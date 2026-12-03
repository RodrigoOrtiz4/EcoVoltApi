<?php

declare(strict_types=1);

/**
 * Datos de DEMOSTRACIÓN de lecturas semanales (solo para desarrollo).
 *
 * Registra 8 semanas de lecturas de inicio (lunes 7:30) y cierre (viernes 14:30) en la
 * institución 1 a nombre de lectura.demo, usando el MISMO servicio que la API, así que
 * los consumos y las alertas se calculan como en uso real. Incluye:
 *   - un fin de semana con consumo fantasma,
 *   - una semana con consumo excesivo,
 *   - una lectura atípica confirmada (la del lunes tras el fin de semana fantasma),
 *   - la lectura de cierre de la semana actual sin tomar (aparece como faltante).
 *
 * Uso (desde la carpeta del proyecto):
 *   C:\xampp\php\php.exe database\seeders\demo_medidor.php            carga los datos (reemplaza los anteriores)
 *   C:\xampp\php\php.exe database\seeders\demo_medidor.php --quitar   los borra
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Este script solo se ejecuta desde la línea de comandos.');
}

require dirname(__DIR__, 2) . '/bootstrap/app.php';

if (!\App\Support\Config::esDesarrollo()) {
    fwrite(STDERR, "Los datos de demostración solo se cargan con APP_ENTORNO=desarrollo en .env.\n");
    exit(1);
}

use App\Providers\Contenedor;
use App\Repositories\PdoUsuarioRepository;
use App\Support\BaseDatos;
use App\Support\Fecha;

const INSTITUCION = 1;
const RESPONSABLE = 'lectura.demo@escuela.edu.mx';

$pdo = BaseDatos::conexion();
$carpetaFotos = dirname(__DIR__, 2) . '/storage/app/fotos';

// ---------------------------------------------------------------- limpiar
$fotos = $pdo->query('SELECT foto_url FROM lecturas_medidor WHERE fkInstitucion = ' . INSTITUCION . ' AND foto_url IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN);
$pdo->beginTransaction();
$pdo->exec('DELETE FROM alertas WHERE fkInstitucion = ' . INSTITUCION);
$pdo->exec('DELETE FROM consumos_fin_semana WHERE fkInstitucion = ' . INSTITUCION);
$pdo->exec('DELETE FROM consumos_semana WHERE fkInstitucion = ' . INSTITUCION);
$pdo->exec('DELETE FROM lecturas_medidor WHERE fkInstitucion = ' . INSTITUCION);
$pdo->exec("DELETE FROM notificaciones WHERE fkInstitucion = " . INSTITUCION . " AND tipo IN ('alerta_consumo', 'lectura_faltante')");
$pdo->commit();
foreach ($fotos as $foto) {
    @unlink($carpetaFotos . '/' . $foto);
}

if (in_array('--quitar', $argv, true)) {
    echo "Lecturas semanales de demostración quitadas.\n";
    exit(0);
}

// ---------------------------------------------------------------- cargar
$responsable = (new PdoUsuarioRepository())->buscarPorCorreo(RESPONSABLE);
if ($responsable === null) {
    fwrite(STDERR, "No existe la cuenta " . RESPONSABLE . ". Instala primero las semillas.\n");
    exit(1);
}
$servicio = (new Contenedor())->lecturaMedidorService();
set_exception_handler(static function (Throwable $e): void {
    $campos = $e instanceof \App\Http\ApiException ? json_encode($e->campos, JSON_UNESCAPED_UNICODE) : '';
    fwrite(STDERR, $e->getMessage() . ' ' . $campos . "\n");
    exit(1);
});

$zona = Fecha::zonaLocal();
$lunesActual = (new DateTimeImmutable('now', $zona))->modify('monday this week')->setTime(0, 0);

// Por semana (de la más antigua a la actual): consumo de lunes a viernes y del fin de semana siguiente.
$semanas = [
    ['semana' => 512, 'finde' => 3.4],
    ['semana' => 538, 'finde' => 2.9],
    ['semana' => 497, 'finde' => 3.8],
    ['semana' => 525, 'finde' => 18.6],  // fantasma: algo se quedó encendido
    ['semana' => 508, 'finde' => 3.1],
    ['semana' => 761, 'finde' => 3.5],  // excesivo: ~46 % arriba del promedio
    ['semana' => 531, 'finde' => 2.7],
    ['semana' => 519, 'finde' => 3.0],  // semana actual: solo hay lectura de inicio
];

$medidor = 152340.0;
$registradas = 0;
$alertas = [];
$total = count($semanas);
foreach ($semanas as $i => $s) {
    $lunes = $lunesActual->modify('-' . ($total - 1 - $i) . ' weeks');
    $foto = $i === $total - 1 ? fotoDemo($medidor) : null;

    $r = $servicio->registrar($responsable, [
        'uuidCliente' => uuid(), 'tipo' => 'inicio', 'valorKwh' => $medidor, 'metodo' => $foto ? 'ocr' : 'manual',
        'capturadaEn' => $lunes->setTime(7, 30)->format(DATE_ATOM), 'fotoBase64' => $foto, 'confirmada' => true,
    ]);
    $registradas++;
    $alertas = array_merge($alertas, $r['alertas']);

    if ($i === $total - 1) {
        break; // el cierre de esta semana todavía no se toma
    }
    $medidor += $s['semana'];
    $r = $servicio->registrar($responsable, [
        'uuidCliente' => uuid(), 'tipo' => 'cierre', 'valorKwh' => $medidor, 'metodo' => 'ocr',
        'capturadaEn' => $lunes->modify('+4 days')->setTime(14, 30)->format(DATE_ATOM), 'confirmada' => true,
    ]);
    $registradas++;
    $alertas = array_merge($alertas, $r['alertas']);
    $medidor += $s['finde'];
}

printf("Listo: %d lecturas, %d alertas generadas.\n", $registradas, count($alertas));
foreach ($alertas as $a) {
    echo "  - [{$a['tipo']}] {$a['mensaje']}\n";
}

function uuid(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

/** Foto de ejemplo del medidor (database/seeders/demo/foto_medidor.jpg, con el valor de esa lectura). */
function fotoDemo(float $valor): ?string
{
    $ruta = __DIR__ . '/demo/foto_medidor.jpg';
    return is_file($ruta) ? base64_encode((string) file_get_contents($ruta)) : null;
}
