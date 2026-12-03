<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\ApiException;
use App\Http\Validador;
use App\Models\Usuario;
use App\Repositories\InventarioRepository;
use App\Support\Fecha;

/**
 * Tipos de equipo, áreas y activos (pantalla "Registro de activos" y
 * "Desglose de carga" del escritorio). La web no los edita: estos endpoints
 * son para la app de escritorio (Guía 6.1).
 *
 * Reglas:
 *  - Los nombres no se repiten (tipos en todo el catálogo; áreas dentro de la institución).
 *  - Un tipo o un área en uso no se elimina (los activos y los reportes los referencian):
 *    primero se cambian esos activos de tipo o de área.
 *  - Límites de los activos según sus columnas: potencia DECIMAL(8,2), horas DECIMAL(4,2) hasta 24,
 *    días DECIMAL(3,1) hasta 7 por semana, vida en años y fecha de instalación no futura.
 */
final class InventarioService
{
    public function __construct(private readonly InventarioRepository $repositorio)
    {
    }

    // ------------------------------------------------------------------ tipos

    public function tipos(Usuario $usuario): array
    {
        return array_map(fn (array $t): array => $this->tipo($t), $this->repositorio->tipos($usuario->institucionId));
    }

    public function crearTipo(array $datos): array
    {
        $nombre = $this->nombre($datos, 'el nombre del tipo', 40);
        if ($this->repositorio->tipoPorNombre($nombre) !== null) {
            throw ApiException::conflicto('TIPO_DUPLICADO', 'Ya existe un tipo con ese nombre.', ['nombre' => 'Ya existe un tipo con ese nombre.']);
        }
        $id = $this->repositorio->crearTipo($nombre);
        return ['id' => $id, 'nombre' => $nombre, 'activos' => 0];
    }

    public function renombrarTipo(Usuario $usuario, int $tipoId, array $datos): array
    {
        $this->tipoExistente($tipoId);
        $nombre = $this->nombre($datos, 'el nombre del tipo', 40);
        if ($this->repositorio->tipoPorNombre($nombre, $tipoId) !== null) {
            throw ApiException::conflicto('TIPO_DUPLICADO', 'Ya existe un tipo con ese nombre.', ['nombre' => 'Ya existe un tipo con ese nombre.']);
        }
        $this->repositorio->renombrarTipo($tipoId, $nombre);
        foreach ($this->repositorio->tipos($usuario->institucionId) as $t) {
            if ((int) $t['pkTipo'] === $tipoId) {
                return $this->tipo($t);
            }
        }
        return ['id' => $tipoId, 'nombre' => $nombre];
    }

    public function eliminarTipo(int $tipoId): void
    {
        $this->tipoExistente($tipoId);
        $enUso = $this->repositorio->activosConTipo($tipoId);
        if ($enUso > 0) {
            throw ApiException::conflicto('TIPO_EN_USO', $this->enUso('Este tipo', $enUso) . ' Cámbialos de tipo antes de eliminarlo.');
        }
        $this->repositorio->eliminarTipo($tipoId);
    }

    // ------------------------------------------------------------------ áreas

    public function areas(Usuario $usuario): array
    {
        return array_map(fn (array $a): array => $this->area($a), $this->repositorio->areas($usuario->institucionId));
    }

    public function crearArea(Usuario $usuario, array $datos): array
    {
        $nombre = $this->nombre($datos, 'el nombre del área', 40);
        if ($this->repositorio->areaPorNombre($nombre, $usuario->institucionId) !== null) {
            throw ApiException::conflicto('AREA_DUPLICADA', 'Ya existe un área con ese nombre.', ['nombre' => 'Ya existe un área con ese nombre.']);
        }
        $id = $this->repositorio->crearArea($nombre, $usuario->institucionId);
        return $this->area($this->repositorio->area($id, $usuario->institucionId));
    }

    public function renombrarArea(Usuario $usuario, int $areaId, array $datos): array
    {
        $this->areaExistente($areaId, $usuario);
        $nombre = $this->nombre($datos, 'el nombre del área', 40);
        if ($this->repositorio->areaPorNombre($nombre, $usuario->institucionId, $areaId) !== null) {
            throw ApiException::conflicto('AREA_DUPLICADA', 'Ya existe un área con ese nombre.', ['nombre' => 'Ya existe un área con ese nombre.']);
        }
        $this->repositorio->renombrarArea($areaId, $nombre);
        return $this->area($this->repositorio->area($areaId, $usuario->institucionId));
    }

    public function eliminarArea(Usuario $usuario, int $areaId): void
    {
        $area = $this->areaExistente($areaId, $usuario);
        if ((int) $area['activos'] > 0) {
            throw ApiException::conflicto('AREA_EN_USO', $this->enUso('Esta área', (int) $area['activos']) . ' Cámbialos de área antes de eliminarla.');
        }
        if ((int) $area['reportes'] > 0) {
            throw ApiException::conflicto('AREA_EN_USO', 'Esta área tiene reportes de la brigada. Se conserva para no perder su historial.');
        }
        $this->repositorio->eliminarArea($areaId);
    }

