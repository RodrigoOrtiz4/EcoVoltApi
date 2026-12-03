<?php

declare(strict_types=1);

/**
 * Prueba de humo de la fase 5 (reportes de desperdicio y fallas).
 *
 * Uso:  C:\xampp\php\php.exe api\tests\Feature\humo_fase5.php [URL_BASE]
 *
 * Carga los reportes de demostración (database/seeders/demo_reportes.php) al empezar y
 * los vuelve a cargar al terminar, así que deja la base como estaba.
 */

if (PHP_SAPI !== 'cli') {
    exit('Solo desde la línea de comandos.');
}

$base = rtrim($argv[1] ?? 'http://localhost:8080/EcoVolt/api/v1', '/');
$contrasena = 'EcoMbrq#1628'; // cuentas de prueba de database/README.md
$demo = dirname(__DIR__, 2) . '/database/seeders/demo_reportes.php';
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

function uuid(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

echo "Cargando reportes de demostración...\n";
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($demo));

[$admin] = entrar('admin.ecovolt@escuela.edu.mx');
[$operativo, $idOperativo] = entrar('operativo.demo@escuela.edu.mx');
[$docente, $idDocente] = entrar('docente.demo@escuela.edu.mx');
[$lector] = entrar('lectura.demo@escuela.edu.mx');
$png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

echo "\n== Enviar reportes ==\n";
$r = llamar('GET', '/areas', null, $docente);
$areas = $r['json']['datos'] ?? [];
comprobar('Cualquier sesión lee las áreas', $r['estado'] === 200 && count($areas) === 8, $r);
$areaId = (int) ($areas[0]['id'] ?? 0);

$r = llamar('POST', '/reportes', ['areaId' => 999, 'descripcion' => 'corto', 'capturadoEn' => 'hoy'], $docente);
$campos = $r['json']['error']['campos'] ?? [];
comprobar('Datos inválidos -> 422 con cada campo', $r['estado'] === 422
    && isset($campos['uuidCliente'], $campos['areaId'], $campos['tipo'], $campos['descripcion'], $campos['capturadoEn'], $campos['fotoBase64']), $r);

$nuevo = ['uuidCliente' => uuid(), 'areaId' => $areaId, 'tipo' => 'desperdicio', 'descripcion' => '  La luz   del pasillo se queda encendida toda la tarde. ',
    'capturadoEn' => (new DateTimeImmutable('-5 minutes'))->format(DATE_ATOM), 'fotoBase64' => $png];
$r = llamar('POST', '/reportes', $nuevo, $docente);
$reporte = $r['json']['datos']['reporte'] ?? [];
$idNuevo = (int) ($reporte['id'] ?? 0);
comprobar('Reporte válido -> 201 recibido, con foto y descripción limpia', $r['estado'] === 201 && $reporte['estatus'] === 'recibido'
    && $reporte['tieneFoto'] === true && $reporte['descripcion'] === 'La luz del pasillo se queda encendida toda la tarde.', $r);
comprobar('El reporte guarda su tipo (migración 006)', ($reporte['tipo'] ?? null) === 'desperdicio', $r);
comprobar('Quien no gestiona no ve cambios posibles', ($reporte['siguientes'] ?? null) === [], $r);
$r = llamar('POST', '/reportes', $nuevo, $docente);
comprobar('Mismo uuid_cliente -> 200 sin duplicar', $r['estado'] === 200 && ($r['json']['datos']['duplicado'] ?? false) === true, $r);

$r = llamar('GET', '/notificaciones?limite=50', null, $admin);
$avisoNuevo = array_filter($r['json']['datos']['elementos'] ?? [], static fn ($n): bool => $n['enlace'] === "/reportes/{$idNuevo}" && !$n['leida']);
comprobar('El reporte nuevo avisa al Administrativo', count($avisoNuevo) === 1, $r);

echo "\n== Quién ve qué ==\n";
$r = llamar('GET', '/reportes?porPagina=100', null, $docente);
$ids = array_unique(array_column(array_column($r['json']['datos']['elementos'] ?? [], 'reportadoPor'), 'id'));
comprobar('El Docente solo ve sus reportes', $r['estado'] === 200 && $ids === [$idDocente], $r);
$r = llamar('GET', "/reportes/{$idNuevo}", null, $lector);
comprobar('Otro usuario no ve un reporte ajeno -> 404', $r['estado'] === 404, $r);
$r = llamar('GET', "/reportes/{$idNuevo}/foto", null, $lector);
comprobar('Ni su foto -> 404', $r['estado'] === 404, $r);
$r = llamar('GET', "/reportes/{$idNuevo}/foto", null, $docente);
comprobar('Quien reportó sí ve su foto', $r['estado'] === 200 && str_starts_with($r['tipo'], 'image/png'), $r);
$r = llamar('GET', '/reportes?porPagina=100', null, $operativo);
comprobar('El Operativo ve todos (12 de demostración + 1)', $r['estado'] === 200 && $r['json']['datos']['total'] === 13, $r);
$r = llamar('GET', '/reportes?estatus=recibido', null, $operativo);
comprobar('Filtro por estatus', $r['estado'] === 200 && $r['json']['datos']['total'] === 4
    && array_unique(array_column($r['json']['datos']['elementos'], 'estatus')) === ['recibido'], $r);
