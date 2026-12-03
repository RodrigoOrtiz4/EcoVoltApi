<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\ApiException;
use App\Models\Usuario;
use App\Repositories\CursoRepository;
use App\Repositories\GrupoRepository;
use App\Repositories\ProgresoRepository;
use App\Support\Constantes;

/**
 * Recurso pedagógico del alumno en la app móvil (RF-024 a RF-032, RF-035; migración 010).
 *
 *   Curso: evaluación INICIAL -> lecciones en orden -> evaluación FINAL (las mismas preguntas).
 *   - Cada paso se abre al terminar el anterior; si algo está bloqueado, la API dice por qué
 *     y en qué paso va el alumno.
 *   - Cada momento de la evaluación se contesta una sola vez y se califica al enviarlo (0 a 100).
 *     En la inicial no se dicen las respuestas correctas (no adelantarle el contenido);
 *     en la final sí, junto con la comparación contra la inicial.
 *   - Al contestar la final el curso queda terminado y da sus puntos fijos (una sola vez).
 *   - La pregunta rápida de una lección es de repaso: llega con su respuesta y no se califica.
 *   - Los retos (envío y validación) están en RetoService.
 *   - La tabla de posiciones es por grupo (RF-028, RF-029).
 */
final class AprendizajeService
{
    public const MOMENTOS = ['inicial', 'final'];

    /** Consejos de ahorro para la escuela y el hogar (RF-030). */
    private const RECOMENDACIONES = [
        ['tipo' => 'escuela', 'titulo' => 'Apaga al salir', 'texto' => 'Si el salón se queda vacío en el recreo, apaga luces y ventiladores.'],
        ['tipo' => 'escuela', 'titulo' => 'Usa la luz del sol', 'texto' => 'Abre cortinas antes de prender focos: en la mañana casi nunca hacen falta.'],
        ['tipo' => 'escuela', 'titulo' => 'Caza fantasmas', 'texto' => 'Proyectores, bocinas y cargadores gastan energía aunque nadie los use. Desconéctalos al final del día.'],
        ['tipo' => 'escuela', 'titulo' => 'Puertas cerradas', 'texto' => 'Con el aire acondicionado encendido, mantén puertas y ventanas cerradas.'],
        ['tipo' => 'hogar', 'titulo' => 'Refrigerador cerrado', 'texto' => 'Piensa qué vas a sacar antes de abrirlo; cada vez que se abre gasta más.'],
        ['tipo' => 'hogar', 'titulo' => 'Cargadores fuera', 'texto' => 'Desconecta el cargador cuando el celular termine de cargar.'],
        ['tipo' => 'hogar', 'titulo' => 'Focos LED', 'texto' => 'Un foco LED gasta mucho menos que uno incandescente y dura más años.'],
        ['tipo' => 'hogar', 'titulo' => 'Pantallas en reposo', 'texto' => 'Apaga la televisión y la consola desde el botón o el contacto, no solo con el control.'],
    ];

    public function __construct(
        private readonly ProgresoRepository $progreso,
        private readonly GrupoRepository $grupos,
        private readonly CursoRepository $cursos
    ) {
    }

    /** GET /mis-cursos: cursos publicados en el grupo del alumno, con sus pasos y su avance. */
    public function misCursos(Usuario $alumno): array
    {
        $grupo = $this->grupoDe($alumno);
        $cursos = [];
        foreach ($this->progreso->cursosDeGrupo((int) $grupo['pkGrupo'], $alumno->id) as $c) {
            $cursos[] = $this->cursoAlumno($c, $alumno);
        }
        return [
            'grupo'  => ['id' => (int) $grupo['pkGrupo'], 'nombre' => $grupo['nombre'], 'grado' => $grupo['grado']],
            'puntos' => $this->progreso->puntosDe($alumno->id),
            'cursos' => $cursos,
        ];
    }

    /** GET /mis-cursos/{id}: un curso con sus pasos y sus lecciones. */
    public function curso(Usuario $alumno, int $cursoId): array
    {
        return $this->cursoAlumno($this->cursoDisponible($alumno, $cursoId), $alumno);
    }

    /**
     * GET /mis-cursos/{id}/evaluacion: preguntas (sin respuestas) del momento que le toca.
     * 409 EVALUACION_BLOQUEADA si aún no termina las lecciones; 409 CURSO_TERMINADO si ya hizo las dos.
     */
    public function evaluacion(Usuario $alumno, int $cursoId): array
    {
        $curso = $this->cursoAlumno($this->cursoDisponible($alumno, $cursoId), $alumno);
        $momento = $this->momentoQueToca($curso);
        return [
            'curso'     => ['id' => $curso['id'], 'titulo' => $curso['titulo']],
            'momento'   => $momento,
            'puntos'    => $curso['puntos'],
            'preguntas' => array_map(static fn (array $p): array => CursoService::preguntaArreglo($p, false),
                $this->cursos->preguntas($this->cursos->evaluacionId($cursoId))),
        ];
    }

