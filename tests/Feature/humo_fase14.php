<?php

declare(strict_types=1);

/**
 * Prueba de humo de la fase 14: respaldos por institución y restauración por el Administrativo.
 *
 * Genera un respaldo, cambia datos, prueba los rechazos (confirmación, id, archivo alterado,
 * otra versión) y restaura: los datos deben quedar idénticos al respaldo, otra institución no se
 * toca y las sesiones se cierran. Luego restaura la copia previa (deshacer) y al final borra lo
 * que creó: la institución temporal, el área de prueba, los archivos y los eventos de la prueba.
 *
 * Antes de correrla conviene un respaldo de la base local (mysqldump): restaura datos de verdad.
 *
 * Uso:  C:\xampp\php\php.exe api\tests\Feature\humo_fase14.php [URL_BASE]
 */

if (PHP_SAPI !== 'cli') {
    exit('Solo desde la línea de comandos.');
}

require dirname(__DIR__, 2) . '/bootstrap/app.php';

use App\Providers\Contenedor;
use App\Repositories\PdoRespaldoRepository;
use App\Services\RespaldoService;
use App\Support\AlcanceRespaldo;
use App\Support\ArchivosRespaldo;
use App\Support\Config;

$base = rtrim($argv[1] ?? 'http://localhost:8080/EcoVolt/api/v1', '/');
$contrasena = 'EcoMbrq#1628'; // cuentas de prueba de database/README.md
$fallas = 0;
$total = 0;

function llamar(string $metodo, string $ruta, ?array $cuerpo = null, ?string $token = null): array
{
    global $base;
    $ch = curl_init($base . $ruta);
    $encabezados = ['Accept: application/json'];
    if ($cuerpo !== null) {
        $encabezados[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($cuerpo, JSON_UNESCAPED_UNICODE));
    }
    if ($token !== null) {
        $encabezados[] = 'Authorization: Bearer ' . $token;
    }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $metodo, CURLOPT_HTTPHEADER => $encabezados, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120]);
    $crudo = curl_exec($ch);
    $estado = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ['estado' => $estado, 'json' => is_string($crudo) ? json_decode($crudo, true) : null, 'crudo' => $crudo];
}

function comprobar(string $descripcion, bool $condicion, array $r = []): void
{
    global $fallas, $total;
    $total++;
    if ($condicion) {
        echo "  OK   {$descripcion}\n";
        return;
    }
    $fallas++;
    echo "  FALLA {$descripcion}\n";
    if ($r !== []) {
        echo '        HTTP ' . $r['estado'] . ': ' . mb_strimwidth((string) $r['crudo'], 0, 400, '...') . "\n";
    }
}

function codigo(array $r): ?string
{
    return $r['json']['error']['codigo'] ?? null;
}

function entrar(string $correo): array
{
    global $contrasena;
    $r = llamar('POST', '/auth/login', ['correo' => $correo, 'contrasena' => $contrasena]);
    if (!isset($r['json']['datos']['token'])) {
        fwrite(STDERR, "No se pudo iniciar sesión con {$correo}.\n");
        exit(1);
    }
    return [$r['json']['datos']['token'], $r['json']['datos']['usuario']];
}

/** Exportación sin notificaciones (restaurar crea avisos nuevos a propósito). */
function sinAvisos(array $datos): array
{
    unset($datos['notificaciones']);
    return $datos;
}

