<?php

declare(strict_types=1);

/**
 * Prueba de humo de los retos del docente (migración 009).
 *
 * Uso:  C:\xampp\php\php.exe api\tests\Feature\humo_fase10.php [URL_BASE]
 *
 * Crea dos retos de prueba del docente de demostración, los publica en 1° A, los envían dos
 * alumnos de ese grupo (con y sin foto), se rechaza, se reenvía y se valida (uno por uno y
 * "validar todos"). Al final borra los retos, sus envíos, sus puntos y sus avisos; no
 * vuelve a cargar los datos de demostración.
 */

if (PHP_SAPI !== 'cli') {
    exit('Solo desde la línea de comandos.');
}

require dirname(__DIR__, 2) . '/bootstrap/app.php';

$base = rtrim($argv[1] ?? 'http://localhost:8080/EcoVolt/api/v1', '/');
$contrasena = 'EcoMbrq#1628'; // cuentas de prueba de database/README.md
$fallas = 0;
$total = 0;
// PNG de 1x1 como foto de evidencia
const FOTO = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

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
    return ['estado' => $estado, 'tipo' => $tipo, 'json' => is_string($crudo) ? json_decode($crudo, true) : null, 'crudo' => $crudo];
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

/** El reto $id en la lista del alumno (o null). */
function miReto(string $token, int $id): ?array
{
    foreach (datos(llamar('GET', '/mis-retos', null, $token))['retos'] ?? [] as $x) {
        if ($x['id'] === $id) {
            return $x;
        }
    }
    return null;
}

$docente = entrar('docente.demo@escuela.edu.mx');
$admin = entrar('admin.ecovolt@escuela.edu.mx');
$alumno = entrar('alumno.demo.01@escuela.edu.mx');
$alumno2 = entrar('alumno.demo.02@escuela.edu.mx');
$pdo = App\Support\BaseDatos::conexion();
$grupoId = 1; // 1° A, del docente de demostración; ahí están alumno.demo.01 y .02
$hoy = (new DateTimeImmutable('now', App\Support\Fecha::zonaLocal()))->format('Y-m-d');
$sufijo = strtoupper(bin2hex(random_bytes(2)));
$retos = [];

$puntosDe = static fn (string $token): int => (int) (datos(llamar('GET', '/mis-cursos', null, $token))['puntos'] ?? 0);

