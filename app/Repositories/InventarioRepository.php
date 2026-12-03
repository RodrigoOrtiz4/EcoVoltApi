<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Catálogos e inventario que administra la app de escritorio:
 * tipos de equipo (catálogo general), áreas y activos (por institución).
 */
interface InventarioRepository
{
    // ------------------------------------------------------------------ tipos

    /** @return list<array<string, mixed>> con pkTipo, nombre y activos (de la institución) */
    public function tipos(int $institucionId): array;

    public function tipo(int $tipoId): ?array;

    public function tipoPorNombre(string $nombre, int $excluirId = 0): ?array;

    public function crearTipo(string $nombre): int;

    public function renombrarTipo(int $tipoId, string $nombre): void;

    public function eliminarTipo(int $tipoId): void;

    /** Activos de cualquier institución que usan el tipo. */
    public function activosConTipo(int $tipoId): int;

    // ------------------------------------------------------------------ áreas

    /** @return list<array<string, mixed>> con pkArea, nombre, activos y reportes */
    public function areas(int $institucionId): array;

    public function area(int $areaId, int $institucionId): ?array;

    public function areaPorNombre(string $nombre, int $institucionId, int $excluirId = 0): ?array;

    public function crearArea(string $nombre, int $institucionId): int;

    public function renombrarArea(int $areaId, string $nombre): void;

    public function eliminarArea(int $areaId): void;

    // ---------------------------------------------------------------- activos

    /**
     * @param array{areaId?: ?int, tipoId?: ?int} $filtros
     * @return list<array<string, mixed>>
     */
    public function activos(int $institucionId, array $filtros = []): array;

    public function activo(int $activoId, int $institucionId): ?array;

    /** @param array{tipoId: int, nombre: string, areaId: int, potencia: float, cantidad: int, horas: float, dias: float, vida: int, fecha: string} $datos */
    public function crearActivo(array $datos, int $institucionId): int;

    /** @param array{tipoId: int, nombre: string, areaId: int, potencia: float, cantidad: int, horas: float, dias: float, vida: int, fecha: string} $datos */
    public function actualizarActivo(int $activoId, array $datos): void;

    public function eliminarActivo(int $activoId): void;
}