$pdo = new PDO('mysql:host=127.0.0.1;port=3307;dbname=ecovolt;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$repo = new PdoRespaldoRepository($pdo);
$archivos = new ArchivosRespaldo(API_RAIZ . '/storage/app/respaldos', Config::texto('APP_CLAVE', ''));
$servicio = (new Contenedor())->respaldoService();
$sufijo = bin2hex(random_bytes(3));
$ultimoEvento = (int) $pdo->query('SELECT COALESCE(MAX(pkBitacoraRespaldo), 0) FROM bitacora_respaldos')->fetchColumn();
$ultimoAviso = (int) $pdo->query('SELECT COALESCE(MAX(pkNotificacion), 0) FROM notificaciones')->fetchColumn();

[$tokenAdmin, $admin] = entrar('admin.ecovolt@escuela.edu.mx');
[$tokenDocente] = entrar('docente.demo@escuela.edu.mx');
$inst = (int) $pdo->query('SELECT fkInstitucion FROM usuarios WHERE pkUsuario = ' . (int) $admin['id'])->fetchColumn();
$nombreInst = (string) $pdo->query("SELECT nombre FROM instituciones WHERE pkInstitucion = {$inst}")->fetchColumn();
$archivosAntes = array_column($archivos->listar($inst), 'id');

// Otra institución que no debe tocarse
$pdo->prepare("INSERT INTO instituciones (nombre, giro, activa) VALUES (?, 'Escuela', 1)")->execute(["Prueba respaldo {$sufijo}"]);
$otra = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO areas (nombre, fkInstitucion) VALUES (?, ?)')->execute(["Área ajena {$sufijo}", $otra]);
$areaAjena = (int) $pdo->lastInsertId();
$areaPrueba = 0;

try {
    echo "1. Alcance\n";
    $clasificadas = array_merge(array_keys(AlcanceRespaldo::TABLAS), array_keys(AlcanceRespaldo::LIMPIAR), AlcanceRespaldo::COMPARTIDAS);
    $sinClasificar = array_diff($repo->tablas(), $clasificadas);
    comprobar('cada tabla de la base está clasificada' . ($sinClasificar ? ' (faltan: ' . implode(', ', $sinClasificar) . ')' : ''), $sinClasificar === []);
    comprobar('ninguna tabla está en dos grupos', count($clasificadas) === count(array_unique($clasificadas)));

    echo "2. Generar y listar\n";
    $id = $servicio->generar($inst);
    $original = $repo->exportar($inst);
    $leido = $archivos->leer($inst, $id);
    comprobar('el respaldo se lee y su firma es válida', is_array($leido) && $leido['institucion']['id'] === $inst);
    comprobar('el respaldo trae los mismos datos que la base', sinAvisos($leido['tablas']) == sinAvisos($original));
    comprobar('el respaldo no trae filas de la otra institución', !str_contains(json_encode($leido, JSON_UNESCAPED_UNICODE), "Área ajena {$sufijo}"));

    $r = llamar('GET', '/respaldos', null, $tokenDocente);
    comprobar('un Docente no puede ver respaldos (403)', $r['estado'] === 403, $r);
    $r = llamar('GET', '/respaldos', null, $tokenAdmin);
    $ids = array_column($r['json']['datos']['respaldos'] ?? [], 'id');
    comprobar('el Administrativo ve la lista con el respaldo nuevo primero', $r['estado'] === 200 && ($ids[0] ?? null) === $id, $r);
    comprobar('la lista trae la bitácora', ($r['json']['datos']['eventos'][0]['evento'] ?? null) === 'generado', $r);

    echo "3. Rechazos (no cambian nada)\n";
    $pdo->prepare('INSERT INTO areas (nombre, fkInstitucion) VALUES (?, ?)')->execute(["Área posterior {$sufijo}", $inst]);
    $areaPrueba = (int) $pdo->lastInsertId();
    $modificado = $repo->exportar($inst);

    $r = llamar('POST', "/respaldos/{$id}/restaurar", ['confirmacion' => 'otra escuela'], $tokenAdmin);
    comprobar('confirmación equivocada: 422', $r['estado'] === 422 && isset($r['json']['error']['campos']['confirmacion']), $r);
    $r = llamar('POST', '/respaldos/diario_20200101-000000/restaurar', ['confirmacion' => $nombreInst], $tokenAdmin);
    comprobar('respaldo que no existe: 404', $r['estado'] === 404, $r);
    $r = llamar('POST', '/respaldos/..%2F..%2F.env/restaurar', ['confirmacion' => $nombreInst], $tokenAdmin);
    comprobar('id con otra ruta: 404', $r['estado'] === 404, $r);
    $r = llamar('POST', "/respaldos/{$id}/restaurar", ['confirmacion' => $nombreInst], $tokenDocente);
    comprobar('un Docente no puede restaurar (403)', $r['estado'] === 403, $r);

    // Archivo alterado: mismo contenido con un dato cambiado y la firma vieja
    $alterado = 'diario_20200102-000000';
    $ruta = API_RAIZ . "/storage/app/respaldos/{$inst}/";
    $crudo = gzdecode(file_get_contents($ruta . $id . '.json.gz'));
    file_put_contents($ruta . $alterado . '.json.gz', gzencode(str_replace($nombreInst, $nombreInst . ' X', $crudo)));
    $r = llamar('POST', "/respaldos/{$alterado}/restaurar", ['confirmacion' => $nombreInst], $tokenAdmin);
    comprobar('archivo alterado: 409 RESPALDO_INVALIDO', $r['estado'] === 409 && codigo($r) === 'RESPALDO_INVALIDO', $r);

    // Respaldo firmado pero de otra versión de la base
    $viejo = $leido;
    array_pop($viejo['version']);
    $otraVersion = $archivos->guardar($inst, ArchivosRespaldo::DIARIO, json_encode($viejo, JSON_UNESCAPED_UNICODE), new DateTimeImmutable('2020-01-03 00:00:00', new DateTimeZone('UTC')));
    $r = llamar('POST', "/respaldos/{$otraVersion}/restaurar", ['confirmacion' => $nombreInst], $tokenAdmin);
    comprobar('otra versión de la base: 409 RESPALDO_OTRA_VERSION', $r['estado'] === 409 && codigo($r) === 'RESPALDO_OTRA_VERSION', $r);

    // Respaldo sin la cuenta de quien restaura
    $sinCuenta = $leido;
    $col = array_search('pkUsuario', $sinCuenta['tablas']['usuarios']['columnas'], true);
    $sinCuenta['tablas']['usuarios']['filas'] = array_values(array_filter($sinCuenta['tablas']['usuarios']['filas'], static fn (array $f): bool => (int) $f[$col] !== (int) $admin['id']));
    $idSinCuenta = $archivos->guardar($inst, ArchivosRespaldo::DIARIO, json_encode($sinCuenta, JSON_UNESCAPED_UNICODE), new DateTimeImmutable('2020-01-04 00:00:00', new DateTimeZone('UTC')));
    $r = llamar('POST', "/respaldos/{$idSinCuenta}/restaurar", ['confirmacion' => $nombreInst], $tokenAdmin);
    comprobar('respaldo sin la cuenta de quien restaura: 409', $r['estado'] === 409 && codigo($r) === 'RESPALDO_SIN_TU_CUENTA', $r);

    comprobar('los rechazos no cambiaron datos', sinAvisos($repo->exportar($inst)) == sinAvisos($modificado));
    $error = $pdo->query("SELECT COUNT(*) FROM bitacora_respaldos WHERE pkBitacoraRespaldo > {$ultimoEvento} AND evento = 'error_restaurar' AND respaldo = '{$alterado}'")->fetchColumn();
    comprobar('el archivo alterado quedó en la bitácora', (int) $error === 1);

    echo "4. Restaurar\n";
    $r = llamar('POST', "/respaldos/{$id}/restaurar", ['confirmacion' => '  ' . mb_strtoupper($nombreInst) . ' '], $tokenAdmin);
    comprobar('restaura (sin importar mayúsculas ni espacios)', $r['estado'] === 200 && ($r['json']['datos']['restaurado'] ?? null) === $id, $r);
    $previo = (string) ($r['json']['datos']['copiaPrevia'] ?? '');
    comprobar('los datos quedaron idénticos al respaldo', sinAvisos($repo->exportar($inst)) == sinAvisos($original));
    $existe = (int) $pdo->query("SELECT COUNT(*) FROM areas WHERE pkArea = {$areaPrueba}")->fetchColumn();
    comprobar('lo registrado después del respaldo se eliminó', $existe === 0);
    $ajena = (int) $pdo->query("SELECT COUNT(*) FROM areas WHERE pkArea = {$areaAjena}")->fetchColumn();
    comprobar('la otra institución no se tocó', $ajena === 1);
    $r = llamar('GET', '/respaldos', null, $tokenAdmin);
    comprobar('la sesión del Administrativo se cerró (401)', $r['estado'] === 401, $r);
    $r = llamar('GET', '/notificaciones', null, $tokenDocente);
    comprobar('la sesión del Docente se cerró (401)', $r['estado'] === 401, $r);
    comprobar('se guardó la copia previa', ArchivosRespaldo::idValido($previo) && str_starts_with($previo, 'previo_') && $archivos->leer($inst, $previo) !== null);
    $evento = $pdo->query("SELECT COUNT(*) FROM bitacora_respaldos WHERE pkBitacoraRespaldo > {$ultimoEvento} AND evento = 'restaurado' AND respaldo = '{$id}'")->fetchColumn();
    comprobar('la restauración quedó en la bitácora', (int) $evento === 1);
    $aviso = $pdo->query("SELECT COUNT(*) FROM notificaciones WHERE fkInstitucion = {$inst} AND tipo = 'respaldo_restaurado' AND fkUsuario = " . (int) $admin['id'])->fetchColumn();
    comprobar('los Administrativos recibieron el aviso', (int) $aviso >= 1);

    echo "5. Deshacer con la copia previa\n";
    [$tokenAdmin] = entrar('admin.ecovolt@escuela.edu.mx');
    $r = llamar('POST', "/respaldos/{$previo}/restaurar", ['confirmacion' => $nombreInst], $tokenAdmin);
    comprobar('restaura la copia previa', $r['estado'] === 200, $r);
    $existe = (int) $pdo->query("SELECT COUNT(*) FROM areas WHERE pkArea = {$areaPrueba}")->fetchColumn();
    comprobar('lo registrado después volvió', $existe === 1);
    comprobar('los datos quedaron como antes de restaurar', sinAvisos($repo->exportar($inst)) == sinAvisos($modificado));

    echo "6. Falla del respaldo nocturno\n";
    $falla = $servicio->generarTodos(999999);
    comprobar('una institución que no existe se reporta como fallida', $falla['generados'] === 0 && count($falla['fallidos']) === 1);

    // Sin APP_CLAVE no se puede firmar: falla, queda en la bitácora y los Administrativos reciben el aviso
    $contenedor = new Contenedor();
    $sinClave = new RespaldoService(new PdoRespaldoRepository($pdo), new ArchivosRespaldo(API_RAIZ . '/storage/app/respaldos', ''),
        $contenedor->medidorRepository(), $contenedor->notificacionRepository(), $contenedor->fotos());
    $falla = $sinClave->generarTodos($inst);
    comprobar('sin APP_CLAVE el respaldo falla y explica por qué', count($falla['fallidos']) === 1 && str_contains($falla['fallidos'][0]['motivo'], 'APP_CLAVE'));
    $evento = $pdo->query("SELECT COUNT(*) FROM bitacora_respaldos WHERE pkBitacoraRespaldo > {$ultimoEvento} AND evento = 'error_generar' AND fkInstitucion = {$inst}")->fetchColumn();
    comprobar('la falla quedó en la bitácora', (int) $evento === 1);
    $aviso = $pdo->query("SELECT COUNT(*) FROM notificaciones WHERE pkNotificacion > {$ultimoAviso} AND tipo = 'respaldo_error' AND fkUsuario = " . (int) $admin['id'])->fetchColumn();
    comprobar('el Administrativo recibió el aviso de la falla', (int) $aviso === 1);
} finally {
    if ($areaPrueba > 0) {
        $pdo->exec("DELETE FROM areas WHERE pkArea = {$areaPrueba}");
    }
    $pdo->exec("DELETE FROM areas WHERE pkArea = {$areaAjena}");
    $pdo->exec("DELETE FROM instituciones WHERE pkInstitucion = {$otra}");
    $pdo->exec("DELETE FROM notificaciones WHERE pkNotificacion > {$ultimoAviso} AND tipo LIKE 'respaldo%'");
    // El evento de la institución inexistente no puede guardarse (llave foránea): no hay nada que borrar
    $pdo->exec("DELETE FROM bitacora_respaldos WHERE pkBitacoraRespaldo > {$ultimoEvento}");
    foreach (array_diff(array_column($archivos->listar($inst), 'id'), $archivosAntes) as $nuevo) {
        @unlink(API_RAIZ . "/storage/app/respaldos/{$inst}/{$nuevo}.json.gz");
    }
}

echo "\n" . ($total - $fallas) . " de {$total} comprobaciones pasaron.\n";
exit($fallas === 0 ? 0 : 1);
