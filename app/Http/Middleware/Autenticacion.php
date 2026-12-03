<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use App\Http\ApiException;
use App\Http\Request;
use App\Http\Response;
use App\Services\AuthService;

/**
 * Exige "Authorization: Bearer <token>" válido, vigente y de una cuenta activa.
 * Deja al usuario autenticado disponible en $request->usuario().
 */
final class Autenticacion implements Middleware
{
    public function __construct(private readonly AuthService $auth)
    {
    }

    public function procesar(Request $request, Closure $siguiente): Response
    {
        $token = $request->tokenBearer();
        if ($token === null) {
            throw ApiException::noAutenticado('Inicia sesión para continuar.');
        }
        [$usuario, $hash] = $this->auth->usuarioDeToken($token);
        return $siguiente($request->autenticar($usuario, $hash));
    }
}
