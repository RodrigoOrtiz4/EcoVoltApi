<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use App\Http\ApiException;
use App\Models\Usuario;
use App\Repositories\NotificacionRepository;
use App\Repositories\ReporteRepository;
use App\Support\Constantes;
use App\Support\Fecha;
use App\Support\Fotos;
use App\Support\Transaccion;
use Exception;

/**
 * Reportes de desperdicio y fallas (RF-021 a RF-023, Guía 5.4).
 *
 *   - Cualquier usuario envía reportes desde la app móvil: foto, área y descripción.
 *   - Administrativo y Operativo ven todos los de su institución y cambian el estatus;
 *     los demás solo ven los suyos.
 *   - Estatus en orden válido y sin reabrir:
 *       recibido -> en_atencion -> resuelto
 *       recibido | en_atencion -> descartado
 *     ("pendiente_de_envio" solo existe en el teléfono, antes de sincronizar).
 *   - Cada cambio queda en el historial con quién, cuándo y un comentario opcional.
 */
final class ReporteService
{
    public const ESTATUS = ['recibido', 'en_atencion', 'resuelto', 'descartado'];
    /** Desperdicio: luces o equipos encendidos sin uso. Falla: algo descompuesto (migración 006). */
    public const TIPOS = ['desperdicio', 'falla'];
    public const TRANSICIONES = [
        'recibido'    => ['en_atencion', 'descartado'],
        'en_atencion' => ['resuelto', 'descartado'],
        'resuelto'    => [],
        'descartado'  => [],
    ];
    public const ROLES_GESTION = [Constantes::ROL_ADMINISTRATIVO, Constantes::ROL_OPERATIVO];
    public const LOTE_MAXIMO = 10;
    private const DESCRIPCION_MINIMA = 10;
    private const DESCRIPCION_MAXIMA = 500;

    public function __construct(
        private readonly ReporteRepository $reportes,
        private readonly NotificacionRepository $notificaciones,
        private readonly Fotos $fotos
    ) {
    }

    /** GET /areas: para el formulario del reporte en el móvil y el filtro de la web. */
    public function areas(Usuario $usuario): array
    {
        return array_map(static fn (array $a): array => ['id' => (int) $a['pkArea'], 'nombre' => $a['nombre']],
            $this->reportes->areas($usuario->institucionId));
    }

    /**
     * POST /reportes
     *
     * @return array{reporte: array, duplicado: bool}
     */
    public function crear(Usuario $usuario, array $entrada): array
    {
        $datos = $this->validar($usuario, $entrada);

        $existente = $this->reportes->porUuid($datos['uuid']);
        if ($existente !== null) {
            if ((int) $existente['fkInstitucion'] !== $usuario->institucionId || (int) $existente['fkUsuario'] !== $usuario->id) {
                throw ApiException::conflicto('UUID_EN_USO', 'Ese identificador de reporte ya se usó. Genera uno nuevo.');
            }
            return ['reporte' => $this->aArreglo($usuario, $existente), 'duplicado' => true];
        }

        $foto = $this->fotos->guardar($datos['fotoBase64'], 'reportes', $datos['uuid']);
        try {
            $id = Transaccion::ejecutar(function () use ($usuario, $datos, $foto): int {
                $id = $this->reportes->insertar([
                    'uuid' => $datos['uuid'], 'institucionId' => $usuario->institucionId, 'usuarioId' => $usuario->id,
                    'areaId' => $datos['areaId'], 'tipo' => $datos['tipo'], 'descripcion' => $datos['descripcion'], 'foto' => $foto, 'capturadoEn' => $datos['capturadoEn'],
                ]);
                $this->reportes->registrarHistorial($id, null, 'recibido', $usuario->id, null);
                return $id;
            });
        } catch (\Throwable $e) {
            $this->fotos->borrar($foto);
            throw $e;
        }

        $reporte = $this->reportes->porId($id, $usuario->institucionId);
        $this->avisarNuevo($usuario, $reporte);
        return ['reporte' => $this->aArreglo($usuario, $reporte), 'duplicado' => false];
    }

    /**
     * POST /reportes/sincronizar: reportes guardados sin conexión (RF-040).
     * Cada uno se procesa por separado; un error no detiene a los demás.
     */
    public function sincronizar(Usuario $usuario, mixed $reportes): array
    {
        if (!is_array($reportes) || !array_is_list($reportes) || $reportes === []) {
            throw ApiException::validacion(['reportes' => 'Envía una lista con al menos un reporte.']);
        }
        if (count($reportes) > self::LOTE_MAXIMO) {
            throw ApiException::validacion(['reportes' => 'Envía como máximo ' . self::LOTE_MAXIMO . ' reportes por vez.']);
        }
        $resultados = [];
        foreach ($reportes as $entrada) {
            $uuid = is_array($entrada) ? (string) ($entrada['uuidCliente'] ?? '') : '';
            try {
                $r = $this->crear($usuario, is_array($entrada) ? $entrada : []);
                $resultados[] = ['uuidCliente' => $uuid, 'ok' => true, 'duplicado' => $r['duplicado'], 'reporte' => $r['reporte']];
            } catch (ApiException $e) {
                $resultados[] = ['uuidCliente' => $uuid, 'ok' => false, 'error' => $e->aArreglo()];
            }
        }
        return $resultados;
    }

