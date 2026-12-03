<?php

declare(strict_types=1);

/**
 * Prueba de humo de la fase 1 (acceso y cuentas) contra la API en ejecución.
 *
 * Uso:  C:\xampp\php\php.exe api\tests\Feature\humo_fase1.php [URL_BASE]
 * Por defecto: http://localhost:8080/EcoVolt/api/v1
 *
 * Crea usuarios con un sufijo aleatorio y los borra al terminar.
 * Requiere la base con los datos iniciales (database/instalar.php) y la extensión curl.
 */

if (PHP_SAPI !== 'cli') {
    exit('Solo desde la línea de comandos.');
}

require dirname(__DIR__, 2) . '/bootstrap/app.php';

$pdo = App\Support\BaseDatos::conexion();
$base = rtrim($argv[1] ?? 'http://localhost:8080/EcoVolt/api/v1', '/');
$contrasenaPrueba = 'EcoMbrq#1628'; // cuentas de prueba de database/README.md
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
        CURLOPT_TIMEOUT        => 10,
    ]);
    $inicio = microtime(true);
    $crudo = curl_exec($ch);
    $ms = (int) ((microtime(true) - $inicio) * 1000);
    $estado = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $json = is_string($crudo) ? json_decode($crudo, true) : null;
    return ['estado' => $estado, 'json' => $json, 'crudo' => $crudo, 'ms' => $ms];
}

