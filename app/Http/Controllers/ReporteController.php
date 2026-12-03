<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Request;
use App\Http\Response;
use App\Services\ReporteEstadisticasService;
use App\Services\ReporteService;

/**
 * Reportes de desperdicio y fallas:
 *   GET  /areas                       cualquier sesión (formulario del móvil y filtros)
 *   POST /reportes                    cualquier sesión
 *   POST /reportes/sincronizar        cualquier sesión
 *   GET  /reportes                    ADMINISTRATIVO y OPERATIVO: todos; los demás: los suyos
 *   GET  /reportes/resumen            ADMINISTRATIVO, OPERATIVO
 *   GET  /reportes/estadisticas       ADMINISTRATIVO, OPERATIVO (?desde=&hasta=, opcionales)
 *   GET  /reportes/{id}               con su historial (mismo alcance que la lista)
 *   GET  /reportes/{id}/foto          mismo alcance que la lista
 *   PUT  /reportes/{id}/estatus       ADMINISTRATIVO, OPERATIVO
 */
final class ReporteController
{
    public function __construct(
        private readonly ReporteService $reportes,
        private readonly ReporteEstadisticasService $estadisticas
    ) {
    }

    public function areas(Request $request): Response
    {
        return Response::ok($this->reportes->areas($request->usuario()));
    }

    public function crear(Request $request): Response
    {
        $r = $this->reportes->crear($request->usuario(), $request->cuerpo());
        return $r['duplicado']
            ? Response::ok($r + ['mensaje' => 'Este reporte ya estaba registrado.'])
            : Response::creado($r + ['mensaje' => '¡Reporte enviado!']);
    }

    public function sincronizar(Request $request): Response
    {
        return Response::ok(['resultados' => $this->reportes->sincronizar($request->usuario(), $request->entrada('reportes'))]);
    }

    public function listar(Request $request): Response
    {
        $filtros = [
            'estatus' => in_array($request->consulta('estatus'), ReporteService::ESTATUS, true) ? $request->consulta('estatus') : null,
            'areaId'  => filter_var($request->consulta('area'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null,
            'tipo'    => in_array($request->consulta('tipo'), ReporteService::TIPOS, true) ? $request->consulta('tipo') : null,
        ];
        $p = $request->paginacion();
        [$elementos, $total] = $this->reportes->listar($request->usuario(), $filtros, $p['desplazamiento'], $p['porPagina']);
        return Response::paginada($elementos, $p['pagina'], $p['porPagina'], $total);
    }

    public function resumen(Request $request): Response
    {
        return Response::ok($this->reportes->resumen($request->usuario()));
    }

    public function estadisticas(Request $request): Response
    {
        return Response::ok($this->estadisticas->estadisticas($request->usuario(), $request->consulta('desde'), $request->consulta('hasta')));
    }

    public function ver(Request $request): Response
    {
        return Response::ok($this->reportes->obtener($request->usuario(), $request->parametroEntero('id')));
    }

    public function foto(Request $request): Response
    {
        $foto = $this->reportes->rutaFoto($request->usuario(), $request->parametroEntero('id'));
        return Response::archivo($foto['ruta'], $foto['tipo']);
    }

    public function cambiarEstatus(Request $request): Response
    {
        $reporte = $this->reportes->cambiarEstatus(
            $request->usuario(),
            $request->parametroEntero('id'),
            $request->entrada('estatus'),
            $request->entrada('comentario')
        );
        return Response::ok(['reporte' => $reporte, 'mensaje' => '¡Estatus actualizado!']);
    }
}