$r = llamar('GET', '/reportes?tipo=falla', null, $operativo);
comprobar('Filtro por tipo: solo fallas', $r['estado'] === 200
    && array_diff(array_column($r['json']['datos']['elementos'], 'tipo'), ['falla']) === [], $r);
$r = llamar('GET', "/reportes?area={$areaId}", null, $operativo);
comprobar('Filtro por área', $r['estado'] === 200 && $r['json']['datos']['total'] >= 1
    && array_unique(array_column(array_column($r['json']['datos']['elementos'], 'area'), 'id')) === [$areaId], $r);
$r = llamar('GET', '/reportes/resumen', null, $docente);
comprobar('El Docente no ve el resumen -> 403', $r['estado'] === 403, $r);
$r = llamar('GET', '/reportes/resumen', null, $admin);
comprobar('Resumen por estatus', $r['estado'] === 200 && $r['json']['datos']['recibido'] === 4, $r);

echo "\n== Estatus ==\n";
$r = llamar('PUT', "/reportes/{$idNuevo}/estatus", ['estatus' => 'en_atencion'], $docente);
comprobar('El Docente no cambia estatus -> 403', $r['estado'] === 403, $r);
$r = llamar('PUT', "/reportes/{$idNuevo}/estatus", ['estatus' => 'resuelto'], $operativo);
comprobar('Recibido -> Resuelto sin pasar por atención -> 409', $r['estado'] === 409 && codigo($r) === 'ESTATUS_INVALIDO', $r);
$r = llamar('PUT', "/reportes/{$idNuevo}/estatus", ['estatus' => 'en_atencion'], $operativo);
comprobar('Recibido -> En atención (queda a cargo del Operativo)', $r['estado'] === 200
    && $r['json']['datos']['reporte']['estatus'] === 'en_atencion' && ($r['json']['datos']['reporte']['atiende']['id'] ?? 0) === $idOperativo, $r);
$r2 = llamar('GET', '/notificaciones?limite=50', null, $admin);
$avisoNuevo = array_filter($r2['json']['datos']['elementos'] ?? [], static fn ($n): bool => $n['enlace'] === "/reportes/{$idNuevo}" && !$n['leida']);
comprobar('Al tomarlo, su aviso queda leído', count($avisoNuevo) === 0, $r2);
$r = llamar('PUT', "/reportes/{$idNuevo}/estatus", ['estatus' => 'resuelto', 'comentario' => 'Se cambió el sensor de presencia.'], $operativo);
$historial = $r['json']['datos']['reporte']['historial'] ?? [];
comprobar('En atención -> Resuelto con comentario y 3 pasos en el historial', $r['estado'] === 200
    && count($historial) === 3 && end($historial)['comentario'] === 'Se cambió el sensor de presencia.', $r);
$r = llamar('PUT', "/reportes/{$idNuevo}/estatus", ['estatus' => 'en_atencion'], $admin);
comprobar('Un reporte resuelto no se reabre -> 409', $r['estado'] === 409 && str_contains($r['json']['error']['mensaje'] ?? '', 'no se puede reabrir'), $r);
$r = llamar('PUT', "/reportes/{$idNuevo}/estatus", ['estatus' => 'perdido'], $admin);
comprobar('Estatus inexistente -> 422', $r['estado'] === 422, $r);

echo "\n== Sincronizar ==\n";
$r = llamar('POST', '/reportes/sincronizar', ['reportes' => [$nuevo, ['uuidCliente' => uuid(), 'areaId' => $areaId]]], $docente);
$res = $r['json']['datos']['resultados'] ?? [];
comprobar('Lote: el repetido no se duplica y el incompleto reporta su error', $r['estado'] === 200 && count($res) === 2
    && ($res[0]['duplicado'] ?? null) === true && ($res[1]['ok'] ?? true) === false && ($res[1]['error']['codigo'] ?? '') === 'VALIDACION', $r);

echo "\nRestaurando reportes de demostración...\n";
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($demo));

echo "\n" . ($fallas === 0 ? "Todo bien: {$total} comprobaciones." : "{$fallas} de {$total} comprobaciones fallaron.") . "\n";
exit($fallas === 0 ? 0 : 1);
