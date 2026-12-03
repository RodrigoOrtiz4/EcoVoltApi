<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use App\Http\ApiException;
use App\Models\Usuario;
use App\Repositories\MedidorRepository;
use App\Repositories\NotificacionRepository;
use App\Support\Constantes;
use App\Support\Fecha;
use App\Support\Fotos;
use App\Support\Transaccion;
use Exception;

/**
 * Lecturas semanales del medidor (LecturaMedidor, Guía 1.4):
 *   "inicio" al empezar las clases de la semana y "cierre" al terminarlas.
 *   No se fija el día: con un feriado, el inicio puede ser martes o el cierre jueves.
 *
 * Reglas (Guía 5.4 y 8.5, RF-015, RF-016):
 *   - Cada lectura llega con su uuid_cliente: si se reenvía (sin conexión), no se duplica.
 *   - Es atípica si es menor que la anterior o si avanza mucho más de lo normal;
 *     entonces se exige confirmación explícita ("confirmada": true).
 *   - La foto es opcional, JPG/PNG/WebP de 200 KB como máximo.
 */
final class LecturaMedidorService
{
    public const TIPOS = ['cierre', 'inicio'];
    public const METODOS = ['ocr', 'manual'];
    public const ESTADOS = ['registrada', 'usada_en_calculo', 'omitida'];

    /** Una lectura que avanza más de esta cantidad de veces lo normal se marca atípica. */
    private const FACTOR_FUERA_DE_RANGO = 3;

    /** Lecturas registradas en un solo envío de sincronización. */
    public const LOTE_MAXIMO = 20;

    /**
     * Hora límite (local) para tener cada lectura de la semana. Deja margen para feriados:
     * el inicio puede tomarse lunes o martes (límite martes 12:00) y el cierre jueves o
     * viernes (límite viernes 20:00).
     */
    public const LIMITES = ['inicio' => ['dia' => 2, 'hora' => 12], 'cierre' => ['dia' => 5, 'hora' => 20]];

    private const MESES = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

    public function __construct(
        private readonly MedidorRepository $medidor,
        private readonly ConsumoSemanalService $consumos,
        private readonly NotificacionRepository $notificaciones,
        private readonly Fotos $fotos
    ) {
    }

    /**
     * POST /lecturas-medidor
     *
     * @return array{lectura: array, duplicada: bool, consumos: list<array>, alertas: list<array>}
     */
    public function registrar(Usuario $usuario, array $entrada): array
    {
        $datos = $this->validar($entrada);
        $institucionId = $usuario->institucionId;

        $existente = $this->medidor->lecturaPorUuid($datos['uuid']);
        if ($existente !== null) {
            if ((int) $existente['fkInstitucion'] !== $institucionId) {
                throw ApiException::conflicto('UUID_EN_USO', 'Ese identificador de lectura ya se usó. Genera uno nuevo.');
            }
            return ['lectura' => self::aArreglo($existente), 'duplicada' => true, 'consumos' => [], 'alertas' => []];
        }

        // Después de una lectura de inicio sigue la de cierre: no se toma otra de inicio mientras siga
        // abierto el plazo del cierre de esa semana. Si venció sin cierre, ya se puede tomar otro inicio.
        if ($datos['tipo'] === 'inicio') {
            $anterior = $this->medidor->lecturaVecina($institucionId, $datos['capturadaEn'], 0, true);
            if ($anterior !== null && $anterior['tipo'] === 'inicio') {
                $limiteCierre = self::limiteCierreDe($anterior['capturada_en']);
                if (Fecha::aLocal($datos['capturadaEn']) <= $limiteCierre) {
                    $fecha = Fecha::aLocal($anterior['capturada_en'])->format('d/m');
                    $limite = $limiteCierre->format('d/m') . ' a las ' . $limiteCierre->format('H:i');
                    throw ApiException::conflicto('CIERRE_PENDIENTE',
                        "Ya se tomó la lectura de inicio del {$fecha}. Toma la de cierre; si no se toma antes del {$limite} h, podrás tomar otra de inicio.",
                        ['tipo' => 'Ya se tomó la lectura de inicio; ahora toca la de cierre.']);
                }
            }
        }

        $motivo = $this->motivoAtipica($institucionId, $datos);
        if ($motivo !== null && !$datos['confirmada']) {
            throw ApiException::conflicto('LECTURA_ATIPICA', $motivo, ['valorKwh' => $motivo]);
        }

        $foto = $datos['fotoBase64'] !== null ? $this->fotos->guardar($datos['fotoBase64'], 'lecturas', $datos['uuid']) : null;
        try {
            $resultado = Transaccion::ejecutar(function () use ($usuario, $institucionId, $datos, $motivo, $foto): array {
                $id = $this->medidor->insertarLectura([
                    'uuid' => $datos['uuid'], 'institucionId' => $institucionId, 'responsableId' => $usuario->id,
                    'tipo' => $datos['tipo'], 'valorKwh' => $datos['valorKwh'], 'capturadaEn' => $datos['capturadaEn'],
                    'foto' => $foto, 'metodo' => $datos['metodo'], 'atipica' => $motivo !== null,
                ]);
                $calculo = $this->consumos->procesar($this->medidor->lecturaPorId($id, $institucionId));
                // Si había un aviso de que faltaba esta lectura, ya no aplica.
                $semana = Fecha::aLocal($datos['capturadaEn'])->modify('monday this week')->format('Y-m-d');
                $this->notificaciones->eliminarPorClave("lectura_faltante:{$semana}:{$datos['tipo']}:");
                return ['lectura' => self::aArreglo($this->medidor->lecturaPorId($id, $institucionId)), 'duplicada' => false] + $calculo;
            });
        } catch (\Throwable $e) {
            $this->fotos->borrar($foto);
            throw $e;
        }
        // Fuera de la transacción: el push no debe retrasar ni deshacer el registro.
        $this->avisarAdministradores($usuario, $resultado['lectura'], $motivo !== null);
        return $resultado;
    }

