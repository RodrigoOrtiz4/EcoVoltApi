<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use App\Http\ApiException;
use App\Http\Request;
use App\Http\Response;

/** Permite pasar solo a los roles indicados (RNF-S-002). Va siempre después de 'auth'. */
final class RequiereRol implements Middleware
{
    /** @param list<string> $roles */
    public function __construct(private readonly array $roles)
    {
    }

    public function procesar(Request $request, Closure $siguiente): Response
    {
        if (!$request->usuario()->tieneRol(...$this->roles)) {
            throw ApiException::prohibido();
        }
        return $siguiente($request);
    }
}
