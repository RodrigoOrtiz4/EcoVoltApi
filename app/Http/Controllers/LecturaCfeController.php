<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Request;
use App\Http\Response;
use App\Services\LecturaCfeService;
use App\Services\TarifaService;

/**
 * Lecturas del recibo CFE y precios de tarifa para la app de escritorio (solo ADMINISTRATIVO):
 *   GET    /lecturas-cfe                 (AnalisisController: historial, promedio e histórico)
 *   GET/PUT/DELETE /lecturas-cfe/{id}, POST /lecturas-cfe
 *   GET    /tarifas, GET /tarifas/{codigo}
 *   PUT    /tarifas/{codigo}             registra cada cambio en la bitácora
 *   GET    /tarifas/bitacora?codigo=     paginada
 */
final class LecturaCfeController
{
    public function __construct(
        private readonly LecturaCfeService $lecturas,
        private readonly TarifaService $tarifas
    ) {
    }

    // -------------------------------------------------------- lecturas CFE

    public function ver(Request $r): Response
    {
        return Response::ok($this->lecturas->ver($r->usuario(), $r->parametroEntero('id')));
    }

    public function crear(Request $r): Response
    {
        return Response::creado(['lectura' => $this->lecturas->crear($r->usuario(), $r->cuerpo()), 'mensaje' => '¡Lectura registrada!']);
    }

    public function actualizar(Request $r): Response
    {
        return Response::ok(['lectura' => $this->lecturas->actualizar($r->usuario(), $r->parametroEntero('id'), $r->cuerpo()), 'mensaje' => '¡Datos guardados correctamente!']);
    }

    public function eliminar(Request $r): Response
    {
        $this->lecturas->eliminar($r->usuario(), $r->parametroEntero('id'));
        return Response::ok(['mensaje' => 'Lectura eliminada.']);
    }

    // ------------------------------------------------------------- tarifas

    public function tarifas(Request $r): Response
    {
        return Response::ok($this->tarifas->listar());
    }

    public function tarifa(Request $r): Response
    {
        return Response::ok($this->tarifas->ver($this->codigo($r)));
    }

    public function actualizarTarifa(Request $r): Response
    {
        $tarifa = $this->tarifas->actualizar($r->usuario(), $this->codigo($r), $r->cuerpo());
        $mensaje = $tarifa['cambios'] === 0 ? 'No hubo cambios en los precios.' : '¡Precios guardados! Quedó registro en la bitácora.';
        return Response::ok(['tarifa' => $tarifa, 'mensaje' => $mensaje]);
    }

    public function bitacora(Request $r): Response
    {
        $codigo = $r->consulta('codigo');
        $p = $r->paginacion();
        [$filas, $total] = $this->tarifas->bitacora(is_string($codigo) && $codigo !== '' ? strtoupper($codigo) : null, $p['desplazamiento'], $p['porPagina']);
        return Response::paginada($filas, $p['pagina'], $p['porPagina'], $total);
    }

    /** Los códigos se aceptan en mayúsculas o minúsculas ("1a" = "1A"). */
    private function codigo(Request $r): string
    {
        return strtoupper(rawurldecode((string) $r->parametro('codigo')));
    }
}
