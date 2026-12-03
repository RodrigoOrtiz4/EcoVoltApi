<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Consultas de apoyo para el registro de cuentas: instituciones por clave,
 * preguntas de seguridad y grupos por código de acceso.
 */
interface CatalogoAccesoRepository
{
    /** @return array{pkInstitucion: int, nombre: string}|null institución activa con esa clave */
    public function institucionPorClave(string $clave): ?array;

    /** @return list<array{pkInstitucion: int, nombre: string, giro: string}> instituciones activas, por nombre */
    public function institucionesActivas(): array;

    /** @return array{pkInstitucion: int, nombre: string}|null institución activa con ese id */
    public function institucionActivaPorId(int $id): ?array;

    /** ¿Ya hay una institución con ese nombre? (sin distinguir mayúsculas ni acentos) */
    public function existeNombreInstitucion(string $nombre): bool;

    public function existeClaveInstitucion(string $clave): bool;

    /** Da de alta una institución activa y devuelve su id. */
    public function crearInstitucion(string $nombre, string $giro, ?string $clave): int;

    /** @return array{pkGrupo: int, fkInstitucion: int, nombre: string, grado: string}|null grupo activo */
    public function grupoActivoPorCodigo(string $codigo): ?array;

    public function inscribirAlumno(int $alumnoId, int $grupoId): void;
}
