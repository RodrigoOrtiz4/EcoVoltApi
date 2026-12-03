<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use App\Http\ApiException;
use App\Models\Usuario;
use App\Repositories\MedidorRepository;
use App\Repositories\NotificacionRepository;
use App\Support\Fecha;

/**
 * Consulta de alertas y consumos semanales, alertas vistas y umbrales (ADMINISTRATIVO).
 * Las alertas las crea ConsumoSemanalService al registrar lecturas.
 */
final class AlertaService
{
    public const TIPOS = ['fantasma', 'excesivo'];
    public const ESTADOS = ['nueva', 'vista'];

    public function __construct(
        private readonly MedidorRepository $medidor,
        private readonly ConsumoSemanalService $consumos,
        private readonly NotificacionRepository $notificaciones
    ) {
    }

    /** @return array{0: list<array>, 1: int} */
    public function listar(Usuario $usuario, array $filtros, int $desplazamiento, int $limite): array
    {
        [$filas, $total] = $this->medidor->listarAlertas($usuario->institucionId, $filtros, $desplazamiento, $limite);
        return [array_map([self::class, 'aArreglo'], $filas), $total];
    }

    public function resumen(Usuario $usuario): array
    {
        return $this->medidor->resumenAlertas($usuario->institucionId);
    }

    /** PUT /alertas/{id}: marcar como vista (las alertas no se atienden en el sistema, solo se revisan). */
    public function marcarVista(Usuario $usuario, int $id): array
    {
        $alerta = $this->medidor->alertaPorId($id, $usuario->institucionId);
        if ($alerta === null) {
            throw ApiException::noEncontrado('No encontramos esa alerta.');
        }
        if ($alerta['estado'] === 'nueva') {
            $this->medidor->marcarVista($id, $usuario->id);
            $this->notificaciones->marcarLeidasPorClave("alerta:{$id}:");
        }
        return self::aArreglo($this->medidor->alertaPorId($id, $usuario->institucionId));
    }

    /** POST /alertas/marcar-vistas: todas las nuevas de la institución. */
    public function marcarTodasVistas(Usuario $usuario): int
    {
        $ids = $this->medidor->marcarTodasVistas($usuario->institucionId, $usuario->id);
        foreach ($ids as $id) {
            $this->notificaciones->marcarLeidasPorClave("alerta:{$id}:");
        }
        return count($ids);
    }

    /** GET /umbrales */
    public function umbrales(Usuario $usuario): array
    {
        $u = $this->consumos->umbrales($usuario->institucionId);
        return [
            'fantasmaKwh'        => $u['fantasma_kwh'],
            'excesivoPct'        => $u['excesivo_pct'],
            'semanasComparacion' => $u['semanas_comparacion'],
            'semanasMinimas'     => $u['semanas_minimas'],
            'actualizadoEn'      => Fecha::aIso($u['actualizado_en'] ?? null),
            'actualizadoPor'     => $u['actualizo_nombre'] ? trim($u['actualizo_nombre'] . ' ' . $u['actualizo_apellido']) : null,
        ];
    }

    /** PUT /umbrales (los valores ya vienen validados). Aplican a las alertas que se generen desde ahora. */
    public function guardarUmbrales(Usuario $usuario, array $valores): array
    {
        $this->medidor->guardarUmbrales($usuario->institucionId, [
            'fantasma_kwh'        => $valores['fantasmaKwh'],
            'excesivo_pct'        => $valores['excesivoPct'],
            'semanas_comparacion' => $valores['semanasComparacion'],
            'semanas_minimas'     => $valores['semanasMinimas'],
        ], $usuario->id);
        return $this->umbrales($usuario);
    }

    /** Semanas máximas que se traen al consultar un periodo (unos 3 años de clases). */
    public const MAXIMO_SEMANAS_PERIODO = 160;

