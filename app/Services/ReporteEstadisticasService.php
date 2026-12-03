<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use App\Models\Usuario;
use App\Repositories\ReporteRepository;
use App\Support\Fecha;
use App\Support\Periodo;

/**
 * GET /reportes/estadisticas?desde=&hasta=  (ADMINISTRATIVO, OPERATIVO)
 *
 * Estadísticas de los reportes de desperdicio y fallas capturados en el periodo
 * (sin fechas: todos). Las fechas se agrupan en hora local.
 *
 *   - Tasa de resolución: resueltos entre los que no se descartaron.
 *   - Primera respuesta: de que llega a la API al primer cambio de estatus.
 *   - Resolución: de que llega a la API a que se marca resuelto.
 *   - Tendencia: por semana (lunes a domingo) si el rango es de hasta 120 días; si no, por mes.
 *   - Pendientes atrasados: recibidos o en atención con 3 días o más de espera (los 5 más antiguos).
 */
final class ReporteEstadisticasService
{
    private const DIAS_POR_SEMANA_MAXIMO = 120;
    private const PENDIENTES_MAXIMO = 5;
    /** Un pendiente se considera atrasado desde los 3 días de espera. */
    private const DIAS_ATRASO = 3;

    public function __construct(private readonly ReporteRepository $reportes)
    {
    }

    public function estadisticas(Usuario $usuario, mixed $desde, mixed $hasta): array
    {
        $periodo = Periodo::opcional($desde, $hasta);
        $filas = $this->reportes->paraEstadisticas($usuario->institucionId, $periodo['desdeBd'] ?? null, $periodo['hastaBd'] ?? null);

        return [
            'periodo'             => $periodo === null ? null : ['desde' => $periodo['desde'], 'hasta' => $periodo['hasta'], 'dias' => $periodo['dias']],
            'totales'             => $this->totales($filas),
            'tiempos'             => $this->tiempos($filas),
            'tendencia'           => $this->tendencia($filas, $periodo),
            'porArea'             => $this->porArea($filas),
            'atencion'            => $this->atencion($filas),
            'pendientesAntiguos'  => $this->pendientesAntiguos($filas),
        ];
    }

    private function totales(array $filas): array
    {
        $estatus = array_fill_keys(ReporteService::ESTATUS, 0);
        $tipos = array_fill_keys(ReporteService::TIPOS, 0);
        foreach ($filas as $f) {
            $estatus[$f['estatus']]++;
            $tipos[$f['tipo']]++;
        }
        $validos = count($filas) - $estatus['descartado'];
        return [
            'reportes'        => count($filas),
            'porEstatus'      => $estatus,
            'porTipo'         => $tipos,
            'pendientes'      => $estatus['recibido'] + $estatus['en_atencion'],
            'tasaResolucion'  => $validos > 0 ? round($estatus['resuelto'] * 100 / $validos, 1) : null,
        ];
    }

    private function tiempos(array $filas): array
    {
        $horas = static fn (string $de, string $a): float => (strtotime($a . ' UTC') - strtotime($de . ' UTC')) / 3600;
        $respuesta = [];
        $resolucion = [];
        foreach ($filas as $f) {
            if ($f['primera_respuesta'] !== null) {
                $respuesta[] = max(0.0, $horas($f['recibido_en'], $f['primera_respuesta']));
            }
            if ($f['resuelto_en'] !== null) {
                $resolucion[] = max(0.0, $horas($f['recibido_en'], $f['resuelto_en']));
            }
        }
        return ['primeraRespuesta' => self::medidas($respuesta), 'resolucion' => self::medidas($resolucion)];
    }

    /** @param list<float> $valores */
    private static function medidas(array $valores): array
    {
        if ($valores === []) {
            return ['reportes' => 0, 'promedioHoras' => null, 'medianaHoras' => null];
        }
        sort($valores);
        $n = count($valores);
        $mitad = intdiv($n, 2);
        $mediana = $n % 2 === 1 ? $valores[$mitad] : ($valores[$mitad - 1] + $valores[$mitad]) / 2;
        return ['reportes' => $n, 'promedioHoras' => round(array_sum($valores) / $n, 1), 'medianaHoras' => round($mediana, 1)];
    }

