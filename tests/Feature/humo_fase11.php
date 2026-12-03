<?php

declare(strict_types=1);

/**
 * Prueba de humo de Google: entrar, vincular (migración 012) y crear cuentas sin contraseña (013).
 *
 * Uso:  C:\xampp\php\php.exe api\tests\Feature\humo_fase11.php [URL_BASE]
 *
 * No habla con Google: genera una llave RSA propia, firma ID tokens de prueba con ella y se
 * la da al verificador (TokenGoogle). Así se prueban la firma, las reglas del token y cómo se
 * encuentra, vincula y desvincula la cuenta. Por HTTP revisa lo que se puede sin Google
 * (configuración, ruta deshabilitada, desvincular y la sesión que se abrió). Borra lo que crea.
 */

use App\Http\ApiException;
use App\Repositories\PdoCatalogoAccesoRepository;
use App\Repositories\PdoIntentoAccesoRepository;
use App\Repositories\PdoNotificacionRepository;
use App\Repositories\PdoTokenRepository;
use App\Repositories\PdoUsuarioRepository;
use App\Services\AccesoGoogleService;
use App\Services\AuthService;
use App\Services\CuentaService;
use App\Services\LimiteAccesoService;
use App\Support\BaseDatos;
use App\Support\Config;
use App\Support\Contrasena;
use App\Support\Fecha;
use App\Support\TokenGoogle;

if (PHP_SAPI !== 'cli') {
    exit('Solo desde la línea de comandos.');
}

require dirname(__DIR__, 2) . '/bootstrap/app.php';

$base = rtrim($argv[1] ?? 'http://localhost:8080/EcoVolt/api/v1', '/');
$contrasena = 'EcoMbrq#1628';
$fallas = 0;
$total = 0;
$sufijo = bin2hex(random_bytes(3));
$pdo = BaseDatos::conexion();

function llamar(string $metodo, string $ruta, ?array $cuerpo = null, ?string $token = null): array
{
    global $base;
    $curl = curl_init($base . $ruta);
    $encabezados = ['Accept: application/json'];
    if ($cuerpo !== null) {
        $encabezados[] = 'Content-Type: application/json';
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($cuerpo, JSON_UNESCAPED_UNICODE));
    }
    if ($token !== null) {
        $encabezados[] = "Authorization: Bearer {$token}";
    }
    curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $metodo, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $encabezados, CURLOPT_TIMEOUT => 30]);
    $texto = (string) curl_exec($curl);
    $estado = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    return ['estado' => $estado, 'json' => json_decode($texto, true)];
}

function comprobar(string $descripcion, bool $condicion, mixed $detalle = null): void
{
    global $fallas, $total;
    $total++;
    if ($condicion) {
        echo "  OK   {$descripcion}\n";
        return;
    }
    $fallas++;
    echo "  FALLA {$descripcion}\n";
    if ($detalle !== null) {
        echo '        ' . substr(json_encode($detalle, JSON_UNESCAPED_UNICODE), 0, 400) . "\n";
    }
}

/** Ejecuta y devuelve el código del ApiException (o 'OK'). */
function codigoDe(callable $accion): string
{
    try {
        $accion();
        return 'OK';
    } catch (ApiException $e) {
        return $e->codigo;
    }
}

