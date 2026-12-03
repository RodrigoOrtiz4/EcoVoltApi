<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Fecha;
use DateTimeImmutable;
use App\Http\ApiException;
use App\Http\Request;
use App\Http\Response;
use App\Services\AlertaService;
use App\Services\LecturaMedidorService;

/**
 * Lecturas semanales del medidor, consumos, alertas y umbrales.
 *   POST /lecturas-medidor                 RESPONSABLE_LECTURA, ADMINISTRATIVO
 *   POST /lecturas-medidor/sincronizar     RESPONSABLE_LECTURA, ADMINISTRATIVO
 *   GET  /lecturas-medidor                 RESPONSABLE_LECTURA, ADMINISTRATIVO
 *   GET  /lecturas-medidor/ultima          RESPONSABLE_LECTURA, ADMINISTRATIVO
 *   GET  /lecturas-medidor/faltantes       ADMINISTRATIVO
 *   GET  /lecturas-medidor/{id}/foto       RESPONSABLE_LECTURA, ADMINISTRATIVO
 *   GET  /recordatorios/pendientes         RESPONSABLE_LECTURA, ADMINISTRATIVO
 *   GET  /consumos-semanales               ADMINISTRATIVO
 *   GET  /mi-escuela/consumo               ALUMNO (última semana de clases y su CO₂, para las equivalencias de la app)
 *   GET  /alertas | PUT /alertas/{id} | POST /alertas/marcar-vistas   ADMINISTRATIVO
 *   GET  /umbrales | PUT /umbrales         ADMINISTRATIVO
 */
final class MedidorController
{
    public function __construct(
        private readonly LecturaMedidorService $lecturas,
        private readonly AlertaService $alertas
    ) {
    }

    // ---------------------------------------------------------------- lecturas

    public function registrar(Request $request): Response
    {
        $r = $this->lecturas->registrar($request->usuario(), $request->cuerpo());
        if ($r['duplicada']) {
            return Response::ok($r + ['mensaje' => 'Esta lectura ya estaba registrada.']);
        }
        return Response::creado($r + ['mensaje' => '¡Lectura guardada correctamente!']);
    }

    public function sincronizar(Request $request): Response
    {
        return Response::ok(['resultados' => $this->lecturas->sincronizar($request->usuario(), $request->entrada('lecturas'))]);
    }

    public function listar(Request $request): Response
    {
        $filtros = [
            'tipo'    => in_array($request->consulta('tipo'), LecturaMedidorService::TIPOS, true) ? $request->consulta('tipo') : null,
            'estado'  => in_array($request->consulta('estado'), LecturaMedidorService::ESTADOS, true) ? $request->consulta('estado') : null,
            'atipica' => in_array($request->consulta('atipica'), ['1', 'true'], true),
        ];
        // Periodo en días locales -> límites en UTC para comparar con capturada_en
        $periodo = self::periodoDe($request);
        if ($periodo !== null) {
            $zona = Fecha::zonaLocal();
            $filtros['desdeBd'] = Fecha::aBd(new DateTimeImmutable($periodo['desde'] . ' 00:00:00', $zona));
            $filtros['hastaBd'] = Fecha::aBd((new DateTimeImmutable($periodo['hasta'] . ' 00:00:00', $zona))->modify('+1 day'));
        }
        $p = $request->paginacion();
        [$elementos, $total] = $this->lecturas->listar($request->usuario(), $filtros, $p['desplazamiento'], $p['porPagina']);
        return Response::paginada($elementos, $p['pagina'], $p['porPagina'], $total);
    }

    public function ultima(Request $request): Response
    {
        return Response::ok($this->lecturas->ultimas($request->usuario()));
    }

