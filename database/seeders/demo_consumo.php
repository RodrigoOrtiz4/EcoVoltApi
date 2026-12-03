<?php

declare(strict_types=1);

/**
 * Datos de DEMOSTRACIÓN para la sección Consumo (solo para desarrollo).
 *
 * Simula lo que dejaría la app de escritorio en la institución 1: inventario de
 * activos, 12 recibos CFE bimestrales (tarifa PDBT) y su diagnóstico.
 * Los montos esperados se aproximan con el precio de PDBT de tarifas_precios;
 * en producción los calcula y guarda el escritorio.
 *
 * Uso (desde la carpeta del proyecto):
 *   C:\xampp\php\php.exe database\seeders\demo_consumo.php            carga los datos (reemplaza los anteriores)
 *   C:\xampp\php\php.exe database\seeders\demo_consumo.php --quitar   borra activos, lecturas y diagnósticos de la institución 1
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Este script solo se ejecuta desde la línea de comandos.');
}

require dirname(__DIR__, 2) . '/bootstrap/app.php';

if (!\App\Support\Config::esDesarrollo()) {
    fwrite(STDERR, "Los datos de demostración solo se cargan con APP_ENTORNO=desarrollo en .env.\n");
    exit(1);
}

use App\Support\BaseDatos;
use App\Support\Constantes;

const INSTITUCION = 1;

$pdo = BaseDatos::conexion();

$pdo->beginTransaction();
$pdo->prepare('DELETE d FROM diagnosticos d JOIN lecturas l ON l.pkLectura = d.fkLectura WHERE l.fkInstitucion = ?')->execute([INSTITUCION]);
$pdo->prepare('DELETE FROM lecturas WHERE fkInstitucion = ?')->execute([INSTITUCION]);
$pdo->prepare('DELETE FROM activos WHERE fkInstitucion = ?')->execute([INSTITUCION]);

if (in_array('--quitar', $argv, true)) {
    $pdo->commit();
    echo "Datos de demostración quitados.\n";
    exit(0);
}

// Áreas y tipos de la semilla, por nombre.
$areas = array_column($pdo->query('SELECT nombre, pkArea FROM areas WHERE fkInstitucion = ' . INSTITUCION)->fetchAll(), 'pkArea', 'nombre');
$tipos = array_column($pdo->query('SELECT nombre, pkTipo FROM tipos')->fetchAll(), 'pkTipo', 'nombre');

// nombre, tipo, área, W, cantidad, horas/día, días/semana, vida (años), instalación
$activos = [
    ['Lámpara LED T8 18 W', 'Iluminación', 'Aulas', 18, 96, 7, 5, 8, '2022-08-15'],
    ['Lámpara fluorescente T12 40 W', 'Iluminación', 'Aulas', 40, 24, 7, 5, 6, '2018-08-10'],
    ['Ventilador de techo', 'Climatización y ventilación', 'Aulas', 75, 24, 5, 5, 10, '2019-08-20'],
    ['Proyector', 'Audio y video', 'Aulas', 260, 6, 3, 5, 5, '2021-09-01'],
    ['Pantalla interactiva', 'Audio y video', 'Aulas', 180, 2, 4, 5, 7, '2024-01-15'],
    ['Computadora de escritorio', 'Equipo de cómputo', 'Sala de cómputo', 150, 20, 5, 5, 6, '2020-02-10'],
    ['Aire acondicionado minisplit 1.5 t', 'Climatización y ventilación', 'Sala de cómputo', 1600, 2, 5, 5, 10, '2017-03-01'],
    ['Lámpara LED panel 40 W', 'Iluminación', 'Sala de cómputo', 40, 8, 7, 5, 8, '2022-08-15'],
    ['Switch de red', 'Equipo de cómputo', 'Sala de cómputo', 30, 1, 24, 7, 7, '2021-01-20'],
    ['Computadora de escritorio', 'Equipo de cómputo', 'Dirección', 150, 3, 8, 5, 6, '2019-07-01'],
    ['Impresora láser', 'Equipo de cómputo', 'Dirección', 450, 1, 1, 5, 5, '2020-11-11'],
    ['Aire acondicionado minisplit 1 t', 'Climatización y ventilación', 'Dirección', 1100, 1, 4, 5, 10, '2016-05-01'],
    ['Cafetera', 'Electrodomésticos', 'Dirección', 900, 1, 1, 5, 5, '2023-02-01'],
    ['Lámpara LED T8 18 W', 'Iluminación', 'Dirección', 18, 8, 8, 5, 8, '2022-08-15'],
    ['Lámpara LED T8 18 W', 'Iluminación', 'Biblioteca', 18, 16, 6, 5, 8, '2022-08-15'],
    ['Computadora de consulta', 'Equipo de cómputo', 'Biblioteca', 120, 4, 4, 5, 6, '2021-08-01'],
    ['Refrigerador comercial', 'Electrodomésticos', 'Cooperativa', 350, 2, 24, 7, 10, '2016-08-01'],
    ['Horno de microondas', 'Electrodomésticos', 'Cooperativa', 1200, 1, 1, 5, 7, '2020-08-01'],
    ['Licuadora industrial', 'Electrodomésticos', 'Cooperativa', 750, 1, 0.5, 5, 6, '2022-02-14'],
    ['Bomba de agua 1 HP', 'Bombeo de agua', 'Patio y exteriores', 746, 1, 2, 7, 12, '2015-06-01'],
    ['Reflector LED 100 W', 'Iluminación', 'Patio y exteriores', 100, 6, 11, 7, 8, '2023-05-20'],
    ['Equipo de sonido', 'Audio y video', 'Patio y exteriores', 400, 1, 1, 1, 8, '2019-09-01'],
    ['Lámpara LED T8 18 W', 'Iluminación', 'Sanitarios', 18, 10, 8, 5, 8, '2022-08-15'],
    ['Secador de manos', 'Otros', 'Sanitarios', 1800, 2, 0.3, 5, 7, '2018-01-10'],
    ['Lámpara fluorescente T12 40 W', 'Iluminación', 'Bodega', 40, 4, 1, 5, 6, '2014-08-01'],
];

$insertarActivo = $pdo->prepare(
    'INSERT INTO activos (fkTipo, nombre, fkArea, potencia, cantidad, horas, dias, vida, fecha, fkInstitucion)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
);
$esperadoBimestre = 0.0;
foreach ($activos as [$nombre, $tipo, $area, $w, $cantidad, $horas, $dias, $vida, $fecha]) {
    $insertarActivo->execute([$tipos[$tipo], $nombre, $areas[$area], $w, $cantidad, $horas, $dias, $vida, $fecha, INSTITUCION]);
    $esperadoBimestre += $w * $horas * $dias * Constantes::SEMANAS_POR_BIMESTRE * $cantidad / 1000;
}

// Precio de PDBT (el escritorio usa su calculadora; aquí basta una aproximación).
$precios = array_column($pdo->query("SELECT campo, valor FROM tarifas_precios WHERE codigo = 'PDBT'")->fetchAll(), 'valor', 'campo');
$precioKwh = (float) ($precios['precioPorKwh'] ?? 3.7);
$cargoFijo = (float) ($precios['cargoFijo'] ?? 120);
$dap = 95.00;
$monto = static fn (float $kwh): float => round($kwh * $precioKwh + $cargoFijo + $dap, 2);

// 12 bimestres, del más antiguo al más reciente: proporción del consumo real contra el esperado
// (vacaciones de verano bajan el consumo; mayo-junio sube por el calor).
$fechas = [];
$fecha = new DateTimeImmutable('2024-12-20');
for ($i = 0; $i < 12; $i++) {
    $fechas[] = $fecha->format('Y-m-d');
    $fecha = $fecha->modify('+2 months');
}
$proporciones = [0.97, 0.99, 0.96, 1.06, 0.58, 0.95, 0.93, 0.92, 0.88, 1.01, 0.55, 0.86];

$insertarLectura = $pdo->prepare(
    'INSERT INTO lecturas (tarifa, fecha, lecAnterior, lecActual, consumo, reactiva, factor, multiplicador, dap, monto, fkInstitucion)
     VALUES (?, ?, ?, ?, ?, NULL, NULL, 1, ?, ?, ?)'
);
$insertarDiagnostico = $pdo->prepare(
    'INSERT INTO diagnosticos (fecha, consumoEsperado, consumoReal, monto_esperado, kwh_ahorrados, fkInstitucion, fkLectura)
     VALUES (?, ?, ?, ?, ?, ?, ?)'
);

$medidor = 48210.0;
foreach ($fechas as $i => $f) {
    $esperado = round($esperadoBimestre, 2);
    $real = round($esperadoBimestre * $proporciones[$i]);
    $anterior = $medidor;
    $medidor += $real;
    $insertarLectura->execute(['PDBT', $f, $anterior, $medidor, $real, $dap, $monto($real), INSTITUCION]);
    $idLectura = (int) $pdo->lastInsertId();
    $insertarDiagnostico->execute([$f, $esperado, $real, $monto($esperado), round($esperado - $real, 2), INSTITUCION, $idLectura]);
}

$pdo->commit();
printf("Listo: %d activos, %d lecturas CFE con diagnóstico. Consumo esperado por bimestre: %.2f kWh.\n",
    count($activos), count($fechas), $esperadoBimestre);
