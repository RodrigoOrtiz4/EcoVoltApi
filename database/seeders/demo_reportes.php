<?php

declare(strict_types=1);

/**
 * Datos de DEMOSTRACIÓN de reportes de desperdicio y fallas (solo para desarrollo).
 *
 * Crea 12 reportes en la institución 1 con el MISMO servicio que la API (fotos, historial
 * y avisos incluidos) y los mueve por distintos estatus como lo haría el personal que los atiende
 * (tres operativos y el administrativo; los dos operativos extra se crean si no existen, con la
 * contraseña de las cuentas de prueba y la pregunta 1 con respuesta "demo").
 * Las fotos son ilustraciones de database/seeders/demo/reporte_*.jpg.
 *
 * Uso (desde la carpeta del proyecto):
 *   C:\xampp\php\php.exe database\seeders\demo_reportes.php            carga los reportes (reemplaza los anteriores)
 *   C:\xampp\php\php.exe database\seeders\demo_reportes.php --quitar   los borra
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

use App\Providers\Contenedor;
use App\Repositories\PdoUsuarioRepository;
use App\Support\BaseDatos;
use App\Support\Contrasena;

const INSTITUCION = 1;

set_exception_handler(static function (Throwable $e): void {
    $campos = $e instanceof \App\Http\ApiException ? json_encode($e->campos, JSON_UNESCAPED_UNICODE) : '';
    fwrite(STDERR, $e->getMessage() . ' ' . $campos . "\n");
    exit(1);
});

$pdo = BaseDatos::conexion();
$contenedor = new Contenedor();
$fotos = $contenedor->fotos();

// ---------------------------------------------------------------- limpiar
foreach ($pdo->query('SELECT foto_url FROM reportes WHERE fkInstitucion = ' . INSTITUCION)->fetchAll(PDO::FETCH_COLUMN) as $foto) {
    $fotos->borrar($foto);
}
$pdo->beginTransaction();
$pdo->exec('DELETE h FROM historial_estatus_reporte h JOIN reportes r ON r.pkReporte = h.fkReporte WHERE r.fkInstitucion = ' . INSTITUCION);
$pdo->exec('DELETE FROM reportes WHERE fkInstitucion = ' . INSTITUCION);
$pdo->exec("DELETE FROM notificaciones WHERE fkInstitucion = " . INSTITUCION . " AND tipo = 'reporte_nuevo'");
$pdo->commit();

if (in_array('--quitar', $argv, true)) {
    echo "Reportes de demostración quitados.\n";
    exit(0);
}

// ---------------------------------------------------------------- cargar
$usuarios = new PdoUsuarioRepository();
$persona = static function (string $correo) use ($usuarios) {
    return $usuarios->buscarPorCorreo($correo) ?? throw new RuntimeException("No existe la cuenta {$correo}.");
};
$docente = $persona('docente.demo@escuela.edu.mx');
$lector = $persona('lectura.demo@escuela.edu.mx');
$admin = $persona('admin.ecovolt@escuela.edu.mx');
$operativo = $persona('operativo.demo@escuela.edu.mx');

// Personal extra que atiende reportes (solo demostración)
$alta = $pdo->prepare("INSERT IGNORE INTO usuarios (nombre, apellido, correo, contrasena, rol, telefono, fkInstitucion, estado)
                       VALUES (?, ?, ?, ?, 'OPERATIVO', ?, ?, 'ACTIVO')");
foreach ([['Jorge', 'Ramírez', 'operativo2.demo@escuela.edu.mx', '7715550105'], ['Rosa', 'Méndez', 'operativo3.demo@escuela.edu.mx', '7715550106']] as [$nombre, $apellido, $correo, $telefono]) {
    $alta->execute([$nombre, $apellido, $correo, Contrasena::hash('EcoMbrq#1628'), $telefono, INSTITUCION]);
}
$jorge = $persona('operativo2.demo@escuela.edu.mx');
$rosa = $persona('operativo3.demo@escuela.edu.mx');

$areas = array_column($pdo->query('SELECT nombre, pkArea FROM areas WHERE fkInstitucion = ' . INSTITUCION)->fetchAll(), 'pkArea', 'nombre');
// Si un área se renombró (p. ej. desde la app de escritorio), se usa su número de la semilla.
$areas += ['Dirección' => 1, 'Aulas' => 2, 'Sala de cómputo' => 3, 'Biblioteca' => 4, 'Patio y exteriores' => 5, 'Sanitarios' => 6, 'Cooperativa' => 7];
$servicio = $contenedor->reporteService();
$foto = static fn (string $nombre): string => base64_encode((string) file_get_contents(__DIR__ . "/demo/reporte_{$nombre}.jpg"));

// [quién, área, tipo, descripción, hace cuántos días, foto, [cambios de estatus: [estatus, comentario]], quién lo atiende]
$reportes = [
    [$docente, 'Aulas', 'desperdicio', 'Las luces del salón de 4° B se quedan encendidas durante todo el recreo.', 18, 'luces',
        [['en_atencion', null], ['resuelto', 'Se colocó un letrero junto al apagador y se habló con el grupo.']], $operativo],
    [$lector, 'Biblioteca', 'desperdicio', 'El ventilador de la biblioteca está encendido y no hay nadie adentro.', 15, 'falla',
        [['descartado', 'Al revisar ya estaba apagado; era la hora de lectura de 2° A.']], $jorge],
    [$docente, 'Dirección', 'desperdicio', 'El aire acondicionado está encendido con la puerta de la dirección abierta.', 12, 'falla',
        [['en_atencion', null], ['resuelto', 'Se ajustó el cierre automático de la puerta.']], $jorge],
    [$docente, 'Aulas', 'desperdicio', 'El proyector de 5° A se queda encendido toda la tarde aunque no haya clase.', 11, 'computadoras',
        [['en_atencion', null], ['resuelto', 'Se programó el apagado automático del proyector.']], $rosa],
    [$lector, 'Patio y exteriores', 'falla', 'Una lámpara del patio parpadea y hace ruido por la noche.', 10, 'reflector',
        [['en_atencion', 'Se cambió el balastro.'], ['resuelto', 'La lámpara ya funciona bien.']], $jorge],
    [$admin, 'Cooperativa', 'falla', 'El refrigerador hace mucho ruido y la puerta no cierra bien; se escarcha por dentro.', 9, 'falla',
        [['en_atencion', 'Se pidió revisión al técnico de mantenimiento.']], $operativo],
    [$docente, 'Biblioteca', 'desperdicio', 'Las luces de la biblioteca quedan encendidas después de la salida.', 8, 'luces',
        [['en_atencion', null], ['resuelto', 'Se dejó un recordatorio a quien cierra la biblioteca.']], $admin],
    [$lector, 'Sala de cómputo', 'desperdicio', 'Seis computadoras se quedaron encendidas el viernes después de clases.', 6, 'computadoras',
        [['en_atencion', null]], $rosa],
    [$docente, 'Dirección', 'falla', 'El contacto junto al escritorio de la dirección está quemado.', 5, 'falla',
        [['en_atencion', 'Se pidió un contacto nuevo.']], $jorge],
    [$docente, 'Sanitarios', 'desperdicio', 'El secador de manos se queda encendido aunque nadie lo esté usando.', 4, 'falla', [], $operativo],
    [$docente, 'Patio y exteriores', 'desperdicio', 'Los reflectores del patio siguen prendidos a las 9 de la mañana.', 2, 'reflector', [], $operativo],
    [$docente, 'Aulas', 'falla', 'Un contacto del salón de 2° A está flojo y hace chispa al conectar el proyector.', 0, 'falla', [], $operativo],
];

$ahora = new DateTimeImmutable('now');
foreach ($reportes as [$quien, $area, $tipo, $descripcion, $dias, $imagen, $cambios, $atiende]) {
    $capturado = $ahora->modify("-{$dias} days")->setTime(9 + $dias % 5, 15 + $dias);
    if ($capturado > $ahora) {
        $capturado = $ahora->modify('-20 minutes');
    }
    $r = $servicio->crear($quien, [
        'uuidCliente' => uuid(), 'areaId' => $areas[$area], 'descripcion' => $descripcion,
        'tipo' => $tipo,
        'capturadoEn' => $capturado->format(DATE_ATOM), 'fotoBase64' => $foto($imagen),
    ]);
    foreach ($cambios as [$estatus, $comentario]) {
        $servicio->cambiarEstatus($atiende, $r['reporte']['id'], $estatus, $comentario);
    }
}

// Las fechas del historial quedan en el momento de la carga; se reparten para que se vean naturales.
$pdo->exec("UPDATE historial_estatus_reporte h JOIN reportes r ON r.pkReporte = h.fkReporte
               SET h.fecha = CASE h.estatus_nuevo
                     WHEN 'recibido'    THEN r.capturado_en + INTERVAL 1 MINUTE
                     WHEN 'en_atencion' THEN r.capturado_en + INTERVAL 1 DAY
                     ELSE r.capturado_en + INTERVAL 2 DAY END
             WHERE r.fkInstitucion = " . INSTITUCION);
$pdo->exec('UPDATE reportes SET recibido_en = capturado_en + INTERVAL 1 MINUTE WHERE fkInstitucion = ' . INSTITUCION);

$resumen = $servicio->resumen($admin);
printf("Listo: %d reportes (recibidos: %d, en atención: %d, resueltos: %d, descartados: %d).\n",
    array_sum($resumen), $resumen['recibido'], $resumen['en_atencion'], $resumen['resuelto'], $resumen['descartado']);

function uuid(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}