try {
    echo "\n== Retos del docente ==\n";
    $r = llamar('GET', '/retos', null, $admin);
    comprobar('El Administrativo no administra retos -> 403', $r['estado'] === 403, $r);
    $r = llamar('GET', '/retos', null, $docente);
    comprobar('Lista sin ejemplos: solo sus retos (escuela 10, hogar 15)', $r['estado'] === 200 && !isset(datos($r)['ejemplos'])
        && array_filter(datos($r)['retos'], static fn ($e): bool => $e['puntos'] !== ($e['tipo'] === 'hogar' ? 15 : 10)) === [], $r);
    $r = llamar('POST', '/retos', ['titulo' => 'x', 'descripcion' => 'corta', 'tipo' => 'parque', 'fechaLimite' => '2020-01-01'], $docente);
    $campos = $r['json']['error']['campos'] ?? [];
    comprobar('Datos inválidos -> 422 en título, descripción, tipo y fecha', $r['estado'] === 422
        && isset($campos['titulo'], $campos['descripcion'], $campos['tipo'], $campos['fechaLimite']), $r);
    $r = llamar('POST', '/retos', ['titulo' => "Reto de prueba {$sufijo}", 'descripcion' => '<b>Apaga</b> la luz al salir del salón.', 'tipo' => 'escuela', 'puntos' => 99], $docente);
    $reto = datos($r)['reto'] ?? [];
    $retos[] = $retoId = (int) ($reto['id'] ?? 0);
    comprobar('Crear -> 201 en borrador, 10 puntos por ser de escuela y sin HTML', $r['estado'] === 201 && $reto['estado'] === 'guardado'
        && $reto['puntos'] === 10 && $reto['descripcion'] === 'Apaga la luz al salir del salón.', $r);
    $r = llamar('PUT', "/retos/{$retoId}", ['titulo' => "Reto de prueba {$sufijo}", 'descripcion' => 'Apaga la luz al salir del salón.', 'tipo' => 'hogar', 'fechaLimite' => $hoy], $docente);
    comprobar('En borrador se edita: hogar = 15 puntos, fecha límite hoy', $r['estado'] === 200 && datos($r)['reto']['puntos'] === 15 && datos($r)['reto']['fechaLimite'] === $hoy, $r);
    llamar('PUT', "/retos/{$retoId}", ['titulo' => "Reto de prueba {$sufijo}", 'descripcion' => 'Apaga la luz al salir del salón.', 'tipo' => 'escuela'], $docente);
    $r = llamar('POST', "/retos/{$retoId}/publicar", ['grupos' => [9999]], $docente);
    comprobar('Publicar en un grupo ajeno -> 422', $r['estado'] === 422, $r);
    $r = llamar('POST', "/retos/{$retoId}/publicar", ['grupos' => [$grupoId]], $docente);
    comprobar('Publicar en 1° A', $r['estado'] === 200 && datos($r)['reto']['estado'] === 'publicado' && datos($r)['reto']['grupos'][0]['id'] === $grupoId, $r);
    $aviso = $pdo->query("SELECT COUNT(*) FROM notificaciones WHERE tipo = 'reto_publicado' AND clave_unica LIKE 'reto:{$retoId}:%'")->fetchColumn();
    comprobar('Aviso de reto nuevo a los alumnos del grupo', (int) $aviso >= 2);
    $r = llamar('PUT', "/retos/{$retoId}", ['titulo' => 'Cambio', 'descripcion' => 'Otra descripción larga.', 'tipo' => 'escuela'], $docente);
    comprobar('Publicado ya no se edita -> 409', $r['estado'] === 409 && codigo($r) === 'RETO_PUBLICADO', $r);
    $r = llamar('DELETE', "/retos/{$retoId}", null, $docente);
    comprobar('Publicado no se elimina -> 409', $r['estado'] === 409, $r);

    echo "\n== Alumno ==\n";
    $r = llamar('GET', '/retos', null, $alumno);
    comprobar('El alumno no ve los retos del docente -> 403', $r['estado'] === 403, $r);
    $mio = miReto($alumno, $retoId);
    comprobar('El reto aparece en su app, pendiente y con quién lo publicó', $mio !== null && $mio['estado'] === 'pendiente' && $mio['puedeEnviar'] === true && $mio['docente'] !== '');
    $r = llamar('POST', "/mis-retos/{$retoId}/envios", ['comentario' => 'Sin foto.'], $alumno);
    comprobar('Enviar sin foto -> 422 (la foto es obligatoria)', $r['estado'] === 422 && isset($r['json']['error']['campos']['fotoBase64']), $r);
    $r = llamar('POST', "/mis-retos/{$retoId}/envios", ['fotoBase64' => base64_encode('no soy imagen')], $alumno);
    comprobar('Foto que no es imagen -> 422', $r['estado'] === 422 && isset($r['json']['error']['campos']['fotoBase64']), $r);
    $r = llamar('POST', "/mis-retos/{$retoId}/envios", ['fotoBase64' => FOTO, 'comentario' => 'Apagué las luces del salón.'], $alumno);
    comprobar('Enviar con foto -> 201 por validar', $r['estado'] === 201 && datos($r)['reto']['estado'] === 'por_validar' && datos($r)['reto']['puedeEnviar'] === false, $r);
    $r = llamar('POST', "/mis-retos/{$retoId}/envios", ['fotoBase64' => FOTO], $alumno);
    comprobar('Mientras se revisa no se reenvía -> 409', $r['estado'] === 409 && codigo($r) === 'RETO_ENVIADO', $r);
    $r = llamar('POST', "/mis-retos/{$retoId}/envios", ['fotoBase64' => FOTO], $alumno2);
    comprobar('Otro alumno lo envía', $r['estado'] === 201, $r);
    $avisos = (int) $pdo->query("SELECT COUNT(*) FROM notificaciones WHERE tipo = 'retos_por_validar' AND clave_unica = 'retos-validar:" . (int) $pdo->query("SELECT fkDocente FROM grupos WHERE pkGrupo = {$grupoId}")->fetchColumn() . ":{$grupoId}:'")->fetchColumn();
    comprobar('Un solo aviso al docente por grupo con pendientes', $avisos === 1);

    echo "\n== Validación ==\n";
    $r = llamar('GET', "/envios-reto?estado=por_validar&reto={$retoId}", null, $docente);
    $envios = datos($r) ?? [];
    $conFoto = array_values(array_filter($envios, static fn ($e): bool => $e['comentario'] === 'Apagué las luces del salón.'))[0] ?? null;
    $otroEnvio = array_values(array_filter($envios, static fn ($e): bool => $e['comentario'] !== 'Apagué las luces del salón.'))[0] ?? null;
    comprobar('El docente ve los 2 envíos por validar, los dos con foto', $r['estado'] === 200 && count($envios) === 2 && $conFoto !== null && $otroEnvio !== null
        && $conFoto['tieneFoto'] && $otroEnvio['tieneFoto'], $r);
    $r = llamar('GET', '/envios-reto?estado=otro', null, $docente);
    comprobar('Estado inválido -> 422', $r['estado'] === 422, $r);
    $r = llamar('GET', "/envios-reto/{$conFoto['id']}/foto", null, $docente);
    comprobar('Foto de evidencia', $r['estado'] === 200 && str_starts_with($r['tipo'], 'image/png'), $r);
    $r = llamar('POST', "/envios-reto/{$conFoto['id']}/rechazar", ['motivo' => 'no'], $docente);
    comprobar('Rechazar sin motivo suficiente -> 422', $r['estado'] === 422, $r);
    $r = llamar('POST', "/envios-reto/{$conFoto['id']}/rechazar", ['motivo' => 'La foto no muestra el salón.'], $docente);
    comprobar('Rechazar con motivo (la foto se queda)', $r['estado'] === 200 && datos($r)['envio']['estado'] === 'rechazado' && datos($r)['envio']['tieneFoto'] === true, $r);
    $r = llamar('GET', "/envios-reto/{$conFoto['id']}/foto", null, $docente);
    comprobar('El docente sigue viendo la foto del rechazado', $r['estado'] === 200 && str_starts_with($r['tipo'], 'image/png'), $r);
    $fotosRetos = dirname(__DIR__, 2) . '/storage/app/fotos/';
    $fotoVieja = (string) $pdo->query("SELECT foto_url FROM envios_reto WHERE pkEnvioReto = {$conFoto['id']}")->fetchColumn();
    $mio = miReto($alumno, $retoId);
    comprobar('El alumno ve el motivo y puede reenviar', $mio['estado'] === 'rechazado' && $mio['motivo'] === 'La foto no muestra el salón.' && $mio['puedeEnviar'] === true);
    $avisoRechazo = (int) $pdo->query("SELECT COUNT(*) FROM notificaciones WHERE tipo = 'reto_rechazado' AND clave_unica LIKE 'reto-rechazado:{$conFoto['id']}:%'")->fetchColumn();
    comprobar('Aviso de rechazo al alumno', $avisoRechazo === 1);
    $r = llamar('POST', "/mis-retos/{$retoId}/envios", ['fotoBase64' => FOTO], $alumno);
    comprobar('Reenvía el rechazado', $r['estado'] === 201 && datos($r)['reto']['estado'] === 'por_validar', $r);
    $fotoNueva = (string) $pdo->query("SELECT foto_url FROM envios_reto WHERE pkEnvioReto = {$conFoto['id']}")->fetchColumn();
    comprobar('Al reenviar se borra la foto anterior y queda la nueva', $fotoVieja !== '' && $fotoNueva !== $fotoVieja
        && !is_file($fotosRetos . $fotoVieja) && is_file($fotosRetos . $fotoNueva));

    $antes = $puntosDe($alumno);
    $r = llamar('POST', "/envios-reto/{$conFoto['id']}/validar", null, $docente);
    comprobar('Validar uno: se dan 10 puntos', $r['estado'] === 200 && datos($r)['envio']['estado'] === 'validado' && $puntosDe($alumno) === $antes + 10, $r);
    clearstatcache(); // is_file ya vio ese archivo antes de validarlo
    comprobar('Al validarlo se borra la foto', datos($r)['envio']['tieneFoto'] === false && !is_file($fotosRetos . $fotoNueva), $r);
    $r = llamar('POST', "/envios-reto/{$conFoto['id']}/validar", null, $docente);
    comprobar('Validarlo otra vez -> 409', $r['estado'] === 409 && codigo($r) === 'ENVIO_REVISADO', $r);
    $r = llamar('POST', "/mis-retos/{$retoId}/envios", ['fotoBase64' => FOTO], $alumno);
    comprobar('Validado ya no se envía -> 409', $r['estado'] === 409 && codigo($r) === 'RETO_VALIDADO', $r);
    $avisoValidado = (int) $pdo->query("SELECT COUNT(*) FROM notificaciones WHERE tipo = 'reto_validado' AND clave_unica = 'reto-validado:{$conFoto['id']}'")->fetchColumn();
    comprobar('Aviso de validado al alumno', $avisoValidado === 1);

    $antes2 = $puntosDe($alumno2);
    $r = llamar('POST', '/envios-reto/validar', ['envios' => []], $docente);
    comprobar('Validar varios sin elegir -> 422', $r['estado'] === 422, $r);
    $r = llamar('POST', '/envios-reto/validar', ['envios' => [$conFoto['id'], $otroEnvio['id'], 999999]], $docente);
    comprobar('"Validar todos": valida solo el pendiente y omite los demás', $r['estado'] === 200 && datos($r)['validados'] === 1
        && datos($r)['puntos'] === 10 && datos($r)['omitidos'] === 2 && $puntosDe($alumno2) === $antes2 + 10, $r);
    // El aviso al docente sigue solo si quedan otros envíos por validar en el grupo (p. ej. los de demostración)
    $restantes = (int) $pdo->query("SELECT COUNT(*) FROM notificaciones WHERE clave_unica LIKE 'retos-validar:%:{$grupoId}:'")->fetchColumn();
    $pendientesGrupo = (int) $pdo->query("SELECT COUNT(*) FROM envios_reto WHERE fkGrupo = {$grupoId} AND estado = 'por_validar'")->fetchColumn();
    comprobar('Sin pendientes en el grupo se quita el aviso del docente; con pendientes se queda', $restantes === ($pendientesGrupo > 0 ? 1 : 0));
    $r = llamar('POST', "/retos/{$retoId}/borrador", null, $docente);
    comprobar('Con envíos ya no vuelve a borrador -> 409', $r['estado'] === 409 && codigo($r) === 'RETO_CON_ENVIOS', $r);
    $r = llamar('GET', "/avance/grupos/{$grupoId}", null, $docente);
    $fila = array_values(array_filter(datos($r)['alumnos'] ?? [], static fn ($a): bool => $a['correo'] === 'alumno.demo.01@escuela.edu.mx'))[0] ?? [];
    $validadosBd = (int) $pdo->query("SELECT COUNT(*) FROM envios_reto e JOIN usuarios u ON u.pkUsuario = e.fkAlumno WHERE u.correo = 'alumno.demo.01@escuela.edu.mx' AND e.estado = 'validado'")->fetchColumn();
    comprobar('Avance cuenta solo los retos validados', ($fila['retos'] ?? -1) === $validadosBd, $r);

    echo "\n== Fecha límite y borrador ==\n";
    $r = llamar('POST', '/retos', ['titulo' => "Reto vencido {$sufijo}", 'descripcion' => 'Desconecta los cargadores en casa.', 'tipo' => 'hogar'], $docente);
    $retos[] = $vencidoId = (int) (datos($r)['reto']['id'] ?? 0);
    llamar('POST', "/retos/{$vencidoId}/publicar", ['grupos' => [$grupoId]], $docente);
    $pdo->exec("UPDATE retos_ahorro SET fecha_limite = DATE_SUB(CURDATE(), INTERVAL 2 DAY) WHERE pkRetoAhorro = {$vencidoId}");
    $mio = miReto($alumno, $vencidoId);
    comprobar('Reto vencido: el alumno lo ve sin poder enviarlo', $mio !== null && $mio['vencido'] === true && $mio['puedeEnviar'] === false);
    $r = llamar('POST', "/mis-retos/{$vencidoId}/envios", ['fotoBase64' => FOTO], $alumno);
    comprobar('Enviar después de la fecha límite -> 409', $r['estado'] === 409 && codigo($r) === 'RETO_VENCIDO', $r);
    $r = llamar('PUT', "/retos/{$vencidoId}/fecha-limite", ['fechaLimite' => $hoy], $docente);
    comprobar('Ampliar la fecha límite de uno publicado', $r['estado'] === 200 && datos($r)['reto']['fechaLimite'] === $hoy && miReto($alumno, $vencidoId)['puedeEnviar'] === true, $r);
    $r = llamar('POST', "/retos/{$vencidoId}/borrador", null, $docente);
    comprobar('Sin envíos vuelve a borrador y sale de la app', $r['estado'] === 200 && datos($r)['reto']['estado'] === 'guardado' && miReto($alumno, $vencidoId) === null, $r);
    $r = llamar('DELETE', "/retos/{$vencidoId}", null, $docente);
    comprobar('En borrador se elimina', $r['estado'] === 200, $r);
    $r = llamar('GET', "/retos/{$vencidoId}", null, $docente);
    comprobar('Ya no existe -> 404', $r['estado'] === 404, $r);
} finally {
    echo "\nLimpiando retos de prueba...\n";
    foreach (array_filter($retos) as $id) {
        $envios = implode(',', array_map('intval', $pdo->query("SELECT pkEnvioReto FROM envios_reto WHERE fkReto = {$id}")->fetchAll(PDO::FETCH_COLUMN))) ?: '0';
        $pdo->exec("DELETE FROM notificaciones WHERE clave_unica LIKE 'reto:{$id}:%' OR clave_unica IN (" . implode(',', array_map(static fn ($e) => "'reto-validado:{$e}'", explode(',', $envios))) . ')');
        foreach (explode(',', $envios) as $e) {
            $pdo->exec("DELETE FROM notificaciones WHERE clave_unica LIKE 'reto-rechazado:{$e}:%'");
        }
        $pdo->exec("DELETE FROM puntos_impacto WHERE origen = 'reto' AND id_origen = {$id}");
        $pdo->exec("DELETE FROM retos_ahorro WHERE pkRetoAhorro = {$id}");
    }
    $pdo->exec("DELETE FROM notificaciones WHERE clave_unica LIKE 'retos-validar:%:{$grupoId}:'");
    foreach (glob(dirname(__DIR__, 2) . '/storage/app/fotos/retos/reto{' . implode(',', array_filter($retos) ?: [0]) . '}_*', GLOB_BRACE) ?: [] as $archivo) {
        @unlink($archivo);
    }
}

echo "\n" . ($fallas === 0 ? "Todo bien: {$total} comprobaciones." : "{$fallas} de {$total} comprobaciones fallaron.") . "\n";
exit($fallas === 0 ? 0 : 1);
