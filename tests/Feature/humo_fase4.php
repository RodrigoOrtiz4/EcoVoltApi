<?php

declare(strict_types=1);

/**
 * Prueba de humo de la fase 4 (lecturas semanales, consumos, alertas, umbrales y avisos).
 *
 * Uso:  C:\xampp\php\php.exe api\tests\Feature\humo_fase4.php [URL_BASE]
 *
 * Parte de los datos de demostración (database/seeders/demo_medidor.php): los carga al empezar
 * y los vuelve a cargar al terminar, así que deja la base como estaba.
 */

if (PHP_SAPI !== 'cli') {
    exit('Solo desde la línea de comandos.');
}

$base = rtrim($argv[1] ?? 'http://localhost:8080/EcoVolt/api/v1', '/');
require dirname(__DIR__, 2) . '/bootstrap/app.php';

$contrasena = 'EcoMbrq#1628'; // cuentas de prueba de database/README.md
$demo = dirname(__DIR__, 3) . '/database/seeders/demo_medidor.php';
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

function entrar(string $correo): string
{
    global $contrasena;
    $r = llamar('POST', '/auth/login', ['correo' => $correo, 'contrasena' => $contrasena]);
    if (!isset($r['json']['datos']['token'])) {
        fwrite(STDERR, "No se pudo iniciar sesión con {$correo}.\n");
        exit(1);
    }
    return $r['json']['datos']['token'];
}

function uuid(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

function haceMinutos(int $minutos): string
{
    return (new DateTimeImmutable("-{$minutos} minutes"))->format(DATE_ATOM);
}

echo "Cargando datos de demostración...\n";
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($demo), $salida);

$admin = entrar('admin.ecovolt@escuela.edu.mx');
$lector = entrar('lectura.demo@escuela.edu.mx');
$operativo = entrar('operativo.demo@escuela.edu.mx');

echo "\n== Permisos ==\n";
$r = llamar('GET', '/lecturas-medidor');
comprobar('Sin token -> 401', $r['estado'] === 401, $r);
$r = llamar('GET', '/alertas', null, $operativo);
comprobar('Operativo no ve alertas -> 403', $r['estado'] === 403, $r);
$r = llamar('GET', '/alertas', null, $lector);
comprobar('Responsable de lectura no ve alertas -> 403', $r['estado'] === 403, $r);
$r = llamar('POST', '/lecturas-medidor', [], $operativo);
comprobar('Operativo no registra lecturas -> 403', $r['estado'] === 403, $r);

echo "\n== Registrar lecturas ==\n";
$ultima = llamar('GET', '/lecturas-medidor/ultima', null, $lector);
comprobar('GET /lecturas-medidor/ultima', $ultima['estado'] === 200 && ($ultima['json']['datos']['ultima']['tipo'] ?? '') === 'inicio', $ultima);
$valorInicio = (float) ($ultima['json']['datos']['ultima']['valorKwh'] ?? 0);

$r = llamar('POST', '/lecturas-medidor', ['tipo' => 'semanal', 'valorKwh' => -3, 'metodo' => 'x', 'capturadaEn' => 'ayer'], $lector);
$campos = $r['json']['error']['campos'] ?? [];
comprobar('Datos inválidos -> 422 con cada campo', $r['estado'] === 422 && isset($campos['uuidCliente'], $campos['tipo'], $campos['valorKwh'], $campos['metodo'], $campos['capturadaEn']), $r);

$r = llamar('POST', '/lecturas-medidor', ['uuidCliente' => uuid(), 'tipo' => 'cierre', 'valorKwh' => $valorInicio + 500, 'metodo' => 'manual',
    'capturadaEn' => (new DateTimeImmutable('+2 hours'))->format(DATE_ATOM)], $lector);
comprobar('Fecha en el futuro -> 422', $r['estado'] === 422 && isset($r['json']['error']['campos']['capturadaEn']), $r);

$pendientes = llamar('GET', '/recordatorios/pendientes', null, $lector)['json']['datos'] ?? [];
$cierreVencido = ($pendientes['cierre']['estado'] ?? '') === 'vencida';
if ($cierreVencido) {
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/artisan') . ' lecturas:recordar' . ' > ' . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'));
    $r = llamar('GET', '/notificaciones?limite=50', null, $lector);
    comprobar('La tarea avisa al responsable que falta el cierre', in_array('lectura_faltante', array_column($r['json']['datos']['elementos'] ?? [], 'tipo'), true), $r);
}