    /** Aviso (y push) a los administradores de la institución: se registró una lectura. */
    private function avisarAdministradores(Usuario $usuario, array $lectura, bool $atipica): void
    {
        $quien = trim($usuario->nombre . ' ' . ($usuario->apellido ?? ''));
        $valor = number_format((float) $lectura['valorKwh'], 1, '.', ',');
        $titulo = 'Lectura de ' . $lectura['tipo'] . ' registrada' . ($atipica ? ' (atípica)' : '');
        $mensaje = "{$quien} registró {$valor} kWh." . ($atipica ? ' Se confirmó como atípica: revísala.' : '');
        foreach ($this->medidor->usuariosActivos($usuario->institucionId, [Constantes::ROL_ADMINISTRATIVO]) as $destino) {
            if ($destino === $usuario->id) {
                continue;
            }
            $this->notificaciones->crear($usuario->institucionId, $destino, 'lectura_registrada', $titulo, $mensaje,
                '/lecturas-medidor', "lectura:{$lectura['id']}:{$destino}");
        }
    }

    /**
     * POST /lecturas-medidor/sincronizar: varias lecturas guardadas sin conexión.
     * Cada una se procesa por separado; un error no detiene a las demás.
     *
     * @return list<array>
     */
    public function sincronizar(Usuario $usuario, mixed $lecturas): array
    {
        if (!is_array($lecturas) || !array_is_list($lecturas) || $lecturas === []) {
            throw ApiException::validacion(['lecturas' => 'Envía una lista con al menos una lectura.']);
        }
        if (count($lecturas) > self::LOTE_MAXIMO) {
            throw ApiException::validacion(['lecturas' => 'Envía como máximo ' . self::LOTE_MAXIMO . ' lecturas por vez.']);
        }
        // En orden de captura, para que los consumos se calculen en secuencia.
        usort($lecturas, static fn ($a, $b): int => strcmp((string) ($a['capturadaEn'] ?? ''), (string) ($b['capturadaEn'] ?? '')));

        $resultados = [];
        foreach ($lecturas as $entrada) {
            $uuid = is_array($entrada) ? (string) ($entrada['uuidCliente'] ?? '') : '';
            try {
                $r = $this->registrar($usuario, is_array($entrada) ? $entrada : []);
                $resultados[] = ['uuidCliente' => $uuid, 'ok' => true, 'duplicada' => $r['duplicada'], 'lectura' => $r['lectura'], 'alertas' => $r['alertas']];
            } catch (ApiException $e) {
                $resultados[] = ['uuidCliente' => $uuid, 'ok' => false, 'error' => $e->aArreglo()];
            }
        }
        return $resultados;
    }

    /** @return array{0: list<array>, 1: int} */
    public function listar(Usuario $usuario, array $filtros, int $desplazamiento, int $limite): array
    {
        [$filas, $total] = $this->medidor->listarLecturas($usuario->institucionId, $filtros, $desplazamiento, $limite);
        return [array_map([self::class, 'aArreglo'], $filas), $total];
    }

    /** GET /lecturas-medidor/ultima: la última de cada tipo (el móvil compara antes de guardar). */
    public function ultimas(Usuario $usuario): array
    {
        $map = fn (?array $l): ?array => $l === null ? null : self::aArreglo($l);
        return [
            'ultima' => $map($this->medidor->ultimaLectura($usuario->institucionId)),
            'cierre' => $map($this->medidor->ultimaLectura($usuario->institucionId, 'cierre')),
            'inicio' => $map($this->medidor->ultimaLectura($usuario->institucionId, 'inicio')),
        ];
    }

