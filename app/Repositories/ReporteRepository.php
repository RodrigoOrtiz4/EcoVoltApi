<?php

declare(strict_types=1);

namespace App\Repositories;

/** Reportes de desperdicio y fallas, su historial de estatus y las áreas de la institución. */
interface ReporteRepository
{
    /** @return list<array{pkArea: int, nombre: string}> */
    public function areas(int $institucionId): array;

    public function area(int $areaId, int $institucionId): ?array;

    public function porUuid(string $uuid): ?array;

    public function porId(int $id, int $institucionId): ?array;

    /** @param array<string, mixed> $datos */
    public function insertar(array $datos): int;

    /** @return array{0: list<array>, 1: int} */
    public function listar(int $institucionId, array $filtros, int $desplazamiento, int $limite): array;

    /** @return array<string, int> reportes por estatus */
    public function resumen(int $institucionId): array;

    /**
     * Reportes capturados en el periodo (sin periodo: todos) con lo necesario para las estadísticas:
     * área, rol de quien reporta, quién lo atiende, primera respuesta y resolución (del historial).
     */
    public function paraEstadisticas(int $institucionId, ?string $desdeBd, ?string $hastaBd): array;

    public function cambiarEstatus(int $id, string $estatus, ?int $atiendeId): void;

    public function registrarHistorial(int $reporteId, ?string $anterior, string $nuevo, int $usuarioId, ?string $comentario): void;

    /** @return list<array> del más antiguo al más reciente */
    public function historial(int $reporteId): array;

    /**
     * @param list<string> $roles
     * @return list<int>
     */
    public function usuariosActivos(int $institucionId, array $roles): array;
}
