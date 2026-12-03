<?php

declare(strict_types=1);

/**
 * Prueba de humo de la fase 7 (escritura para la app de escritorio):
 * tipos, áreas, activos, lecturas CFE con diagnóstico y tarifas con bitácora.
 *
 * Uso:  C:\xampp\php\php.exe api\tests\Feature\humo_fase7.php [URL_BASE]
 *
 * Todo lo que crea lo borra al final; los precios de tarifa vuelven a su valor
 * y se quitan de la bitácora los cambios de la prueba. La base queda como estaba.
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

$admin = entrar('admin.ecovolt@escuela.edu.mx');
$operativo = entrar('operativo.demo@escuela.edu.mx');
$docente = entrar('docente.demo@escuela.edu.mx');
$pdo = App\Support\BaseDatos::conexion();
$ultimaBitacora = (int) $pdo->query('SELECT COALESCE(MAX(pkBitacoraPrecioTarifa), 0) FROM bitacora_precios_tarifa')->fetchColumn();
$preciosPdbt = null;
$sufijo = strtoupper(bin2hex(random_bytes(2)));
$tipoId = 0;
$areaId = 0;
$activoId = 0;
$lecturaId = 0;

try {
    echo "== Tipos ==\n";
    $r = llamar('GET', '/tipos', null, $operativo);
    comprobar('El Operativo ve los tipos con cuántos activos usan cada uno', $r['estado'] === 200 && isset(datos($r)[0]['activos']), $r);
    $r = llamar('POST', '/tipos', ['nombre' => "Prueba {$sufijo}"], $operativo);
    comprobar('El Operativo no crea tipos -> 403', $r['estado'] === 403, $r);
    $r = llamar('POST', '/tipos', ['nombre' => "Prueba {$sufijo}"], $admin);
    $tipoId = (int) (datos($r)['tipo']['id'] ?? 0);
    comprobar('El Administrativo crea un tipo -> 201', $r['estado'] === 201 && $tipoId > 0, $r);
    $r = llamar('POST', '/tipos', ['nombre' => "prueba {$sufijo}"], $admin);
    comprobar('Nombre repetido (sin importar mayúsculas) -> 409', $r['estado'] === 409 && codigo($r) === 'TIPO_DUPLICADO', $r);
    $r = llamar('PUT', "/tipos/{$tipoId}", ['nombre' => "Prueba {$sufijo} B"], $admin);
    comprobar('Renombrar el tipo', $r['estado'] === 200 && (datos($r)['tipo']['nombre'] ?? '') === "Prueba {$sufijo} B", $r);

    echo "\n== Áreas ==\n";
    $r = llamar('POST', '/areas', ['nombre' => ''], $admin);
    comprobar('Área sin nombre -> 422', $r['estado'] === 422 && isset(campos($r)['nombre']), $r);
    $r = llamar('POST', '/areas', ['nombre' => "Área {$sufijo}"], $admin);
    $areaId = (int) (datos($r)['area']['id'] ?? 0);
    comprobar('Crear un área -> 201', $r['estado'] === 201 && $areaId > 0, $r);
    $r = llamar('GET', '/areas/detalle', null, $operativo);
    comprobar('Áreas con su número de activos y reportes', $r['estado'] === 200 && in_array($areaId, array_column(datos($r), 'id'), true), $r);
    $r = llamar('GET', '/areas/detalle', null, $docente);
    comprobar('El Docente no ve el detalle de áreas -> 403', $r['estado'] === 403, $r);

    echo "\n== Activos ==\n";
    $activo = ['nombre' => 'Ventilador de prueba', 'tipoId' => $tipoId, 'areaId' => $areaId, 'potencia' => 75.5,
        'cantidad' => 4, 'horas' => 6, 'dias' => 5, 'vida' => 8, 'fecha' => '2022-08-15'];
    $r = llamar('POST', '/activos', ['potencia' => -1, 'horas' => 25, 'dias' => 7.25, 'cantidad' => 1.5, 'fecha' => '2099-01-01', 'tipoId' => 999999] + $activo, $operativo);
    $c = campos($r);
    comprobar('Validación de activo -> 422 con cada campo', $r['estado'] === 422
        && isset($c['potencia'], $c['horas'], $c['dias'], $c['cantidad'], $c['fecha'], $c['tipoId']), $r);
    $r = llamar('POST', '/activos', $activo, $operativo);
    $activoId = (int) (datos($r)['activo']['id'] ?? 0);
    // 75.5 W × 6 h × 5 días × 8.7 semanas × 4 / 1000 = 78.822 → 78.82 kWh por bimestre
    comprobar('El Operativo registra un activo con su consumo esperado (78.82 kWh)', $r['estado'] === 201 && $activoId > 0
        && (datos($r)['activo']['consumoEsperadoKwh'] ?? null) == 78.82 && (datos($r)['activo']['vidaUtil']['estado'] ?? '') === 'buena', $r);
    $r = llamar('PUT', "/activos/{$activoId}", ['cantidad' => 2] + $activo, $admin);
    comprobar('Editar el activo', $r['estado'] === 200 && (datos($r)['activo']['cantidad'] ?? 0) === 2 && (datos($r)['activo']['consumoEsperadoKwh'] ?? null) == 39.41, $r);
    $r = llamar('GET', "/activos?area={$areaId}", null, $operativo);
    comprobar('Filtrar activos por área', $r['estado'] === 200 && array_column(datos($r), 'id') === [$activoId], $r);
    $r = llamar('GET', '/activos', null, $docente);
    comprobar('El Docente no ve activos -> 403', $r['estado'] === 403, $r);
    $r = llamar('DELETE', "/tipos/{$tipoId}", null, $admin);
    comprobar('Un tipo en uso no se elimina -> 409', $r['estado'] === 409 && codigo($r) === 'TIPO_EN_USO', $r);
    $r = llamar('DELETE', "/areas/{$areaId}", null, $admin);
    comprobar('Un área en uso no se elimina -> 409', $r['estado'] === 409 && codigo($r) === 'AREA_EN_USO', $r);
    $r = llamar('GET', '/desglose-carga', null, $admin);
    $areasDesglose = array_column(datos($r)['areas'] ?? [], 'nombre');
    comprobar('El desglose de la web ya incluye el área nueva', $r['estado'] === 200 && in_array("Área {$sufijo}", $areasDesglose, true), $r);
    $r = llamar('DELETE', "/activos/{$activoId}", null, $operativo);
    comprobar('Eliminar el activo', $r['estado'] === 200, $r);
    $activoId = 0;
    $r = llamar('DELETE', "/areas/{$areaId}", null, $admin);
    comprobar('Eliminar el área ya sin activos', $r['estado'] === 200, $r);
    $areaId = 0;
    $r = llamar('DELETE', "/tipos/{$tipoId}", null, $admin);
    comprobar('Eliminar el tipo ya sin activos', $r['estado'] === 200, $r);
    $tipoId = 0;

    echo "\n== Lecturas CFE ==\n";
    $lectura = ['tarifa' => 'PDBT', 'fecha' => '2019-02-20', 'lecturaAnterior' => 10000, 'lecturaActual' => 10500.5,
        'consumoKwh' => 4200, 'reactivaKvarh' => null, 'factorPotencia' => null, 'multiplicador' => 8, 'dap' => 150.25, 'monto' => 15890.4,
        'diagnostico' => ['esperadoKwh' => 4600, 'realKwh' => 4200, 'montoEsperado' => 17300.5]];
    $r = llamar('POST', '/lecturas-cfe', $lectura, $operativo);
    comprobar('El Operativo no registra lecturas CFE -> 403', $r['estado'] === 403, $r);
    $r = llamar('POST', '/lecturas-cfe', ['tarifa' => 'XYZ', 'lecturaActual' => 9000, 'diagnostico' => ['esperadoKwh' => 'mucho']] + $lectura, $admin);
    $c = campos($r);
    comprobar('Validación: tarifa, lectura actual menor y diagnóstico -> 422', $r['estado'] === 422
        && isset($c['tarifa'], $c['lecturaActual'], $c['diagnostico.esperadoKwh']), $r);
    $r = llamar('POST', '/lecturas-cfe', $lectura, $admin);
    $lecturaId = (int) (datos($r)['lectura']['id'] ?? 0);
    comprobar('Registrar una lectura con su diagnóstico (ahorro calculado: 400 kWh)', $r['estado'] === 201 && $lecturaId > 0
        && (datos($r)['lectura']['diagnostico']['ahorroKwh'] ?? null) == 400, $r);
    $r = llamar('POST', '/lecturas-cfe', $lectura, $admin);
    comprobar('Otra lectura con la misma fecha -> 422', $r['estado'] === 422 && isset(campos($r)['fecha']), $r);
    $r = llamar('PUT', "/lecturas-cfe/{$lecturaId}", ['monto' => 16000] + array_diff_key($lectura, ['diagnostico' => 1]), $admin);
    comprobar('Editar sin mandar el diagnóstico lo conserva', $r['estado'] === 200 && (datos($r)['lectura']['monto'] ?? 0) == 16000
        && (datos($r)['lectura']['diagnostico']['esperadoKwh'] ?? 0) == 4600, $r);
    $r = llamar('PUT', "/lecturas-cfe/{$lecturaId}", ['diagnostico' => null] + $lectura, $admin);
    comprobar('Editar con diagnostico = null lo borra', $r['estado'] === 200 && array_key_exists('diagnostico', datos($r)['lectura'] ?? [])
        && datos($r)['lectura']['diagnostico'] === null, $r);
    $r = llamar('GET', '/lecturas-cfe', null, $admin);
    comprobar('La lectura aparece en el historial que lee la web', $r['estado'] === 200 && in_array($lecturaId, array_column(datos($r)['lecturas'] ?? [], 'id'), true), $r);
    $r = llamar('DELETE', "/lecturas-cfe/{$lecturaId}", null, $admin);
    comprobar('Eliminar la lectura', $r['estado'] === 200, $r);
    $r = llamar('GET', "/lecturas-cfe/{$lecturaId}", null, $admin);
    comprobar('Ya no existe -> 404', $r['estado'] === 404, $r);
    $lecturaId = 0;

    echo "\n== Tarifas ==\n";
    $r = llamar('GET', '/tarifas', null, $admin);
    comprobar('Las 14 tarifas en el orden del catálogo', $r['estado'] === 200 && count(datos($r)) === 14 && (datos($r)[0]['codigo'] ?? '') === '1', $r);
    $r = llamar('GET', '/tarifas', null, $operativo);
    comprobar('El Operativo lee los precios (calculadoras del escritorio)', $r['estado'] === 200, $r);
    $r = llamar('PUT', '/tarifas/1', ['precios' => ['precioBasico' => 1]], $operativo);
    comprobar('El Operativo no edita las tarifas -> 403', $r['estado'] === 403, $r);
    $r = llamar('GET', '/tarifas/pdbt', null, $admin);
    $preciosPdbt = datos($r)['precios'] ?? null;
    comprobar('Ver una tarifa (el código acepta minúsculas)', $r['estado'] === 200 && isset($preciosPdbt['precioPorKwh']), $r);
    $r = llamar('PUT', '/tarifas/PDBT', ['precios' => ['precioBasico' => 1, 'cargoFijo' => 1.00001]], $admin);
    $c = campos($r);
    comprobar('Campo que no tiene la tarifa y más de 4 decimales -> 422', $r['estado'] === 422 && isset($c['precios.precioBasico'], $c['precios.cargoFijo']), $r);
    $nuevo = round($preciosPdbt['precioPorKwh'] + 0.1234, 4);
    $r = llamar('PUT', '/tarifas/PDBT', ['precios' => ['precioPorKwh' => $nuevo, 'cargoFijo' => $preciosPdbt['cargoFijo']]], $admin);
    comprobar('Cambiar un precio: solo cuenta el que cambió', $r['estado'] === 200 && (datos($r)['tarifa']['cambios'] ?? 0) === 1
        && (datos($r)['tarifa']['precios']['precioPorKwh'] ?? 0) == $nuevo, $r);
    $r = llamar('GET', '/tarifas/bitacora?codigo=PDBT&porPagina=1', null, $admin);
    $b = datos($r)['elementos'][0] ?? [];
    comprobar('La bitácora registra quién, el valor anterior y el nuevo', $r['estado'] === 200 && ($b['usuario'] ?? '') === 'admin.ecovolt@escuela.edu.mx'
        && ($b['valorAnterior'] ?? null) == $preciosPdbt['precioPorKwh'] && ($b['valorNuevo'] ?? null) == $nuevo, $r);
    $r = llamar('PUT', '/tarifas/PDBT', ['precios' => ['precioPorKwh' => $nuevo]], $admin);
    comprobar('Guardar el mismo valor no deja registro', $r['estado'] === 200 && (datos($r)['tarifa']['cambios'] ?? -1) === 0, $r);
    $r = llamar('GET', '/tarifas/XYZ', null, $admin);
    comprobar('Tarifa inexistente -> 404', $r['estado'] === 404, $r);
} finally {
    echo "\nLimpiando lo creado por la prueba...\n";
    if ($preciosPdbt !== null) {
        foreach ($preciosPdbt as $campo => $valor) {
            $pdo->prepare("UPDATE tarifas_precios SET valor = ? WHERE codigo = 'PDBT' AND campo = ?")->execute([$valor, $campo]);
        }
    }
    $pdo->exec('DELETE FROM bitacora_precios_tarifa WHERE pkBitacoraPrecioTarifa > ' . $ultimaBitacora);
    if ($lecturaId > 0) {
        $pdo->exec("DELETE FROM lecturas WHERE pkLectura = {$lecturaId}");
    }
    if ($activoId > 0) {
        $pdo->exec("DELETE FROM activos WHERE pkActivo = {$activoId}");
    }
    if ($areaId > 0) {
        $pdo->exec("DELETE FROM areas WHERE pkArea = {$areaId}");
    }
    if ($tipoId > 0) {
        $pdo->exec("DELETE FROM tipos WHERE pkTipo = {$tipoId}");
    }
}

echo "\n" . ($fallas === 0 ? "Todo bien: {$total} comprobaciones." : "{$fallas} de {$total} comprobaciones fallaron.") . "\n";
exit($fallas === 0 ? 0 : 1);