    /** @return array{0: list<array>, 1: int} */
    public function listar(Usuario $usuario, array $filtros, int $desplazamiento, int $limite): array
    {
        if (!$this->gestiona($usuario)) {
            $filtros['usuarioId'] = $usuario->id; // solo los suyos
        }
        [$filas, $total] = $this->reportes->listar($usuario->institucionId, $filtros, $desplazamiento, $limite);
        return [array_map(fn (array $r): array => $this->aArreglo($usuario, $r), $filas), $total];
    }

    public function resumen(Usuario $usuario): array
    {
        return $this->reportes->resumen($usuario->institucionId);
    }

    /** GET /reportes/{id}: con su historial de estatus. */
    public function obtener(Usuario $usuario, int $id): array
    {
        $reporte = $this->accesible($usuario, $id);
        return $this->aArreglo($usuario, $reporte) + [
            'historial' => array_map(static fn (array $h): array => [
                'estatusAnterior' => $h['estatus_anterior'],
                'estatus'         => $h['estatus_nuevo'],
                'comentario'      => $h['comentario'],
                'fecha'           => Fecha::aIso($h['fecha']),
                'usuario'         => [
                    'id' => (int) $h['fkUsuario'], 'nombre' => trim($h['nombre'] . ' ' . $h['apellido']),
                    'rolEtiqueta' => Constantes::ETIQUETAS_ROL[$h['rol']] ?? $h['rol'],
                ],
            ], $this->reportes->historial($id)),
        ];
    }

    /** PUT /reportes/{id}/estatus */
    public function cambiarEstatus(Usuario $usuario, int $id, mixed $estatus, mixed $comentario): array
    {
        $reporte = $this->accesible($usuario, $id);
        if (!in_array($estatus, self::ESTATUS, true)) {
            throw ApiException::validacion(['estatus' => 'Elige un estatus de la lista.']);
        }
        if ($comentario !== null && (!is_string($comentario) || mb_strlen(trim($comentario)) > 255)) {
            throw ApiException::validacion(['comentario' => 'El comentario debe tener como máximo 255 caracteres.']);
        }
        $comentario = is_string($comentario) && trim($comentario) !== '' ? trim($comentario) : null;

        $actual = $reporte['estatus'];
        if (!in_array($estatus, self::TRANSICIONES[$actual] ?? [], true)) {
            $mensaje = in_array($actual, ['resuelto', 'descartado'], true)
                ? 'Este reporte ya está ' . ($actual === 'resuelto' ? 'resuelto' : 'descartado') . ' y no se puede reabrir.'
                : 'Ese cambio de estatus no es válido. Un reporte recibido pasa primero a "En atención".';
            throw ApiException::conflicto('ESTATUS_INVALIDO', $mensaje, ['estatus' => $mensaje]);
        }

        Transaccion::ejecutar(function () use ($usuario, $id, $actual, $estatus, $comentario): void {
            $this->reportes->cambiarEstatus($id, $estatus, $estatus === 'en_atencion' ? $usuario->id : null);
            $this->reportes->registrarHistorial($id, $actual, $estatus, $usuario->id, $comentario);
        });
        // Alguien ya lo tomó: el aviso de "nuevo reporte" deja de estar pendiente para todos.
        $this->notificaciones->marcarLeidasPorClave("reporte:{$id}:");
        return $this->obtener($usuario, $id);
    }

    /** @return array{ruta: string, tipo: string} */
    public function rutaFoto(Usuario $usuario, int $id): array
    {
        $foto = $this->fotos->ubicar($this->accesible($usuario, $id)['foto_url']);
        if ($foto === null) {
            throw ApiException::noEncontrado('Este reporte no tiene foto.');
        }
        return $foto;
    }