    /**
     * POST /mis-cursos/{id}/evaluacion/{momento}  { respuestas: [{ preguntaId, opcionId }] }
     * Se califica al instante. En la final se devuelve qué estuvo bien y la comparación con la inicial.
     */
    public function responder(Usuario $alumno, int $cursoId, string $momento, mixed $respuestas): array
    {
        if (!in_array($momento, self::MOMENTOS, true)) {
            throw ApiException::noEncontrado('Usa "inicial" o "final".');
        }
        $fila = $this->cursoDisponible($alumno, $cursoId);
        $curso = $this->cursoAlumno($fila, $alumno);
        if ($momento === 'inicial' && $curso['paso'] !== 'inicial') {
            throw ApiException::conflicto('YA_CONTESTADO', 'Ya contestaste la evaluación inicial.');
        }
        if ($momento === 'final' && $curso['paso'] !== 'final') {
            $this->momentoQueToca($curso);   // explica por qué no se puede (bloqueada o ya terminada)
            throw ApiException::conflicto('EVALUACION_BLOQUEADA', 'Primero contesta la evaluación inicial.');
        }

        $cuestionarioId = (int) $fila['evaluacion'];
        $preguntas = $this->cursos->preguntas($cuestionarioId);
        $elegidas = $this->validarRespuestas($preguntas, $respuestas);
        $correctas = 0;
        $detalle = [];
        foreach ($preguntas as $p) {
            $correcta = null;
            foreach ($p['opciones'] as $o) {
                if ($o['es_correcta']) {
                    $correcta = (int) $o['pkOpcionPregunta'];
                }
            }
            $acerto = $elegidas[(int) $p['pkPregunta']] === $correcta;
            $correctas += $acerto ? 1 : 0;
            $detalle[] = ['preguntaId' => (int) $p['pkPregunta'], 'opcionElegida' => $elegidas[(int) $p['pkPregunta']], 'opcionCorrecta' => $correcta, 'acerto' => $acerto];
        }
        $calificacion = round($correctas / count($preguntas) * 100, 2);

        if (!$this->progreso->guardarIntento($alumno->id, $cuestionarioId, $momento, $detalle, $calificacion)) {
            throw ApiException::conflicto('YA_CONTESTADO', 'Ya contestaste esta evaluación.');
        }
        $final = $momento === 'final';
        $puntos = 0;
        if ($final && $this->progreso->otorgarPuntos($alumno->id, 'curso', $cursoId, CursoService::PUNTOS_CURSO)) {
            $puntos = CursoService::PUNTOS_CURSO;
        }
        $inicial = $curso['evaluacionInicial']['calificacion'] ?? null;
        return [
            'momento'             => $momento,
            'calificacion'        => $calificacion,
            'correctas'           => $correctas,
            'total'               => count($preguntas),
            // En la inicial no se revelan las respuestas: son las mismas preguntas de la final.
            'detalle'             => $final ? $detalle : [],
            'calificacionInicial' => $final ? $inicial : null,
            'mejora'              => $final && $inicial !== null ? round($calificacion - $inicial, 2) : null,
            'cursoTerminado'      => $final,
            'puntosGanados'       => $puntos,
            'puntosTotales'       => $this->progreso->puntosDe($alumno->id),
        ];
    }

    /**
     * GET /mis-sesiones/{id}: una lección con sus bloques y su pregunta rápida (con la respuesta,
     * porque es de repaso). 409 LECCION_BLOQUEADA si todavía no le toca.
     */
    public function sesion(Usuario $alumno, int $sesionId): array
    {
        [$sesion, $curso, $leccion] = $this->leccionDisponible($alumno, $sesionId);
        $repaso = $this->cursos->repasoId($sesionId);
        $pregunta = $repaso === null ? null : ($this->cursos->preguntas($repaso)[0] ?? null);
        $siguiente = null;
        foreach ($curso['lecciones'] as $l) {
            if ($l['numero'] === $leccion['numero'] + 1) {
                $siguiente = ['id' => $l['id'], 'numero' => $l['numero'], 'titulo' => $l['titulo']];
            }
        }
        return CursoService::sesionArreglo($sesion) + [
            'curso'          => ['id' => $curso['id'], 'titulo' => $curso['titulo']],
            'totalLecciones' => $curso['totalLecciones'],
            'terminada'      => $leccion['estado'] === 'terminada',
            'siguiente'      => $siguiente,
            'repaso'         => $pregunta === null ? null : CursoService::preguntaArreglo($pregunta),
        ];
    }

