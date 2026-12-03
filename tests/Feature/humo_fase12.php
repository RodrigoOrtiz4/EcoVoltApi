<?php

declare(strict_types=1);

/**
 * Prueba de humo de la fase 12: consultar las lecturas semanales por periodo (solo lee, no cambia la base).
 *
 * Uso:  C:\xampp\php\php.exe api\tests\Feature\humo_fase12.php [URL_BASE]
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



/** Lo mismo que calcula la API, pero leído directo de la base, para comparar. */
function totalBd(string $tabla, string $desde, string $hasta): array
{
    $pdo = new PDO('mysql:host=127.0.0.1;port=3307;dbname=ecovolt;charset=utf8mb4', 'root', '');
    $c = $pdo->prepare("SELECT COUNT(*), COALESCE(SUM(consumo_kwh), 0) FROM {$tabla} WHERE fkInstitucion = 1 AND periodo_inicio BETWEEN ? AND ?");
    $c->execute([$desde, $hasta]);
    [$n, $suma] = $c->fetch(PDO::FETCH_NUM);
    return [(int) $n, round((float) $suma, 2)];
}

[$admin] = entrar('admin.ecovolt@escuela.edu.mx');
[$docente] = entrar('docente.demo@escuela.edu.mx');

echo "\nConsumos sin periodo (como antes)\n";
$r = llamar('GET', '/consumos-semanales?semanas=8', null, $admin);
comprobar('200 con semanas, resumen y periodo null', $r['estado'] === 200 && isset($r['json']['datos']['resumen']) && $r['json']['datos']['periodo'] === null, $r);
comprobar('promedioSemanaKwh igual al del resumen', ($r['json']['datos']['promedioSemanaKwh'] ?? 'x') === ($r['json']['datos']['resumen']['promedioSemanaKwh'] ?? 'y'), $r);

echo "\nConsumos de un periodo\n";
$r = llamar('GET', '/consumos-semanales?desde=2026-10-01&hasta=2026-10-31', null, $admin);
$d = $r['json']['datos'] ?? [];
[$nS, $sumaS] = totalBd('consumos_semana', '2026-10-01', '2026-10-31');
[$nF, $sumaF] = totalBd('consumos_fin_semana', '2026-10-01', '2026-10-31');
comprobar('200 y devuelve el periodo pedido', $r['estado'] === 200 && ($d['periodo'] ?? null) === ['desde' => '2026-10-01', 'hasta' => '2026-10-31'], $r);
comprobar("semanas de clases = {$nS} y total = {$sumaS}", ($d['resumen']['semanasClases'] ?? -1) === $nS && abs(($d['resumen']['totalSemanaKwh'] ?? -1) - $sumaS) < 0.01, $r);
comprobar("fines de semana = {$nF} y total = {$sumaF}", ($d['resumen']['finesSemana'] ?? -1) === $nF && abs(($d['resumen']['totalFinSemanaKwh'] ?? -1) - $sumaF) < 0.01, $r);
comprobar('total = clases + fines', abs(($d['resumen']['totalKwh'] ?? -1) - round($sumaS + $sumaF, 2)) < 0.01, $r);
$fuera = array_filter($d['semanas'] ?? [], static fn (array $s): bool => $s['semana'] < '2026-09-28' || $s['semana'] > '2026-10-31');
comprobar('todas las semanas caen en octubre', $fuera === [] && ($d['semanas'] ?? []) !== [], $r);
comprobar('semana mayor >= semana menor', ($d['resumen']['semanaMayor']['kwh'] ?? 0) >= ($d['resumen']['semanaMenor']['kwh'] ?? 1), $r);

$r = llamar('GET', '/consumos-semanales?desde=2020-01-01&hasta=2020-02-01', null, $admin);
comprobar('periodo sin datos: lista vacía y promedios null', $r['estado'] === 200 && $r['json']['datos']['semanas'] === []
    && $r['json']['datos']['resumen']['promedioSemanaKwh'] === null && $r['json']['datos']['resumen']['totalKwh'] == 0, $r);

echo "\nFechas inválidas\n";
foreach ([
    'solo desde'      => ['?desde=2026-10-01', 'hasta'],
    'mal escrita'     => ['?desde=2026-13-01&hasta=2026-10-31', 'desde'],
    'al revés'        => ['?desde=2026-11-01&hasta=2026-10-01', 'hasta'],
    'más de 3 años'   => ['?desde=2020-01-01&hasta=2026-01-01', 'hasta'],
] as $caso => [$consulta, $campo]) {
    $r = llamar('GET', '/consumos-semanales' . $consulta, null, $admin);
    comprobar("{$caso}: 422 con error en {$campo}", $r['estado'] === 422 && isset($r['json']['error']['campos'][$campo]), $r);
    $r = llamar('GET', '/lecturas-medidor' . $consulta, null, $admin);
    comprobar("{$caso} en el historial: 422", $r['estado'] === 422, $r);
}

echo "\nHistorial de lecturas por periodo\n";
$r = llamar('GET', '/lecturas-medidor?desde=2026-10-12&hasta=2026-10-16&porPagina=50', null, $admin);
$fechas = array_map(static fn (array $l): string => substr($l['capturadaEn'], 0, 10), $r['json']['datos']['elementos'] ?? []);
comprobar('200 y solo lecturas del 12 al 16 oct', $r['estado'] === 200 && $fechas !== []
    && array_filter($fechas, static fn (string $f): bool => $f < '2026-10-12' || $f > '2026-10-17') === [], $r);
$todas = llamar('GET', '/lecturas-medidor?porPagina=100', null, $admin);
comprobar('con periodo trae menos que sin periodo', ($r['json']['datos']['total'] ?? 0) < ($todas['json']['datos']['total'] ?? 0), $r);
$r2 = llamar('GET', '/lecturas-medidor?tipo=inicio&desde=2026-10-12&hasta=2026-10-16', null, $admin);
comprobar('se combina con el tipo', array_filter($r2['json']['datos']['elementos'] ?? [], static fn (array $l): bool => $l['tipo'] !== 'inicio') === [], $r2);

echo "\nPermisos\n";
$r = llamar('GET', '/consumos-semanales?desde=2026-10-01&hasta=2026-10-31', null, $docente);
comprobar('el docente no puede consultar consumos (403)', $r['estado'] === 403, $r);

echo "\n{$total} comprobaciones, {$fallas} fallas.\n";
exit($fallas === 0 ? 0 : 1);
