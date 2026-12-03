<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use App\Repositories\AnalisisRepository;
use App\Support\Constantes;
use App\Support\Fecha;

/**
 * Análisis del consumo bimestral (Guía 2.4) para que la web muestre lo mismo
 * que el escritorio (RNF-U-004).
 *
 * Quién calcula qué (Guía 6.4): el escritorio guarda en "diagnosticos" el consumo
 * esperado, el real, el monto esperado y los kWh ahorrados. Aquí solo se leen
 * esos valores y se derivan las equivalencias fijas (CO2, árboles, pesos) y las
 * agrupaciones por bimestre. El consumo por activo usa la misma fórmula del
 * escritorio porque el desglose no se guarda.
 */
final class AnalisisService
{
    /** Bimestres que se muestran en el histórico (Guía 2.4). */
    public const BIMESTRES_HISTORICO = 6;

    private const MESES = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];

    public function __construct(private readonly AnalisisRepository $repositorio)
    {
    }

    // ------------------------------------------------------------------ panel

    /** GET /panel: indicadores de la última lectura, histórico y comparativo. */
    public function panel(int $institucionId): array
    {
        $lecturas = $this->repositorio->lecturasConDiagnostico($institucionId);
        if ($lecturas === []) {
            return ['hayDatos' => false, 'ultimaLectura' => null, 'indicadores' => null, 'historico' => [], 'comparativo' => null];
        }

        $ultima = $lecturas[0];
        $bimestres = $this->bimestres($lecturas);

        return [
            'hayDatos'      => true,
            'ultimaLectura' => $this->lectura($ultima),
            'indicadores'   => $this->indicadores($ultima),
            'historico'     => $bimestres,
            'comparativo'   => $this->comparativo($bimestres),
        ];
    }

    // ------------------------------------------------------- desglose de carga

    /** GET /desglose-carga: consumo esperado por área y por activo, de mayor a menor. */
    public function desgloseCarga(int $institucionId): array
    {
        $activos = [];
        $areas = [];
        $total = 0.0;
        $hoy = Fecha::ahora();

        foreach ($this->repositorio->activos($institucionId) as $fila) {
            $kwh = self::consumoEsperadoActivo($fila);
            $total += $kwh;
            $areaId = (int) $fila['pkArea'];
            $areas[$areaId] ??= ['id' => $areaId, 'nombre' => $fila['area'], 'kwh' => 0.0, 'activos' => 0, 'equipos' => 0];
            $areas[$areaId]['kwh'] += $kwh;
            $areas[$areaId]['activos']++;
            $areas[$areaId]['equipos'] += (int) $fila['cantidad'];

            $activos[] = [
                'id'        => (int) $fila['pkActivo'],
                'nombre'    => $fila['nombre'],
                'area'      => ['id' => $areaId, 'nombre' => $fila['area']],
                'tipo'      => ['id' => (int) $fila['pkTipo'], 'nombre' => $fila['tipo']],
                'potenciaW' => (float) $fila['potencia'],
                'cantidad'  => (int) $fila['cantidad'],
                'horas'     => (float) $fila['horas'],
                'dias'      => (float) $fila['dias'],
                'kwh'       => $kwh,
                'vidaUtil'  => self::vidaUtil((string) $fila['fecha'], (int) $fila['vida'], $hoy),
            ];
        }

        foreach ($activos as &$activo) {
            $kwhArea = $areas[$activo['area']['id']]['kwh'];
            $activo['porcentajeTotal'] = self::porcentaje($activo['kwh'], $total);
            $activo['porcentajeArea'] = self::porcentaje($activo['kwh'], $kwhArea);
            $activo['kwh'] = round($activo['kwh'], 2);
        }
        unset($activo);

        $areas = array_values(array_map(static function (array $a) use ($total): array {
            $a['porcentaje'] = self::porcentaje($a['kwh'], $total);
            $a['kwh'] = round($a['kwh'], 2);
            return $a;
        }, $areas));

        usort($areas, static fn (array $a, array $b): int => $b['kwh'] <=> $a['kwh']);
        usort($activos, static fn (array $a, array $b): int => $b['kwh'] <=> $a['kwh']);

        $porEstado = ['buena' => 0, 'reemplazar' => 0, 'vencida' => 0];
        foreach ($activos as $a) {
            $porEstado[$a['vidaUtil']['estado']]++;
        }

        return [
            'totalKwh'      => round($total, 2),
            'totalActivos'  => count($activos),
            'totalEquipos'  => array_sum(array_column($activos, 'cantidad')),
            'vidaUtil'      => $porEstado,
            'areas'         => $areas,
            'activos'       => $activos,
        ];
    }

    // ----------------------------------------------------------- lecturas CFE

    /** GET /lecturas-cfe: historial del recibo, promedios e histórico bimestral. */
    public function lecturasCfe(int $institucionId): array
    {
        $lecturas = $this->repositorio->lecturasConDiagnostico($institucionId);
        $n = count($lecturas);
        $sumaConsumo = array_sum(array_map(static fn (array $l): float => (float) $l['consumo'], $lecturas));
        $sumaMonto = array_sum(array_map(static fn (array $l): float => (float) $l['monto'], $lecturas));

        return [
            'total'           => $n,
            'promedioKwh'     => $n > 0 ? round($sumaConsumo / $n, 2) : null,
            'promedioMonto'   => $n > 0 ? round($sumaMonto / $n, 2) : null,
            'precioMedioKwh'  => $sumaConsumo > 0 ? round($sumaMonto / $sumaConsumo, 2) : null,
            'historico'       => $this->bimestres($lecturas),
            'lecturas'        => array_map(fn (array $l): array => $this->lectura($l), $lecturas),
        ];
    }

    // ------------------------------------------------------------- utilidades

    /** Consumo esperado de un activo por bimestre (Guía 2.4): W × h × días × 8.7 semanas × cantidad / 1000. */
    public static function consumoEsperadoActivo(array $activo): float
    {
        return (float) $activo['potencia'] * (float) $activo['horas'] * (float) $activo['dias']
            * Constantes::SEMANAS_POR_BIMESTRE * (int) $activo['cantidad'] / 1000;
    }

    /** "Reemplazar" si queda 15 % o menos de la vida total; "vencida" si ya pasó (Guía 2.4). */
    public static function vidaUtil(string $fechaInstalacion, int $vidaAnios, DateTimeImmutable $hoy): array
    {
        $instalado = new DateTimeImmutable($fechaInstalacion);
        $fin = $instalado->modify("+{$vidaAnios} years");
        $totalDias = max(1, (int) $instalado->diff($fin)->days);
        $restantes = (int) $hoy->diff($fin)->format('%r%a');
        $porcentaje = round($restantes / $totalDias * 100, 1);

        $estado = match (true) {
            $restantes < 0 => 'vencida',
            $porcentaje <= Constantes::PORCENTAJE_VIDA_REEMPLAZO => 'reemplazar',
            default => 'buena',
        };
        return ['estado' => $estado, 'porcentajeRestante' => max(0.0, $porcentaje), 'fin' => $fin->format('Y-m-d')];
    }

    private static function porcentaje(float $parte, float $total): float
    {
        return $total > 0 ? round($parte / $total * 100, 2) : 0.0;
    }

    /** Indicadores de una lectura con su diagnóstico (lo que muestra el Panel principal del escritorio). */
    private function indicadores(array $l): array
    {
        $hayDiagnostico = $l['pkDiagnostico'] !== null;
        $esperado = $hayDiagnostico ? (float) $l['consumoEsperado'] : null;
        $real = $hayDiagnostico ? (float) $l['consumoReal'] : (float) $l['consumo'];
        $ahorrados = !$hayDiagnostico ? null
            : ($l['kwh_ahorrados'] !== null ? (float) $l['kwh_ahorrados'] : round($esperado - $real, 2));
        $montoEsperado = $l['monto_esperado'] !== null ? (float) $l['monto_esperado'] : null;

        return [
            'hayDiagnostico' => $hayDiagnostico,
            'esperadoKwh'    => $esperado,
            'realKwh'        => $real,
            'ahorroKwh'      => $ahorrados,
            'porcentajeAhorro' => $esperado ? self::porcentaje((float) $ahorrados, $esperado) : null,
            'co2EvitadoKg'   => $ahorrados === null ? null : round($ahorrados * Constantes::FACTOR_EMISION_CO2, 2),
            'arboles'        => $ahorrados === null ? null : round($ahorrados / Constantes::KWH_POR_ARBOL, 2),
            'montoEsperado'  => $montoEsperado,
            'montoReal'      => (float) $l['monto'],
            'pesosAhorrados' => $montoEsperado === null ? null : round($montoEsperado - (float) $l['monto'], 2),
        ];
    }

    /** Forma JSON de una lectura CFE con su diagnóstico (también la usa LecturaCfeService). */
    public static function lectura(array $l): array
    {
        return [
            'id'            => (int) $l['pkLectura'],
            'fecha'         => $l['fecha'],
            'tarifa'        => $l['tarifa'],
            'lecturaAnterior' => (float) $l['lecAnterior'],
            'lecturaActual' => (float) $l['lecActual'],
            'consumoKwh'    => (float) $l['consumo'],
            'reactivaKvarh' => $l['reactiva'] !== null ? (float) $l['reactiva'] : null,
            'factorPotencia' => $l['factor'] !== null ? (float) $l['factor'] : null,
            'multiplicador' => (float) $l['multiplicador'],
            'dap'           => (float) $l['dap'],
            'monto'         => (float) $l['monto'],
            'diagnostico'   => $l['pkDiagnostico'] === null ? null : [
                'esperadoKwh'   => (float) $l['consumoEsperado'],
                'realKwh'       => (float) $l['consumoReal'],
                'montoEsperado' => $l['monto_esperado'] !== null ? (float) $l['monto_esperado'] : null,
                'ahorroKwh'     => $l['kwh_ahorrados'] !== null ? (float) $l['kwh_ahorrados']
                    : round((float) $l['consumoEsperado'] - (float) $l['consumoReal'], 2),
            ],
        ];
    }

    /**
     * Bimestres dinámicos (Guía 2.4): hasta 6, del más antiguo al más reciente.
     * La fase sale del mes de la última lectura: ese mes cierra el bimestre actual.
     *
     * @param list<array<string, mixed>> $lecturas ordenadas de la más reciente a la más antigua
     */
    private function bimestres(array $lecturas): array
    {
        if ($lecturas === []) {
            return [];
        }
        $ultima = new DateTimeImmutable((string) $lecturas[0]['fecha']);
        $mesFin = (int) $ultima->format('Y') * 12 + (int) $ultima->format('n') - 1; // meses desde el año 0

        $grupos = [];
        for ($k = self::BIMESTRES_HISTORICO - 1; $k >= 0; $k--) {
            $fin = $mesFin - 2 * $k;
            $inicio = $fin - 1;
            $grupos[$k] = [
                'etiqueta'      => self::MESES[$inicio % 12] . '–' . self::MESES[$fin % 12] . ' ' . intdiv($fin, 12),
                'desde'         => sprintf('%04d-%02d-01', intdiv($inicio, 12), $inicio % 12 + 1),
                'hasta'         => (new DateTimeImmutable(sprintf('%04d-%02d-01', intdiv($fin, 12), $fin % 12 + 1)))->format('Y-m-t'),
                'lecturas'      => 0,
                'diagnosticos'  => 0,
                'realKwh'       => 0.0,
                'esperadoKwh'   => 0.0,
                'ahorroKwh'     => 0.0,
                'montoReal'     => 0.0,
                'montoEsperado' => 0.0,
            ];
        }

        foreach ($lecturas as $l) {
            $fecha = new DateTimeImmutable((string) $l['fecha']);
            $mes = (int) $fecha->format('Y') * 12 + (int) $fecha->format('n') - 1;
            $k = intdiv($mesFin - $mes, 2);
            if ($k >= self::BIMESTRES_HISTORICO) {
                continue;
            }
            $g = &$grupos[$k];
            $g['lecturas']++;
            $g['realKwh'] += (float) $l['consumo'];
            $g['montoReal'] += (float) $l['monto'];
            if ($l['pkDiagnostico'] !== null) {
                $g['diagnosticos']++;
                $g['esperadoKwh'] += (float) $l['consumoEsperado'];
                $g['ahorroKwh'] += $l['kwh_ahorrados'] !== null ? (float) $l['kwh_ahorrados']
                    : (float) $l['consumoEsperado'] - (float) $l['consumoReal'];
                $g['montoEsperado'] += (float) ($l['monto_esperado'] ?? $l['monto']);
            }
            unset($g);
        }

        $resultado = [];
        for ($k = self::BIMESTRES_HISTORICO - 1; $k >= 0; $k--) {
            $g = $grupos[$k];
            foreach (['realKwh', 'esperadoKwh', 'ahorroKwh', 'montoReal', 'montoEsperado'] as $campo) {
                $g[$campo] = round($g[$campo], 2);
            }
            $resultado[] = $g;
        }
        return $resultado;
    }

    /** Comparativo (Guía 2.4): bimestre actual contra el anterior. */
    private function comparativo(array $bimestres): ?array
    {
        $n = count($bimestres);
        if ($n < 2) {
            return null;
        }
        $actual = $bimestres[$n - 1];
        $anterior = $bimestres[$n - 2];
        $variacion = static fn (float $a, float $b): ?float => $b > 0 ? round(($a - $b) / $b * 100, 1) : null;
        return [
            'actual'             => $actual,
            'anterior'           => $anterior,
            'variacionKwh'       => $variacion($actual['realKwh'], $anterior['realKwh']),
            'variacionMonto'     => $variacion($actual['montoReal'], $anterior['montoReal']),
        ];
    }
}