function comprobar(string $descripcion, bool $condicion, array $r = []): void
{
    global $fallas, $total;
    $total++;
    if ($condicion) {
        echo "  OK   {$descripcion}" . (isset($r['ms']) ? " ({$r['ms']} ms)" : '') . "\n";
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

echo "API: {$base}\n\n== Básico ==\n";
$r = llamar('GET', '/salud');
comprobar('GET /salud responde ok', $r['estado'] === 200 && ($r['json']['ok'] ?? false) === true, $r);
$r = llamar('GET', '/no-existe');
comprobar('Ruta inexistente -> 404 JSON', $r['estado'] === 404 && codigo($r) === 'RUTA_NO_ENCONTRADA', $r);
$r = llamar('DELETE', '/auth/login');
comprobar('Método no permitido -> 405', $r['estado'] === 405, $r);

echo "\n== Inicio de sesión ==\n";
$r = llamar('POST', '/auth/login', ['correo' => '', 'contrasena' => '']);
comprobar('Campos vacíos -> 422 con campos', $r['estado'] === 422 && isset($r['json']['error']['campos']['correo']), $r);
$r = llamar('POST', '/auth/login', ['correo' => 'admin.ecovolt@escuela.edu.mx', 'contrasena' => 'Incorrecta#1']);
comprobar('Contraseña incorrecta -> 401 genérico', $r['estado'] === 401 && codigo($r) === 'CREDENCIALES_INVALIDAS', $r);
$r2 = llamar('POST', '/auth/login', ['correo' => "nadie.{$sufijo}@escuela.edu.mx", 'contrasena' => 'Incorrecta#1']);
comprobar('Usuario inexistente -> mismo mensaje', $r2['estado'] === 401
    && ($r2['json']['error']['mensaje'] ?? '') === ($r['json']['error']['mensaje'] ?? '-'), $r2);
$r = llamar('POST', '/auth/login', ['correo' => 'admin.ecovolt', 'contrasena' => $contrasenaPrueba]);
comprobar('Nombre de usuario sin @ -> 422 (se entra con correo)', $r['estado'] === 422 && isset($r['json']['error']['campos']['correo']), $r);
$r = llamar('POST', '/auth/login', ['correo' => "' OR 1=1 -- ", 'contrasena' => "' OR '1'='1"]);
comprobar('Inyección SQL en login -> rechazada', in_array($r['estado'], [401, 422], true), $r);
$r = llamar('POST', '/auth/login', ['correo' => 'ADMIN.ECOVOLT@ESCUELA.EDU.MX', 'contrasena' => $contrasenaPrueba, 'cliente' => 'web']);
comprobar('Login correcto (mayúsculas en el correo)', $r['estado'] === 200 && strlen($r['json']['datos']['token'] ?? '') === 64, $r);
// Sin pregunta de seguridad ni contraseña temporal (29/11): no hay pasos pendientes al entrar
comprobar('La sesión ya no trae pasos pendientes', !array_key_exists('debeConfigurarPregunta', $r['json']['datos'] ?? [])
    && !array_key_exists('debeCambiarContrasena', $r['json']['datos'] ?? []), $r);
comprobar('Indica que la cuenta tiene contraseña', ($r['json']['datos']['usuario']['tieneContrasena'] ?? null) === true, $r);
comprobar('No expone la contraseña', !str_contains((string) $r['crudo'], '$2a$'), $r);
$tokenAdmin = $r['json']['datos']['token'] ?? '';

$r = llamar('GET', '/auth/yo');
comprobar('Sin token -> 401', $r['estado'] === 401, $r);
$r = llamar('GET', '/auth/yo', null, str_repeat('a', 64));
comprobar('Token falso -> 401', $r['estado'] === 401, $r);
$r = llamar('GET', '/auth/yo', null, $tokenAdmin);
comprobar('GET /auth/yo con token', $r['estado'] === 200 && ($r['json']['datos']['usuario']['rol'] ?? '') === 'ADMINISTRATIVO', $r);

echo "\n== Sin pregunta de seguridad (29/11) ==\n";
$r = llamar('GET', '/auth/preguntas-seguridad');
comprobar('Ya no hay catálogo de preguntas -> 404', $r['estado'] === 404, $r);
$r = llamar('PUT', '/auth/pregunta-seguridad', ['preguntaSeguridadId' => 1, 'respuesta' => 'Firulais', 'contrasena' => $contrasenaPrueba], $tokenAdmin);
comprobar('Ya no se configura una pregunta -> 404', $r['estado'] === 404, $r);

echo "\n== Solicitud de cuenta (docente) ==\n";
$solicitud = [
    'nombre' => 'Laura', 'apellido' => 'Pruebas', 'correo' => "laura.{$sufijo}@escuela.edu.mx",
    'contrasena' => 'Docente#2026', 'confirmacion' => 'Docente#2026', 'rol' => 'DOCENTE',
    'claveInstitucion' => 'hchap-tul',
    'telefono' => '7751234567',
];
// El teléfono es obligatorio para todos (28/11)
$r = llamar('POST', '/cuentas/solicitudes', ['telefono' => ''] + $solicitud);
comprobar('Solicitud sin teléfono -> 422', $r['estado'] === 422 && isset($r['json']['error']['campos']['telefono']), $r);
$r = llamar('POST', '/cuentas/solicitudes', ['claveInstitucion' => 'NO-EXISTE'] + $solicitud);
comprobar('Clave de institución inválida -> 422', $r['estado'] === 422 && isset($r['json']['error']['campos']['claveInstitucion']), $r);
$r = llamar('POST', '/cuentas/solicitudes', ['rol' => 'ADMINISTRATIVO'] + $solicitud);
comprobar('No se puede solicitar rol ADMINISTRATIVO -> 422', $r['estado'] === 422, $r);
$r = llamar('POST', '/cuentas/solicitudes', ['contrasena' => 'debil', 'confirmacion' => 'debil'] + $solicitud);
comprobar('Contraseña débil -> 422', $r['estado'] === 422 && isset($r['json']['error']['campos']['contrasena']), $r);
$r = llamar('POST', '/cuentas/solicitudes', ['nombre' => '<b>x</b>', 'correo' => "script.{$sufijo}@escuela.edu.mx"] + $solicitud);
comprobar('HTML en el nombre se guarda como texto literal (se escapa al mostrar)', $r['estado'] === 201
    && ($r['json']['datos']['usuario']['nombre'] ?? '') === '<b>x</b>', $r);
$idScript = (int) ($r['json']['datos']['usuario']['id'] ?? 0);
$r = llamar('POST', '/cuentas/solicitudes', $solicitud);
comprobar('Solicitud enviada -> 201 PENDIENTE', $r['estado'] === 201 && ($r['json']['datos']['usuario']['estado'] ?? '') === 'PENDIENTE', $r);
$idSolicitud = (int) ($r['json']['datos']['usuario']['id'] ?? 0);
$r = llamar('POST', '/cuentas/solicitudes', $solicitud);
comprobar('Correo repetido -> 409', $r['estado'] === 409 && codigo($r) === 'CORREO_EN_USO', $r);
$r = llamar('POST', '/auth/login', ['correo' => $solicitud['correo'], 'contrasena' => 'Docente#2026']);
comprobar('Login de solicitud pendiente -> 403 en revisión', $r['estado'] === 403 && codigo($r) === 'SOLICITUD_EN_REVISION', $r);

echo "\n== Administración de usuarios ==\n";
$r = llamar('GET', '/usuarios?estado=PENDIENTE', null, $tokenAdmin);
comprobar('Admin lista solicitudes pendientes', $r['estado'] === 200 && ($r['json']['datos']['total'] ?? 0) >= 1, $r);
$r = llamar('POST', "/usuarios/{$idSolicitud}/aceptar", ['rol' => 'DOCENTE'], $tokenAdmin);
comprobar('Admin acepta la solicitud', $r['estado'] === 200 && ($r['json']['datos']['usuario']['estado'] ?? '') === 'ACTIVO', $r);
$r = llamar('POST', "/usuarios/{$idScript}/rechazar", null, $tokenAdmin);
comprobar('Admin rechaza otra solicitud', $r['estado'] === 200 && ($r['json']['datos']['usuario']['estado'] ?? '') === 'RECHAZADO', $r);
$r = llamar('POST', "/usuarios/{$idSolicitud}/rechazar", null, $tokenAdmin);
comprobar('No se puede rechazar una ya revisada -> 409', $r['estado'] === 409, $r);
$r = llamar('POST', '/auth/login', ['correo' => $solicitud['correo'], 'contrasena' => 'Docente#2026']);
comprobar('El docente aceptado ya entra', $r['estado'] === 200, $r);
$tokenDocente = $r['json']['datos']['token'] ?? '';

$r = llamar('GET', '/usuarios', null, $tokenDocente);
comprobar('Docente NO puede listar usuarios -> 403', $r['estado'] === 403, $r);

// El administrador ya no crea cuentas (29/11): cada quien la solicita
$r = llamar('POST', '/usuarios', [
    'nombre' => 'Óscar', 'apellido' => 'Operativo', 'correo' => "oscar.{$sufijo}@escuela.edu.mx",
    'contrasena' => 'Operativo#1', 'rol' => 'OPERATIVO', 'telefono' => '775 123 4567',
], $tokenAdmin);
comprobar('El admin ya no crea usuarios -> 405', $r['estado'] === 405, $r);
$r = llamar('POST', '/cuentas/solicitudes', [
    'nombre' => 'Óscar', 'apellido' => 'Operativo', 'correo' => "oscar.{$sufijo}@escuela.edu.mx",
    'contrasena' => 'Propia#2026', 'confirmacion' => 'Propia#2026', 'rol' => 'OPERATIVO',
    'claveInstitucion' => 'HCHAP-TUL', 'telefono' => '775 123 4567',
]);
$idOperativo = (int) ($r['json']['datos']['usuario']['id'] ?? 0);
$r = llamar('POST', "/usuarios/{$idOperativo}/aceptar", null, $tokenAdmin);
comprobar('El operativo solicita su cuenta y el admin la acepta', $r['estado'] === 200
    && ($r['json']['datos']['usuario']['telefono'] ?? '') === '7751234567', $r);
$r = llamar('POST', '/auth/login', ['correo' => "oscar.{$sufijo}@escuela.edu.mx", 'contrasena' => 'Propia#2026']);
comprobar('Entra directo con su contraseña', $r['estado'] === 200, $r);
$r = llamar('GET', '/notificaciones', null, $r['json']['datos']['token'] ?? '');
comprobar('Y usa las demás funciones sin pasos previos', $r['estado'] === 200, $r);

$r = llamar('PUT', "/usuarios/{$idOperativo}/estado", ['estado' => 'INACTIVO'], $tokenAdmin);
comprobar('Admin desactiva usuario', $r['estado'] === 200 && ($r['json']['datos']['usuario']['estado'] ?? '') === 'INACTIVO', $r);
$r = llamar('POST', '/auth/login', ['correo' => "oscar.{$sufijo}@escuela.edu.mx", 'contrasena' => 'Propia#2026']);
comprobar('Cuenta desactivada no entra -> 403', $r['estado'] === 403 && codigo($r) === 'CUENTA_DESACTIVADA', $r);
$r = llamar('PUT', '/usuarios/1/estado', ['estado' => 'INACTIVO'], $tokenAdmin);
comprobar('Admin no puede desactivarse a sí mismo -> 422', $r['estado'] === 422, $r);
$r = llamar('GET', '/usuarios/999999', null, $tokenAdmin);
comprobar('Usuario inexistente -> 404', $r['estado'] === 404, $r);

echo "\n== Registro de alumno con código de grupo ==\n";
$alumno = [
    'nombre' => 'Pepe', 'apellido' => 'Pruebas', 'telefono' => '7759876543',
    'correo' => "pepe.{$sufijo}@escuela.edu.mx", 'contrasena' => 'Alumno#2026', 'confirmacion' => 'Alumno#2026',
    // El código cambia cuando el docente genera uno nuevo: se toma el vigente de 1° A.
    'codigoGrupo' => (string) $pdo->query("SELECT codigo_acceso FROM grupos WHERE nombre = '1° A' AND activo = TRUE ORDER BY pkGrupo LIMIT 1")->fetchColumn(),
];
// El alumno también da su apellido y su teléfono (28/11)
$r = llamar('POST', '/cuentas/alumnos', ['apellido' => '', 'telefono' => ''] + $alumno);
comprobar('Alumno sin apellido ni teléfono -> 422', $r['estado'] === 422
    && isset($r['json']['error']['campos']['apellido'], $r['json']['error']['campos']['telefono']), $r);
$r = llamar('POST', '/cuentas/alumnos', ['codigoGrupo' => 'ZZZZZZ'] + $alumno);
comprobar('Código de grupo inválido -> 422', $r['estado'] === 422 && isset($r['json']['error']['campos']['codigoGrupo']), $r);
$r = llamar('POST', '/cuentas/alumnos', $alumno);
comprobar('Alumno registrado y activo en 1° A', $r['estado'] === 201
    && ($r['json']['datos']['usuario']['estado'] ?? '') === 'ACTIVO' && ($r['json']['datos']['grupo']['nombre'] ?? '') === '1° A', $r);
$idAlumno = (int) ($r['json']['datos']['usuario']['id'] ?? 0);
// Correo de bienvenida al alumno (30/11). Sin SMTP se guarda como .eml en storage/app/correos
if (App\Support\Config::texto('CORREO_SMTP_HOST', '') === '') {
    $eml = glob(dirname(__DIR__, 2) . "/storage/app/correos/*pepe.{$sufijo}*.eml") ?: [];
    $contenido = $eml !== [] ? (string) file_get_contents(end($eml)) : '';
    comprobar('Al alumno le llega un correo de bienvenida con su grupo', $contenido !== ''
        && str_contains((string) base64_decode(preg_replace('/\s+/', '', explode("\r\n\r\n", $contenido, 2)[1] ?? '')), '1° A'));
}

// Nadie restablece la contraseña de otra persona ni edita sus datos (29/11)
$r = llamar('POST', "/usuarios/{$idAlumno}/restablecer-contrasena", ['contrasena' => 'Nueva#2026'], $tokenAdmin);
comprobar('Ya no existe restablecer la contraseña de otro -> 404', $r['estado'] === 404, $r);
$r = llamar('PUT', "/usuarios/{$idAlumno}", ['nombre' => 'Otro', 'apellido' => 'Nombre', 'correo' => $alumno['correo'], 'telefono' => '7710000000'], $tokenAdmin);
comprobar('El admin ya no edita los datos de otro -> 405', $r['estado'] === 405, $r);

echo "\n== La recuperación es solo con código por correo (fase 9) ==\n";
$r = llamar('POST', '/auth/recuperar', ['correo' => $solicitud['correo']]);
comprobar('Ya no se recupera con pregunta -> 404', $r['estado'] === 404, $r);
$r = llamar('POST', '/auth/validar-respuesta', ['correo' => $solicitud['correo'], 'respuesta' => 'tacos']);
comprobar('Ya no se valida una respuesta -> 404', $r['estado'] === 404, $r);

echo "\n== Cambio de contraseña, perfil y cierre de sesión ==\n";
$r = llamar('POST', '/auth/cambiar-contrasena', ['contrasenaActual' => 'Mala#1234', 'contrasenaNueva' => 'Cambiada#1', 'confirmacion' => 'Cambiada#1'], $tokenDocente);
comprobar('Contraseña actual incorrecta -> 422', $r['estado'] === 422 && isset($r['json']['error']['campos']['contrasenaActual']), $r);
$r = llamar('POST', '/auth/cambiar-contrasena', ['contrasenaActual' => 'Docente#2026', 'contrasenaNueva' => 'Cambiada#1', 'confirmacion' => 'Cambiada#1'], $tokenDocente);
comprobar('Cambia su contraseña', $r['estado'] === 200, $r);
$r = llamar('GET', '/auth/yo', null, $tokenDocente);
comprobar('La sesión actual sigue abierta', $r['estado'] === 200, $r);
$r = llamar('PUT', '/perfil', ['nombre' => 'Laura María', 'apellido' => 'Pruebas', 'telefono' => '123'], $tokenDocente);
comprobar('Teléfono inválido -> 422', $r['estado'] === 422, $r);
$r = llamar('PUT', '/perfil', ['nombre' => 'Laura María', 'apellido' => 'Pruebas', 'telefono' => ''], $tokenDocente);
comprobar('Perfil sin teléfono -> 422', $r['estado'] === 422, $r);
$r = llamar('PUT', '/perfil', ['nombre' => 'Laura María', 'apellido' => 'Pruebas', 'telefono' => '7751112233'], $tokenDocente);
comprobar('Actualiza su perfil', $r['estado'] === 200 && ($r['json']['datos']['usuario']['nombre'] ?? '') === 'Laura María', $r);
$r = llamar('POST', '/auth/logout', null, $tokenDocente);
comprobar('Cierra sesión', $r['estado'] === 200, $r);
$r = llamar('GET', '/auth/yo', null, $tokenDocente);
comprobar('Token cerrado ya no sirve -> 401', $r['estado'] === 401, $r);

echo "\n== Bloqueo por intentos fallidos ==\n";
$victima = "bloqueo.{$sufijo}@escuela.edu.mx";
for ($i = 0; $i < 5; $i++) {
    llamar('POST', '/auth/login', ['correo' => $victima, 'contrasena' => 'Mala#1234']);
}
$r = llamar('POST', '/auth/login', ['correo' => $victima, 'contrasena' => 'Mala#1234']);
comprobar('Sexto intento -> 429', $r['estado'] === 429 && codigo($r) === 'DEMASIADOS_INTENTOS', $r);

echo "\nBorrando las cuentas de prueba...\n";
$creadas = ["laura.{$sufijo}@escuela.edu.mx", "script.{$sufijo}@escuela.edu.mx", "oscar.{$sufijo}@escuela.edu.mx", "pepe.{$sufijo}@escuela.edu.mx"];
$ids = $pdo->prepare('SELECT pkUsuario FROM usuarios WHERE correo IN (?, ?, ?, ?)');
$ids->execute($creadas);
foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $id) {
    $id = (int) $id;
    $pdo->exec("DELETE FROM alumno_grupo WHERE fkAlumno = {$id}");
    $pdo->exec("DELETE FROM notificaciones WHERE clave_unica LIKE 'solicitud:{$id}:%'");
    $pdo->exec("DELETE FROM usuarios WHERE pkUsuario = {$id}"); // sus sesiones y avisos se borran en cascada
}
$pdo->prepare('DELETE FROM intentos_acceso WHERE correo LIKE ?')->execute(["%.{$sufijo}%"]);

echo "\n" . ($fallas === 0 ? "Todo bien: {$total} comprobaciones." : "{$fallas} de {$total} comprobaciones fallaron.") . "\n";
exit($fallas === 0 ? 0 : 1);