    /** Ruta de la foto de una lectura de la institución (o error 404). */
    public function rutaFoto(Usuario $usuario, int $id): array
    {
        $lectura = $this->medidor->lecturaPorId($id, $usuario->institucionId);
        $foto = $this->fotos->ubicar($lectura['foto_url'] ?? null);
        if ($foto === null) {
            throw ApiException::noEncontrado('Esta lectura no tiene foto.');
        }
        return $foto;
    }

    /**
     * Estado de las lecturas de las últimas semanas (RF-013).
     * Una lectura falta cuando pasó su hora límite y no hay ninguna de ese tipo en esa semana.
     * Solo se revisan semanas desde la primera lectura registrada (antes no se usaba el sistema).
     *
     * @return array{semanaActual: array, faltantes: list<array>}
     */
    public function estadoSemanas(int $institucionId, int $semanas = 8, ?DateTimeImmutable $ahora = null): array
    {
        $ahora = ($ahora ?? Fecha::ahora())->setTimezone(Fecha::zonaLocal());
        $lunesActual = $ahora->modify('monday this week')->setTime(0, 0);
        $desde = $lunesActual->modify('-' . ($semanas - 1) . ' weeks');

        $presentes = [];
        foreach ($this->medidor->lecturasDesde($institucionId, Fecha::aBd($desde)) as $l) {
            $lunes = Fecha::aLocal($l['capturada_en'])->modify('monday this week')->format('Y-m-d');
            $presentes[$lunes][$l['tipo']] = true;
        }
        $primera = $this->medidor->lecturasDesde($institucionId, '1970-01-01 00:00:00')[0]['capturada_en'] ?? null;
        $inicioUso = $primera === null ? $lunesActual : Fecha::aLocal($primera)->modify('monday this week')->setTime(0, 0);

        $faltantes = [];
        $actual = [];
        for ($lunes = $desde; $lunes <= $lunesActual; $lunes = $lunes->modify('+1 week')) {
            $clave = $lunes->format('Y-m-d');
            foreach (['inicio', 'cierre'] as $tipo) {
                $limite = $lunes->modify('+' . (self::LIMITES[$tipo]['dia'] - 1) . ' days')->setTime(self::LIMITES[$tipo]['hora'], 0);
                $hecha = isset($presentes[$clave][$tipo]);
                $vencida = !$hecha && $ahora > $limite;
                $item = ['semana' => $clave, 'etiqueta' => self::etiquetaSemana($lunes), 'tipo' => $tipo, 'fechaLimite' => $limite->format(DATE_ATOM)];
                if ($lunes == $lunesActual) {
                    $actual[$tipo] = $item + ['estado' => $hecha ? 'hecha' : ($vencida ? 'vencida' : 'pendiente')];
                }
                if ($vencida && $lunes >= $inicioUso) {
                    $faltantes[] = $item;
                }
            }
        }
        return ['semanaActual' => $actual, 'faltantes' => array_reverse($faltantes)];
    }

    /** Hora límite (local) del cierre de la semana en que se tomó una lectura: viernes 20:00. */
    private static function limiteCierreDe(string $capturadaEnBd): DateTimeImmutable
    {
        $lunes = Fecha::aLocal($capturadaEnBd)->modify('monday this week')->setTime(0, 0);
        return $lunes->modify('+' . (self::LIMITES['cierre']['dia'] - 1) . ' days')->setTime(self::LIMITES['cierre']['hora'], 0);
    }

    public static function aArreglo(array $l): array
    {
        return [
            'id'          => (int) $l['pkLecturaMedidor'],
            'uuidCliente' => $l['uuid_cliente'],
            'tipo'        => $l['tipo'],
            'valorKwh'    => (float) $l['valor_kwh'],
            'capturadaEn' => Fecha::aIso($l['capturada_en']),
            'recibidaEn'  => Fecha::aIso($l['recibida_en']),
            'metodo'      => $l['metodo'],
            'estado'      => $l['estado'],
            'esAtipica'   => (bool) $l['es_atipica'],
            'tieneFoto'   => !empty($l['foto_url']),
            'responsable' => [
                'id'     => (int) $l['fkResponsable'],
                'nombre' => trim(($l['responsable_nombre'] ?? '') . ' ' . ($l['responsable_apellido'] ?? '')),
            ],
        ];
    }

