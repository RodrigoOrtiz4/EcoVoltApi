<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\ApiException;
use App\Http\Request;
use App\Http\Response;
use App\Support\BaseDatos;
use Throwable;

/** GET /salud: comprueba que la API y la base de datos respondan. */
final class SaludController
{
    public function ver(Request $request): Response
    {
        try {
            BaseDatos::conexion()->query('SELECT 1')->fetchColumn();
        } catch (Throwable) {
            throw new ApiException(
                503,
                'BD_NO_DISPONIBLE',
                'No se pudo conectar con la base de datos. Intenta de nuevo en unos minutos.'
            );
        }
        return Response::ok(['servicio' => 'EcoVolt API', 'version' => 'v1', 'baseDatos' => 'conectada']);
    }
}
