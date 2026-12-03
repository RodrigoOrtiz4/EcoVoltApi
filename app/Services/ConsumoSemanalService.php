<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\MedidorRepository;
use App\Repositories\NotificacionRepository;
use App\Support\Constantes;
use App\Support\Fecha;

/**
 * Calcula los consumos con las lecturas del medidor y genera las alertas (Guía 9.6).
 * Corre en el servidor al registrar cada lectura, no cuando alguien abre la página.
 *
 *   cierre -> inicio de la semana siguiente = consumo del FIN DE SEMANA -> alerta FANTASMA si supera fantasma_kwh
 *   inicio -> cierre de la misma semana     = consumo de la SEMANA      -> alerta EXCESIVA si supera en excesivo_pct %
 *                                                                          el promedio histórico semanal
 * No se fijan días: con feriados el cierre puede ser jueves o el inicio martes.
 * Ambos se multiplican por el multiplicador del medidor (el del último recibo CFE).
 * Solo se emparejan lecturas consecutivas de tipo distinto y cercanas en el tiempo:
 * si falta una lectura, ese periodo no se calcula (no se inventan consumos).
 */
final class ConsumoSemanalService
{
    /** Días máximos entre el cierre y el inicio para contarlo como fin de semana (puentes incluidos). */
    public const DIAS_MAXIMOS_FIN_SEMANA = 5;

    /** Días máximos entre el inicio y el cierre para contarlo como una semana de clases. */
    public const DIAS_MAXIMOS_SEMANA = 6;

    /** Valores si la institución aún no configuró sus umbrales. */
    public const UMBRALES_POR_DEFECTO = ['fantasma_kwh' => 5.0, 'excesivo_pct' => 30.0, 'semanas_comparacion' => 0, 'semanas_minimas' => 3];

    private const MESES = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

    public function __construct(
        private readonly MedidorRepository $medidor,
        private readonly NotificacionRepository $notificaciones
    ) {
    }

    /**
     * Empareja una lectura recién registrada con su anterior y su siguiente.
     *
     * @return array{consumos: list<array>, alertas: list<array>}
     */
    public function procesar(array $lectura): array
    {
        $resultado = ['consumos' => [], 'alertas' => []];
        $institucionId = (int) $lectura['fkInstitucion'];
        $id = (int) $lectura['pkLecturaMedidor'];

        $anterior = $this->medidor->lecturaVecina($institucionId, $lectura['capturada_en'], $id, true);
        $siguiente = $this->medidor->lecturaVecina($institucionId, $lectura['capturada_en'], $id, false);

        foreach ([[$anterior, $lectura], [$lectura, $siguiente]] as [$a, $b]) {
            if ($a !== null && $b !== null) {
                $this->emparejar($a, $b, $resultado);
            }
        }
        return $resultado;
    }

    /** Umbrales vigentes de una institución (o los valores por defecto). */
    public function umbrales(int $institucionId): array
    {
        $fila = $this->medidor->umbrales($institucionId);
        if ($fila === null) {
            return self::UMBRALES_POR_DEFECTO + ['fkActualizo' => null, 'actualizado_en' => null, 'actualizo_nombre' => null, 'actualizo_apellido' => null];
        }
        return [
            'fantasma_kwh'        => (float) $fila['fantasma_kwh'],
            'excesivo_pct'        => (float) $fila['excesivo_pct'],
            'semanas_comparacion' => (int) $fila['semanas_comparacion'],
            'semanas_minimas'     => (int) $fila['semanas_minimas'],
        ] + $fila;
    }

    /** "17 al 21 nov" o "28 nov al 2 dic". */
    public static function periodoTexto(string $desde, string $hasta): string
    {
        [, $m1, $d1] = array_map('intval', explode('-', $desde));
        [, $m2, $d2] = array_map('intval', explode('-', $hasta));
        return $m1 === $m2
            ? "{$d1} al {$d2} " . self::MESES[$m2 - 1]
            : "{$d1} " . self::MESES[$m1 - 1] . " al {$d2} " . self::MESES[$m2 - 1];
    }

    // ---------------------------------------------------------------- privado

