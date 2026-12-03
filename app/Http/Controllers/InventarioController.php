<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Request;
use App\Http\Response;
use App\Services\InventarioService;

/**
 * Tipos de equipo, áreas y activos para la app de escritorio (la web no los edita):
 *   GET    /tipos                    ADMINISTRATIVO, OPERATIVO
 *   POST   /tipos, PUT/DELETE /tipos/{id}         ADMINISTRATIVO
 *   GET    /areas                    cualquier sesión (ReporteController; formulario de reportes)
 *   GET    /areas/detalle            ADMINISTRATIVO, OPERATIVO (con cuántos activos y reportes tiene cada una)
 *   POST   /areas, PUT/DELETE /areas/{id}         ADMINISTRATIVO
 *   GET    /activos?area=&tipo=      ADMINISTRATIVO, OPERATIVO
 *   GET/PUT/DELETE /activos/{id}, POST /activos   ADMINISTRATIVO, OPERATIVO ("Registro de activos" es para todos)
 */
final class InventarioController
{
    public function __construct(private readonly InventarioService $inventario)
    {
    }

    // ------------------------------------------------------------------ tipos

    public function tipos(Request $r): Response
    {
        return Response::ok($this->inventario->tipos($r->usuario()));
    }

    public function crearTipo(Request $r): Response
    {
        return Response::creado(['tipo' => $this->inventario->crearTipo($r->cuerpo()), 'mensaje' => '¡Tipo agregado!']);
    }

    public function actualizarTipo(Request $r): Response
    {
        return Response::ok(['tipo' => $this->inventario->renombrarTipo($r->usuario(), $r->parametroEntero('id'), $r->cuerpo()), 'mensaje' => '¡Datos guardados correctamente!']);
    }

    public function eliminarTipo(Request $r): Response
    {
        $this->inventario->eliminarTipo($r->parametroEntero('id'));
        return Response::ok(['mensaje' => 'Tipo eliminado.']);
    }

    // ------------------------------------------------------------------ áreas

    public function areas(Request $r): Response
    {
        return Response::ok($this->inventario->areas($r->usuario()));
    }

    public function crearArea(Request $r): Response
    {
        return Response::creado(['area' => $this->inventario->crearArea($r->usuario(), $r->cuerpo()), 'mensaje' => '¡Área agregada!']);
    }

    public function actualizarArea(Request $r): Response
    {
        return Response::ok(['area' => $this->inventario->renombrarArea($r->usuario(), $r->parametroEntero('id'), $r->cuerpo()), 'mensaje' => '¡Datos guardados correctamente!']);
    }

    public function eliminarArea(Request $r): Response
    {
        $this->inventario->eliminarArea($r->usuario(), $r->parametroEntero('id'));
        return Response::ok(['mensaje' => 'Área eliminada.']);
    }

    // ---------------------------------------------------------------- activos

    public function activos(Request $r): Response
    {
        $filtros = [
            'areaId' => filter_var($r->consulta('area'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null,
            'tipoId' => filter_var($r->consulta('tipo'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null,
        ];
        return Response::ok($this->inventario->activos($r->usuario(), $filtros));
    }

    public function verActivo(Request $r): Response
    {
        return Response::ok($this->inventario->verActivo($r->usuario(), $r->parametroEntero('id')));
    }

    public function crearActivo(Request $r): Response
    {
        return Response::creado(['activo' => $this->inventario->crearActivo($r->usuario(), $r->cuerpo()), 'mensaje' => '¡Activo registrado!']);
    }

    public function actualizarActivo(Request $r): Response
    {
        return Response::ok(['activo' => $this->inventario->actualizarActivo($r->usuario(), $r->parametroEntero('id'), $r->cuerpo()), 'mensaje' => '¡Datos guardados correctamente!']);
    }

    public function eliminarActivo(Request $r): Response
    {
        $this->inventario->eliminarActivo($r->usuario(), $r->parametroEntero('id'));
        return Response::ok(['mensaje' => 'Activo eliminado.']);
    }
}
