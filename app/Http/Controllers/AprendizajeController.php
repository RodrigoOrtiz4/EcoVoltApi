<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Request;
use App\Http\Response;
use App\Services\AprendizajeService;
use App\Services\AvanceService;
use App\Services\CursoService;
use App\Services\GrupoService;

/**
 * Recurso pedagógico (fase 6). Rutas y permisos en routes/api.php:
 *   Grupos del Docente, cursos y cuestionarios del Docente, lo que usa el alumno
 *   en la app móvil, y el avance y las posiciones para la web.
 */
final class AprendizajeController
{
    public function __construct(
        private readonly GrupoService $grupos,
        private readonly CursoService $cursos,
        private readonly AprendizajeService $aprendizaje,
        private readonly AvanceService $avance
    ) {
    }

    // ------------------------------------------------------------------ grupos

    public function grupos(Request $r): Response
    {
        return Response::ok($this->grupos->listar($r->usuario()));
    }

    public function grupo(Request $r): Response
    {
        return Response::ok($this->grupos->obtener($r->usuario(), $r->parametroEntero('id')));
    }

    public function crearGrupo(Request $r): Response
    {
        return Response::creado(['grupo' => $this->grupos->crear($r->usuario(), $r->cuerpo()), 'mensaje' => '¡Grupo creado!']);
    }

    public function actualizarGrupo(Request $r): Response
    {
        return Response::ok(['grupo' => $this->grupos->actualizar($r->usuario(), $r->parametroEntero('id'), $r->cuerpo()), 'mensaje' => '¡Datos guardados correctamente!']);
    }

    public function activoGrupo(Request $r): Response
    {
        $grupo = $this->grupos->cambiarActivo($r->usuario(), $r->parametroEntero('id'), $r->entrada('activo'));
        return Response::ok(['grupo' => $grupo, 'mensaje' => $grupo['activo'] ? 'Grupo activado.' : 'Grupo desactivado.']);
    }

    public function codigoGrupo(Request $r): Response
    {
        $grupo = $this->grupos->regenerarCodigo($r->usuario(), $r->parametroEntero('id'));
        return Response::ok(['grupo' => $grupo, 'mensaje' => "Código nuevo: {$grupo['codigo']}. El anterior ya no funciona."]);
    }

    public function quitarAlumno(Request $r): Response
    {
        $this->grupos->quitarAlumno($r->usuario(), $r->parametroEntero('id'), $r->parametroEntero('alumnoId'));
        return Response::ok(['mensaje' => 'El alumno salió del grupo.']);
    }

    public function unirse(Request $r): Response
    {
        return Response::ok(['grupo' => $this->grupos->unirse($r->usuario(), $r->entrada('codigoGrupo')), 'mensaje' => '¡Ya eres parte del grupo!']);
    }

    // ------------------------------------------------------------------ cursos

    public function cursos(Request $r): Response
    {
        return Response::ok($this->cursos->listar($r->usuario()));
    }

    public function curso(Request $r): Response
    {
        return Response::ok($this->cursos->obtener($r->usuario(), $r->parametroEntero('id')));
    }

    public function crearCurso(Request $r): Response
    {
        return Response::creado(['curso' => $this->cursos->crear($r->usuario(), $r->cuerpo()), 'mensaje' => '¡Curso creado!']);
    }

    public function actualizarCurso(Request $r): Response
    {
        return Response::ok(['curso' => $this->cursos->actualizar($r->usuario(), $r->parametroEntero('id'), $r->cuerpo()), 'mensaje' => '¡Datos guardados correctamente!']);
    }

    public function eliminarCurso(Request $r): Response
    {
        $this->cursos->eliminar($r->usuario(), $r->parametroEntero('id'));
        return Response::ok(['mensaje' => 'Curso eliminado.']);
    }

    public function publicarCurso(Request $r): Response
    {
        return Response::ok(['curso' => $this->cursos->publicar($r->usuario(), $r->parametroEntero('id'), $r->entrada('grupos')), 'mensaje' => '¡Curso publicado!']);
    }

    /** GET /cursos/{id}/avance?grupo= */
    public function avanceCurso(Request $r): Response
    {
        return Response::ok($this->cursos->avance($r->usuario(), $r->parametroEntero('id'), $r->consulta('grupo')));
    }

    public function borradorCurso(Request $r): Response
    {
        return Response::ok(['curso' => $this->cursos->volverABorrador($r->usuario(), $r->parametroEntero('id')), 'mensaje' => 'El curso volvió a borrador.']);
    }

    public function crearSesion(Request $r): Response
    {
        return Response::creado(['sesion' => $this->cursos->crearSesion($r->usuario(), $r->parametroEntero('id'), $r->cuerpo()), 'mensaje' => '¡Lección agregada!']);
    }