    /** POST /mis-sesiones/{id}/terminar: marca la lección como leída y dice qué sigue. */
    public function terminarSesion(Usuario $alumno, int $sesionId): array
    {
        [, , $leccion] = $this->leccionDisponible($alumno, $sesionId);
        if ($leccion['estado'] !== 'terminada') {
            $this->progreso->marcarSesion($alumno->id, $sesionId, 'completada');
        }
        $curso = $this->curso($alumno, (int) $this->cursos->sesion($sesionId)['fkCurso']);
        return [
            'leccionesTerminadas' => $curso['leccionesTerminadas'],
            'totalLecciones'      => $curso['totalLecciones'],
            'siguiente'           => $curso['siguienteLeccion'],
            'paso'                => $curso['paso'],
        ];
    }

    /**
     * GET /posiciones?grupo=  Tabla de posiciones de un grupo (RF-028, RF-029).
     * El alumno ve la de su grupo; el docente la de sus grupos; el administrativo, cualquiera.
     */
    public function posiciones(Usuario $usuario, ?int $grupoId): array
    {
        if ($usuario->tieneRol(Constantes::ROL_ALUMNO)) {
            $grupo = $this->grupoDe($usuario);
        } else {
            $grupo = $grupoId === null ? null : $this->grupos->porId($grupoId, $usuario->institucionId);
            if ($grupo === null || ($usuario->tieneRol(Constantes::ROL_DOCENTE) && (int) $grupo['fkDocente'] !== $usuario->id)) {
                throw ApiException::noEncontrado('No encontramos ese grupo.');
            }
        }
        $lugar = 0;
        $anterior = null;
        $tabla = [];
        foreach ($this->progreso->posiciones((int) $grupo['pkGrupo']) as $i => $a) {
            $puntos = (int) $a['puntos'];
            if ($puntos !== $anterior) {
                $lugar = $i + 1; // con empate comparten lugar (1, 2, 2, 4)
                $anterior = $puntos;
            }
            $tabla[] = [
                'lugar'  => $lugar,
                'alumno' => ['id' => (int) $a['pkUsuario'], 'nombre' => trim($a['nombre'] . ' ' . $a['apellido'])],
                'puntos' => $puntos,
                'esTu'   => (int) $a['pkUsuario'] === $usuario->id,
            ];
        }
        return ['grupo' => ['id' => (int) $grupo['pkGrupo'], 'nombre' => $grupo['nombre']], 'posiciones' => $tabla];
    }

    /** GET /recomendaciones?tipo=escuela|hogar (RF-030) */
    public function recomendaciones(?string $tipo): array
    {
        return array_values(array_filter(self::RECOMENDACIONES, static fn (array $r): bool => $tipo === null || $r['tipo'] === $tipo));
    }

    // ---------------------------------------------------------------- privado

    /**
     * Pasos del curso para el alumno:
     *   paso = inicial (falta la evaluación inicial) | lecciones | final (le toca la final) | terminado.
     *   Cada lección: terminada, disponible (la siguiente por leer) o bloqueada.
     *   avance = pasos hechos / (lecciones + 2), en porcentaje.
     */
    private function cursoAlumno(array $c, Usuario $alumno): array
    {
        $inicial = $c['calificacion_inicial'] !== null ? round((float) $c['calificacion_inicial'], 2) : null;
        $final = $c['calificacion_final'] !== null ? round((float) $c['calificacion_final'], 2) : null;
        $lecciones = [];
        $siguiente = null;
        foreach ($this->progreso->sesionesDeCurso((int) $c['pkCurso'], $alumno->id) as $s) {
            $terminada = $s['estado'] === 'completada';
            $estado = $terminada ? 'terminada' : ($inicial !== null && $siguiente === null ? 'disponible' : 'bloqueada');
            $leccion = [
                'id'      => (int) $s['pkSesion'],
                'numero'  => (int) $s['numero'],
                'titulo'  => $s['titulo'],
                'resumen' => $s['resumen'],
                'minutos' => CursoService::minutosLectura(CursoService::bloquesDe($s['bloques'])),
                'estado'  => $estado,
            ];
            if ($estado === 'disponible') {
                $siguiente = ['id' => $leccion['id'], 'numero' => $leccion['numero'], 'titulo' => $leccion['titulo']];
            }
            $lecciones[] = $leccion;
        }
        $total = count($lecciones);
        $terminadas = count(array_filter($lecciones, static fn (array $l): bool => $l['estado'] === 'terminada'));
        $paso = match (true) {
            $final !== null   => 'terminado',
            $inicial === null => 'inicial',
            $terminadas < $total => 'lecciones',
            default => 'final',
        };
        $hechos = ($inicial !== null ? 1 : 0) + $terminadas + ($final !== null ? 1 : 0);
        return [
            'id'                  => (int) $c['pkCurso'],
            'titulo'              => $c['titulo'],
            'descripcion'         => (string) $c['descripcion'],
            'puntos'              => CursoService::PUNTOS_CURSO,
            'preguntas'           => (int) $c['preguntas'],
            'paso'                => $paso,
            'avance'              => (int) round($hechos / ($total + 2) * 100),
            'evaluacionInicial'   => $inicial === null ? null : ['calificacion' => $inicial],
            'evaluacionFinal'     => $final === null ? null : ['calificacion' => $final],
            'totalLecciones'      => $total,
            'leccionesTerminadas' => $terminadas,
            'siguienteLeccion'    => $siguiente,
            'lecciones'           => $lecciones,
        ];
    }

