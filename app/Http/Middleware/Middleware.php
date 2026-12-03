<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use App\Http\Request;
use App\Http\Response;

/** Paso intermedio antes del controlador: puede cortar la solicitud o dejarla pasar con $siguiente. */
interface Middleware
{
    /** @param Closure(Request): Response $siguiente */
    public function procesar(Request $request, Closure $siguiente): Response;
}