    public function sesion(Request $r): Response
    {
        return Response::ok($this->cursos->sesion($r->usuario(), $r->parametroEntero('id')));
    }

    public function actualizarSesion(Request $r): Response
    {
        return Response::ok(['sesion' => $this->cursos->actualizarSesion($r->usuario(), $r->parametroEntero('id'), $r->cuerpo()), 'mensaje' => '¡Datos guardados correctamente!']);
    }

    public function eliminarSesion(Request $r): Response
    {
        $this->cursos->eliminarSesion($r->usuario(), $r->parametroEntero('id'));
        return Response::ok(['mensaje' => 'Sesión eliminada.']);
    }

    public function moverSesion(Request $r): Response
    {
        return Response::ok(['curso' => $this->cursos->moverSesion($r->usuario(), $r->parametroEntero('id'), $r->entrada('direccion'))]);
    }

    public function evaluacionCurso(Request $r): Response
    {
        return Response::ok($this->cursos->evaluacion($r->usuario(), $r->parametroEntero('id')));
    }

    public function crearPreguntaEvaluacion(Request $r): Response
    {
        return Response::creado(['pregunta' => $this->cursos->crearPreguntaEvaluacion($r->usuario(), $r->parametroEntero('id'), $r->cuerpo()), 'mensaje' => '¡Pregunta agregada!']);
    }

    public function guardarRepaso(Request $r): Response
    {
        return Response::ok(['pregunta' => $this->cursos->guardarRepaso($r->usuario(), $r->parametroEntero('id'), $r->cuerpo()), 'mensaje' => '¡Pregunta rápida guardada!']);
    }

    public function eliminarRepaso(Request $r): Response
    {
        $this->cursos->eliminarRepaso($r->usuario(), $r->parametroEntero('id'));
        return Response::ok(['mensaje' => 'Pregunta rápida quitada.']);
    }

    public function subirImagen(Request $r): Response
    {
        return Response::creado($this->cursos->subirImagen($r->usuario(), $r->parametroEntero('id'), $r->entrada('imagenBase64')) + ['mensaje' => 'Imagen guardada.']);
    }

    public function imagenLeccion(Request $r): Response
    {
        $foto = $this->cursos->rutaImagen((string) $r->parametro('nombre'));
        return Response::archivo($foto['ruta'], $foto['tipo']);
    }

    public function actualizarPregunta(Request $r): Response
    {
        return Response::ok(['pregunta' => $this->cursos->actualizarPregunta($r->usuario(), $r->parametroEntero('id'), $r->cuerpo()), 'mensaje' => '¡Pregunta guardada!']);
    }

    public function eliminarPregunta(Request $r): Response
    {
        $this->cursos->eliminarPregunta($r->usuario(), $r->parametroEntero('id'));
        return Response::ok(['mensaje' => 'Pregunta eliminada.']);
    }

    // ------------------------------------------------------------------ alumno

    public function misCursos(Request $r): Response
    {
        return Response::ok($this->aprendizaje->misCursos($r->usuario()));
    }

    public function miCurso(Request $r): Response
    {
        return Response::ok($this->aprendizaje->curso($r->usuario(), $r->parametroEntero('id')));
    }

    public function miEvaluacion(Request $r): Response
    {
        return Response::ok($this->aprendizaje->evaluacion($r->usuario(), $r->parametroEntero('id')));
    }

    public function responderEvaluacion(Request $r): Response
    {
        return Response::creado($this->aprendizaje->responder($r->usuario(), $r->parametroEntero('id'), (string) $r->parametro('momento'), $r->entrada('respuestas')));
    }

    public function miSesion(Request $r): Response
    {
        return Response::ok($this->aprendizaje->sesion($r->usuario(), $r->parametroEntero('id')));
    }

    public function terminarSesion(Request $r): Response
    {
        return Response::ok($this->aprendizaje->terminarSesion($r->usuario(), $r->parametroEntero('id')));
    }

    public function posiciones(Request $r): Response
    {
        $grupo = filter_var($r->consulta('grupo'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return Response::ok($this->aprendizaje->posiciones($r->usuario(), $grupo === false ? null : $grupo));
    }

    public function recomendaciones(Request $r): Response
    {
        $tipo = in_array($r->consulta('tipo'), ['escuela', 'hogar'], true) ? $r->consulta('tipo') : null;
        return Response::ok($this->aprendizaje->recomendaciones($tipo));
    }

    // ------------------------------------------------------------------ avance

    public function avance(Request $r): Response
    {
        return Response::ok($this->avance->resumen($r->usuario()));
    }

    public function avanceGrupo(Request $r): Response
    {
        return Response::ok($this->avance->grupo($r->usuario(), $r->parametroEntero('id')));
    }
}
