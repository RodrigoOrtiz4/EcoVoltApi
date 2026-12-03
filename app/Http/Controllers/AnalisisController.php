<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Request;
use App\Http\Response;
use App\Services\AnalisisService;

/**
 * Análisis de solo lectura (lo que ya analizó el escritorio):
 *   GET /panel            ADMINISTRATIVO, OPERATIVO
 *   GET /desglose-carga   ADMINISTRATIVO
 *   GET /lecturas-cfe     ADMINISTRATIVO
 * Todo se limita a la institución de quien consulta.
 */
final class AnalisisController
{
    public function __construct(private readonly AnalisisService $analisis)
    {
    }

    public function panel(Request $request): Response
    {
        return Response::ok($this->analisis->panel($request->usuario()->institucionId));
    }

    public function desgloseCarga(Request $request): Response
    {
        return Response::ok($this->analisis->desgloseCarga($request->usuario()->institucionId));
    }

    public function lecturasCfe(Request $request): Response
    {
        return Response::ok($this->analisis->lecturasCfe($request->usuario()->institucionId));
    }
}
