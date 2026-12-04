<?php

declare(strict_types=1);

/**
 * Instalador de la base de datos central de EcoVolt (solo línea de comandos).
 *
 * Uso (desde la carpeta del proyecto):
 *   C:\xampp\php\php.exe database\instalar.php              crea/actualiza la base
 *   C:\xampp\php\php.exe database\instalar.php --reiniciar  BORRA la base y la crea de cero (solo en desarrollo)
 *   php database/instalar.php --vaciar                       BORRA la base, las fotos y los respaldos; la deja vacía, con
 *                                                            tablas y catálogos (también en producción). Pide escribir
 *                                                            el nombre de la base; sin preguntar: --confirmar=NOMBRE
 *
 * Orden: schema.sql  ->  migrations/*.sql  ->  seeders/*.sql  ->  seeders/demo/*.sql
 *   seeders/*.sql       catálogos (tipos de equipo, precios de tarifa): siempre
 *   seeders/demo/*.sql  escuela de demostración con cuentas de prueba: solo con APP_ENTORNO=desarrollo
 * Cada migración y semilla se registra en la tabla "migraciones" y no se vuelve a aplicar.
 * La conexión y APP_ENTORNO se toman de .env o de las variables de entorno (sin APP_ENTORNO se trata como producción).
 * La base se llama como diga DB_NOMBRE (en Railway suele ser "railway"); los "USE ecovolt" de los .sql
 * se ajustan a ese nombre.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Este script solo se ejecuta desde la línea de comandos.');
}

require dirname(__DIR__) . '/bootstrap/app.php';

use App\Support\Config;

$reiniciar = in_array('--reiniciar', $argv, true);
$vaciar = in_array('--vaciar', $argv, true);
$nombreBd = Config::texto('DB_NOMBRE');
$desarrollo = Config::esDesarrollo();
// Con --vaciar la base queda sin escuelas, también en desarrollo.
$cargarDemo = $desarrollo && !$vaciar;

if ($reiniciar && $vaciar) {
    fwrite(STDERR, "Usa --reiniciar o --vaciar, no los dos.\n");
    exit(1);
}
if ($reiniciar && !$desarrollo) {
    fwrite(STDERR, "--reiniciar borra todos los datos y solo se permite con APP_ENTORNO=desarrollo en .env.\n"
        . "Para dejar la base vacía (también en producción) usa --vaciar.\n");
    exit(1);
}

if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $nombreBd)) {
    fwrite(STDERR, "DB_NOMBRE solo puede tener letras, números y guion bajo.\n");
    exit(1);
}

try {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%d;charset=utf8mb4', Config::texto('DB_HOST'), Config::entero('DB_PUERTO')),
        Config::texto('DB_USUARIO'),
        Config::texto('DB_CONTRASENA', ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $pdo->exec("SET time_zone = '+00:00'");
} catch (PDOException $e) {
    fwrite(STDERR, 'No se pudo conectar con el servidor de base de datos: ' . $e->getMessage() . "\n");
    exit(1);
}

echo 'Servidor: ' . $pdo->query('SELECT VERSION()')->fetchColumn() . "\n";
echo 'Entorno: ' . ($desarrollo ? 'desarrollo' : 'producción')
    . ($cargarDemo ? ' (con la escuela de demostración)' : ' (sin datos de demostración)') . "\n";

if ($vaciar) {
    $fotos = API_RAIZ . '/storage/app/fotos';
    echo "\nATENCIÓN: se borrarán TODOS los datos de la base '{$nombreBd}' (escuelas, cuentas, lecturas, reportes,\n"
        . "cursos...), las fotos de {$fotos} y los respaldos. No se puede deshacer.\n";
    if (!confirmado($argv, $nombreBd)) {
        fwrite(STDERR, "No se borró nada: el nombre no coincide.\n");
        exit(1);
    }
}

if ($reiniciar || $vaciar) {
    echo "Borrando la base '{$nombreBd}'...\n";
    $pdo->exec("DROP DATABASE IF EXISTS `{$nombreBd}`");
}
if ($vaciar) {
    echo '  ' . vaciarCarpeta(API_RAIZ . '/storage/app/fotos') . " fotos borradas.\n";
    // Los respaldos eran de las instituciones que se acaban de borrar: ya no sirven
    echo '  ' . vaciarCarpeta(API_RAIZ . '/storage/app/respaldos') . " respaldos borrados.\n";
}

$raiz = __DIR__;

$pdo->exec('CREATE DATABASE IF NOT EXISTS `' . $nombreBd . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$pdo->exec('USE `' . $nombreBd . '`');

echo "Aplicando schema.sql...\n";
ejecutarArchivo($pdo, $raiz . '/schema.sql');
$pdo->exec(
    'CREATE TABLE IF NOT EXISTS migraciones (
        pkMigracion INT AUTO_INCREMENT PRIMARY KEY,
        archivo     VARCHAR(150) NOT NULL UNIQUE,
        aplicada_en DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
    )'
);

$aplicadas = $pdo->query('SELECT archivo FROM migraciones')->fetchAll(PDO::FETCH_COLUMN);
$registrar = $pdo->prepare('INSERT INTO migraciones (archivo) VALUES (?)');

// Semillas de demostración que antes estaban en seeders/: en las bases que ya las tenían
// cuentan como aplicadas (la 002 borra y vuelve a crear el curso de ejemplo).
$nombresAnteriores = [
    'seeders/demo/001_escuela_demo.sql' => 'seeders/001_datos_iniciales.sql',
    'seeders/demo/002_curso_ejemplo.sql' => 'seeders/002_curso_ejemplo.sql',
    'seeders/demo/003_telefonos_demo.sql' => 'seeders/003_telefonos_demo.sql',
];

$carpetas = ['migrations', 'seeders'];
if ($cargarDemo) {
    $carpetas[] = 'seeders/demo';
}

foreach ($carpetas as $carpeta) {
    $archivos = glob("{$raiz}/{$carpeta}/*.sql") ?: [];
    sort($archivos, SORT_STRING);
    foreach ($archivos as $ruta) {
        $clave = $carpeta . '/' . basename($ruta);
        $anterior = $nombresAnteriores[$clave] ?? null;
        if ($anterior !== null && in_array($anterior, $aplicadas, true)) {
            echo "  = {$clave} (ya aplicada como {$anterior})\n";
            continue;
        }
        if (in_array($clave, $aplicadas, true)) {
            echo "  = {$clave} (ya aplicada)\n";
            continue;
        }
        echo "  + {$clave}\n";
        ejecutarArchivo($pdo, $ruta);
        $registrar->execute([$clave]);
    }
}

echo "Listo. Base '{$nombreBd}' instalada.\n";
if ($vaciar) {
    echo "La base quedó vacía: registra la escuela desde el escritorio o carga los datos de prueba con\n"
        . "  php database/cargar_upt.php\n";
} elseif (!$cargarDemo) {
    echo "Sin datos de demostración: da de alta la institución y su administrador desde el escritorio.\n";
}

/** --vaciar: pide escribir el nombre de la base (o lo toma de --confirmar=NOMBRE). */
function confirmado(array $argv, string $nombreBd): bool
{
    foreach ($argv as $argumento) {
        if (str_starts_with($argumento, '--confirmar=')) {
            return substr($argumento, strlen('--confirmar=')) === $nombreBd;
        }
    }
    echo "Para confirmar, escribe el nombre de la base ({$nombreBd}): ";
    $respuesta = fgets(STDIN);
    return $respuesta !== false && trim($respuesta) === $nombreBd;
}