    private function emparejar(array $a, array $b, array &$resultado): void
    {
        if ($a['tipo'] === $b['tipo']) {
            return; // falta una lectura entre ambas
        }
        $institucionId = (int) $a['fkInstitucion'];
        $desdeLocal = Fecha::aLocal($a['capturada_en']);
        $hastaLocal = Fecha::aLocal($b['capturada_en']);
        $dias = $desdeLocal->setTime(0, 0)->diff($hastaLocal->setTime(0, 0))->days;
        $esFinSemana = $a['tipo'] === 'cierre';
        if ($dias > ($esFinSemana ? self::DIAS_MAXIMOS_FIN_SEMANA : self::DIAS_MAXIMOS_SEMANA)) {
            return;
        }

        $multiplicador = $this->medidor->multiplicadorVigente($institucionId);
        $kwh = round(((float) $b['valor_kwh'] - (float) $a['valor_kwh']) * $multiplicador, 2);
        if ($kwh < 0) {
            return; // una de las dos lecturas es errónea: no se calcula un consumo negativo
        }
        $desde = $desdeLocal->format('Y-m-d');
        $hasta = $hastaLocal->format('Y-m-d');

        if ($esFinSemana) {
            $consumoId = $this->medidor->crearConsumoFinSemana($institucionId, (int) $a['pkLecturaMedidor'], (int) $b['pkLecturaMedidor'], $kwh, $multiplicador, $desde, $hasta);
        } else {
            $consumoId = $this->medidor->crearConsumoSemana($institucionId, (int) $a['pkLecturaMedidor'], (int) $b['pkLecturaMedidor'], $kwh, $multiplicador, $desde, $hasta);
        }
        $this->medidor->marcarUsadas([(int) $a['pkLecturaMedidor'], (int) $b['pkLecturaMedidor']]);
        if ($consumoId === 0) {
            return; // ya estaba calculado
        }

        $resultado['consumos'][] = [
            'id' => $consumoId, 'tipo' => $esFinSemana ? 'fin_semana' : 'semana', 'consumoKwh' => $kwh,
            'multiplicador' => $multiplicador, 'desde' => $desde, 'hasta' => $hasta,
        ];
        $alerta = $esFinSemana
            ? $this->evaluarFantasma($institucionId, $consumoId, $kwh, $desde, $hasta)
            : $this->evaluarExcesivo($institucionId, $consumoId, $kwh, $desde, $hasta);
        if ($alerta !== null) {
            $resultado['alertas'][] = $alerta;
        }
    }

    private function evaluarFantasma(int $institucionId, int $consumoId, float $kwh, string $desde, string $hasta): ?array
    {
        $umbral = $this->umbrales($institucionId)['fantasma_kwh'];
        if ($kwh <= $umbral) {
            return null;
        }
        $mensaje = sprintf(
            'El fin de semana del %s se consumieron %s kWh con la escuela vacía (umbral: %s kWh).',
            self::periodoTexto($desde, $hasta), self::numero($kwh), self::numero($umbral)
        );
        return $this->crearAlerta($institucionId, 'fantasma', $consumoId, null, $kwh, $umbral, $mensaje);
    }

    private function evaluarExcesivo(int $institucionId, int $consumoId, float $kwh, string $desde, string $hasta): ?array
    {
        $u = $this->umbrales($institucionId);
        $historial = $this->medidor->promedioSemanal($institucionId, $desde, $u['semanas_comparacion'], $consumoId);
        if ($historial['semanas'] < $u['semanas_minimas'] || !$historial['promedio']) {
            return null; // todavía no hay historial suficiente para comparar
        }
        $promedio = round($historial['promedio'], 2);
        if ($kwh <= $promedio * (1 + $u['excesivo_pct'] / 100)) {
            return null;
        }
        $mensaje = sprintf(
            'La semana del %s se consumieron %s kWh, %s %% más que el promedio de %s kWh.',
            self::periodoTexto($desde, $hasta), self::numero($kwh),
            self::numero(($kwh - $promedio) / $promedio * 100, 0), self::numero($promedio)
        );
        return $this->crearAlerta($institucionId, 'excesivo', null, $consumoId, $kwh, $promedio, $mensaje);
    }

    private function crearAlerta(int $institucionId, string $tipo, ?int $finSemanaId, ?int $semanaId, float $kwh, float $referencia, string $mensaje): ?array
    {
        $id = $this->medidor->crearAlerta([
            'institucionId' => $institucionId, 'finSemanaId' => $finSemanaId, 'semanaId' => $semanaId, 'tipo' => $tipo,
            'consumoKwh' => $kwh, 'referenciaKwh' => $referencia, 'mensaje' => $mensaje,
        ]);
        if ($id === 0) {
            return null;
        }
        $titulo = $tipo === 'fantasma' ? 'Consumo fantasma' : 'Consumo excesivo';
        foreach ($this->medidor->usuariosActivos($institucionId, [Constantes::ROL_ADMINISTRATIVO]) as $usuarioId) {
            $this->notificaciones->crear($institucionId, $usuarioId, 'alerta_consumo', $titulo, $mensaje, '/alertas', "alerta:{$id}:{$usuarioId}");
        }
        return ['id' => $id, 'tipo' => $tipo, 'consumoKwh' => $kwh, 'referenciaKwh' => $referencia, 'mensaje' => $mensaje];
    }

    private static function numero(float $valor, int $decimales = 1): string
    {
        $texto = number_format($valor, $decimales, '.', ',');
        return str_contains($texto, '.') ? rtrim(rtrim($texto, '0'), '.') : $texto;
    }
}
