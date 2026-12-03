<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\ApiException;
use App\Http\Validador;
use App\Models\Usuario;
use App\Repositories\LecturaCfeRepository;
use App\Support\Constantes;
use App\Support\Transaccion;

/**
 * Alta, edición y baja de las lecturas bimestrales del recibo CFE con su
 * diagnóstico (pantalla "Lecturas CFE" del escritorio).
 *
 * Quién calcula qué (Guía 6.4): el escritorio calcula el consumo, el factor de
 * potencia, el monto y el diagnóstico con sus calculadoras de tarifa, y la API
 * guarda esos resultados tal como llegan. Aquí solo se valida que sean coherentes
 * con las columnas y entre sí; la web los lee (GET /panel, /lecturas-cfe).
 *
 * Diagnóstico en el cuerpo:
 *   "diagnostico": { esperadoKwh, realKwh, montoEsperado?, ahorroKwh? }  lo crea o lo reemplaza
 *   "diagnostico": null                                                    lo borra (solo en PUT)
 *   sin la clave "diagnostico"                                             lo deja como está
 */
final class LecturaCfeService
{
    private const MAX_KWH = 999_999.99;       // DECIMAL(8,2)
    private const MAX_PESOS = 99_999_999.99;  // DECIMAL(10,2)

    public function __construct(private readonly LecturaCfeRepository $repositorio)
    {
    }

    public function ver(Usuario $usuario, int $lecturaId): array
    {
        return AnalisisService::lectura($this->existente($lecturaId, $usuario));
    }

    public function crear(Usuario $usuario, array $cuerpo): array
    {
        [$datos, $diagnostico] = $this->validar($cuerpo, $usuario);
        $id = Transaccion::ejecutar(function () use ($usuario, $datos, $diagnostico): int {
            $id = $this->repositorio->crear($datos, $usuario->institucionId);
            if (is_array($diagnostico)) {
                $this->repositorio->guardarDiagnostico($id, $usuario->institucionId, $datos['fecha'], $diagnostico);
            }
            return $id;
        });
        return $this->ver($usuario, $id);
    }

    public function actualizar(Usuario $usuario, int $lecturaId, array $cuerpo): array
    {
        $this->existente($lecturaId, $usuario);
        [$datos, $diagnostico] = $this->validar($cuerpo, $usuario, $lecturaId);
        Transaccion::ejecutar(function () use ($usuario, $lecturaId, $datos, $diagnostico, $cuerpo): void {
            $this->repositorio->actualizar($lecturaId, $datos);
            if (is_array($diagnostico)) {
                $this->repositorio->guardarDiagnostico($lecturaId, $usuario->institucionId, $datos['fecha'], $diagnostico);
            } elseif (array_key_exists('diagnostico', $cuerpo)) {
                $this->repositorio->eliminarDiagnostico($lecturaId);
            } else {
                $this->repositorio->sincronizarFechaDiagnostico($lecturaId, $datos['fecha']);
            }
        });
        return $this->ver($usuario, $lecturaId);
    }

    public function eliminar(Usuario $usuario, int $lecturaId): void
    {
        $this->existente($lecturaId, $usuario);
        $this->repositorio->eliminar($lecturaId);
    }

    // ---------------------------------------------------------------- privado

    /** @return array{0: array<string, mixed>, 1: ?array} datos de la lectura y diagnóstico (null si no viene) */
    private function validar(array $cuerpo, Usuario $usuario, int $lecturaId = 0): array
    {
        $v = new Validador($cuerpo);
        $v->enLista('tarifa', Constantes::TARIFAS, 'Selecciona una tarifa de la lista.')
            ->fecha('fecha', 'la fecha del recibo')
            ->decimal('lecturaAnterior', 'la lectura anterior', 0, self::MAX_KWH)
            ->decimal('lecturaActual', 'la lectura actual', 0, self::MAX_KWH)
            ->decimal('consumoKwh', 'el consumo (kWh)', 0, self::MAX_KWH)
            ->decimal('reactivaKvarh', 'la energía reactiva (kVArh)', 0, self::MAX_KWH, 2, false)
            ->decimal('factorPotencia', 'el factor de potencia', 0, 100, 2, false)
            ->decimal('multiplicador', 'el multiplicador', 0, 999.99, 2, true, true)
            ->decimal('dap', 'el DAP', 0, self::MAX_PESOS)
            ->decimal('monto', 'el monto', 0, self::MAX_PESOS);

        if (!$v->tieneError('lecturaAnterior') && !$v->tieneError('lecturaActual') && $v->valor('lecturaActual') < $v->valor('lecturaAnterior')) {
            $v->errorEn('lecturaActual', 'La lectura actual no puede ser menor que la anterior.');
        }
        if (!$v->tieneError('fecha') && $this->repositorio->porFecha((string) $v->valor('fecha'), $usuario->institucionId, $lecturaId) !== null) {
            $v->errorEn('fecha', 'Ya hay una lectura con esa fecha.');
        }

        $diagnostico = null;
        $errores = [];
        if (is_array($cuerpo['diagnostico'] ?? null)) {
            [$diagnostico, $errores] = $this->validarDiagnostico($cuerpo['diagnostico']);
        } elseif (isset($cuerpo['diagnostico'])) {
            $errores['diagnostico'] = 'El diagnóstico debe ser un objeto o null.';
        }
        foreach ($errores as $campo => $mensaje) {
            $v->errorEn($campo, $mensaje);
        }
        $v->validar();
        return [$v->valores(), $diagnostico];
    }

    /** @return array{0: ?array, 1: array<string, string>} con los errores prefijados ("diagnostico.esperadoKwh") */
    private function validarDiagnostico(array $datos): array
    {
        $v = new Validador($datos);
        $v->decimal('esperadoKwh', 'el consumo esperado (kWh)', 0, self::MAX_KWH)
            ->decimal('realKwh', 'el consumo real (kWh)', 0, self::MAX_KWH)
            ->decimal('montoEsperado', 'el monto esperado', 0, self::MAX_PESOS, 2, false)
            ->decimal('ahorroKwh', 'los kWh ahorrados', -self::MAX_KWH, self::MAX_KWH, 2, false);
        try {
            $v->validar();
        } catch (ApiException $e) {
            $errores = [];
            foreach ($e->campos ?? [] as $campo => $mensaje) {
                $errores['diagnostico.' . $campo] = $mensaje;
            }
            return [null, $errores];
        }
        $d = $v->valores();
        // Si el escritorio no manda el ahorro, se guarda el que resulta (esperado - real).
        $d['ahorroKwh'] ??= round($d['esperadoKwh'] - $d['realKwh'], 2);
        return [$d, []];
    }

    private function existente(int $lecturaId, Usuario $usuario): array
    {
        return $this->repositorio->lectura($lecturaId, $usuario->institucionId)
            ?? throw ApiException::noEncontrado('No encontramos esa lectura CFE.');
    }
}
