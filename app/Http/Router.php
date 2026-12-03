<?php

declare(strict_types=1);

namespace App\Http;

use Closure;
use App\Providers\Contenedor;
use App\Http\Middleware\Autenticacion;
use App\Http\Middleware\Middleware;
use App\Http\Middleware\RequiereRol;

/**
 * Enrutador mínimo: asocia método + patrón ("/usuarios/{id}") con un
 * controlador [Clase::class, 'metodo'] y una lista de middleware.
 *
 * Middleware disponible por nombre:
 *   'auth'                    -> token válido (Autenticacion)
 *   'rol:ADMINISTRATIVO,...'  -> el usuario tiene alguno de esos roles (RequiereRol)
 */
final class Router
{
    /** @var list<array{metodo: string, regex: string, controlador: array{0: class-string, 1: string}, middleware: list<string>}> */
    private array $rutas = [];

    public function __construct(private readonly Contenedor $contenedor)
    {
    }

    /** @param array{0: class-string, 1: string} $controlador @param list<string> $middleware */
    public function get(string $patron, array $controlador, array $middleware = []): void
    {
        $this->agregar('GET', $patron, $controlador, $middleware);
    }

    /** @param array{0: class-string, 1: string} $controlador @param list<string> $middleware */
    public function post(string $patron, array $controlador, array $middleware = []): void
    {
        $this->agregar('POST', $patron, $controlador, $middleware);
    }

    /** @param array{0: class-string, 1: string} $controlador @param list<string> $middleware */
    public function put(string $patron, array $controlador, array $middleware = []): void
    {
        $this->agregar('PUT', $patron, $controlador, $middleware);
    }

    /** @param array{0: class-string, 1: string} $controlador @param list<string> $middleware */
    public function delete(string $patron, array $controlador, array $middleware = []): void
    {
        $this->agregar('DELETE', $patron, $controlador, $middleware);
    }

    /** @param array{0: class-string, 1: string} $controlador @param list<string> $middleware */
    private function agregar(string $metodo, string $patron, array $controlador, array $middleware): void
    {
        $regex = '#^' . preg_replace('#\{([a-zA-Z]+)\}#', '(?P<$1>[^/]+)', rtrim($patron, '/') ?: '/') . '$#';
        $this->rutas[] = ['metodo' => $metodo, 'regex' => $regex, 'controlador' => $controlador, 'middleware' => $middleware];
    }

    public function despachar(Request $request): Response
    {
        $metodosPermitidos = [];

        foreach ($this->rutas as $ruta) {
            if (!preg_match($ruta['regex'], $request->ruta, $coincidencias)) {
                continue;
            }
            if ($ruta['metodo'] !== $request->metodo) {
                $metodosPermitidos[] = $ruta['metodo'];
                continue;
            }

            $parametros = array_filter($coincidencias, 'is_string', ARRAY_FILTER_USE_KEY);
            $request = $request->conParametros($parametros);

            [$clase, $metodo] = $ruta['controlador'];
            $destino = function (Request $r) use ($clase, $metodo): Response {
                return $this->contenedor->controlador($clase)->{$metodo}($r);
            };

            return $this->encadenar($ruta['middleware'], $destino)($request);
        }

        if ($metodosPermitidos !== []) {
            return Response::error('METODO_NO_PERMITIDO', 'Ese método no está permitido para esta ruta.', 405)
                ->conEncabezado('Allow', implode(', ', array_unique($metodosPermitidos)));
        }

        throw new ApiException(404, 'RUTA_NO_ENCONTRADA', 'La ruta solicitada no existe. Revisa la dirección e intenta de nuevo.');
    }

    /** @param list<string> $nombres */
    private function encadenar(array $nombres, Closure $destino): Closure
    {
        $siguiente = $destino;
        foreach (array_reverse($nombres) as $nombre) {
            $middleware = $this->crearMiddleware($nombre);
            $siguiente = static fn (Request $r): Response => $middleware->procesar($r, $siguiente);
        }
        return $siguiente;
    }

    private function crearMiddleware(string $nombre): Middleware
    {
        if ($nombre === 'auth') {
            return new Autenticacion($this->contenedor->authService());
        }
        if (str_starts_with($nombre, 'rol:')) {
            return new RequiereRol(explode(',', substr($nombre, 4)));
        }
        throw new \LogicException("Middleware desconocido: {$nombre}");
    }
}