// ------------------------------------------------------------ llaves y tokens de prueba
$b64 = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
// En Windows (XAMPP) OpenSSL necesita su archivo de configuración para generar llaves
$opcionesLlave = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
foreach ([getenv('OPENSSL_CONF') ?: '', dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf'] as $cnf) {
    if ($cnf !== '' && is_file($cnf)) {
        $opcionesLlave['config'] = $cnf;
        break;
    }
}
$privada = openssl_pkey_new($opcionesLlave);
$rsa = openssl_pkey_get_details($privada)['rsa'];
$otraPrivada = openssl_pkey_new($opcionesLlave);
$jwks = ['keys' => [['kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => 'prueba-1', 'n' => $b64($rsa['n']), 'e' => $b64($rsa['e'])]]];
const CLIENTE = 'cliente-web-de-prueba.apps.googleusercontent.com';

$firmar = static function (array $datos, array $cambiosEncabezado = [], $llave = null) use ($b64, $privada): string {
    $encabezado = $cambiosEncabezado + ['alg' => 'RS256', 'kid' => 'prueba-1', 'typ' => 'JWT'];
    $datos += ['iss' => 'https://accounts.google.com', 'aud' => CLIENTE, 'iat' => time(), 'exp' => time() + 3600, 'email_verified' => true];
    $cuerpo = $b64(json_encode($encabezado)) . '.' . $b64(json_encode($datos));
    openssl_sign($cuerpo, $firma, $llave ?? $privada, OPENSSL_ALGO_SHA256);
    return $cuerpo . '.' . $b64($firma);
};

$verificador = new TokenGoogle([CLIENTE], static fn (bool $renovar): array => $jwks);
$usuarios = new PdoUsuarioRepository();
$auth = new AuthService($usuarios, new PdoTokenRepository(), new LimiteAccesoService(new PdoIntentoAccesoRepository()));
$cuentas = new CuentaService($usuarios, new PdoCatalogoAccesoRepository(), new PdoNotificacionRepository());
$google = new AccesoGoogleService($verificador, $usuarios, $auth, $cuentas, CLIENTE);

echo "== Verificación del ID token ==\n";
$valido = $firmar(['sub' => 'sub-a', 'email' => 'Ana@Escuela.edu.mx', 'nonce' => 'n123']);
$datos = $verificador->verificar($valido);
comprobar('Token bien firmado -> sub y correo en minúsculas', $datos['sub'] === 'sub-a' && $datos['email'] === 'ana@escuela.edu.mx', $datos);
comprobar('Con el nonce correcto', codigoDe(fn () => $verificador->verificar($valido, 'n123')) === 'OK');
comprobar('Nonce distinto -> inválido', codigoDe(fn () => $verificador->verificar($valido, 'otro')) === 'GOOGLE_TOKEN_INVALIDO');
comprobar('Firmado con otra llave -> inválido', codigoDe(fn () => $verificador->verificar($firmar(['sub' => 'x', 'email' => 'a@b.mx'], [], $otraPrivada))) === 'GOOGLE_TOKEN_INVALIDO');
$partes = explode('.', $valido);
$alterado = $partes[0] . '.' . $b64(json_encode(['sub' => 'sub-a', 'email' => 'admin.ecovolt@escuela.edu.mx', 'iss' => 'accounts.google.com', 'aud' => CLIENTE, 'exp' => time() + 99, 'iat' => time(), 'email_verified' => true])) . '.' . $partes[2];
comprobar('Datos cambiados después de firmar -> inválido', codigoDe(fn () => $verificador->verificar($alterado)) === 'GOOGLE_TOKEN_INVALIDO');
comprobar('Para otro ID de cliente (aud) -> inválido', codigoDe(fn () => $verificador->verificar($firmar(['sub' => 'x', 'email' => 'a@b.mx', 'aud' => 'otra-app']))) === 'GOOGLE_TOKEN_INVALIDO');
comprobar('Emisor que no es Google -> inválido', codigoDe(fn () => $verificador->verificar($firmar(['sub' => 'x', 'email' => 'a@b.mx', 'iss' => 'https://malo.example']))) === 'GOOGLE_TOKEN_INVALIDO');
comprobar('Vencido -> inválido', codigoDe(fn () => $verificador->verificar($firmar(['sub' => 'x', 'email' => 'a@b.mx', 'exp' => time() - 600]))) === 'GOOGLE_TOKEN_INVALIDO');
comprobar('Llave (kid) desconocida -> inválido', codigoDe(fn () => $verificador->verificar($firmar(['sub' => 'x', 'email' => 'a@b.mx'], ['kid' => 'nada']))) === 'GOOGLE_TOKEN_INVALIDO');
comprobar('Algoritmo "none" -> inválido', codigoDe(fn () => $verificador->verificar($b64('{"alg":"none"}') . '.' . $partes[1] . '.')) === 'GOOGLE_TOKEN_INVALIDO');
comprobar('Basura -> inválido', codigoDe(fn () => $verificador->verificar('no.es.token')) === 'GOOGLE_TOKEN_INVALIDO');
comprobar('Correo sin verificar -> rechazado', codigoDe(fn () => $verificador->verificar($firmar(['sub' => 'x', 'email' => 'a@b.mx', 'email_verified' => false]))) === 'GOOGLE_CORREO_SIN_VERIFICAR');
comprobar('email_verified como texto "true" (así lo manda a veces Google)', codigoDe(fn () => $verificador->verificar($firmar(['sub' => 'x', 'email' => 'a@b.mx', 'email_verified' => 'true']))) === 'OK');

echo "\n== Cuentas de prueba ==\n";
$r = llamar('POST', '/auth/login', ['correo' => 'admin.ecovolt@escuela.edu.mx', 'contrasena' => $contrasena]);
$tokenAdmin = $r['json']['datos']['token'] ?? '';
// El admin ya no crea cuentas: se dan de alta directo, activas y con contraseña
$crear = static function (string $nombre) use ($sufijo, $usuarios): array {
    $correo = "{$nombre}.{$sufijo}@escuela.edu.mx";
    $id = $usuarios->crear(['nombre' => 'Prueba', 'apellido' => 'Google', 'correo' => $correo, 'contrasena' => Contrasena::hash('Propia#2026'),
        'rol' => 'DOCENTE', 'telefono' => '7715550399', 'fkInstitucion' => 1, 'estado' => 'ACTIVO']);
    return [$id, $correo];
};
[$id1, $correo1] = $crear('google1');
[$id2, $correo2] = $crear('google2');
comprobar('Dos cuentas con contraseña', $id1 > 0 && $id2 > 0);

echo "\n== Entrar con Google ==\n";
$s = $google->iniciarSesion($firmar(['sub' => "sub-1-{$sufijo}", 'email' => strtoupper($correo1)]), null, 'web');
comprobar('Mismo correo -> entra con la sesión de siempre', strlen($s['token'] ?? '') === 64 && ($s['usuario']['id'] ?? 0) === $id1, $s);
comprobar('Y queda vinculada', ($s['usuario']['googleCorreo'] ?? null) === $correo1, $s['usuario'] ?? null);
comprobar('Sin pasos pendientes (ni pregunta ni contraseña temporal)', !array_key_exists('debeCambiarContrasena', $s) && !array_key_exists('debeConfigurarPregunta', $s));
$r = llamar('GET', '/auth/yo', null, $s['token']);
comprobar('Su token sirve en la API', $r['estado'] === 200 && ($r['json']['datos']['usuario']['id'] ?? 0) === $id1, $r);
$s = $google->iniciarSesion($firmar(['sub' => "sub-1-{$sufijo}", 'email' => "cambio.{$sufijo}@gmail.com"]), null, 'movil');
comprobar('Ya vinculada, se encuentra por Google aunque cambie el correo', ($s['usuario']['id'] ?? 0) === $id1);
comprobar('Desde el escritorio un docente no entra',
    codigoDe(fn () => $google->iniciarSesion($firmar(['sub' => "sub-1-{$sufijo}", 'email' => $correo1]), null, 'escritorio')) === 'APLICACION_NO_PERMITIDA');
comprobar('Correo sin cuenta -> no la crea al entrar',
    codigoDe(fn () => $google->iniciarSesion($firmar(['sub' => "sub-x-{$sufijo}", 'email' => "nadie.{$sufijo}@gmail.com"]), null, 'web')) === 'CUENTA_GOOGLE_NO_ENCONTRADA');
comprobar('Su correo, pero otra cuenta de Google -> rechazado',
    codigoDe(fn () => $google->iniciarSesion($firmar(['sub' => "sub-otro-{$sufijo}", 'email' => $correo1]), null, 'web')) === 'GOOGLE_OTRA_CUENTA');

llamar('PUT', "/usuarios/{$id2}/estado", ['estado' => 'INACTIVO'], $tokenAdmin);
comprobar('Cuenta desactivada no entra',
    codigoDe(fn () => $google->iniciarSesion($firmar(['sub' => "sub-2-{$sufijo}", 'email' => $correo2]), null, 'web')) === 'CUENTA_DESACTIVADA');
comprobar('...y no se vincula', $usuarios->buscarPorId($id2)?->googleSub === null);
llamar('PUT', "/usuarios/{$id2}/estado", ['estado' => 'ACTIVO'], $tokenAdmin);

echo "\n== Vincular otro correo de Google desde el perfil ==\n";
$cuenta2 = $usuarios->buscarPorId($id2);
$personal = "personal.{$sufijo}@gmail.com";
$u = $google->vincular($cuenta2, $firmar(['sub' => "sub-2-{$sufijo}", 'email' => $personal]), null);
comprobar('Vincula un Gmail distinto al correo de la cuenta', $u->googleCorreo === $personal);
$s = $google->iniciarSesion($firmar(['sub' => "sub-2-{$sufijo}", 'email' => $personal]), null, 'web');
comprobar('Ya entra con ese Gmail', ($s['usuario']['id'] ?? 0) === $id2);
comprobar('Ese Google no se puede vincular a otra cuenta',
    codigoDe(fn () => $google->vincular($usuarios->buscarPorId($id1), $firmar(['sub' => "sub-2-{$sufijo}", 'email' => $personal]), null)) === 'GOOGLE_YA_VINCULADA');

echo "\n== Por HTTP ==\n";
$r = llamar('GET', '/auth/google/configuracion');
$habilitado = Config::texto('GOOGLE_CLIENTE_WEB', '') !== '';
comprobar('Configuración pública', $r['estado'] === 200 && ($r['json']['datos']['habilitado'] ?? null) === $habilitado, $r);
if (!$habilitado) {
    $r = llamar('POST', '/auth/google', ['idToken' => $firmar(['sub' => 'x', 'email' => $correo1]), 'cliente' => 'web']);
    comprobar('Sin IDs de cliente -> 503 GOOGLE_NO_CONFIGURADO', $r['estado'] === 503 && ($r['json']['error']['codigo'] ?? '') === 'GOOGLE_NO_CONFIGURADO', $r);
}
$r = llamar('POST', '/auth/google', ['cliente' => 'web']);
comprobar('Sin comprobante -> 422', $r['estado'] === 422 && isset($r['json']['error']['campos']['idToken']), $r);
$r = llamar('DELETE', '/auth/google/vincular', null, $s['token']);
comprobar('Desvincula su cuenta de Google', $r['estado'] === 200
    && array_key_exists('googleCorreo', $r['json']['datos']['usuario'] ?? []) && $r['json']['datos']['usuario']['googleCorreo'] === null, $r);
comprobar('Ya no entra con ese Gmail',
    codigoDe(fn () => $google->iniciarSesion($firmar(['sub' => "sub-2-{$sufijo}", 'email' => $personal]), null, 'web')) === 'CUENTA_GOOGLE_NO_ENCONTRADA');
$r = llamar('POST', '/auth/login', ['correo' => $correo2, 'contrasena' => 'Propia#2026']);
comprobar('Sigue entrando con su contraseña', $r['estado'] === 200, $r);

echo "\n== Crear cuenta con Google (sin contraseña) ==\n";
$codigoGrupo = (string) $pdo->query("SELECT codigo_acceso FROM grupos WHERE nombre = '1° A' AND activo = TRUE ORDER BY pkGrupo LIMIT 1")->fetchColumn();
$gmailAlumno = "alumno.{$sufijo}@gmail.com";
// Google da nombre y apellido (migración 015): se usan esos aunque el formulario mande otros
$tokenAlumno = $firmar(['sub' => "sub-al-{$sufijo}", 'email' => $gmailAlumno, 'nonce' => 'n-al', 'given_name' => 'Luisa', 'family_name' => 'Gómez Google']);
$datosAlumno = ['nombre' => 'Luis', 'apellido' => 'Google', 'telefono' => '7715550311', 'codigoGrupo' => $codigoGrupo];
comprobar('El nonce también se revisa al registrarse',
    codigoDe(fn () => $google->registrarAlumno($tokenAlumno, 'otro', 'movil', $datosAlumno)) === 'GOOGLE_TOKEN_INVALIDO');
comprobar('Código de grupo inválido -> no se crea',
    codigoDe(fn () => $google->registrarAlumno($tokenAlumno, 'n-al', 'movil', ['codigoGrupo' => 'ZZZZZZ'] + $datosAlumno)) === 'VALIDACION');
$s = $google->registrarAlumno($tokenAlumno, 'n-al', 'movil', $datosAlumno);
$idAlumno = (int) ($s['usuario']['id'] ?? 0);
comprobar('Alumno registrado con Google: activo, en su grupo y con sesión', strlen($s['token'] ?? '') === 64
    && ($s['usuario']['estado'] ?? '') === 'ACTIVO' && ($s['grupo']['nombre'] ?? '') === '1° A', $s);
comprobar('Su correo es el de Google y no tiene contraseña', ($s['usuario']['correo'] ?? '') === $gmailAlumno
    && ($s['usuario']['googleCorreo'] ?? '') === $gmailAlumno && ($s['usuario']['tieneContrasena'] ?? null) === false, $s['usuario'] ?? null);
comprobar('En la base la contraseña queda vacía (NULL)',
    $pdo->query("SELECT contrasena IS NULL FROM usuarios WHERE pkUsuario = {$idAlumno}")->fetchColumn() == 1);
comprobar('Registrarse otra vez -> ya tiene cuenta',
    codigoDe(fn () => $google->registrarAlumno($tokenAlumno, 'n-al', 'movil', $datosAlumno)) === 'CUENTA_EXISTENTE');
$s = $google->iniciarSesion($firmar(['sub' => "sub-al-{$sufijo}", 'email' => $gmailAlumno]), null, 'movil');
comprobar('Después entra con Google', ($s['usuario']['id'] ?? 0) === $idAlumno);
$tokenSesionAlumno = $s['token'];

echo "
== Nombre tomado de Google (migración 015) ==
";
comprobar('Nombre y apellido son los de Google, no los del formulario', ($s['usuario']['nombre'] ?? '') === 'Luisa'
    && ($s['usuario']['apellido'] ?? '') === 'Gómez Google' && ($s['usuario']['nombreDeGoogle'] ?? null) === true, $s['usuario'] ?? null);
$r = llamar('PUT', '/perfil', ['nombre' => 'Otro', 'apellido' => 'Nombre', 'telefono' => '7715550399'], $tokenSesionAlumno);
comprobar('Editar el perfil no cambia el nombre de Google, pero sí el teléfono', $r['estado'] === 200
    && ($r['json']['datos']['usuario']['nombre'] ?? '') === 'Luisa' && ($r['json']['datos']['usuario']['apellido'] ?? '') === 'Gómez Google'
    && ($r['json']['datos']['usuario']['telefono'] ?? '') === '7715550399', $r);
$r = llamar('PUT', '/perfil', ['telefono' => '7715550311'], $tokenSesionAlumno);
comprobar('Sin nombre ni apellido también se guarda (no se piden)', $r['estado'] === 200
    && ($r['json']['datos']['usuario']['nombre'] ?? '') === 'Luisa', $r);

$r = llamar('POST', '/auth/login', ['correo' => $gmailAlumno, 'contrasena' => 'Cualquiera#1']);
comprobar('Con correo y contraseña -> "esta cuenta entra con Google"', $r['estado'] === 401
    && ($r['json']['error']['codigo'] ?? '') === 'CUENTA_CON_GOOGLE' && str_contains($r['json']['error']['mensaje'] ?? '', '¿Olvidaste tu contraseña?'), $r);
$r = llamar('POST', '/auth/cambiar-contrasena', ['contrasenaActual' => '', 'contrasenaNueva' => 'Nueva#2026', 'confirmacion' => 'Nueva#2026'], $tokenSesionAlumno);
comprobar('No cambia una contraseña que no tiene -> 409 SIN_CONTRASENA', $r['estado'] === 409
    && ($r['json']['error']['codigo'] ?? '') === 'SIN_CONTRASENA', $r);
$r = llamar('DELETE', '/auth/google/vincular', null, $tokenSesionAlumno);
comprobar('No desvincula Google si es su única forma de entrar -> 409', $r['estado'] === 409
    && ($r['json']['error']['codigo'] ?? '') === 'GOOGLE_UNICO_ACCESO', $r);

// Crea su contraseña con un código por correo (se pone un código conocido, como en la fase 9)
$pdo->prepare('INSERT INTO recuperaciones_contrasena (correo, codigo_hash, fecha_expiracion, usado, intentos) VALUES (?, ?, ?, FALSE, 0)')
    ->execute([$gmailAlumno, Contrasena::hash('654321'), Fecha::enMinutosBd(15)]);
$r = llamar('POST', '/auth/codigo-recuperacion/restablecer', ['correo' => $gmailAlumno, 'codigo' => '654321', 'contrasenaNueva' => 'Alumno#2026', 'confirmacion' => 'Alumno#2026']);
comprobar('Crea su contraseña con el código', $r['estado'] === 200, $r);
$r = llamar('POST', '/auth/login', ['correo' => $gmailAlumno, 'contrasena' => 'Alumno#2026', 'cliente' => 'movil']);
comprobar('Desde entonces entra también con contraseña', $r['estado'] === 200
    && ($r['json']['datos']['usuario']['tieneContrasena'] ?? null) === true, $r);
$r = llamar('DELETE', '/auth/google/vincular', null, $r['json']['datos']['token'] ?? '');
comprobar('...y ya puede desvincular Google', $r['estado'] === 200, $r);
comprobar('Al desvincular, el nombre deja de ser de Google', ($r['json']['datos']['usuario']['nombreDeGoogle'] ?? null) === false, $r);
$tokenConContrasena = llamar('POST', '/auth/login', ['correo' => $gmailAlumno, 'contrasena' => 'Alumno#2026', 'cliente' => 'movil'])['json']['datos']['token'] ?? '';
$r = llamar('PUT', '/perfil', ['nombre' => 'Luisa María', 'apellido' => 'Gómez', 'telefono' => '7715550311'], $tokenConContrasena);
comprobar('...y ya puede editarlo', ($r['json']['datos']['usuario']['nombre'] ?? '') === 'Luisa María', $r);

// Personal: solicitud con Google (web)
$gmailDocente = "docente.{$sufijo}@gmail.com";
$tokenDocente = $firmar(['sub' => "sub-do-{$sufijo}", 'email' => $gmailDocente]);
$datosDocente = ['nombre' => 'Rosa', 'apellido' => 'Google', 'rol' => 'DOCENTE', 'telefono' => '7715550322', 'claveInstitucion' => 'hchap-tul'];
comprobar('Rol administrativo no se solicita',
    codigoDe(fn () => $google->solicitarCuenta($tokenDocente, null, ['rol' => 'ADMINISTRATIVO'] + $datosDocente)) === 'VALIDACION');
$u = $google->solicitarCuenta($tokenDocente, null, $datosDocente);
$idDocente = $u->id;
comprobar('Google no dio nombre: se usa el del formulario y sí se puede editar', $u->nombre === 'Rosa' && !$u->nombreDeGoogle);
comprobar('Solicitud con Google -> PENDIENTE, sin contraseña y ya vinculada', $u->estado === 'PENDIENTE'
    && !$u->tieneContrasena() && $u->googleCorreo === $gmailDocente && $u->correo === $gmailDocente);
comprobar('Repetirla -> ya está en revisión',
    codigoDe(fn () => $google->solicitarCuenta($tokenDocente, null, $datosDocente)) === 'SOLICITUD_EN_REVISION');
comprobar('Pendiente, no entra con Google',
    codigoDe(fn () => $google->iniciarSesion($tokenDocente, null, 'web')) === 'SOLICITUD_EN_REVISION');
comprobar('Correo que ya tiene cuenta -> la usa en vez de crear otra',
    codigoDe(fn () => $google->solicitarCuenta($firmar(['sub' => "sub-nuevo-{$sufijo}", 'email' => $correo1]), null, $datosDocente)) === 'CUENTA_EXISTENTE');
$r = llamar('POST', "/usuarios/{$idDocente}/aceptar", null, $tokenAdmin);
comprobar('El admin la acepta', $r['estado'] === 200, $r);
$s = $google->iniciarSesion($tokenDocente, null, 'web');
comprobar('Aceptada, entra con Google', ($s['usuario']['id'] ?? 0) === $idDocente && ($s['usuario']['rol'] ?? '') === 'DOCENTE');
$r = llamar('POST', '/cuentas/google/solicitudes', ['nombre' => 'Sin', 'apellido' => 'Token', 'rol' => 'DOCENTE', 'telefono' => '7715550333', 'claveInstitucion' => 'HCHAP-TUL']);
comprobar('Por HTTP: solicitud sin comprobante -> 422', $r['estado'] === 422 && isset($r['json']['error']['campos']['idToken']), $r);
$r = llamar('POST', '/cuentas/google/alumnos', ['idToken' => str_repeat('x', 40), 'nombre' => 'A', 'apellido' => 'B', 'telefono' => '7715550344', 'codigoGrupo' => 'ABCD']);
comprobar('Por HTTP: alumno con comprobante falso -> rechazado', in_array($r['estado'], [401, 503], true), $r);

echo "\nBorrando las cuentas de prueba...\n";
$pdo->exec("DELETE FROM alumno_grupo WHERE fkAlumno = {$idAlumno}");
$pdo->prepare('DELETE FROM recuperaciones_contrasena WHERE correo = ?')->execute([$gmailAlumno]);
$pdo->exec("DELETE FROM notificaciones WHERE clave_unica LIKE 'solicitud:{$idDocente}:%'");
foreach ([$id1, $id2, $idAlumno, $idDocente] as $id) {
    $pdo->exec("DELETE FROM notificaciones WHERE fkUsuario = {$id}");
    $pdo->exec("DELETE FROM usuarios WHERE pkUsuario = {$id}");
}
$pdo->prepare('DELETE FROM intentos_acceso WHERE correo LIKE ?')->execute(["%.{$sufijo}@%"]);

echo "\n" . ($fallas === 0 ? "Todo bien: {$total} comprobaciones." : "{$fallas} de {$total} comprobaciones fallaron.") . "\n";
exit($fallas === 0 ? 0 : 1);