/** Borra el contenido de una carpeta (no la carpeta) y dice cuántos archivos quitó. */
function vaciarCarpeta(string $carpeta): int
{
    if (!is_dir($carpeta)) {
        return 0;
    }
    $borrados = 0;
    $elementos = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($carpeta, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($elementos as $elemento) {
        if ($elemento->isDir() && !$elemento->isLink()) {
            rmdir($elemento->getPathname());
        } elseif (unlink($elemento->getPathname())) {
            $borrados++;
        }
    }
    return $borrados;
}

/**
 * Ejecuta un archivo .sql sentencia por sentencia para que cualquier error
 * se detenga y se informe con la sentencia que falló.
 */
function ejecutarArchivo(PDO $pdo, string $ruta): void
{
    $sql = file_get_contents($ruta);
    if ($sql === false) {
        throw new RuntimeException("No se pudo leer {$ruta}");
    }
    $sql = preg_replace('/^\xEF\xBB\xBF/', '', $sql); // BOM

    foreach (dividirSentencias($sql) as $sentencia) {
        // Los .sql traen "CREATE DATABASE ecovolt" y "USE ecovolt": la base ya se eligió con DB_NOMBRE.
        if (preg_match('/^(CREATE\s+DATABASE|USE)\s/i', $sentencia)) {
            continue;
        }
        try {
            $pdo->exec($sentencia);
        } catch (PDOException $e) {
            fwrite(STDERR, "\nError en " . basename($ruta) . ":\n" . $e->getMessage() . "\n\nSentencia:\n"
                . mb_strimwidth($sentencia, 0, 600, '...') . "\n");
            exit(1);
        }
    }
}

/**
 * Divide un script SQL en sentencias por ";" respetando cadenas y comentarios.
 *
 * @return list<string>
 */
function dividirSentencias(string $sql): array
{
    $sentencias = [];
    $actual = '';
    $longitud = strlen($sql);
    $comilla = null;

    for ($i = 0; $i < $longitud; $i++) {
        $c = $sql[$i];
        $siguiente = $sql[$i + 1] ?? '';

        if ($comilla !== null) {
            $actual .= $c;
            if ($c === '\\' && $comilla !== '`') {
                $actual .= $siguiente;
                $i++;
            } elseif ($c === $comilla) {
                if ($siguiente === $comilla) { // comilla escapada duplicándola
                    $actual .= $siguiente;
                    $i++;
                } else {
                    $comilla = null;
                }
            }
            continue;
        }

        if ($c === '-' && $siguiente === '-') {
            $fin = strpos($sql, "\n", $i);
            $i = $fin === false ? $longitud : $fin;
            $actual .= "\n";
            continue;
        }
        if ($c === '#') {
            $fin = strpos($sql, "\n", $i);
            $i = $fin === false ? $longitud : $fin;
            $actual .= "\n";
            continue;
        }
        if ($c === '/' && $siguiente === '*') {
            $fin = strpos($sql, '*/', $i + 2);
            $i = $fin === false ? $longitud : $fin + 1;
            continue;
        }

        if ($c === "'" || $c === '"' || $c === '`') {
            $comilla = $c;
            $actual .= $c;
            continue;
        }

        if ($c === ';') {
            if (trim($actual) !== '') {
                $sentencias[] = trim($actual);
            }
            $actual = '';
            continue;
        }

        $actual .= $c;
    }

    if (trim($actual) !== '') {
        $sentencias[] = trim($actual);
    }
    return $sentencias;
}