    // ---------------------------------------------------------------- activos

    /** @param array{areaId?: ?int, tipoId?: ?int} $filtros */
    public function activos(Usuario $usuario, array $filtros): array
    {
        $hoy = Fecha::ahora()->setTimezone(Fecha::zonaLocal());
        return array_map(fn (array $a): array => $this->activo($a, $hoy), $this->repositorio->activos($usuario->institucionId, $filtros));
    }

    public function verActivo(Usuario $usuario, int $activoId): array
    {
        return $this->activo($this->activoExistente($activoId, $usuario), Fecha::ahora()->setTimezone(Fecha::zonaLocal()));
    }

    public function crearActivo(Usuario $usuario, array $datos): array
    {
        $id = $this->repositorio->crearActivo($this->validarActivo($usuario, $datos), $usuario->institucionId);
        return $this->verActivo($usuario, $id);
    }

    public function actualizarActivo(Usuario $usuario, int $activoId, array $datos): array
    {
        $this->activoExistente($activoId, $usuario);
        $this->repositorio->actualizarActivo($activoId, $this->validarActivo($usuario, $datos));
        return $this->verActivo($usuario, $activoId);
    }

    public function eliminarActivo(Usuario $usuario, int $activoId): void
    {
        $this->activoExistente($activoId, $usuario);
        $this->repositorio->eliminarActivo($activoId);
    }

    // ---------------------------------------------------------------- privado

    private function validarActivo(Usuario $usuario, array $datos): array
    {
        $v = new Validador($datos);
        $v->texto('nombre', 'el nombre del activo', 1, 60)
            ->entero('tipoId', 'un tipo')
            ->entero('areaId', 'un área')
            ->decimal('potencia', 'la potencia (W)', 0, 999_999.99, 2, true, true)
            ->decimal('cantidad', 'la cantidad', 1, 100_000, 0)
            ->decimal('horas', 'las horas de uso por día', 0, 24, 2, true, true)
            ->decimal('dias', 'los días de uso por semana', 0, 7, 1, true, true)
            ->decimal('vida', 'la vida útil (años)', 1, 100, 0)
            ->fecha('fecha', 'la fecha de instalación');
        if (!$v->tieneError('tipoId') && $this->repositorio->tipo((int) $v->valor('tipoId')) === null) {
            $v->errorEn('tipoId', 'Selecciona un tipo de la lista.');
        }
        if (!$v->tieneError('areaId') && $this->repositorio->area((int) $v->valor('areaId'), $usuario->institucionId) === null) {
            $v->errorEn('areaId', 'Selecciona un área de la lista.');
        }
        $v->validar();
        return $v->valores();
    }

    private function nombre(array $datos, string $nombreLegible, int $max): string
    {
        $v = new Validador($datos);
        $v->texto('nombre', $nombreLegible, 1, $max)->validar();
        return (string) $v->valor('nombre');
    }

    private function tipoExistente(int $tipoId): array
    {
        return $this->repositorio->tipo($tipoId) ?? throw ApiException::noEncontrado('No encontramos ese tipo de equipo.');
    }

    private function areaExistente(int $areaId, Usuario $usuario): array
    {
        return $this->repositorio->area($areaId, $usuario->institucionId) ?? throw ApiException::noEncontrado('No encontramos esa área.');
    }

    private function activoExistente(int $activoId, Usuario $usuario): array
    {
        return $this->repositorio->activo($activoId, $usuario->institucionId) ?? throw ApiException::noEncontrado('No encontramos ese activo.');
    }

    private function enUso(string $sujeto, int $activos): string
    {
        return $sujeto . ' tiene ' . $activos . ($activos === 1 ? ' activo.' : ' activos.');
    }

    private function tipo(array $t): array
    {
        return ['id' => (int) $t['pkTipo'], 'nombre' => $t['nombre'], 'activos' => (int) ($t['activos'] ?? 0)];
    }

    private function area(array $a): array
    {
        return ['id' => (int) $a['pkArea'], 'nombre' => $a['nombre'], 'activos' => (int) $a['activos'], 'reportes' => (int) $a['reportes']];
    }

    /** Mismos datos y cálculos que el desglose de carga (consumo esperado y vida útil, Guía 2.4). */
    private function activo(array $a, \DateTimeImmutable $hoy): array
    {
        return [
            'id'                  => (int) $a['pkActivo'],
            'nombre'              => $a['nombre'],
            'tipo'                => ['id' => (int) $a['pkTipo'], 'nombre' => $a['tipo']],
            'area'                => ['id' => (int) $a['pkArea'], 'nombre' => $a['area']],
            'potencia'            => (float) $a['potencia'],
            'cantidad'            => (int) $a['cantidad'],
            'horas'               => (float) $a['horas'],
            'dias'                => (float) $a['dias'],
            'vida'                => (int) $a['vida'],
            'fecha'               => $a['fecha'],
            'consumoEsperadoKwh'  => round(AnalisisService::consumoEsperadoActivo($a), 2),
            'vidaUtil'            => AnalisisService::vidaUtil($a['fecha'], (int) $a['vida'], $hoy),
        ];
    }
}