// La última es de inicio: no se acepta otra de inicio mientras siga abierto el plazo del cierre (28/11).
// Se manda una hora después de ese inicio (antes del viernes 20:00 de su semana).
$unaHoraDespues = (new DateTimeImmutable((string) ($ultima['json']['datos']['ultima']['capturadaEn'] ?? 'now')))->modify('+1 hour')->format(DATE_ATOM);
$r = llamar('POST', '/lecturas-medidor', ['uuidCliente' => uuid(), 'tipo' => 'inicio', 'valorKwh' => $valorInicio + 100, 'metodo' => 'manual',
    'capturadaEn' => $unaHoraDespues, 'confirmada' => true], $lector);
comprobar('Inicio después de inicio -> 409 CIERRE_PENDIENTE', $r['estado'] === 409 && codigo($r) === 'CIERRE_PENDIENTE', $r);

$uuidCierre = uuid();
$cierre = ['uuidCliente' => $uuidCierre, 'tipo' => 'cierre', 'valorKwh' => $valorInicio + 519, 'metodo' => 'ocr', 'capturadaEn' => haceMinutos(60)];
$r = llamar('POST', '/lecturas-medidor', $cierre, $lector);
$consumos = $r['json']['datos']['consumos'] ?? [];
comprobar('Cierre válido -> 201 y calcula el consumo de la semana (519 kWh)',
    $r['estado'] === 201 && count($consumos) === 1 && $consumos[0]['tipo'] === 'semana' && abs($consumos[0]['consumoKwh'] - 519) < 0.01, $r);
comprobar('La semana normal no genera alerta', ($r['json']['datos']['alertas'] ?? null) === [], $r);
if ($cierreVencido) {
    $r = llamar('GET', '/notificaciones?limite=50', null, $lector);
    comprobar('Al llegar el cierre, el aviso de faltante desaparece', !in_array('lectura_faltante', array_column($r['json']['datos']['elementos'] ?? [], 'tipo'), true), $r);
}

$r = llamar('POST', '/lecturas-medidor', $cierre, $lector);
comprobar('Mismo uuid_cliente -> 200 sin duplicar', $r['estado'] === 200 && ($r['json']['datos']['duplicada'] ?? false) === true, $r);

$png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
$atipica = ['uuidCliente' => uuid(), 'tipo' => 'inicio', 'valorKwh' => $valorInicio, 'metodo' => 'manual', 'capturadaEn' => haceMinutos(30), 'fotoBase64' => $png];
$r = llamar('POST', '/lecturas-medidor', $atipica, $lector);
comprobar('Lectura menor a la anterior -> 409 LECTURA_ATIPICA', $r['estado'] === 409 && codigo($r) === 'LECTURA_ATIPICA', $r);
$r = llamar('POST', '/lecturas-medidor', $atipica + ['confirmada' => true], $lector);
$idAtipica = (int) ($r['json']['datos']['lectura']['id'] ?? 0);
comprobar('Con confirmación explícita se guarda como atípica', $r['estado'] === 201 && ($r['json']['datos']['lectura']['esAtipica'] ?? false) === true, $r);
comprobar('Un consumo negativo no se calcula', ($r['json']['datos']['consumos'] ?? null) === [], $r);

$r = llamar('GET', "/lecturas-medidor/{$idAtipica}/foto", null, $admin);
comprobar('GET foto -> imagen PNG', $r['estado'] === 200 && str_starts_with($r['tipo'], 'image/png'), $r);
$r = llamar('GET', '/lecturas-medidor/999999/foto', null, $admin);
comprobar('Foto inexistente -> 404', $r['estado'] === 404, $r);

$base64Grande = base64_encode("\x89PNG\r\n\x1a\n" . random_bytes(210 * 1024));
$r = llamar('POST', '/lecturas-medidor', ['uuidCliente' => uuid(), 'tipo' => 'cierre', 'valorKwh' => $valorInicio + 520, 'metodo' => 'ocr',
    'capturadaEn' => haceMinutos(10), 'fotoBase64' => $base64Grande, 'confirmada' => true], $lector);
comprobar('Foto de más de 200 KB -> 422', $r['estado'] === 422 && isset($r['json']['error']['campos']['fotoBase64']), $r);
$r = llamar('POST', '/lecturas-medidor', ['uuidCliente' => uuid(), 'tipo' => 'cierre', 'valorKwh' => $valorInicio + 520, 'metodo' => 'ocr',
    'capturadaEn' => haceMinutos(10), 'fotoBase64' => base64_encode('esto no es una imagen'), 'confirmada' => true], $lector);