    /** Etiqueta de la semana de clases: "17–21 nov". */
    public static function etiquetaSemana(DateTimeImmutable $lunes): string
    {
        $viernes = $lunes->modify('+4 days');
        $m1 = self::MESES[(int) $lunes->format('n') - 1];
        $m2 = self::MESES[(int) $viernes->format('n') - 1];
        return $m1 === $m2
            ? $lunes->format('j') . '–' . $viernes->format('j') . ' ' . $m2
            : $lunes->format('j') . ' ' . $m1 . ' – ' . $viernes->format('j') . ' ' . $m2;
    }

    // ---------------------------------------------------------------- privado

    /** @return array{uuid: string, tipo: string, valorKwh: float, capturadaEn: string, metodo: string, confirmada: bool, fotoBase64: ?string} */
    private function validar(array $e): array
    {
        $errores = [];

        $uuid = strtolower(trim((string) ($e['uuidCliente'] ?? '')));
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $uuid)) {
            $errores['uuidCliente'] = 'Envía un identificador UUID válido para la lectura.';
        }
        $tipo = $e['tipo'] ?? null;
        if (!in_array($tipo, self::TIPOS, true)) {
            $errores['tipo'] = 'Elige si es lectura de cierre o de inicio.';
        }
        $metodo = $e['metodo'] ?? null;
        if (!in_array($metodo, self::METODOS, true)) {
            $errores['metodo'] = 'Indica si el valor salió de la foto (ocr) o se capturó a mano (manual).';
        }
        $valor = $e['valorKwh'] ?? null;
        if (!is_int($valor) && !is_float($valor) && !(is_string($valor) && is_numeric($valor))) {
            $errores['valorKwh'] = 'Escribe el valor del medidor en kWh.';
        } elseif ((float) $valor < 0 || (float) $valor > 99_999_999.99 || abs(round((float) $valor, 2) - (float) $valor) > 0.000001) {
            $errores['valorKwh'] = 'El valor del medidor debe ser positivo y tener como máximo 2 decimales.';
        }

        $capturadaEn = null;
        try {
            $texto = (string) ($e['capturadaEn'] ?? '');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})$/', $texto)) {
                throw new Exception();
            }
            $fecha = new DateTimeImmutable($texto);
            $ahora = Fecha::ahora();
            if ($fecha > $ahora->modify('+10 minutes')) {
                $errores['capturadaEn'] = 'La fecha de la lectura no puede estar en el futuro. Revisa la hora del teléfono.';
            } elseif ($fecha < $ahora->modify('-90 days')) {
                $errores['capturadaEn'] = 'La lectura tiene más de 90 días. Ya no se puede registrar.';
            } else {
                $capturadaEn = Fecha::aBd($fecha);
            }
        } catch (Exception) {
            $errores['capturadaEn'] = 'Envía la fecha y hora de la lectura en formato ISO 8601 con zona horaria.';
        }

        $foto = $e['fotoBase64'] ?? null;
        if ($foto !== null && (!is_string($foto) || $foto === '')) {
            $errores['fotoBase64'] = 'La foto debe ir en base64.';
        }

        if ($errores !== []) {
            throw ApiException::validacion($errores);
        }
        return [
            'uuid' => $uuid, 'tipo' => $tipo, 'valorKwh' => round((float) $valor, 2), 'capturadaEn' => $capturadaEn,
            'metodo' => $metodo, 'confirmada' => ($e['confirmada'] ?? false) === true, 'fotoBase64' => $foto,
        ];
    }

    /** Motivo por el que la lectura es atípica, o null si es normal (RF-016). */
    private function motivoAtipica(int $institucionId, array $datos): ?string
    {
        $anterior = $this->medidor->lecturaVecina($institucionId, $datos['capturadaEn'], 0, true);
        $siguiente = $this->medidor->lecturaVecina($institucionId, $datos['capturadaEn'], 0, false);

        if ($anterior !== null && $datos['valorKwh'] < (float) $anterior['valor_kwh']) {
            return 'La lectura es menor a la anterior. Revísala antes de guardar.';
        }
        if ($siguiente !== null && $datos['valorKwh'] > (float) $siguiente['valor_kwh']) {
            return 'La lectura es mayor a una lectura posterior ya registrada. Revísala antes de guardar.';
        }
        if ($anterior !== null) {
            $diferencias = $this->medidor->diferenciasRecientes($institucionId, $anterior['tipo'], $datos['tipo'], 8);
            if (count($diferencias) >= 3) {
                $promedio = array_sum($diferencias) / count($diferencias);
                $avance = $datos['valorKwh'] - (float) $anterior['valor_kwh'];
                if ($promedio > 0 && $avance > $promedio * self::FACTOR_FUERA_DE_RANGO) {
                    return 'La lectura avanzó mucho más de lo normal desde la anterior. Revísala antes de guardar.';
                }
            }
        }
        return null;
    }
}
