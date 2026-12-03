<?php

declare(strict_types=1);

/**
 * Prueba de humo de la fase 6 (grupos, cursos con evaluación y lecciones, alumno, posiciones y avance).
 *
 * Uso:  C:\xampp\php\php.exe api\tests\Feature\humo_fase6.php [URL_BASE]
 *
 * Crea un grupo y un curso de prueba, los recorre como Docente y como alumno, y al final
 * los borra y vuelve a cargar los datos de demostración (database/seeders/demo_aprendizaje.php).
 */

if (PHP_SAPI !== 'cli') {
    exit('Solo desde la línea de comandos.');
}

require dirname(__DIR__, 2) . '/bootstrap/app.php';

$base = rtrim($argv[1] ?? 'http://localhost:8080/EcoVolt/api/v1', '/');
$contrasena = 'EcoMbrq#1628'; // cuentas de prueba de database/README.md
$demo = dirname(__DIR__, 2) . '/database/seeders/demo_aprendizaje.php';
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

echo "Cargando datos de demostración...\n";
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($demo));

$docente = entrar('docente.demo@escuela.edu.mx');
$admin = entrar('admin.ecovolt@escuela.edu.mx');
$operativo = entrar('operativo.demo@escuela.edu.mx');
$alumno = entrar('alumno.demo.01@escuela.edu.mx');
$sufijo = strtoupper(bin2hex(random_bytes(2)));
$grupoId = 0;
$cursoId = 0;

