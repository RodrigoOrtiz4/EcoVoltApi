<?php

declare(strict_types=1);

/**
 * Punto de entrada único de la API REST de EcoVolt (prefijo /api/v1).
 * Todas las respuestas son JSON (RI-009), incluso los errores inesperados.
 */

use App\Providers\Contenedor;
use App\Http\ApiException;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;
use App\Support\Config;

ini_set('display_errors', '0');

try {
    require dirname(__DIR__) . '/bootstrap/app.php';
} catch (Throwable $e) {
    error_log('[EcoVolt API] Error de arranque: ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => [
        'codigo'  => 'CONFIGURACION',
        'mensaje' => 'La API no está configurada correctamente. Avisa al administrador del sistema.',
    ]], JSON_UNESCAPED_UNICODE);
    exit;
}

// Cualquier aviso de PHP se trata como error para no devolver HTML a los clientes.
set_error_handler(static function (int $nivel, string $mensaje, string $archivo, int $linea): bool {
    throw new ErrorException($mensaje, 0, $nivel, $archivo, $linea);
});

$respuesta = null;
try {
    $request = Request::desdeGlobales();

    if ($request->metodo === 'OPTIONS') {
        $respuesta = Response::sinContenido();
    } else {
        $router = new Router(new Contenedor());
        (require API_RAIZ . '/routes/api.php')($router);
        $respuesta = $router->despachar($request);
    }
} catch (ApiException $e) {
    $respuesta = $e->aRespuesta();
} catch (Throwable $e) {
    error_log(sprintf('[EcoVolt API] %s: %s en %s:%d', $e::class, $e->getMessage(), $e->getFile(), $e->getLine()));
    $mensaje = 'Ocurrió un error inesperado. Intenta de nuevo; si continúa, avisa al administrador del sistema.';
    if (Config::esDesarrollo()) {
        $mensaje .= ' [' . $e::class . ': ' . $e->getMessage() . ' en ' . basename($e->getFile()) . ':' . $e->getLine() . ']';
    }
    $respuesta = Response::error('ERROR_INTERNO', $mensaje, 500);
}

// CORS: solo para los orígenes configurados (la web llama a la API desde el servidor; el móvil no lo necesita).
$origen = $_SERVER['HTTP_ORIGIN'] ?? '';
$permitidos = array_filter(array_map('trim', explode(',', Config::texto('CORS_ORIGENES', ''))));
if ($origen !== '' && in_array($origen, $permitidos, true)) {
    $respuesta = $respuesta
        ->conEncabezado('Access-Control-Allow-Origin', $origen)
        ->conEncabezado('Vary', 'Origin')
        ->conEncabezado('Access-Control-Allow-Methods', 'GET, POST, PUT, DELETE, OPTIONS')
        ->conEncabezado('Access-Control-Allow-Headers', 'Authorization, Content-Type');
}

$respuesta->enviar();
