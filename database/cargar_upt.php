<?php

declare(strict_types=1);

/**
 * Carga los datos de prueba de la Universidad Politécnica de Tulancingo (solo línea de comandos).
 *
 * Uso (desde la carpeta de la API, después de database/instalar.php):
 *   php database/cargar_upt.php
 *
 * En Railway: railway ssh (en el servicio de la API) y luego  php database/cargar_upt.php
 *
 * Importa database/datos_upt/datos_upt.sql y copia sus fotos a storage/app/fotos/.
 * Solo funciona con la base sin datos: si ya hay alguna institución, no hace nada.
 * Las cuentas usan la contraseña de las cuentas de prueba: cámbialas después en producción.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Este script solo se ejecuta desde la línea de comandos.');
}

require dirname(__DIR__) . '/bootstrap/app.php';

use App\Support\Config;

$carpeta = __DIR__ . '/datos_upt';
$archivoSql = $carpeta . '/datos_upt.sql';
if (!is_file($archivoSql)) {
    fwrite(STDERR, "No se encontró {$archivoSql}.\n");
    exit(1);
}

try {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            Config::texto('DB_HOST'), Config::entero('DB_PUERTO'), Config::texto('DB_NOMBRE')),
        Config::texto('DB_USUARIO'),
        Config::texto('DB_CONTRASENA', ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $pdo->exec("SET time_zone = '+00:00'");
} catch (PDOException $e) {
    fwrite(STDERR, 'No se pudo conectar con la base de datos: ' . $e->getMessage() . "\n"
        . "¿Ya corriste php database/instalar.php?\n");
    exit(1);
}

try {
    $instituciones = (int) $pdo->query('SELECT COUNT(*) FROM instituciones')->fetchColumn();
} catch (PDOException $e) {
    fwrite(STDERR, "La base no tiene tablas. Primero corre: php database/instalar.php\n");
    exit(1);
}
if ($instituciones > 0) {
    fwrite(STDERR, "La base ya tiene datos ({$instituciones} institución(es)). No se cargó nada.\n");
    exit(1);
}

// El archivo trae una sentencia por línea (INSERT ...;), sin USE: se carga en la base de DB_NOMBRE.
echo "Cargando datos_upt.sql...\n";
$sentencias = 0;
$pdo->beginTransaction();
try {
    foreach (file($archivoSql, FILE_IGNORE_NEW_LINES) ?: [] as $linea) {
        $linea = trim(preg_replace('/^\xEF\xBB\xBF/', '', $linea));
        if ($linea === '' || str_starts_with($linea, '--')) {
            continue;
        }
        $pdo->exec(rtrim($linea, ';'));
        $sentencias++;
    }
    $pdo->commit();
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    fwrite(STDERR, 'Error al cargar los datos: ' . $e->getMessage() . "\n");
    exit(1);
}
echo "  {$sentencias} sentencias aplicadas.\n";

// Fotos: database/datos_upt/fotos/...  ->  storage/app/fotos/...
$origen = $carpeta . '/fotos';
$destino = API_RAIZ . '/storage/app/fotos';
$copiadas = 0;
if (is_dir($origen)) {
    $iterador = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($origen, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterador as $elemento) {
        $relativa = substr($elemento->getPathname(), strlen($origen));
        $ruta = $destino . str_replace('\\', '/', $relativa);
        if ($elemento->isDir()) {
            if (!is_dir($ruta)) {
                mkdir($ruta, 0770, true);
            }
        } elseif (copy($elemento->getPathname(), $ruta)) {
            $copiadas++;
        }
    }
}
echo "  {$copiadas} fotos copiadas a storage/app/fotos.\n";
echo "Listo. Institución: Universidad Politécnica de Tulancingo (código de acceso UPT-TUL).\n";
echo "Recuerda cambiar las contraseñas de las cuentas de prueba.\n";
