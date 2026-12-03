<?php

declare(strict_types=1);

/**
 * Arranque común de la API: autocarga de clases, configuración y zona horaria.
 * Lo incluyen public/index.php, artisan, las pruebas y los scripts de database/.
 */

define('API_RAIZ', dirname(__DIR__));

// Autocarga PSR-4 sin Composer (como Laravel): App\X\Y  ->  app/X/Y.php
spl_autoload_register(static function (string $clase): void {
    $prefijo = 'App\\';
    if (strncmp($clase, $prefijo, strlen($prefijo)) !== 0) {
        return;
    }
    $relativa = str_replace('\\', '/', substr($clase, strlen($prefijo)));
    $archivo = API_RAIZ . '/app/' . $relativa . '.php';
    if (is_file($archivo)) {
        require $archivo;
    }
});

App\Support\Config::cargar(API_RAIZ . '/.env');

// Todo se calcula y se guarda en UTC; la conversión a hora local es solo al mostrar.
date_default_timezone_set('UTC');