    private function tendencia(array $filas, ?array $periodo): array
    {
        $zona = Fecha::zonaLocal();
        $hoy = Fecha::ahora()->setTimezone($zona)->setTime(0, 0);
        if ($periodo !== null) {
            $inicio = new DateTimeImmutable($periodo['desde'], $zona);
            $fin = new DateTimeImmutable($periodo['hasta'], $zona);
        } elseif ($filas !== []) {
            $inicio = Fecha::aLocal($filas[0]['capturado_en'])->setTime(0, 0);
            $fin = $hoy;
        } else {
            return ['unidad' => 'semana', 'puntos' => []];
        }

        $porSemana = (int) $inicio->diff($fin)->days + 1 <= self::DIAS_POR_SEMANA_MAXIMO;
        $cubeta = static fn (DateTimeImmutable $d): string => $porSemana
            ? $d->modify('-' . ((int) $d->format('N') - 1) . ' days')->format('Y-m-d')
            : $d->format('Y-m-01');

        $puntos = [];
        $paso = $porSemana ? '+1 week' : '+1 month';
        for ($d = new DateTimeImmutable($cubeta($inicio), $zona); $d->format('Y-m-d') <= $fin->format('Y-m-d'); $d = $d->modify($paso)) {
            $puntos[$d->format('Y-m-d')] = ['inicio' => $d->format('Y-m-d'), 'desperdicio' => 0, 'falla' => 0];
        }
        foreach ($filas as $f) {
            $clave = $cubeta(Fecha::aLocal($f['capturado_en']));
            if (isset($puntos[$clave])) {
                $puntos[$clave][$f['tipo']]++;
            }
        }
        return ['unidad' => $porSemana ? 'semana' : 'mes', 'puntos' => array_values($puntos)];
    }

    private function porArea(array $filas): array
    {
        $areas = [];
        foreach ($filas as $f) {
            $id = (int) $f['fkArea'];
            $areas[$id] ??= ['id' => $id, 'nombre' => $f['area_nombre'], 'reportes' => 0, 'desperdicio' => 0, 'falla' => 0, 'pendientes' => 0];
            $areas[$id]['reportes']++;
            $areas[$id][$f['tipo']]++;
            if (in_array($f['estatus'], ['recibido', 'en_atencion'], true)) {
                $areas[$id]['pendientes']++;
            }
        }
        usort($areas, static fn (array $a, array $b): int => [$b['reportes'], $a['nombre']] <=> [$a['reportes'], $b['nombre']]);
        return $areas;
    }

    /** Quién atiende: reportes que tomó (quedaron a su cargo) y que marcó como resueltos. */
    private function atencion(array $filas): array
    {
        $personas = [];
        $sumar = static function (array &$personas, int $id, string $nombre, string $campo): void {
            $personas[$id] ??= ['id' => $id, 'nombre' => $nombre, 'tomados' => 0, 'resueltos' => 0];
            $personas[$id][$campo]++;
        };
        foreach ($filas as $f) {
            if ($f['fkAtiende'] !== null) {
                $sumar($personas, (int) $f['fkAtiende'], trim($f['atiende_nombre'] . ' ' . $f['atiende_apellido']), 'tomados');
            }
            if ($f['resuelto_por'] !== null) {
                $sumar($personas, (int) $f['resuelto_por'], trim($f['resuelve_nombre'] . ' ' . $f['resuelve_apellido']), 'resueltos');
            }
        }
        usort($personas, static fn (array $a, array $b): int => [$b['resueltos'], $b['tomados'], $a['nombre']] <=> [$a['resueltos'], $a['tomados'], $b['nombre']]);
        return $personas;
    }

    /** Sin resolver con 3 días o más de espera, del que lleva más tiempo al más reciente. */
    private function pendientesAntiguos(array $filas): array
    {
        $ahora = Fecha::ahora()->getTimestamp();
        $dias = static fn (array $f): int => intdiv(max(0, $ahora - strtotime($f['recibido_en'] . ' UTC')), 86400);
        $abiertos = array_filter($filas, static fn (array $f): bool => in_array($f['estatus'], ['recibido', 'en_atencion'], true)
            && $dias($f) >= self::DIAS_ATRASO);
        usort($abiertos, static fn (array $a, array $b): int => strcmp($a['recibido_en'], $b['recibido_en']));
        return array_map(static fn (array $f): array => [
            'id'          => (int) $f['pkReporte'],
            'tipo'        => $f['tipo'],
            'area'        => $f['area_nombre'],
            'estatus'     => $f['estatus'],
            'descripcion' => mb_strimwidth($f['descripcion'], 0, 90, '…'),
            'recibidoEn'  => Fecha::aIso($f['recibido_en']),
            'diasEsperando' => $dias($f),
        ], array_slice($abiertos, 0, self::PENDIENTES_MAXIMO));
    }
}