    /** Momento de la evaluación que le toca; si no puede contestar ninguno, 409 con el motivo y su paso. */
    private function momentoQueToca(array $curso): string
    {
        return match ($curso['paso']) {
            'inicial' => 'inicial',
            'final'   => 'final',
            'lecciones' => throw ApiException::conflicto('EVALUACION_BLOQUEADA',
                'La evaluación final se abre al terminar ' . ($curso['totalLecciones'] === 1 ? 'la lección' : 'las ' . $curso['totalLecciones'] . ' lecciones') . '. Vas en la lección '
                . ($curso['siguienteLeccion']['numero'] ?? $curso['leccionesTerminadas']) . ' de ' . $curso['totalLecciones'] . '.'),
            default => throw ApiException::conflicto('YA_CONTESTADO', 'Ya terminaste este curso: contestaste las dos evaluaciones.'),
        };
    }

    /** @return array{0: array, 1: array, 2: array} la lección, el curso del alumno y la lección en sus pasos */
    private function leccionDisponible(Usuario $alumno, int $sesionId): array
    {
        $sesion = $this->progreso->sesionEnGrupo($sesionId, (int) $this->grupoDe($alumno)['pkGrupo']);
        if ($sesion === null) {
            throw ApiException::noEncontrado('Esa lección no está publicada en tu grupo.');
        }
        $curso = $this->curso($alumno, (int) $sesion['fkCurso']);
        $leccion = null;
        foreach ($curso['lecciones'] as $l) {
            if ($l['id'] === $sesionId) {
                $leccion = $l;
            }
        }
        if ($leccion['estado'] === 'bloqueada') {
            throw ApiException::conflicto('LECCION_BLOQUEADA', $curso['paso'] === 'inicial'
                ? 'Primero contesta la evaluación inicial del curso; así sabremos de dónde partes.'
                : 'Primero termina la lección ' . $curso['siguienteLeccion']['numero'] . ': ' . $curso['siguienteLeccion']['titulo'] . '.');
        }
        return [$sesion, $curso, $leccion];
    }

    private function cursoDisponible(Usuario $alumno, int $cursoId): array
    {
        foreach ($this->progreso->cursosDeGrupo((int) $this->grupoDe($alumno)['pkGrupo'], $alumno->id) as $c) {
            if ((int) $c['pkCurso'] === $cursoId) {
                return $c;
            }
        }
        throw ApiException::noEncontrado('Ese curso no está publicado en tu grupo.');
    }

    private function grupoDe(Usuario $alumno): array
    {
        $grupo = $this->grupos->grupoDeAlumno($alumno->id);
        if ($grupo === null || !$grupo['activo']) {
            throw ApiException::conflicto('SIN_GRUPO', 'Únete a un grupo con el código que te dé tu docente.');
        }
        return $grupo;
    }

    /** @return array<int, int> preguntaId => opcionId elegida (todas las preguntas contestadas) */
    private function validarRespuestas(array $preguntas, mixed $respuestas): array
    {
        if ($preguntas === []) {
            throw ApiException::conflicto('SIN_PREGUNTAS', 'Esta evaluación todavía no tiene preguntas.');
        }
        if (!is_array($respuestas)) {
            throw ApiException::validacion(['respuestas' => 'Envía una respuesta por pregunta.']);
        }
        $validas = [];
        foreach ($preguntas as $p) {
            $validas[(int) $p['pkPregunta']] = array_map(static fn (array $o): int => (int) $o['pkOpcionPregunta'], $p['opciones']);
        }
        $elegidas = [];
        foreach ($respuestas as $r) {
            $pregunta = (int) ($r['preguntaId'] ?? 0);
            $opcion = (int) ($r['opcionId'] ?? 0);
            if (isset($validas[$pregunta]) && in_array($opcion, $validas[$pregunta], true)) {
                $elegidas[$pregunta] = $opcion;
            }
        }
        if (count($elegidas) !== count($validas)) {
            throw ApiException::validacion(['respuestas' => 'Contesta todas las preguntas con una de sus opciones.']);
        }
        return $elegidas;
    }
}