    public function aArreglo(Usuario $usuario, array $r): array
    {
        return [
            'id'          => (int) $r['pkReporte'],
            'uuidCliente' => $r['uuid_cliente'],
            'tipo'        => $r['tipo'],
            'area'        => ['id' => (int) $r['fkArea'], 'nombre' => $r['area_nombre']],
            'descripcion' => $r['descripcion'],
            'tieneFoto'   => !empty($r['foto_url']),
            'capturadoEn' => Fecha::aIso($r['capturado_en']),
            'recibidoEn'  => Fecha::aIso($r['recibido_en']),
            'estatus'     => $r['estatus'],
            'reportadoPor' => [
                'id' => (int) $r['fkUsuario'], 'nombre' => trim($r['reporta_nombre'] . ' ' . $r['reporta_apellido']),
                'rolEtiqueta' => Constantes::ETIQUETAS_ROL[$r['reporta_rol']] ?? $r['reporta_rol'],
            ],
            'atiende'     => $r['fkAtiende'] === null ? null
                : ['id' => (int) $r['fkAtiende'], 'nombre' => trim($r['atiende_nombre'] . ' ' . $r['atiende_apellido'])],
            // Cambios que puede hacer quien consulta (vacío si no gestiona reportes o ya es final).
            'siguientes'  => $this->gestiona($usuario) ? self::TRANSICIONES[$r['estatus']] ?? [] : [],
        ];
    }

    // ---------------------------------------------------------------- privado

    private function gestiona(Usuario $usuario): bool
    {
        return $usuario->tieneRol(...self::ROLES_GESTION);
    }

    /** El reporte de la institución; quien no gestiona solo accede a los suyos. */
    private function accesible(Usuario $usuario, int $id): array
    {
        $reporte = $this->reportes->porId($id, $usuario->institucionId);
        if ($reporte === null || (!$this->gestiona($usuario) && (int) $reporte['fkUsuario'] !== $usuario->id)) {
            throw ApiException::noEncontrado('No encontramos ese reporte.');
        }
        return $reporte;
    }

    private function avisarNuevo(Usuario $usuario, array $r): void
    {
        $id = (int) $r['pkReporte'];
        $descripcion = mb_strlen($r['descripcion']) > 110 ? mb_substr($r['descripcion'], 0, 107) . '…' : $r['descripcion'];
        foreach ($this->reportes->usuariosActivos($usuario->institucionId, self::ROLES_GESTION) as $destino) {
            if ($destino === $usuario->id) {
                continue;
            }
            $this->notificaciones->crear($usuario->institucionId, $destino, 'reporte_nuevo', 'Nuevo reporte en ' . $r['area_nombre'],
                $descripcion, "/reportes/{$id}", "reporte:{$id}:{$destino}");
        }
    }

    /** @return array{uuid: string, areaId: int, tipo: string, descripcion: string, capturadoEn: string, fotoBase64: string} */
    private function validar(Usuario $usuario, array $e): array
    {
        $errores = [];

        $uuid = strtolower(trim((string) ($e['uuidCliente'] ?? '')));
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $uuid)) {
            $errores['uuidCliente'] = 'Envía un identificador UUID válido para el reporte.';
        }

        $areaId = filter_var($e['areaId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($areaId === false || $this->reportes->area($areaId, $usuario->institucionId) === null) {
            $errores['areaId'] = 'Elige el área donde viste el problema.';
        }

        $tipo = $e['tipo'] ?? null;
        if (!in_array($tipo, self::TIPOS, true)) {
            $errores['tipo'] = 'Elige si es un desperdicio o una falla.';
        }

        $descripcion = is_string($e['descripcion'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $e['descripcion'])) : '';
        $largo = mb_strlen($descripcion);
        if ($largo < self::DESCRIPCION_MINIMA) {
            $errores['descripcion'] = 'Describe el problema con al menos ' . self::DESCRIPCION_MINIMA . ' caracteres.';
        } elseif ($largo > self::DESCRIPCION_MAXIMA) {
            $errores['descripcion'] = 'La descripción debe tener como máximo ' . self::DESCRIPCION_MAXIMA . ' caracteres.';
        }

        $capturadoEn = null;
        try {
            $texto = (string) ($e['capturadoEn'] ?? '');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})$/', $texto)) {
                throw new Exception();
            }
            $fecha = new DateTimeImmutable($texto);
            $ahora = Fecha::ahora();
            if ($fecha > $ahora->modify('+10 minutes')) {
                $errores['capturadoEn'] = 'La fecha del reporte no puede estar en el futuro. Revisa la hora del teléfono.';
            } elseif ($fecha < $ahora->modify('-90 days')) {
                $errores['capturadoEn'] = 'El reporte tiene más de 90 días. Ya no se puede enviar.';
            } else {
                $capturadoEn = Fecha::aBd($fecha);
            }
        } catch (Exception) {
            $errores['capturadoEn'] = 'Envía la fecha y hora del reporte en formato ISO 8601 con zona horaria.';
        }

        $foto = $e['fotoBase64'] ?? null;
        if (!is_string($foto) || $foto === '') {
            $errores['fotoBase64'] = 'Agrega una foto del problema.';
        }

        if ($errores !== []) {
            throw ApiException::validacion($errores);
        }
        return ['uuid' => $uuid, 'areaId' => $areaId, 'tipo' => $tipo, 'descripcion' => $descripcion, 'capturadoEn' => $capturadoEn, 'fotoBase64' => $foto];
    }
}
