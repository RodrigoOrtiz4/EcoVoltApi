<?php

declare(strict_types=1);

/**
 * Prueba de humo de la fase 9 (conexión del escritorio) contra la API en ejecución:
 * instituciones, alta de institución con su administrativo, solicitud por id de
 * institución, recuperación con código por correo, acceso por rol desde el escritorio
 * y lectura de recibos/tarifas para el Operativo.
 *
 * Uso:  C:\xampp\php\php.exe api\tests\Feature\humo_fase9.php [URL_BASE]
 *
 * No envía correos reales: el código de recuperación se inserta directo en la base
 * y la única solicitud de código se hace para un correo que no existe.
 * Todo lo que crea se borra al terminar.
 */

if (PHP_SAPI !== 'cli') {
    exit('Solo desde la línea de comandos.');
}

require dirname(__DIR__, 2) . '/bootstrap/app.php';

use App\Support\Contrasena;
use App\Support\Fecha;

$pdo = App\Support\BaseDatos::conexion();
$base = rtrim($argv[1] ?? 'http://localhost:8080/EcoVolt/api/v1', '/');
$contrasena = 'EcoMbrq#1628';
$sufijo = bin2hex(random_bytes(3));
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
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $metodo,
        CURLOPT_HTTPHEADER     => $encabezados,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
    ]);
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

function login(string $correo, string $contrasena, string $cliente = 'escritorio'): array
{
    return llamar('POST', '/auth/login', ['correo' => $correo, 'contrasena' => $contrasena, 'cliente' => $cliente]);
}

echo "API: {$base}\n\n== Instituciones ==\n";
$r = llamar('GET', '/instituciones');
$lista = $r['json']['datos'] ?? [];
comprobar('GET /instituciones es público y trae la escuela demo', $r['estado'] === 200 && in_array(1, array_column($lista, 'id'), true), $r);

$nombreInst = "Escuela de Prueba {$sufijo}";
$adminCorreo = "admin.{$sufijo}@prueba.edu.mx";
$alta = [
    'nombreInstitucion' => $nombreInst, 'giro' => 'Educación básica', 'claveInstitucion' => '',
    'nombre' => 'Ana', 'apellido' => 'Prueba', 'correo' => $adminCorreo, 'contrasena' => $contrasena,
    'confirmacion' => $contrasena, 'telefono' => '7751234567',
];
// El correo de bienvenida se manda a un dominio de prueba; no se espera que llegue.
$r = llamar('POST', '/cuentas/instituciones', $alta);
$institucionId = $r['json']['datos']['institucion']['id'] ?? null;
comprobar('Alta de institución sin clave -> 201 con administrativo activo', $r['estado'] === 201
    && ($r['json']['datos']['usuario']['rol'] ?? '') === 'ADMINISTRATIVO'
    && ($r['json']['datos']['usuario']['estado'] ?? '') === 'ACTIVO'
    && array_key_exists('clave', $r['json']['datos']['institucion'] ?? []) && $r['json']['datos']['institucion']['clave'] === null, $r);

$r = llamar('POST', '/cuentas/instituciones', ['correo' => "otro.{$sufijo}@prueba.edu.mx"] + $alta);
comprobar('Nombre de institución repetido -> 422 en nombreInstitucion', $r['estado'] === 422 && isset($r['json']['error']['campos']['nombreInstitucion']), $r);
$r = llamar('POST', '/cuentas/instituciones', ['nombreInstitucion' => "Otra {$sufijo}", 'claveInstitucion' => 'hchap-tul', 'correo' => "otro.{$sufijo}@prueba.edu.mx"] + $alta);
comprobar('Clave en uso -> 422 en claveInstitucion', $r['estado'] === 422 && isset($r['json']['error']['campos']['claveInstitucion']), $r);
$r = llamar('POST', '/cuentas/instituciones', ['nombreInstitucion' => "Otra {$sufijo}", 'claveInstitucion' => 'con espacio', 'correo' => "otro.{$sufijo}@prueba.edu.mx"] + $alta);
comprobar('Clave con espacios -> 422', $r['estado'] === 422 && isset($r['json']['error']['campos']['claveInstitucion']), $r);

$r = login($adminCorreo, $contrasena);
$tokenAdmin = $r['json']['datos']['token'] ?? null;
comprobar('El nuevo administrativo entra al escritorio', $r['estado'] === 200 && $tokenAdmin !== null, $r);

