<?php

declare(strict_types=1);

/**
 * Datos de DEMOSTRACIÓN del recurso pedagógico (solo para desarrollo).
 *
 * Registra 48 alumnos de prueba (6 en cada uno de los grupos 1° A a 4° B) y simula, con el
 * MISMO servicio que usa la app móvil, que contestan la evaluación inicial de los cursos
 * publicados en su grupo, leen sus lecciones, contestan la evaluación final y envían retos. Cada grupo tiene un desempeño distinto para que el
 * avance y los grupos con menor desempeño se vean como en uso real. Siempre genera los
 * mismos resultados (semilla fija).
 *
 * Retos: el docente de demostración tiene 4 retos (3 publicados en 1° A a 4° B, uno ya vencido,
 * y uno en borrador). Los alumnos los envían (algunos con foto de database/seeders/demo/reto_*.jpg) y
 * el docente valida la mayoría, rechaza algunos y deja otros por validar. Sin avisos ni push.
 *
 * Cuentas: alumno.demo.01@escuela.edu.mx ... alumno.demo.48@escuela.edu.mx, con la contraseña de las cuentas de prueba.
 *
 * Uso (desde la carpeta del proyecto):
 *   C:\xampp\php\php.exe database\seeders\demo_aprendizaje.php            carga los alumnos y su avance
 *   C:\xampp\php\php.exe database\seeders\demo_aprendizaje.php --quitar   los borra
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
use App\Repositories\PdoGrupoRepository;
use App\Repositories\PdoProgresoRepository;
use App\Repositories\PdoRetoRepository;
use App\Repositories\PdoUsuarioRepository;
use App\Services\RetoService;
use App\Support\BaseDatos;

const PREFIJO = 'alumno.demo.';
const CONTRASENA = 'EcoMbrq#1628'; // la de las cuentas de prueba (database/README.md)
const DOCENTE = 'docente.demo@escuela.edu.mx';
// Retos del docente: [título, qué hacer, tipo, días para la fecha límite (null = sin fecha), publicado]
const RETOS = [
    ['Guardián de la luz', 'Al salir al recreo, revisa que las luces del salón queden apagadas si no se necesitan.', 'escuela', null, true],
    ['Desconecta en casa', 'Con ayuda de un adulto, desconecta los cargadores que no se estén usando.', 'hogar', 12, true],
    ['Aprovecha el sol', 'Abre cortinas y ventanas para usar la luz natural en lugar de prender focos.', 'escuela', -3, true],
    ['Noche sin pantallas', 'Elige con tu familia una noche para apagar televisión y consolas una hora antes de dormir.', 'hogar', null, false],
];
const FOTOS_RETO = ['Guardián de la luz' => 'reto_luces_apagadas', 'Desconecta en casa' => 'reto_cargadores', 'Aprovecha el sol' => 'reto_luz_natural'];
const COMENTARIOS = ['Apagué las luces del salón antes de salir.', 'Lo hice con mi mamá.', 'Ya lo hice dos veces esta semana.', 'Le avisé a mi maestra.'];
const MOTIVOS = ['La foto no se ve clara; tómala de nuevo con más luz.', 'Falta la foto de la evidencia.', 'La foto no corresponde a este reto.'];

set_exception_handler(static function (Throwable $e): void {
    $campos = $e instanceof \App\Http\ApiException ? json_encode($e->campos, JSON_UNESCAPED_UNICODE) : '';
    fwrite(STDERR, $e->getMessage() . ' ' . $campos . "\n");
    exit(1);
});

$pdo = BaseDatos::conexion();

// ---------------------------------------------------------------- limpiar
$ids = $pdo->query("SELECT pkUsuario FROM usuarios WHERE correo LIKE '" . PREFIJO . "%'")->fetchAll(PDO::FETCH_COLUMN);
if ($ids !== []) {
    $lista = implode(',', array_map('intval', $ids));
    $pdo->beginTransaction();
    $fotos = (new Contenedor())->fotos();
    foreach ($pdo->query("SELECT foto_url FROM envios_reto WHERE foto_url IS NOT NULL AND fkAlumno IN ({$lista})")->fetchAll(PDO::FETCH_COLUMN) as $foto) {
        $fotos->borrar($foto);
    }
    foreach (['puntos_impacto', 'envios_reto', 'avance_sesion', 'intentos_cuestionario', 'alumno_grupo'] as $tabla) {
        $pdo->exec("DELETE FROM {$tabla} WHERE fkAlumno IN ({$lista})");
    }
    $pdo->exec("DELETE FROM tokens_api WHERE fkUsuario IN ({$lista})");
    $pdo->exec("DELETE FROM usuarios WHERE pkUsuario IN ({$lista})");
    $pdo->commit();
}
if (in_array('--quitar', $argv, true)) {
    echo "Alumnos de demostración quitados.\n";
    exit(0);
}

// ---------------------------------------------------------------- cargar
mt_srand(2026);
$contenedor = new Contenedor();
$cuentas = $contenedor->cuentaService();
$aprendizaje = $contenedor->aprendizajeService();
$usuarios = new PdoUsuarioRepository();
// Sin repositorio de avisos: la demostración no manda avisos ni push.
$retoService = new RetoService(new PdoRetoRepository(), new PdoGrupoRepository(), new PdoProgresoRepository(), $contenedor->fotos(), null);

// Retos del docente de demostración (se vuelven a crear en cada carga).
$docente = $usuarios->buscarPorId((int) $pdo->query("SELECT pkUsuario FROM usuarios WHERE correo = '" . DOCENTE . "'")->fetchColumn());
$titulos = implode(',', array_map(static fn (array $r): string => $pdo->quote($r[0]), RETOS));
$pdo->exec("DELETE FROM retos_ahorro WHERE fkDocente = {$docente->id} AND titulo IN ({$titulos})");
$retosDemo = [];
foreach (RETOS as [$titulo, $descripcion, $tipo, $dias, $publicado]) {
    $id = $retoService->crear($docente, ['titulo' => $titulo, 'descripcion' => $descripcion, 'tipo' => $tipo,
        'fechaLimite' => $dias !== null && $dias > 0 ? (new DateTimeImmutable("+{$dias} days"))->format('Y-m-d') : null])['id'];
    if ($publicado) {
        $retoService->publicar($docente, $id, range(1, 8));
    }
    $retosDemo[$titulo] = ['id' => $id, 'dias' => $dias];
}

$nombres = ['Ana', 'Luis', 'Sofía', 'Diego', 'Valeria', 'Mateo', 'Camila', 'Santiago', 'Regina', 'Emiliano', 'Ximena', 'Leonardo',
    'Renata', 'Sebastián', 'Fernanda', 'Iker', 'Daniela', 'Gael', 'Mariana', 'Thiago', 'Paula', 'Bruno', 'Abril', 'Matías'];
$apellidos = ['Hernández', 'García', 'Martínez', 'López', 'González', 'Pérez', 'Rodríguez', 'Sánchez', 'Ramírez', 'Cruz', 'Flores', 'Gómez'];

// grupo => [participación (probabilidad de avanzar cada paso), acierto inicial, acierto final, probabilidad de cada reto]
$perfiles = [
    1 => [0.95, 0.40, 0.85, 0.55],  // 1° A
    2 => [0.55, 0.35, 0.60, 0.25],  // 1° B  (le cuesta)
    3 => [0.90, 0.50, 0.90, 0.60],  // 2° A
    4 => [0.85, 0.45, 0.80, 0.45],  // 2° B
    5 => [0.45, 0.30, 0.55, 0.20],  // 3° A  (le cuesta)
    6 => [0.80, 0.55, 0.85, 0.50],  // 3° B
    7 => [1.00, 0.60, 0.95, 0.70],  // 4° A  (el mejor)
    8 => [0.70, 0.40, 0.70, 0.35],  // 4° B
];
$codigos = array_column($pdo->query('SELECT pkGrupo, codigo_acceso FROM grupos WHERE pkGrupo <= 8')->fetchAll(), 'codigo_acceso', 'pkGrupo');

$probabilidad = static fn (float $p): bool => mt_rand() / mt_getrandmax() < $p;
$alumnosCreados = 0;
$cursosTerminados = 0;
$retosCompletados = 0;

// Contesta la evaluación con la probabilidad de acierto dada.
$contestar = static function ($alumno, int $cursoId, string $momento, float $acierto) use ($aprendizaje, $pdo, $probabilidad): array {
    $respuestas = [];
    foreach ($aprendizaje->evaluacion($alumno, $cursoId)['preguntas'] as $p) {
        $correcta = (int) $pdo->query('SELECT pkOpcionPregunta FROM opciones_pregunta WHERE es_correcta = TRUE AND fkPregunta = ' . (int) $p['id'])->fetchColumn();
        $otras = array_values(array_filter(array_column($p['opciones'], 'id'), static fn ($o): bool => $o !== $correcta));
        $respuestas[] = ['preguntaId' => $p['id'], 'opcionId' => $probabilidad($acierto) ? $correcta : $otras[mt_rand(0, count($otras) - 1)]];
    }
    return $aprendizaje->responder($alumno, $cursoId, $momento, $respuestas);
};

foreach ($perfiles as $grupoId => [$participa, $aciertoInicial, $aciertoFinal, $haceRetos]) {
    for ($i = 1; $i <= 6; $i++) {
        $numero = str_pad((string) ($alumnosCreados + 1), 2, '0', STR_PAD_LEFT);
        $r = $cuentas->registrarAlumno([
            'nombre' => $nombres[$alumnosCreados % count($nombres)],
            'apellido' => $apellidos[($alumnosCreados * 7) % count($apellidos)],
            'telefono' => '77155502' . $numero,   // ficticio: 7715550201 a 7715550248
            'correo' => PREFIJO . $numero . '@escuela.edu.mx', 'contrasena' => CONTRASENA, 'codigoGrupo' => $codigos[$grupoId],
        ]);
        $alumno = $usuarios->buscarPorId((int) $r['usuario']['id']);
        $alumnosCreados++;

        // Cursos: evaluación inicial -> lecciones en orden -> evaluación final.
        // Algunos no empiezan y otros se quedan a medias, como pasa en la vida real.
        foreach ($aprendizaje->misCursos($alumno)['cursos'] as $curso) {
            if ($curso['preguntas'] === 0 || !$probabilidad($participa)) {
                continue;
            }
            $contestar($alumno, $curso['id'], 'inicial', $aciertoInicial);
            $todas = true;
            foreach ($curso['lecciones'] as $leccion) {
                if (!$probabilidad(0.5 + $participa / 2)) {
                    $todas = false;
                    break;
                }
                $aprendizaje->terminarSesion($alumno, $leccion['id']);
            }
            if ($todas && $probabilidad(0.9)) {
                $contestar($alumno, $curso['id'], 'final', $aciertoFinal);
                $cursosTerminados++;
            }
        }
        foreach ($retoService->delAlumno($alumno)['retos'] as $reto) {
            if ($reto['puedeEnviar'] && $probabilidad($haceRetos)) {
                // La foto es obligatoria: la del reto o, si no tiene una propia, la de luces apagadas
                $foto = base64_encode((string) file_get_contents(__DIR__ . '/demo/' . (FOTOS_RETO[$reto['titulo']] ?? 'reto_luces_apagadas') . '.jpg'));
                $retoService->enviar($alumno, $reto['id'], ['fotoBase64' => $foto, 'comentario' => $probabilidad(0.4) ? COMENTARIOS[mt_rand(0, count(COMENTARIOS) - 1)] : null]);
                $retosCompletados++;
            }
        }
    }
}

// Revisión del docente: valida la mayoría, rechaza algunos y deja otros por validar.
$validados = $rechazados = 0;
foreach ($retoService->envios($docente, 'por_validar', null, null) as $envio) {
    $suerte = mt_rand(1, 100);
    if ($suerte <= 65) {
        $retoService->validar($docente, $envio['id']);
        $validados++;
    } elseif ($suerte <= 77) {
        $retoService->rechazar($docente, $envio['id'], MOTIVOS[mt_rand(0, count(MOTIVOS) - 1)]);
        $rechazados++;
    }
}

// Fechas repartidas en los últimos dos meses para que el avance se vea natural y los
// reportes por periodo muestren diferencias. La evaluación inicial de un curso queda hace
// 12 a 56 días; cada lección, dos días después de la anterior, y la final, dos días después
// de la última lección. Los puntos del curso llevan la fecha de la evaluación final.
$lista = implode(',', array_map('intval', $pdo->query("SELECT pkUsuario FROM usuarios WHERE correo LIKE '" . PREFIJO . "%'")->fetchAll(PDO::FETCH_COLUMN)));
$pdo->exec("UPDATE intentos_cuestionario i JOIN cuestionarios q ON q.pkCuestionario = i.fkCuestionario
               SET i.iniciado_en = NOW() - INTERVAL ((i.fkAlumno * 7 + q.fkCurso * 11) MOD 45 + 12) DAY - INTERVAL (i.fkAlumno MOD 9) HOUR
                                 + INTERVAL IF(i.momento = 'final', (SELECT COUNT(*) FROM sesiones s WHERE s.fkCurso = q.fkCurso) * 2 + 2, 0) DAY,
                   i.terminado_en = i.iniciado_en
             WHERE i.fkAlumno IN ({$lista})");
$pdo->exec("UPDATE intentos_cuestionario SET terminado_en = iniciado_en + INTERVAL 6 MINUTE WHERE fkAlumno IN ({$lista})");
$pdo->exec("UPDATE avance_sesion a JOIN sesiones s ON s.pkSesion = a.fkSesion
               JOIN cuestionarios q ON q.fkCurso = s.fkCurso AND q.tipo = 'evaluacion'
               JOIN intentos_cuestionario i ON i.fkCuestionario = q.pkCuestionario AND i.fkAlumno = a.fkAlumno AND i.momento = 'inicial'
                SET a.completada_en = i.terminado_en + INTERVAL (s.numero * 2) DAY
              WHERE a.fkAlumno IN ({$lista})");
$pdo->exec("UPDATE puntos_impacto p
               JOIN cuestionarios q ON q.fkCurso = p.id_origen AND q.tipo = 'evaluacion'
               JOIN intentos_cuestionario i ON i.fkCuestionario = q.pkCuestionario AND i.fkAlumno = p.fkAlumno AND i.momento = 'final'
                SET p.fecha = i.terminado_en WHERE p.origen = 'curso' AND p.fkAlumno IN ({$lista})");
// Retos: los revisados se enviaron hace 4 a 33 días y se revisaron 1 o 2 días después;
// los que esperan revisión llegaron en los últimos 5 días. Los puntos llevan la fecha de la revisión.
$pdo->exec("UPDATE envios_reto SET enviado_en = enviado_en - INTERVAL (4 + (fkAlumno * 5 + fkReto * 13) MOD 30) DAY - INTERVAL (fkAlumno MOD 9) HOUR
             WHERE estado <> 'por_validar' AND fkAlumno IN ({$lista})");
$pdo->exec("UPDATE envios_reto SET revisado_en = enviado_en + INTERVAL (1 + fkAlumno MOD 2) DAY
             WHERE estado <> 'por_validar' AND fkAlumno IN ({$lista})");
$pdo->exec("UPDATE envios_reto SET enviado_en = enviado_en - INTERVAL ((fkAlumno * 7 + fkReto) MOD 5) DAY - INTERVAL (fkAlumno MOD 9) HOUR
             WHERE estado = 'por_validar' AND fkAlumno IN ({$lista})");
$pdo->exec("UPDATE puntos_impacto p JOIN envios_reto e ON e.fkAlumno = p.fkAlumno AND e.fkReto = p.id_origen
               SET p.fecha = e.revisado_en WHERE p.origen = 'reto' AND p.fkAlumno IN ({$lista})");
// El reto vencido: su fecha límite pasó hace unos días.
foreach ($retosDemo as $r) {
    if ($r['dias'] !== null && $r['dias'] < 0) {
        $pdo->exec('UPDATE retos_ahorro SET fecha_limite = CURDATE() - INTERVAL ' . abs($r['dias']) . " DAY WHERE pkRetoAhorro = {$r['id']}");
    }
}
$pdo->exec("UPDATE alumno_grupo SET desde = desde - INTERVAL 70 DAY WHERE fkAlumno IN ({$lista})");

printf("Listo: %d alumnos (alumno.demo.01@escuela.edu.mx a alumno.demo.%02d@escuela.edu.mx), %d cursos terminados y %d retos enviados (%d validados, %d rechazados, %d por validar).\n",
    $alumnosCreados, $alumnosCreados, $cursosTerminados, $retosCompletados, $validados, $rechazados, $retosCompletados - $validados - $rechazados);