    public function faltantes(Request $request): Response
    {
        $semanas = filter_var($request->consulta('semanas', 8), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 26]]) ?: 8;
        return Response::ok($this->lecturas->estadoSemanas($request->usuario()->institucionId, $semanas));
    }

    public function recordatorios(Request $request): Response
    {
        return Response::ok($this->lecturas->estadoSemanas($request->usuario()->institucionId, 1)['semanaActual']);
    }

    public function foto(Request $request): Response
    {
        $foto = $this->lecturas->rutaFoto($request->usuario(), $request->parametroEntero('id'));
        return Response::archivo($foto['ruta'], $foto['tipo']);
    }

    // --------------------------------------------------------------- consumos

    public function consumosSemanales(Request $request): Response
    {
        $semanas = filter_var($request->consulta('semanas', 8), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 52]]) ?: 8;
        return Response::ok($this->alertas->consumosSemanales($request->usuario(), $semanas, self::periodoDe($request)));
    }

    /** kg de CO₂ que se emiten por cada kWh consumido (factor que pidió el proyecto). */
    public const KG_CO2_POR_KWH = 0.444;

    /**
     * Consumo de la escuela para los alumnos: la última semana de clases con dato y la anterior,
     * con su CO₂. La app convierte los kWh en equivalencias que un niño entiende (focos, tele, árboles).
     */
    public function consumoEscuela(Request $request): Response
    {
        $semanas = array_values(array_filter(
            $this->alertas->consumosSemanales($request->usuario(), 8)['semanas'],
            static fn (array $s): bool => $s['semanaKwh'] !== null
        ));
        $dato = static fn (?array $s): ?array => $s === null ? null : [
            'semana'   => $s['semana'],
            'etiqueta' => $s['etiqueta'],
            'kwh'      => round((float) $s['semanaKwh'], 1),
            'co2Kg'    => round((float) $s['semanaKwh'] * self::KG_CO2_POR_KWH, 1),
        ];
        $n = count($semanas);
        return Response::ok([
            'ultima'       => $dato($semanas[$n - 1] ?? null),
            'anterior'     => $dato($semanas[$n - 2] ?? null),
            'kgCo2PorKwh'  => self::KG_CO2_POR_KWH,
        ]);
    }

    /** Días que puede abarcar como máximo un periodo consultado (unos 3 años). */
    private const DIAS_MAXIMOS_PERIODO = 1100;

    /**
     * Periodo opcional ?desde=AAAA-MM-DD&hasta=AAAA-MM-DD (días locales, ambos incluidos).
     * Sin ninguno de los dos: null. Con uno solo, mal escrito o al revés: 422.
     *
     * @return ?array{desde: string, hasta: string}
     */
    private static function periodoDe(Request $request): ?array
    {
        $desde = trim((string) $request->consulta('desde', ''));
        $hasta = trim((string) $request->consulta('hasta', ''));
        if ($desde === '' && $hasta === '') {
            return null;
        }
        $fecha = static function (string $texto): ?DateTimeImmutable {
            $f = DateTimeImmutable::createFromFormat('!Y-m-d', $texto);
            return $f !== false && $f->format('Y-m-d') === $texto ? $f : null;
        };
        $errores = [];
        $d = $fecha($desde);
        $h = $fecha($hasta);
        if ($d === null) {
            $errores['desde'] = 'Elige la fecha de inicio del periodo.';
        }
        if ($h === null) {
            $errores['hasta'] = 'Elige la fecha de fin del periodo.';
        }
        if ($d !== null && $h !== null) {
            if ($d > $h) {
                $errores['hasta'] = 'La fecha de fin debe ser igual o posterior a la de inicio.';
            } elseif ($d->diff($h)->days > self::DIAS_MAXIMOS_PERIODO) {
                $errores['hasta'] = 'El periodo puede abarcar hasta 3 años.';
            }
        }
        if ($errores !== []) {
            throw ApiException::validacion($errores, 'Revisa las fechas del periodo.');
        }
        return ['desde' => $desde, 'hasta' => $hasta];
    }

    // ---------------------------------------------------------------- alertas

    public function alertas(Request $request): Response
    {
        $filtros = [
            'tipo'   => in_array($request->consulta('tipo'), AlertaService::TIPOS, true) ? $request->consulta('tipo') : null,
            'estado' => in_array($request->consulta('estado'), AlertaService::ESTADOS, true) ? $request->consulta('estado') : null,
        ];
        $p = $request->paginacion();
        [$elementos, $total] = $this->alertas->listar($request->usuario(), $filtros, $p['desplazamiento'], $p['porPagina']);
        $respuesta = Response::paginada($elementos, $p['pagina'], $p['porPagina'], $total);
        return $respuesta->conEncabezado('X-Alertas-Nuevas', (string) $this->alertas->resumen($request->usuario())['nuevas']);
    }

    public function resumenAlertas(Request $request): Response
    {
        return Response::ok($this->alertas->resumen($request->usuario()));
    }

    public function marcarVista(Request $request): Response
    {
        if ($request->entrada('estado') !== 'vista') {
            throw ApiException::validacion(['estado' => 'Solo puedes marcar la alerta como "vista".']);
        }
        return Response::ok([
            'alerta'  => $this->alertas->marcarVista($request->usuario(), $request->parametroEntero('id')),
            'mensaje' => 'Alerta marcada como vista.',
        ]);
    }

    public function marcarTodasVistas(Request $request): Response
    {
        $n = $this->alertas->marcarTodasVistas($request->usuario());
        return Response::ok(['marcadas' => $n, 'mensaje' => $n === 1 ? '1 alerta marcada como vista.' : "{$n} alertas marcadas como vistas."]);
    }

    // --------------------------------------------------------------- umbrales

    public function umbrales(Request $request): Response
    {
        return Response::ok($this->alertas->umbrales($request->usuario()));
    }

    public function guardarUmbrales(Request $request): Response
    {
        $cuerpo = $request->cuerpo();
        $errores = [];
        $decimal = static function (string $campo, float $min, float $max, string $mensaje) use ($cuerpo, &$errores): ?float {
            $v = $cuerpo[$campo] ?? null;
            if ((!is_int($v) && !is_float($v) && !(is_string($v) && is_numeric($v))) || (float) $v < $min || (float) $v > $max
                || abs(round((float) $v, 2) - (float) $v) > 0.000001) {
                $errores[$campo] = $mensaje;
                return null;
            }
            return round((float) $v, 2);
        };
        $fantasma = $decimal('fantasmaKwh', 0, 99_999, 'Escribe los kWh del fin de semana: un número de 0 en adelante, con hasta 2 decimales.');
        $excesivo = $decimal('excesivoPct', 1, 500, 'Escribe un porcentaje entre 1 y 500.');

        $entero = static function (string $campo, int $min, int $max, string $mensaje) use ($cuerpo, &$errores): ?int {
            $v = filter_var($cuerpo[$campo] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
            if ($v === false || is_bool($cuerpo[$campo] ?? null)) {
                $errores[$campo] = $mensaje;
                return null;
            }
            return $v;
        };
        $comparacion = $entero('semanasComparacion', 0, 52, 'Escribe un número de semanas entre 0 (todo el historial) y 52.');
        $minimas = $entero('semanasMinimas', 1, 52, 'Escribe un número de semanas entre 1 y 52.');
        if ($comparacion !== null && $minimas !== null && $comparacion > 0 && $minimas > $comparacion) {
            $errores['semanasMinimas'] = 'Las semanas mínimas no pueden ser más que las semanas a comparar.';
        }
        if ($errores !== []) {
            throw ApiException::validacion($errores);
        }

        return Response::ok([
            'umbrales' => $this->alertas->guardarUmbrales($request->usuario(), [
                'fantasmaKwh' => $fantasma, 'excesivoPct' => $excesivo,
                'semanasComparacion' => $comparacion, 'semanasMinimas' => $minimas,
            ]),
            'mensaje'  => '¡Umbrales guardados!',
        ]);
    }
}