try {
    echo "\n== Grupos ==\n";
    $r = llamar('GET', '/grupos', null, $operativo);
    comprobar('Operativo no ve grupos -> 403', $r['estado'] === 403, $r);
    $r = llamar('POST', '/grupos', ['nombre' => "Prueba {$sufijo}", 'grado' => '6°'], $admin);
    comprobar('Administrativo no crea grupos -> 403', $r['estado'] === 403, $r);
    $r = llamar('POST', '/grupos', ['nombre' => '1° A', 'grado' => '1°'], $docente);
    comprobar('Nombre repetido -> 422', $r['estado'] === 422 && isset($r['json']['error']['campos']['nombre']), $r);
    $r = llamar('POST', '/grupos', ['nombre' => "Prueba {$sufijo}", 'grado' => '6°'], $docente);
    $grupo = datos($r)['grupo'] ?? [];
    $grupoId = (int) ($grupo['id'] ?? 0);
    comprobar('Crear grupo -> 201 con código de 6 caracteres', $r['estado'] === 201 && preg_match('/^[A-Z2-9]{6}$/', $grupo['codigo'] ?? '') === 1, $r);
    $r = llamar('POST', "/grupos/{$grupoId}/codigo", null, $docente);
    $codigo = datos($r)['grupo']['codigo'] ?? '';
    comprobar('Código nuevo', $r['estado'] === 200 && $codigo !== $grupo['codigo'], $r);
    llamar('PUT', "/grupos/{$grupoId}/activo", ['activo' => false], $docente);
    $r = llamar('POST', '/grupos/unirse', ['codigoGrupo' => $codigo], $alumno);
    comprobar('Con el grupo inactivo, el código no sirve -> 422', $r['estado'] === 422, $r);
    llamar('PUT', "/grupos/{$grupoId}/activo", ['activo' => true], $docente);
    $r = llamar('POST', '/grupos/unirse', ['codigoGrupo' => strtolower($codigo)], $alumno);
    comprobar('El alumno se une con el código (sin importar mayúsculas)', $r['estado'] === 200 && (datos($r)['grupo']['id'] ?? 0) === $grupoId, $r);
    $r = llamar('GET', "/grupos/{$grupoId}", null, $docente);
    comprobar('El grupo muestra a su alumno', $r['estado'] === 200 && count(datos($r)['alumnosLista'] ?? []) === 1, $r);

    echo "\n== Cursos ==\n";
    $r = llamar('POST', '/cursos', ['titulo' => "Curso de prueba {$sufijo}", 'descripcion' => '<b>Ahorro</b> en el salón.'], $docente);
    $cursoId = (int) (datos($r)['curso']['id'] ?? 0);
    comprobar('Crear curso en borrador (sin HTML), con 25 puntos fijos', $r['estado'] === 201 && datos($r)['curso']['estado'] === 'guardado'
        && datos($r)['curso']['descripcion'] === 'Ahorro en el salón.' && datos($r)['curso']['puntos'] === 25, $r);
    $r = llamar('POST', "/cursos/{$cursoId}/publicar", ['grupos' => [$grupoId]], $docente);
    comprobar('Publicar sin evaluación ni lecciones -> 409', $r['estado'] === 409 && codigo($r) === 'CURSO_INCOMPLETO'
        && str_contains($r['json']['error']['mensaje'] ?? '', 'evaluación') && str_contains($r['json']['error']['mensaje'] ?? '', 'lección'), $r);
    $r = llamar('POST', "/cursos/{$cursoId}/sesiones", ['titulo' => 'Ab'], $docente);
    comprobar('Lección sin título válido -> 422', $r['estado'] === 422 && isset($r['json']['error']['campos']['titulo']), $r);
    $r = llamar('POST', "/cursos/{$cursoId}/sesiones", ['titulo' => 'Apaga la luz', 'resumen' => 'Lo que hacemos al salir.'], $docente);
    $sesion = datos($r)['sesion'] ?? [];
    $sesionId = (int) ($sesion['id'] ?? 0);
    comprobar('Agregar lección: empieza sin bloques', $r['estado'] === 201 && $sesion['numero'] === 1 && $sesion['bloques'] === [], $r);
    $r = llamar('POST', "/cursos/{$cursoId}/sesiones", ['titulo' => 'Desconecta'], $docente);
    $sesion2 = (int) (datos($r)['sesion']['id'] ?? 0);
    $r = llamar('PUT', "/sesiones/{$sesionId}", ['titulo' => 'Apaga la luz', 'resumen' => 'Lo que hacemos al salir.',
        'bloques' => [['tipo' => 'texto', 'texto' => 'Cuando salimos apagamos la luz.'], ['tipo' => 'lista', 'elementos' => []]]], $docente);
    comprobar('Lista sin elementos -> 422 con el número del bloque', $r['estado'] === 422
        && str_starts_with($r['json']['error']['campos']['bloques'] ?? '', 'Bloque 2'), $r);
    $r = llamar('PUT', "/sesiones/{$sesionId}", ['titulo' => 'Apaga la luz', 'resumen' => 'Lo que hacemos al salir.',
        'bloques' => [['tipo' => 'imagen', 'imagen' => str_repeat('a', 32) . '.jpg']]], $docente);
    comprobar('Imagen que no se subió -> 422', $r['estado'] === 422 && isset($r['json']['error']['campos']['bloques']), $r);
    $png = base64_encode((string) file_get_contents(dirname(__DIR__, 2) . '/database/seeders/demo/reto_luz_natural.jpg'));
    $r = llamar('POST', "/sesiones/{$sesionId}/imagenes", ['imagenBase64' => $png], $docente);
    $imagen = (string) (datos($r)['imagen'] ?? '');
    comprobar('Subir una imagen para un bloque', $r['estado'] === 201 && preg_match('/^[a-f0-9]{32}\.jpg$/', $imagen) === 1, $r);
    $r = llamar('PUT', "/sesiones/{$sesionId}", ['titulo' => 'Apaga la luz', 'resumen' => 'Lo que hacemos al salir.', 'bloques' => [
        ['tipo' => 'texto', 'texto' => "Cuando salimos del salón <b>apagamos</b> la luz.\n\nAsí ahorramos energía."],
        ['tipo' => 'nota', 'tono' => 'consejo', 'titulo' => 'Tip', 'texto' => 'Revisa los ventiladores también.'],
        ['tipo' => 'lista', 'titulo' => 'Antes de salir', 'elementos' => ['Luces', ' ', 'Proyector']],
        ['tipo' => 'imagen', 'imagen' => $imagen, 'pie' => 'Un salón con luz natural'],
    ]], $docente);
    $b = datos($r)['sesion']['bloques'] ?? [];
    comprobar('Guardar bloques: texto sin HTML, nota, lista sin vacíos e imagen', $r['estado'] === 200 && count($b) === 4
        && $b[0]['texto'] === "Cuando salimos del salón apagamos la luz.\n\nAsí ahorramos energía." && $b[2]['elementos'] === ['Luces', 'Proyector']
        && $b[3]['imagen'] === $imagen && (datos($r)['sesion']['minutos'] ?? 0) === 1, $r);
    $r = llamar('PUT', "/sesiones/{$sesion2}", ['titulo' => 'Desconecta', 'bloques' => [['tipo' => 'texto', 'texto' => 'Desconecta los cargadores.']]], $docente);
    $r = llamar('PUT', "/sesiones/{$sesionId}/repaso", ['enunciado' => 'Apagar la luz ahorra energía.', 'tipo' => 'verdadero_falso', 'correcta' => 'verdadero'], $docente);
    comprobar('Pregunta rápida de la lección', $r['estado'] === 200 && (datos($r)['pregunta']['opciones'][0]['correcta'] ?? false) === true, $r);
    $r = llamar('PUT', "/sesiones/{$sesionId}/repaso", ['enunciado' => '¿Qué apagamos al salir?', 'tipo' => 'opcion_multiple', 'opciones' => ['La luz', 'Nada'], 'correcta' => 0], $docente);
    $r = llamar('GET', "/sesiones/{$sesionId}", null, $docente);
    comprobar('La pregunta rápida se reemplaza (una por lección)', $r['estado'] === 200 && (datos($r)['repaso']['enunciado'] ?? '') === '¿Qué apagamos al salir?', $r);
    $r = llamar('POST', "/cursos/{$cursoId}/evaluacion/preguntas", ['enunciado' => '¿Qué hacemos al salir?', 'tipo' => 'opcion_multiple',
        'opciones' => ['Apagar la luz'], 'correcta' => 0], $docente);
    comprobar('Opción múltiple con una sola opción -> 422', $r['estado'] === 422 && isset($r['json']['error']['campos']['opciones']), $r);
    $evaluacion = [
        ['enunciado' => '¿Qué hacemos al salir?', 'tipo' => 'opcion_multiple', 'opciones' => ['Dejar todo prendido', 'Apagar la luz', 'Abrir el refri'], 'correcta' => 1],
        ['enunciado' => 'Apagar la luz ahorra energía.', 'tipo' => 'verdadero_falso', 'correcta' => 'verdadero'],
    ];
    foreach ($evaluacion as $p) {
        $r = llamar('POST', "/cursos/{$cursoId}/evaluacion/preguntas", $p, $docente);
    }
    $idVf = (int) (datos($r)['pregunta']['id'] ?? 0);
    comprobar('Agregar preguntas a la evaluación', $r['estado'] === 201 && (datos($r)['pregunta']['opciones'][0]['correcta'] ?? false) === true, $r);
    $r = llamar('POST', "/cursos/{$cursoId}/publicar", ['grupos' => [$grupoId]], $docente);
    comprobar('Con 2 preguntas aún no se publica (mínimo 3) -> 409', $r['estado'] === 409 && str_contains($r['json']['error']['mensaje'] ?? '', 'al menos 3'), $r);
    $r = llamar('POST', "/cursos/{$cursoId}/evaluacion/preguntas", ['enunciado' => 'Un cargador sin celular no gasta.', 'tipo' => 'verdadero_falso', 'correcta' => 'falso'], $docente);
    $r = llamar('GET', "/cursos/{$cursoId}/evaluacion", null, $docente);
    comprobar('La evaluación del docente trae las respuestas correctas', $r['estado'] === 200 && count(datos($r)['preguntas'] ?? []) === 3
        && array_key_exists('correcta', datos($r)['preguntas'][0]['opciones'][0] ?? []), $r);
    $r = llamar('POST', "/cursos/{$cursoId}/publicar", ['grupos' => [1]], $admin);
    comprobar('Solo el Docente publica -> 403', $r['estado'] === 403, $r);
    $r = llamar('POST', "/cursos/{$cursoId}/publicar", ['grupos' => [$grupoId]], $docente);
    comprobar('Publicar en el grupo', $r['estado'] === 200 && datos($r)['curso']['estado'] === 'publicado', $r);
    $r = llamar('PUT', "/preguntas/{$idVf}", ['enunciado' => 'Cambio', 'tipo' => 'verdadero_falso', 'correcta' => 'falso'], $docente);
    comprobar('Ya publicado no se edita el contenido -> 409', $r['estado'] === 409 && codigo($r) === 'CURSO_PUBLICADO', $r);

    echo "\n== Alumno ==\n";
    $r = llamar('GET', '/mis-cursos', null, $alumno);
    $cursos = array_column(datos($r)['cursos'] ?? [], null, 'id');
    $c = $cursos[$cursoId] ?? [];
    comprobar('El curso aparece en la app: paso "inicial" y lecciones bloqueadas', $r['estado'] === 200 && ($c['paso'] ?? '') === 'inicial'
        && array_column($c['lecciones'] ?? [], 'estado') === ['bloqueada', 'bloqueada'] && $c['avance'] === 0, $r);
    $r = llamar('GET', "/mis-sesiones/{$sesionId}", null, $alumno);
    comprobar('Lección bloqueada antes de la evaluación inicial -> 409 con el motivo', $r['estado'] === 409 && codigo($r) === 'LECCION_BLOQUEADA'
        && str_contains($r['json']['error']['mensaje'] ?? '', 'evaluación inicial'), $r);
    $r = llamar('POST', "/mis-cursos/{$cursoId}/evaluacion/final", ['respuestas' => []], $alumno);
    comprobar('La final antes de la inicial -> 409', $r['estado'] === 409 && codigo($r) === 'EVALUACION_BLOQUEADA', $r);
    $r = llamar('GET', "/mis-cursos/{$cursoId}/evaluacion", null, $alumno);
    $ev = datos($r);
    comprobar('Le toca la evaluación inicial, sin las respuestas correctas', $r['estado'] === 200 && ($ev['momento'] ?? '') === 'inicial'
        && count($ev['preguntas'] ?? []) === 3 && !array_key_exists('correcta', $ev['preguntas'][0]['opciones'][0] ?? ['correcta' => 1]), $r);
    $r = llamar('POST', "/mis-cursos/{$cursoId}/evaluacion/inicial", ['respuestas' => []], $alumno);
    comprobar('Sin contestar todo -> 422', $r['estado'] === 422, $r);
    // Inicial: solo acierta la tercera (Falso)
    $elegir = static fn (array $preguntas, array $indices): array => array_map(
        static fn (array $p, int $i): array => ['preguntaId' => $p['id'], 'opcionId' => $p['opciones'][$i]['id']], $preguntas, $indices);
    $r = llamar('POST', "/mis-cursos/{$cursoId}/evaluacion/inicial", ['respuestas' => $elegir($ev['preguntas'], [0, 1, 1])], $alumno);
    comprobar('Inicial calificada (33.33) sin revelar las respuestas', $r['estado'] === 201 && datos($r)['calificacion'] == 33.33
        && datos($r)['correctas'] === 1 && datos($r)['detalle'] === [] && datos($r)['puntosGanados'] === 0, $r);
    $r = llamar('POST', "/mis-cursos/{$cursoId}/evaluacion/inicial", ['respuestas' => $elegir($ev['preguntas'], [0, 1, 1])], $alumno);
    comprobar('No se contesta dos veces -> 409', $r['estado'] === 409 && codigo($r) === 'YA_CONTESTADO', $r);
    $r = llamar('GET', "/mis-sesiones/{$sesion2}", null, $alumno);
    comprobar('La lección 2 espera a la 1 -> 409', $r['estado'] === 409 && str_contains($r['json']['error']['mensaje'] ?? '', 'lección 1'), $r);
    $r = llamar('GET', "/mis-sesiones/{$sesionId}", null, $alumno);
    $l = datos($r);
    comprobar('Lección 1: bloques, siguiente y pregunta rápida con su respuesta', $r['estado'] === 200 && count($l['bloques'] ?? []) === 4
        && ($l['siguiente']['id'] ?? 0) === $sesion2 && ($l['totalLecciones'] ?? 0) === 2 && ($l['repaso']['opciones'][0]['correcta'] ?? false) === true, $r);
    $r = llamar('GET', "/lecciones/imagenes/{$imagen}", null, $alumno);
    comprobar('El alumno descarga la imagen del bloque', $r['estado'] === 200, $r);
    $r = llamar('GET', '/lecciones/imagenes/..%2F..%2Fconfig.jpg', null, $alumno);
    comprobar('Nombre de imagen inválido -> 404', $r['estado'] === 404, $r);
    $r = llamar('POST', "/mis-cursos/{$cursoId}/evaluacion/final", ['respuestas' => $elegir($ev['preguntas'], [1, 0, 1])], $alumno);
    comprobar('La final espera a las lecciones -> 409 diciendo en cuál va', $r['estado'] === 409 && codigo($r) === 'EVALUACION_BLOQUEADA'
        && str_contains($r['json']['error']['mensaje'] ?? '', 'lección 1 de 2'), $r);
    $r = llamar('POST', "/mis-sesiones/{$sesionId}/terminar", null, $alumno);
    comprobar('Terminar la lección 1: sigue la 2', $r['estado'] === 200 && datos($r)['leccionesTerminadas'] === 1 && (datos($r)['siguiente']['id'] ?? 0) === $sesion2, $r);
    $r = llamar('POST', "/mis-sesiones/{$sesion2}/terminar", null, $alumno);
    comprobar('Terminar la última: toca la evaluación final', $r['estado'] === 200 && datos($r)['paso'] === 'final' && datos($r)['siguiente'] === null, $r);
    $antes = (int) (datos(llamar('GET', '/mis-cursos', null, $alumno))['puntos'] ?? 0);
    $r = llamar('POST', "/mis-cursos/{$cursoId}/evaluacion/final", ['respuestas' => $elegir($ev['preguntas'], [1, 0, 1])], $alumno);
    comprobar('Final 100: curso terminado, comparación con la inicial y 25 puntos', $r['estado'] === 201 && datos($r)['calificacion'] == 100
        && datos($r)['calificacionInicial'] == 33.33 && datos($r)['mejora'] == 66.67 && datos($r)['cursoTerminado'] === true
        && count(datos($r)['detalle']) === 3 && datos($r)['puntosGanados'] === 25 && datos($r)['puntosTotales'] === $antes + 25, $r);
    $r = llamar('GET', "/mis-cursos/{$cursoId}", null, $alumno);
    comprobar('El curso queda terminado al 100 %', $r['estado'] === 200 && datos($r)['paso'] === 'terminado' && datos($r)['avance'] === 100
        && (datos($r)['evaluacionFinal']['calificacion'] ?? 0) == 100, $r);
    $r = llamar('GET', "/mis-cursos/{$cursoId}/evaluacion", null, $alumno);
    comprobar('Ya no hay evaluación que contestar -> 409', $r['estado'] === 409 && codigo($r) === 'YA_CONTESTADO', $r);
    $r = llamar('POST', "/cursos/{$cursoId}/borrador", null, $docente);
    comprobar('Con avance ya no vuelve a borrador -> 409', $r['estado'] === 409 && codigo($r) === 'CURSO_CON_AVANCE', $r);

    // Los retos (envío y validación) se prueban en humo_fase10.php
    $r = llamar('GET', '/mis-retos', null, $alumno);
    comprobar('Retos de su grupo nuevo: ninguno publicado aún', $r['estado'] === 200 && (datos($r)['retos'] ?? null) === [], $r);
    $r = llamar('GET', '/posiciones', null, $alumno);
    comprobar('Posiciones de su grupo, marcándolo a él', $r['estado'] === 200 && (datos($r)['grupo']['id'] ?? 0) === $grupoId
        && (datos($r)['posiciones'][0]['esTu'] ?? false) === true, $r);
    $r = llamar('GET', '/recomendaciones?tipo=hogar', null, $alumno);
    comprobar('Recomendaciones para el hogar', $r['estado'] === 200 && count(datos($r)) > 0
        && array_unique(array_column(datos($r), 'tipo')) === ['hogar'], $r);

    echo "\n== Avance ==\n";
    $r = llamar('GET', '/avance', null, $alumno);
    comprobar('El alumno no ve el avance de la web -> 403', $r['estado'] === 403, $r);
    $r = llamar('GET', '/avance', null, $docente);
    $porId = array_column(datos($r)['grupos'] ?? [], null, 'id');
    comprobar('Avance del grupo de prueba: 100 % y mejora de 66.7 puntos', $r['estado'] === 200
        && ($porId[$grupoId]['avance'] ?? null) == 100 && ($porId[$grupoId]['mejora'] ?? null) == 66.7, $r);
    comprobar('Se señalan grupos con menor desempeño', count(array_filter(datos($r)['grupos'], static fn ($g): bool => $g['necesitaApoyo'])) >= 1, $r);
    $r = llamar('GET', "/avance/grupos/{$grupoId}", null, $admin);
    comprobar('Detalle de un grupo: resultados por curso', $r['estado'] === 200 && (datos($r)['alumnos'][0]['lugar'] ?? 0) === 1
        && (datos($r)['cursos'][0]['promedioInicial'] ?? null) == 33.3 && (datos($r)['cursos'][0]['promedioFinal'] ?? null) == 100
        && (datos($r)['cursos'][0]['terminaron'] ?? 0) === 1, $r);
    comprobar('Cursos terminados por alumno en el detalle del grupo', datos($r)['cursosPublicados'] === 1
        && (datos($r)['alumnos'][0]['cursos'] ?? null) === 1 && (datos($r)['alumnos'][0]['cursosTerminados'] ?? []) === ["Curso de prueba {$sufijo}"], $r);

    echo "\n== Avance de los alumnos en un curso ==\n";
    $r = llamar('GET', "/cursos/{$cursoId}/avance", null, $docente);
    $a = datos($r);
    comprobar('Quién terminó el curso, con inicial, final y mejora', $r['estado'] === 200 && ($a['grupo']['id'] ?? 0) === $grupoId
        && $a['resumen']['terminaron'] === 1 && ($a['alumnos'][0]['estado'] ?? '') === 'terminado' && $a['alumnos'][0]['lecciones'] === 2
        && $a['alumnos'][0]['terminadoEn'] !== null && $a['alumnos'][0]['inicial'] == 33.3 && $a['alumnos'][0]['final'] == 100
        && $a['alumnos'][0]['mejora'] == 66.7, $r);
    $r = llamar('GET', "/cursos/{$cursoId}/avance?grupo=1", null, $docente);
    comprobar('Grupo donde no está publicado -> 404', $r['estado'] === 404, $r);
    $r = llamar('GET', "/cursos/{$cursoId}/avance", null, $admin);
    comprobar('Solo el Docente ve el avance de su curso -> 403', $r['estado'] === 403, $r);
    $r = llamar('GET', "/cursos/{$cursoId}/avance", null, $alumno);
    comprobar('El alumno no lo ve -> 403', $r['estado'] === 403, $r);
} finally {
    echo "\nLimpiando grupo y curso de prueba y restaurando la demostración...\n";
    $pdo = App\Support\BaseDatos::conexion();
    if ($cursoId > 0) {
        $sesiones = implode(',', array_map('intval', $pdo->query("SELECT pkSesion FROM sesiones WHERE fkCurso = {$cursoId}")->fetchAll(PDO::FETCH_COLUMN))) ?: '0';
        $pdo->exec("DELETE i FROM intentos_cuestionario i JOIN cuestionarios q ON q.pkCuestionario = i.fkCuestionario WHERE q.fkCurso = {$cursoId}");
        $pdo->exec("DELETE FROM avance_sesion WHERE fkSesion IN ({$sesiones})");
        $pdo->exec("DELETE FROM puntos_impacto WHERE origen = 'curso' AND id_origen = {$cursoId}");
        $pdo->exec("DELETE FROM cursos WHERE pkCurso = {$cursoId}");
    }
    if (!empty($imagen)) {
        @unlink(dirname(__DIR__, 2) . '/storage/app/fotos/lecciones/' . $imagen);
    }
    if ($grupoId > 0) {
        $pdo->exec("DELETE FROM alumno_grupo WHERE fkGrupo = {$grupoId}");
        $pdo->exec("DELETE FROM grupos WHERE pkGrupo = {$grupoId}");
    }
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($demo));
}

echo "\n" . ($fallas === 0 ? "Todo bien: {$total} comprobaciones." : "{$fallas} de {$total} comprobaciones fallaron.") . "\n";
exit($fallas === 0 ? 0 : 1);