    /**
     * GET /consumos-semanales: por cada semana, el consumo de clases (inicio a cierre)
     * y el del fin de semana que le sigue, de la más antigua a la más reciente.
     * Sin periodo: las últimas $semanas. Con periodo ["desde" => "Y-m-d", "hasta" => "Y-m-d"]:
     * las semanas que empiezan dentro de él (el fin de semana cuenta en la semana de su cierre).
     * "resumen" trae los totales para comparar un periodo con otro.
     *
     * @param ?array{desde: string, hasta: string} $periodo
     */
    public function consumosSemanales(Usuario $usuario, int $semanas, ?array $periodo = null): array
    {
        $porSemana = [];
        $agregar = function (string $fecha, string $campo, array $fila) use (&$porSemana): void {
            $lunes = (new DateTimeImmutable($fecha))->modify('monday this week');
            $clave = $lunes->format('Y-m-d');
            $porSemana[$clave] ??= [
                'semana' => $clave, 'etiqueta' => LecturaMedidorService::etiquetaSemana($lunes),
                'semanaKwh' => null, 'finSemanaKwh' => null, 'semanaPeriodo' => null, 'finSemanaPeriodo' => null,
            ];
            $porSemana[$clave][$campo . 'Kwh'] = (float) $fila['consumo_kwh'];
            $porSemana[$clave][$campo . 'Periodo'] = ['desde' => $fila['periodo_inicio'], 'hasta' => $fila['periodo_fin']];
        };
        $limite = $periodo === null ? $semanas : self::MAXIMO_SEMANAS_PERIODO;
        $desde = $periodo['desde'] ?? null;
        $hasta = $periodo['hasta'] ?? null;
        foreach ($this->medidor->consumosSemana($usuario->institucionId, $limite, $desde, $hasta) as $fila) {
            $agregar($fila['periodo_inicio'], 'semana', $fila);
        }
        // El fin de semana empieza con el cierre de clases: pertenece a esa semana.
        foreach ($this->medidor->consumosFinSemana($usuario->institucionId, $limite, $desde, $hasta) as $fila) {
            $agregar($fila['periodo_inicio'], 'finSemana', $fila);
        }
        ksort($porSemana);
        $lista = array_values($porSemana);
        if ($periodo === null) {
            $lista = array_slice($lista, -$semanas);
        }

        $u = $this->consumos->umbrales($usuario->institucionId);
        $resumen = self::totalesPeriodo($lista, (float) $u['fantasma_kwh']);
        return [
            'semanas'           => $lista,
            'periodo'           => $periodo,
            'resumen'           => $resumen,
            'promedioSemanaKwh' => $resumen['promedioSemanaKwh'],
            'umbralFantasmaKwh' => $u['fantasma_kwh'],
        ];
    }

    /** Totales, promedios y extremos de una lista de semanas (solo cuentan las que tienen dato). */
    private static function totalesPeriodo(array $lista, float $umbralFantasma): array
    {
        $clases = array_values(array_filter($lista, static fn (array $s): bool => $s['semanaKwh'] !== null));
        $findes = array_values(array_filter($lista, static fn (array $s): bool => $s['finSemanaKwh'] !== null));
        $extremo = static function (bool $mayor) use ($clases): ?array {
            $elegida = null;
            foreach ($clases as $s) {
                if ($elegida === null || ($mayor ? $s['semanaKwh'] > $elegida['semanaKwh'] : $s['semanaKwh'] < $elegida['semanaKwh'])) {
                    $elegida = $s;
                }
            }
            return $elegida === null ? null : ['semana' => $elegida['semana'], 'etiqueta' => $elegida['etiqueta'], 'kwh' => $elegida['semanaKwh']];
        };
        $totalClases = round(array_sum(array_column($clases, 'semanaKwh')), 2);
        $totalFindes = round(array_sum(array_column($findes, 'finSemanaKwh')), 2);
        return [
            'semanasClases'        => count($clases),
            'finesSemana'          => count($findes),
            'totalSemanaKwh'       => $totalClases,
            'totalFinSemanaKwh'    => $totalFindes,
            'totalKwh'             => round($totalClases + $totalFindes, 2),
            'promedioSemanaKwh'    => $clases === [] ? null : round($totalClases / count($clases), 2),
            'promedioFinSemanaKwh' => $findes === [] ? null : round($totalFindes / count($findes), 2),
            'semanaMayor'          => $extremo(true),
            'semanaMenor'          => $extremo(false),
            'finesSobreUmbral'     => count(array_filter($findes, static fn (array $s): bool => $s['finSemanaKwh'] > $umbralFantasma)),
        ];
    }

    public static function aArreglo(array $a): array
    {
        return [
            'id'            => (int) $a['pkAlerta'],
            'tipo'          => $a['tipo'],
            'estado'        => $a['estado'],
            'mensaje'       => $a['mensaje'],
            'consumoKwh'    => (float) $a['consumo_kwh'],
            'referenciaKwh' => $a['referencia_kwh'] !== null ? (float) $a['referencia_kwh'] : null,
            'periodo'       => ['desde' => $a['periodo_inicio'], 'hasta' => $a['periodo_fin']],
            'creadaEn'      => Fecha::aIso($a['creada_en']),
            'vistaEn'       => Fecha::aIso($a['vista_en']),
            'vistaPor'      => $a['vio_nombre'] ? trim($a['vio_nombre'] . ' ' . $a['vio_apellido']) : null,
        ];
    }
}
