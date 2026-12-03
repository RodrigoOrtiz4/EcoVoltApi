<?php

declare(strict_types=1);

/**
 * Prueba de humo de la fase 8: estadísticas de los reportes de desperdicio y fallas
 * (GET /reportes/estadisticas). Solo lee: no cambia la base.
 *
 * Uso:  C:\xampp\php\php.exe api\tests\Feature\humo_fase8.php [URL_BASE]
 */

if (PHP_SAPI !== 'cli') {
    exit('Solo desde la línea de comandos.');
}

require dirname(__DIR__, 2) . '/bootstrap/app.php';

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

function campos(array $r): array
{
    return $r['json']['error']['campos'] ?? [];
}

function datos(array $r): mixed
{
    return $r['json']['datos'] ?? null;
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

$pdo = \App\Support\BaseDatos::conexion();
$admin = entrar('admin.ecovolt@escuela.edu.mx');
$docente = entrar('docente.demo@escuela.edu.mx');
$operativo = entrar('operativo.demo@escuela.edu.mx');
$hoy = (new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City')))->format('Y-m-d');
$suma = static fn (array $lista, string $campo): int => array_sum(array_column($lista, $campo));

echo "Permisos\n";
$r = llamar('GET', '/reportes/estadisticas');
comprobar('Sin sesión -> 401', $r['estado'] === 401, $r);
$r = llamar('GET', '/reportes/estadisticas', null, $docente);
comprobar('Docente -> 403', $r['estado'] === 403, $r);
$r = llamar('GET', '/reportes/estadisticas', null, $operativo);
comprobar('Operativo -> 200', $r['estado'] === 200, $r);

echo "Todos los reportes (sin periodo)\n";
$r = llamar('GET', '/reportes/estadisticas', null, $admin);
$e = $r['json']['datos'] ?? [];
$t = $e['totales'] ?? [];
$lista = llamar('GET', '/reportes?porPagina=1', null, $admin);
$resumen = llamar('GET', '/reportes/resumen', null, $admin)['json']['datos'] ?? [];
comprobar('200 y periodo null', $r['estado'] === 200 && array_key_exists('periodo', $e) && $e['periodo'] === null, $r);
comprobar('Total igual al de la lista de reportes', ($t['reportes'] ?? -1) === ($lista['json']['datos']['total'] ?? -2), $r);
comprobar('Por estatus igual a /reportes/resumen', ($t['porEstatus'] ?? null) === $resumen, $r);
comprobar('Estatus y tipos suman el total', array_sum($t['porEstatus'] ?? []) === $t['reportes'] && array_sum($t['porTipo'] ?? []) === $t['reportes'], $r);
comprobar('Pendientes = recibidos + en atención', $t['pendientes'] === $t['porEstatus']['recibido'] + $t['porEstatus']['en_atencion'], $r);
$validos = $t['reportes'] - $t['porEstatus']['descartado'];
comprobar('Tasa de resolución = resueltos / no descartados', $t['tasaResolucion'] === ($validos > 0 ? round($t['porEstatus']['resuelto'] * 100 / $validos, 1) : null), $r);
comprobar('Las áreas suman el total', $suma($e['porArea'], 'reportes') === $t['reportes'], $r);
$areas = array_column($e['porArea'], 'reportes');
$ordenadas = $areas;
rsort($ordenadas);
comprobar('Áreas de mayor a menor', $areas === $ordenadas, $r);
comprobar('Tendencia suma el total', $suma($e['tendencia']['puntos'], 'desperdicio') + $suma($e['tendencia']['puntos'], 'falla') === $t['reportes'], $r);
$pend = $e['pendientesAntiguos'];
$fechas = array_column($pend, 'recibidoEn');
$enOrden = $fechas;
sort($enOrden);
$atrasados = (int) $pdo->query("SELECT COUNT(*) FROM reportes WHERE fkInstitucion = 1 AND estatus IN ('recibido', 'en_atencion')
    AND recibido_en <= UTC_TIMESTAMP() - INTERVAL 3 DAY")->fetchColumn();
comprobar('Pendientes atrasados: 3 días o más, máximo 5, abiertos y del más antiguo al más reciente', count($pend) === min(5, $atrasados)
    && array_filter($pend, static fn (array $p): bool => $p['diasEsperando'] < 3) === []
    && array_diff(array_column($pend, 'estatus'), ['recibido', 'en_atencion']) === [] && $fechas === $enOrden, $r);
$m = $e['tiempos']['resolucion'];
comprobar('Tiempo de resolución: uno por reporte resuelto', $m['reportes'] === $t['porEstatus']['resuelto']
    && ($m['reportes'] === 0 ? $m['medianaHoras'] === null : $m['medianaHoras'] >= 0), $r);
comprobar('Quién atiende: resueltos suman los reportes resueltos', $suma($e['atencion'], 'resueltos') === $t['porEstatus']['resuelto'], $r);

echo "Periodos\n";
$r = llamar('GET', '/reportes/estadisticas?desde=2026-08-01&hasta=' . $hoy, null, $admin);
$e = $r['json']['datos'] ?? [];
comprobar('Ciclo escolar -> 200 con su periodo', $r['estado'] === 200 && ($e['periodo']['desde'] ?? '') === '2026-08-01' && ($e['periodo']['hasta'] ?? '') === $hoy, $r);
comprobar('Hasta 120 días: por semana, cada una empieza en lunes', $e['periodo']['dias'] > 120 || ($e['tendencia']['unidad'] === 'semana'
    && array_filter($e['tendencia']['puntos'], static fn (array $p): bool => date('N', strtotime($p['inicio'])) !== '1') === []), $r);
$r = llamar('GET', '/reportes/estadisticas?desde=2025-08-01&hasta=' . $hoy, null, $admin);
comprobar('Más de 120 días: por mes', ($r['json']['datos']['tendencia']['unidad'] ?? '') === 'mes', $r);
$r = llamar('GET', '/reportes/estadisticas?desde=2020-01-01&hasta=2020-01-31', null, $admin);
$e = $r['json']['datos'] ?? [];
comprobar('Periodo sin reportes: ceros, sin tasa ni tiempos', $r['estado'] === 200 && $e['totales']['reportes'] === 0 && $e['totales']['tasaResolucion'] === null
    && $e['tiempos']['primeraRespuesta']['medianaHoras'] === null && $e['pendientesAntiguos'] === [] && count($e['tendencia']['puntos']) === 5, $r);
$r = llamar('GET', '/reportes/estadisticas?desde=2026-11-20&hasta=2026-11-01', null, $admin);
comprobar('Inicio después del fin -> 422 en "desde"', $r['estado'] === 422 && isset($r['json']['error']['campos']['desde']), $r);
$r = llamar('GET', '/reportes/estadisticas?desde=2026-11-01&hasta=2999-01-01', null, $admin);
comprobar('Fin en el futuro -> 422 en "hasta"', $r['estado'] === 422 && isset($r['json']['error']['campos']['hasta']), $r);
$r = llamar('GET', '/reportes/estadisticas?desde=ayer&hasta=' . $hoy, null, $admin);
comprobar('Fecha con otro formato -> 422', $r['estado'] === 422 && codigo($r) === 'VALIDACION', $r);

foreach ([$admin, $docente, $operativo] as $token) {
    llamar('POST', '/auth/logout', null, $token);
}

echo "\n" . ($fallas === 0 ? "Todo bien: {$total} comprobaciones." : "{$fallas} de {$total} comprobaciones fallaron.") . "\n";
exit($fallas === 0 ? 0 : 1);
