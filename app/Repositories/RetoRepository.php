<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Retos de ahorro (migración 009): los del docente, los grupos
 * donde se publican y los envíos de los alumnos.
 */
interface RetoRepository
{
    // ------------------------------------------------------------------ retos

    /** @return list<array> retos del docente con sus grupos y cuántos envíos tienen por estado */
    public function delDocente(int $institucionId, int $docenteId): array;

    public function porId(int $id, int $institucionId): ?array;

    public function crear(int $institucionId, int $docenteId, array $datos): int;

    /** $datos: titulo, descripcion, tipo, puntos, fechaLimite */
    public function actualizar(int $id, array $datos): void;

    public function cambiarFechaLimite(int $id, ?string $fecha): void;

    public function eliminar(int $id): void;

    public function cambiarEstado(int $id, string $estado): void;

    /** @return list<array> pkGrupo, nombre */
    public function grupos(int $retoId): array;

    /** @param list<int> $grupoIds */
    public function asignarGrupos(int $retoId, array $grupoIds): void;

    public function tieneEnvios(int $retoId): bool;

    // ------------------------------------------------------------------ envíos

    /**
     * Envíos a los retos del docente.
     *
     * @param array{estado?: ?string, grupo?: ?int, reto?: ?int} $filtros
     * @return list<array>
     */
    public function envios(int $docenteId, array $filtros): array;

    /** Envío con los datos de su reto (fkDocente, puntos, título) y del alumno. */
    public function envio(int $id): ?array;

    /**
     * Valida o rechaza un envío que sigue por validar. Al validarlo quita su foto; el rechazado
     * la conserva para que el docente vea qué rechazó, hasta que el alumno lo reenvíe.
     * @return bool false si ya no estaba por validar
     */
    public function revisar(int $id, string $estado, ?string $motivo, int $revisorId): bool;

    /** Envíos por validar de los retos del docente en un grupo. */
    public function porValidarEnGrupo(int $docenteId, int $grupoId): int;

    // ------------------------------------------------------------------ alumno

    /** @return list<array> retos publicados en el grupo vigente del alumno, con su envío */
    public function delAlumno(int $alumnoId): array;

    /** Reto publicado en el grupo vigente del alumno (con fkGrupo y su envío, envio_foto incluida), o null. */
    public function paraAlumno(int $retoId, int $alumnoId): ?array;

    /** Crea el envío o, si estaba rechazado, lo vuelve a poner por validar con la foto nueva. Devuelve su id. */
    public function enviar(int $retoId, int $alumnoId, int $grupoId, ?string $comentario, ?string $foto): int;
}
