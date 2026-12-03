<?php

declare(strict_types=1);

namespace App\Repositories;

/** Grupos de alumnos, su código de acceso y sus alumnos vigentes. */
interface GrupoRepository
{
    /**
     * Grupos de la institución con cuántos alumnos vigentes tienen.
     *
     * @param ?int $docenteId null = todos los de la institución
     * @return list<array>
     */
    public function listar(int $institucionId, ?int $docenteId): array;

    public function porId(int $id, int $institucionId): ?array;

    public function crear(int $institucionId, int $docenteId, string $nombre, string $grado, string $codigo): int;

    public function actualizar(int $id, string $nombre, string $grado): void;

    public function cambiarActivo(int $id, bool $activo): void;

    public function cambiarCodigo(int $id, string $codigo): void;

    public function existeCodigo(string $codigo): bool;

    public function existeNombre(int $institucionId, string $nombre, ?int $excluirId): bool;

    /** @return list<array> alumnos vigentes con sus puntos y sesiones completadas */
    public function alumnos(int $grupoId): array;

    public function quitarAlumno(int $grupoId, int $alumnoId): bool;

    /** Grupo vigente del alumno (o null). */
    public function grupoDeAlumno(int $alumnoId): ?array;
}
