<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Request;
use App\Http\Response;
use App\Services\RespaldoService;

/**
 * Respaldos de la institución (solo Administrativo). No hay ruta para generar ni subir respaldos:
 * se generan solos cada noche (artisan respaldos:generar).
 *   GET  /respaldos                      lista y bitácora
 *   POST /respaldos/{id}/restaurar       { confirmacion: nombre de la institución }
 */
final class RespaldoController
{
    public function __construct(private readonly RespaldoService $respaldos)
    {
    }

    public function listar(Request $request): Response
    {
        return Response::ok($this->respaldos->listar($request->usuario()));
    }

    public function restaurar(Request $request): Response
    {
        return Response::ok($this->respaldos->restaurar($request->usuario(), (string) $request->parametro('id'), $request->entrada('confirmacion')));
    }
}