comprobar('Archivo que no es imagen -> 422', $r['estado'] === 422 && isset($r['json']['error']['campos']['fotoBase64']), $r);

echo "\n== Sincronizar ==\n";
$r = llamar('POST', '/lecturas-medidor/sincronizar', ['lecturas' => [$cierre, ['uuidCliente' => 'malo']]], $lector);
$res = $r['json']['datos']['resultados'] ?? [];
comprobar('Lote: el repetido no se duplica y el inválido reporta su error',
    $r['estado'] === 200 && count($res) === 2 && ($res[0]['duplicada'] ?? $res[1]['duplicada'] ?? null) !== null
    && count(array_filter($res, static fn ($x): bool => $x['ok'] === false && ($x['error']['codigo'] ?? '') === 'VALIDACION')) === 1, $r);
$r = llamar('POST', '/lecturas-medidor/sincronizar', ['lecturas' => []], $lector);
comprobar('Lote vacío -> 422', $r['estado'] === 422, $r);

echo "\n== Consultas ==\n";
$r = llamar('GET', '/lecturas-medidor?tipo=cierre&porPagina=5', null, $admin);
comprobar('Lista filtrada por tipo y paginada', $r['estado'] === 200 && count($r['json']['datos']['elementos']) === 5
    && array_unique(array_column($r['json']['datos']['elementos'], 'tipo')) === ['cierre'], $r);
$r = llamar('GET', '/lecturas-medidor?atipica=1', null, $admin);
comprobar('Filtro de atípicas', $r['estado'] === 200 && $r['json']['datos']['total'] >= 2
    && !in_array(false, array_column($r['json']['datos']['elementos'], 'esAtipica'), true), $r);
$r = llamar('GET', '/recordatorios/pendientes', null, $lector);
comprobar('Recordatorios: la semana actual ya tiene inicio y cierre', $r['estado'] === 200
    && ($r['json']['datos']['inicio']['estado'] ?? '') === 'hecha' && ($r['json']['datos']['cierre']['estado'] ?? '') === 'hecha', $r);
$r = llamar('GET', '/lecturas-medidor/faltantes', null, $admin);
comprobar('Faltantes: ninguna en las últimas semanas', $r['estado'] === 200 && ($r['json']['datos']['faltantes'] ?? null) === [], $r);
$r = llamar('GET', '/consumos-semanales', null, $admin);
$semanas = $r['json']['datos']['semanas'] ?? [];
comprobar('Consumos semanales: 8 semanas con su promedio', $r['estado'] === 200 && count($semanas) === 8 && $r['json']['datos']['promedioSemanaKwh'] > 0, $r);

echo "\n== Avisos ==\n";
$r = llamar('GET', '/notificaciones?limite=50', null, $admin);
$avisosAlerta = array_filter($r['json']['datos']['elementos'] ?? [], static fn ($n): bool => $n['tipo'] === 'alerta_consumo' && !$n['leida']);
comprobar('El administrador recibió un aviso por cada alerta', $r['estado'] === 200 && count($avisosAlerta) === 2, $r);
$id = (int) ($r['json']['datos']['elementos'][0]['id'] ?? 0);
$r = llamar('PUT', "/notificaciones/{$id}/leida", null, $lector);
comprobar('No puede marcar avisos de otra persona -> 404', $r['estado'] === 404, $r);

$sufijo = bin2hex(random_bytes(3));
$r = llamar('POST', '/cuentas/solicitudes', [
    'nombre' => 'Prueba', 'apellido' => 'Avisos', 'correo' => "avisos.{$sufijo}@escuela.edu.mx", 'contrasena' => 'Docente#2026', 'confirmacion' => 'Docente#2026',
    'rol' => 'DOCENTE', 'claveInstitucion' => 'HCHAP-TUL',
    'telefono' => '7751234567',
]);
$idSolicitud = (int) ($r['json']['datos']['usuario']['id'] ?? 0);
$tieneAviso = static function () use ($admin, $idSolicitud): bool {
    foreach (llamar('GET', '/notificaciones?limite=50', null, $admin)['json']['datos']['elementos'] ?? [] as $n) {
        if ($n['tipo'] === 'solicitud_cuenta' && str_contains($n['mensaje'], 'Prueba Avisos')) {
            return true;
        }
    }
    return false;
};
comprobar('Una solicitud nueva avisa al administrador', $r['estado'] === 201 && $tieneAviso(), $r);
$r = llamar('POST', "/usuarios/{$idSolicitud}/rechazar", null, $admin);
comprobar('Al responder la solicitud, su aviso desaparece', $r['estado'] === 200 && !$tieneAviso(), $r);
// La cuenta de prueba no se queda en la base (antes se acumulaba una "Prueba Avisos" por corrida)
if ($idSolicitud > 0) {
    $bd = App\Support\BaseDatos::conexion();
    $bd->exec("DELETE FROM notificaciones WHERE clave_unica LIKE 'solicitud:{$idSolicitud}:%'");
    $bd->exec("DELETE FROM usuarios WHERE pkUsuario = {$idSolicitud}");
}

