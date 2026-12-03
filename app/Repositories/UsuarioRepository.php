<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Usuario;

interface UsuarioRepository
{
    public function buscarPorId(int $id): ?Usuario;

    /** Solo si el usuario pertenece a esa institución (Guía 3.5). */
    public function buscarEnInstitucion(int $id, int $institucionId): ?Usuario;

    public function buscarPorCorreo(string $correo): ?Usuario;

    /** Cuenta vinculada a ese identificador de Google (claim "sub"). */
    public function buscarPorGoogle(string $sub): ?Usuario;

    /** Vincula (o con null, desvincula) una cuenta de Google. */
    public function vincularGoogle(int $id, ?string $sub, ?string $correo): void;

    public function existeCorreo(string $correo, ?int $excluirId = null): bool;

    /**
     * @param array{nombre: string, apellido: string, correo: string, contrasena: ?string, google_sub?: ?string, google_correo?: ?string, nombre_google?: bool, rol: string,
     *              telefono: ?string, fkInstitucion: int, estado: string} $datos
     */
    public function crear(array $datos): int;

    /** @param array{nombre?: string, apellido?: string, correo?: string, telefono?: ?string, rol?: string} $datos */
    public function actualizarDatos(int $id, array $datos): void;

    public function actualizarContrasena(int $id, string $hash): void;

    public function cambiarEstado(int $id, string $estado, ?int $revisorId = null): void;

    /**
     * @param array{estado?: ?string, rol?: ?string, buscar?: ?string} $filtros
     * @return array{0: list<Usuario>, 1: int} usuarios y total sin paginar
     */
    public function listar(int $institucionId, array $filtros, int $desplazamiento, int $limite): array;

    /** @return list<int> ids de los administrativos activos de la institución */
    public function idsAdministrativosActivos(int $institucionId): array;
}
