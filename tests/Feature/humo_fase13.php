<?php

declare(strict_types=1);

/**
 * Prueba de humo de la fase 13: el Administrativo acepta o rechaza solicitudes de cuenta desde la app.
 *
 * Crea dos solicitudes de prueba y al final borra esas cuentas (y sus avisos). Corre con el SMTP vacío.
 * Para probar el camino de la app, pásale la dirección del intermediario Ktor (http://localhost:3000/api/v1).
 *
 * Uso:  C:\xampp\php\php.exe api\tests\Feature\humo_fase13.php [URL_BASE]
 */

if (PHP_SAPI !== 'cli') {
    exit('Solo desde la línea de comandos.');
}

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
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $metodo, CURLOPT_HTTPHEADER => $encabezados, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
    $crudo = curl_exec($ch);
    $estado = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $tipo = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    return ['estado' => $estado, 'json' => is_string($crudo) ? json_decode($crudo, true) : null, 'crudo' => $crudo, 'tipo' => $tipo];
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
    return [$r['json']['datos']['token'], (int) $r['json']['datos']['usuario']['id']];
}


$pdo = new PDO('mysql:host=127.0.0.1;port=3307;dbname=ecovolt;charset=utf8mb4', 'root', '');
$sufijo = bin2hex(random_bytes(3));
$creadas = [];

function solicitar(string $nombre, string $rol): int
{
    global $sufijo, $creadas, $contrasena, $base;
    // El personal solicita su cuenta en la web: esto va directo a la API (la app no tiene esta ruta)
    $app = $base;
    $base = 'http://localhost:8080/EcoVolt/api/v1';
    $r = llamar('POST', '/cuentas/solicitudes', [
        'nombre' => $nombre, 'apellido' => 'Solicitud', 'correo' => "prueba.solicitud.{$sufijo}." . strtolower($nombre) . '@escuela.edu.mx',
        'contrasena' => $contrasena, 'confirmacion' => $contrasena, 'rol' => $rol, 'telefono' => '7715550199', 'claveInstitucion' => 'HCHAP-TUL',
    ]);
    $base = $app;
    $id = (int) ($r['json']['datos']['usuario']['id'] ?? 0);
    comprobar("se envía la solicitud de {$nombre}", $r['estado'] === 201 && $id > 0, $r);
    if ($id > 0) {
        $creadas[] = $id;
    }
    return $id;
}

try {
    [$admin, $adminId] = entrar('admin.ecovolt@escuela.edu.mx');
    [$docente] = entrar('docente.demo@escuela.edu.mx');

    echo "\nSolicitudes nuevas y aviso al administrador\n";
    $idA = solicitar('Aceptada', 'DOCENTE');
    $idR = solicitar('Rechazada', 'OPERATIVO');
    $avisos = llamar('GET', '/notificaciones?limite=50', null, $admin);
    $deSolicitud = array_filter($avisos['json']['datos']['elementos'] ?? [], static fn (array $a): bool =>
        $a['tipo'] === 'solicitud_cuenta' && $a['enlace'] === '/usuarios/solicitudes' && str_contains($a['mensaje'], 'Aceptada Solicitud'));
    comprobar('al admin le llega el aviso "Nueva solicitud de cuenta" (también va por push)', count($deSolicitud) === 1, $avisos);

    echo "\nLista de pendientes (la pestaña Cuentas de la app)\n";
    $r = llamar('GET', '/usuarios?estado=PENDIENTE&porPagina=100', null, $admin);
    $ids = array_column($r['json']['datos']['elementos'] ?? [], 'id');
    comprobar('200 y trae las dos solicitudes', $r['estado'] === 200 && in_array($idA, $ids, true) && in_array($idR, $ids, true), $r);
    $una = current(array_filter($r['json']['datos']['elementos'] ?? [], static fn (array $u): bool => $u['id'] === $idA)) ?: [];
    comprobar('cada una trae rol, teléfono, fecha y si tiene contraseña', ($una['rol'] ?? '') === 'DOCENTE' && ($una['telefono'] ?? '') === '7715550199'
        && !empty($una['creadoEn']) && ($una['tieneContrasena'] ?? null) === true, $r);
    $r = llamar('GET', '/usuarios?estado=PENDIENTE', null, $docente);
    comprobar('el docente no puede verlas (403)', $r['estado'] === 403, $r);

    echo "\nAceptar con otro rol y rechazar\n";
    $r = llamar('POST', "/usuarios/{$idA}/aceptar", ['rol' => 'RESPONSABLE_LECTURA'], $docente);
    comprobar('el docente no puede aceptar (403)', $r['estado'] === 403, $r);
    $r = llamar('POST', "/usuarios/{$idA}/aceptar", ['rol' => 'RESPONSABLE_LECTURA'], $admin);
    comprobar('el admin la acepta como Responsable de lectura', $r['estado'] === 200 && ($r['json']['datos']['usuario']['estado'] ?? '') === 'ACTIVO'
        && ($r['json']['datos']['usuario']['rol'] ?? '') === 'RESPONSABLE_LECTURA', $r);
    $r = llamar('POST', "/usuarios/{$idR}/rechazar", [], $admin);
    comprobar('el admin rechaza la otra', $r['estado'] === 200 && ($r['json']['datos']['usuario']['estado'] ?? '') === 'RECHAZADO', $r);
    $r = llamar('POST', "/usuarios/{$idR}/aceptar", ['rol' => 'DOCENTE'], $admin);
    comprobar('una solicitud ya atendida no se vuelve a aceptar (4xx)', $r['estado'] >= 400 && $r['estado'] < 500, $r);
    $r = llamar('GET', '/usuarios?estado=PENDIENTE&porPagina=100', null, $admin);
    $ids = array_column($r['json']['datos']['elementos'] ?? [], 'id');
    comprobar('ya no aparecen en pendientes', !in_array($idA, $ids, true) && !in_array($idR, $ids, true), $r);
    $r = llamar('POST', '/auth/login', ['correo' => "prueba.solicitud.{$sufijo}.aceptada@escuela.edu.mx", 'contrasena' => $contrasena]);
    comprobar('la cuenta aceptada ya puede iniciar sesión', $r['estado'] === 200, $r);
} finally {
    foreach ($creadas as $id) {
        $pdo->exec("DELETE FROM usuarios WHERE pkUsuario = {$id}"); // sus sesiones y avisos se borran en cascada
    }
    $pdo->exec("DELETE FROM notificaciones WHERE tipo = 'solicitud_cuenta' AND mensaje LIKE '% Solicitud solicita acceso%'");
}

echo "\n{$total} comprobaciones, {$fallas} fallas.\n";
exit($fallas === 0 ? 0 : 1);