echo "\n== Solicitud de operativo desde el escritorio ==\n";
$opCorreo = "operativo.{$sufijo}@prueba.edu.mx";
$solicitud = [
    'nombre' => 'Luis', 'apellido' => 'Prueba', 'correo' => $opCorreo, 'contrasena' => $contrasena,
    'confirmacion' => $contrasena, 'rol' => 'OPERATIVO', 'telefono' => '7757654321', 'institucionId' => $institucionId,
];
$r = llamar('POST', '/cuentas/solicitudes', $solicitud);
comprobar('Solicitud con institucionId y sin pregunta -> 201 PENDIENTE', $r['estado'] === 201 && ($r['json']['datos']['usuario']['estado'] ?? '') === 'PENDIENTE', $r);
$r = llamar('POST', '/cuentas/solicitudes', ['correo' => "x.{$sufijo}@prueba.edu.mx", 'institucionId' => 999999] + $solicitud);
comprobar('Institución inexistente -> 422 en institucionId', $r['estado'] === 422 && isset($r['json']['error']['campos']['institucionId']), $r);
$r = llamar('POST', '/cuentas/solicitudes', ['correo' => "y.{$sufijo}@prueba.edu.mx", 'institucionId' => null] + $solicitud);
comprobar('Sin id ni clave pide la clave (y ya no la pregunta)', $r['estado'] === 422
    && isset($r['json']['error']['campos']['claveInstitucion']) && !isset($r['json']['error']['campos']['preguntaSeguridadId']), $r);
$r = login($opCorreo, $contrasena);
comprobar('Operativo pendiente no entra -> SOLICITUD_EN_REVISION', $r['estado'] === 403 && codigo($r) === 'SOLICITUD_EN_REVISION', $r);
$avisos = $pdo->prepare("SELECT COUNT(*) FROM notificaciones WHERE tipo = 'solicitud_cuenta' AND fkInstitucion = ?");
$avisos->execute([$institucionId]);
comprobar('El administrativo recibe el aviso de la solicitud', (int) $avisos->fetchColumn() === 1);

echo "\n== Acceso por rol desde el escritorio ==\n";
$r = login('docente.demo@escuela.edu.mx', $contrasena);
comprobar('Docente en escritorio -> 403 APLICACION_NO_PERMITIDA', $r['estado'] === 403 && codigo($r) === 'APLICACION_NO_PERMITIDA', $r);
$r = login('docente.demo@escuela.edu.mx', $contrasena, 'web');
comprobar('El docente sigue entrando a la web', $r['estado'] === 200, $r);
if (isset($r['json']['datos']['token'])) {
    llamar('POST', '/auth/logout', null, $r['json']['datos']['token']);
}
$r = login('operativo.demo@escuela.edu.mx', $contrasena);
$tokenOp = $r['json']['datos']['token'] ?? null;
comprobar('Operativo entra al escritorio', $r['estado'] === 200 && $tokenOp !== null, $r);
$r = llamar('GET', '/lecturas-cfe', null, $tokenOp);
comprobar('Operativo lee los recibos CFE', $r['estado'] === 200 && isset($r['json']['datos']['lecturas']), $r);
$r = llamar('GET', '/tarifas', null, $tokenOp);
comprobar('Operativo lee los precios de tarifas', $r['estado'] === 200, $r);
$r = llamar('GET', '/tarifas/bitacora', null, $tokenOp);
comprobar('La bitácora sigue siendo solo del administrativo -> 403', $r['estado'] === 403, $r);
$r = llamar('POST', '/lecturas-cfe', ['tarifa' => '1'], $tokenOp);
comprobar('Operativo no registra recibos -> 403', $r['estado'] === 403, $r);
llamar('POST', '/auth/logout', null, $tokenOp);

echo "\n== Recuperación con código por correo ==\n";
$r = llamar('POST', '/auth/codigo-recuperacion', ['correo' => "nadie.{$sufijo}@prueba.edu.mx"]);
comprobar('Correo desconocido -> 200 con el mismo mensaje', $r['estado'] === 200 && isset($r['json']['datos']['mensaje']), $r);
for ($i = 0; $i < 5; $i++) {   // muchos envíos seguidos al mismo correo
    $r = llamar('POST', '/auth/codigo-recuperacion', ['correo' => "nadie.{$sufijo}@prueba.edu.mx"]);
}
comprobar('Muchos códigos seguidos -> 429 con aviso de códigos, no de "intentos fallidos"', $r['estado'] === 429
    && str_contains($r['json']['error']['mensaje'] ?? '', 'Ya pediste varios códigos'), $r);

