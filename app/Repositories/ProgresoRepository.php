<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Avance de los alumnos (migración 010): evaluación inicial y final de cada curso,
 * lecciones terminadas, retos y puntos de impacto, y los resúmenes por alumno y por grupo.
 * En la base las lecciones siguen en la tabla "sesiones" (avance en "avance_sesion").
 */
interface ProgresoRepository
{
    /**
     * Cursos publicados en el grupo con el avance del alumno: total de lecciones, las que
     * terminó, su evaluación y la calificación de cada momento (inicial y final).
     *
     * @return list<array>
     */
    public function cursosDeGrupo(int $grupoId, int $alumnoId): array;

    /** La lección si su curso está publicado en el grupo. */
    public function sesionEnGrupo(int $sesionId, int $grupoId): ?array;

    /** @return list<array> lecciones del curso (con sus bloques) y el estado del alumno en cada una */
    public function sesionesDeCurso(int $cursoId, int $alumnoId): array;

    public function marcarSesion(int $alumnoId, int $sesionId, string $estado): void;

    /** @return bool false si ese momento ya estaba contestado */
    public function guardarIntento(int $alumnoId, int $cuestionarioId, string $momento, array $respuestas, float $calificacion): bool;

    /** @return bool false si ya tenía esos puntos (se dan una sola vez) */
    public function otorgarPuntos(int $alumnoId, string $origen, int $idOrigen, int $puntos): bool;

    public function puntosDe(int $alumnoId): int;

    /** @return list<array> alumnos vigentes del grupo con sus puntos, de más a menos */
    public function posiciones(int $grupoId): array;

    /**
     * Resumen por grupo: alumnos, puntos, lecciones terminadas y publicadas, y promedio de
     * la evaluación inicial y final de sus cursos.
     *
     * @param ?int $docenteId null = todos los grupos activos de la institución
     * @return list<array>
     */
    public function resumenGrupos(int $institucionId, ?int $docenteId): array;

    /** @return list<array> avance de cada alumno vigente del grupo */
    public function avanceAlumnos(int $grupoId): array;

    /** @return list<array> por curso publicado en el grupo: promedio inicial y final y cuántos lo terminaron */
    public function resultadosPorCurso(int $grupoId): array;

    /** @return list<array> por alumno vigente y curso publicado en el grupo: ¿contestó la evaluación final? */
    public function cursosPorAlumno(int $grupoId): array;

    /** Lecciones publicadas en el grupo (para calcular el porcentaje de avance). */
    public function sesionesPublicadas(int $grupoId): int;
}
