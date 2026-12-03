<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Cursos de los docentes (migración 010): su evaluación (un banco de preguntas que el alumno
 * contesta al empezar y al terminar), sus lecciones con bloques de contenido y una pregunta
 * rápida de repaso opcional por lección, y los grupos donde se publica.
 * En la base las lecciones siguen en la tabla "sesiones".
 */
interface CursoRepository
{
    /**
     * @param ?int $docenteId null = todos los de la institución
     * @return list<array>
     */
    public function listar(int $institucionId, ?int $docenteId): array;

    public function porId(int $id, int $institucionId): ?array;

    /** Crea el curso con su evaluación vacía. */
    public function crear(int $institucionId, int $docenteId, string $titulo, ?string $descripcion): int;

    public function actualizar(int $id, string $titulo, ?string $descripcion): void;

    public function eliminar(int $id): void;

    public function cambiarEstado(int $id, string $estado): void;

    /** Evaluación del curso (la crea si aún no existe). */
    public function evaluacionId(int $cursoId): int;

    /** @return list<array> lecciones en orden, con 'tiene_repaso' */
    public function sesiones(int $cursoId): array;

    public function sesion(int $id): ?array;

    /** $datos: titulo, resumen, bloques (lista ya validada). Se agrega al final del curso. */
    public function crearSesion(int $cursoId, array $datos): int;

    public function actualizarSesion(int $id, array $datos): void;

    public function eliminarSesion(int $id, int $cursoId): void;

    /** Sube (-1) o baja (+1) una lección un lugar. */
    public function moverSesion(int $id, int $cursoId, int $direccion): void;

    /** Cuestionario de repaso de la lección, o null si no tiene. */
    public function repasoId(int $sesionId, bool $crear = false): ?int;

    /** Quita la pregunta rápida de la lección. */
    public function eliminarRepaso(int $sesionId): void;

    /** @return list<array> preguntas en orden, cada una con 'opciones' */
    public function preguntas(int $cuestionarioId): array;

    /** Pregunta con su cuestionario (tipo) y el curso al que pertenece ('fkCurso'). */
    public function pregunta(int $id): ?array;

    /** @param list<array{texto: string, correcta: bool}> $opciones */
    public function crearPregunta(int $cuestionarioId, string $enunciado, string $tipo, array $opciones): int;

    /** @param list<array{texto: string, correcta: bool}> $opciones */
    public function actualizarPregunta(int $id, string $enunciado, string $tipo, array $opciones): void;

    public function eliminarPregunta(int $id): void;

    /** @return list<array{pkGrupo: int, nombre: string}> */
    public function grupos(int $cursoId): array;

    /** @param list<int> $grupoIds reemplaza los grupos asignados */
    public function asignarGrupos(int $cursoId, array $grupoIds): void;

    /** ¿Algún alumno ya contestó la evaluación o terminó alguna lección? */
    public function tieneProgreso(int $cursoId): bool;

    /**
     * Avance de cada alumno vigente del grupo en el curso: lecciones terminadas y su
     * calificación y fecha en la evaluación inicial y en la final.
     *
     * @return list<array>
     */
    public function avanceAlumnos(int $cursoId, int $grupoId): array;
}