// Código conocido insertado directo (sin mandar correo).
$pdo->prepare('INSERT INTO recuperaciones_contrasena (correo, codigo_hash, fecha_expiracion, usado, intentos) VALUES (?, ?, ?, FALSE, 0)')
    ->execute([$adminCorreo, Contrasena::hash('123456'), Fecha::enMinutosBd(15)]);
$r = llamar('POST', '/auth/codigo-recuperacion/validar', ['correo' => $adminCorreo, 'codigo' => '000000']);
comprobar('Código incorrecto -> 422 "Código incorrecto."', $r['estado'] === 422 && ($r['json']['error']['campos']['codigo'] ?? '') === 'Código incorrecto.', $r);
$r = llamar('POST', '/auth/codigo-recuperacion/validar', ['correo' => $adminCorreo, 'codigo' => '12a456']);
comprobar('Código con letras -> 422', $r['estado'] === 422, $r);
$r = llamar('POST', '/auth/codigo-recuperacion/validar', ['correo' => $adminCorreo, 'codigo' => '123456']);
comprobar('Código correcto -> valido', $r['estado'] === 200 && ($r['json']['datos']['valido'] ?? false) === true, $r);
$r = llamar('POST', '/auth/restablecer', ['tokenRecuperacion' => str_repeat('0', 64), 'contrasenaNueva' => 'Nueva#2026x', 'confirmacion' => 'Nueva#2026x']);
comprobar('Ya no existe restablecer con la pregunta -> 404', $r['estado'] === 404, $r);
$nueva = 'Nueva#2026x';
$r = llamar('POST', '/auth/codigo-recuperacion/restablecer', ['correo' => $adminCorreo, 'codigo' => '123456', 'contrasenaNueva' => $nueva, 'confirmacion' => $nueva]);
comprobar('Restablece con el código', $r['estado'] === 200, $r);
$r = llamar('GET', '/auth/yo', null, $tokenAdmin);
comprobar('Las sesiones anteriores se cerraron', $r['estado'] === 401, $r);
$r = llamar('POST', '/auth/codigo-recuperacion/restablecer', ['correo' => $adminCorreo, 'codigo' => '123456', 'contrasenaNueva' => $nueva, 'confirmacion' => $nueva]);
comprobar('Código usado -> "Ese código ya se usó."', $r['estado'] === 422 && str_starts_with($r['json']['error']['mensaje'] ?? '', 'Ese código ya se usó'), $r);
$r = login($adminCorreo, $nueva);
comprobar('Entra con la contraseña nueva', $r['estado'] === 200, $r);
if (isset($r['json']['datos']['token'])) {
    llamar('POST', '/auth/logout', null, $r['json']['datos']['token']);
}

$pdo->prepare('INSERT INTO recuperaciones_contrasena (correo, codigo_hash, fecha_expiracion, usado, intentos) VALUES (?, ?, ?, FALSE, 0)')
    ->execute([$adminCorreo, Contrasena::hash('654321'), Fecha::haceMinutosBd(1)]);
$r = llamar('POST', '/auth/codigo-recuperacion/validar', ['correo' => $adminCorreo, 'codigo' => '654321']);
comprobar('Código vencido -> "El código expiró."', $r['estado'] === 422 && str_starts_with($r['json']['error']['mensaje'] ?? '', 'El código expiró'), $r);

echo "\nBorrando lo creado...\n";
$pdo->prepare('DELETE FROM recuperaciones_contrasena WHERE correo LIKE ?')->execute(["%.{$sufijo}@prueba.edu.mx"]);
$pdo->prepare('DELETE FROM intentos_acceso WHERE correo LIKE ?')->execute(["%.{$sufijo}@prueba.edu.mx"]);
$pdo->prepare("DELETE FROM intentos_acceso WHERE correo = 'docente.demo@escuela.edu.mx' OR correo = 'operativo.demo@escuela.edu.mx'")->execute();
if ($institucionId !== null) {
    $pdo->prepare('DELETE FROM notificaciones WHERE fkInstitucion = ?')->execute([$institucionId]);
    $pdo->prepare('DELETE FROM usuarios WHERE fkInstitucion = ?')->execute([$institucionId]);
    $pdo->prepare('DELETE FROM instituciones WHERE pkInstitucion = ?')->execute([$institucionId]);
}

echo "\n" . ($fallas === 0 ? "Todo bien: {$total} comprobaciones." : "{$fallas} de {$total} comprobaciones fallaron.") . "\n";
exit($fallas === 0 ? 0 : 1);