echo "\n== Alertas ==\n";
$r = llamar('GET', '/alertas', null, $admin);
$lista = $r['json']['datos']['elementos'] ?? [];
comprobar('Hay una alerta fantasma y una excesiva', $r['estado'] === 200
    && array_count_values(array_column($lista, 'tipo')) == ['fantasma' => 1, 'excesivo' => 1], $r);
$idAlerta = (int) ($lista[0]['id'] ?? 0);
$r = llamar('PUT', "/alertas/{$idAlerta}", ['estado' => 'atendida'], $admin);
comprobar('Solo se puede marcar como vista -> 422', $r['estado'] === 422, $r);
$noLeidasAntes = llamar('GET', '/notificaciones', null, $admin)['json']['datos']['noLeidas'] ?? 0;
$r = llamar('PUT', "/alertas/{$idAlerta}", ['estado' => 'vista'], $admin);
comprobar('Marcar alerta como vista', $r['estado'] === 200 && ($r['json']['datos']['alerta']['estado'] ?? '') === 'vista'
    && ($r['json']['datos']['alerta']['vistaPor'] ?? '') !== '', $r);
$noLeidasDespues = llamar('GET', '/notificaciones', null, $admin)['json']['datos']['noLeidas'] ?? 0;
comprobar('Su aviso queda leído', $noLeidasDespues === $noLeidasAntes - 1);
$r = llamar('PUT', "/alertas/{$idAlerta}", ['estado' => 'vista'], $admin);
comprobar('Marcarla otra vez no cambia nada -> 200', $r['estado'] === 200, $r);
$r = llamar('GET', '/alertas?estado=nueva', null, $admin);
comprobar('Filtro por estado', $r['estado'] === 200 && $r['json']['datos']['total'] === 1, $r);
$r = llamar('POST', '/alertas/marcar-vistas', null, $admin);
comprobar('Marcar todas como vistas', $r['estado'] === 200 && ($r['json']['datos']['marcadas'] ?? 0) === 1, $r);
$r = llamar('GET', '/alertas/resumen', null, $admin);
comprobar('Ya no quedan alertas nuevas', $r['estado'] === 200 && $r['json']['datos']['nuevas'] === 0 && $r['json']['datos']['total'] === 2, $r);

echo "\n== Umbrales ==\n";
$r = llamar('GET', '/umbrales', null, $admin);
comprobar('GET /umbrales', $r['estado'] === 200 && isset($r['json']['datos']['fantasmaKwh']), $r);
$r = llamar('PUT', '/umbrales', ['fantasmaKwh' => -1, 'excesivoPct' => 0, 'semanasComparacion' => 4, 'semanasMinimas' => 6], $admin);
$campos = $r['json']['error']['campos'] ?? [];
comprobar('Umbrales inválidos -> 422 por campo', $r['estado'] === 422 && isset($campos['fantasmaKwh'], $campos['excesivoPct'], $campos['semanasMinimas']), $r);
$r = llamar('PUT', '/umbrales', ['fantasmaKwh' => 6.5, 'excesivoPct' => 25, 'semanasComparacion' => 8, 'semanasMinimas' => 3], $admin);
comprobar('Guardar umbrales', $r['estado'] === 200 && ($r['json']['datos']['umbrales']['fantasmaKwh'] ?? 0) == 6.5
    && ($r['json']['datos']['umbrales']['actualizadoPor'] ?? null) !== null, $r);
llamar('PUT', '/umbrales', ['fantasmaKwh' => 5, 'excesivoPct' => 30, 'semanasComparacion' => 0, 'semanasMinimas' => 3], $admin);

echo "\nRestaurando datos de demostración...\n";
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($demo));

echo "\n" . ($fallas === 0 ? "Todo bien: {$total} comprobaciones." : "{$fallas} de {$total} comprobaciones fallaron.") . "\n";
exit($fallas === 0 ? 0 : 1);
