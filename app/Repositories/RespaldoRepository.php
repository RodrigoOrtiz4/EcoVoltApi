<?php

declare(strict_types=1);

namespace App\Repositories;

/** Datos de una institución para respaldarlos y restaurarlos (ver App\Support\AlcanceRespaldo). */
interface RespaldoRepository
{
    /**
     * Todas las filas de la institución, tabla por tabla, leídas en un mismo instante.
     * @return array<string, array{columnas: list<string>, filas: list<list<mixed>>}>
     */
    public function exportar(int $institucionId): array;

    /**
     * Borra los datos actuales de la institución (y sus sesiones) y pone los del respaldo, todo en
     * una transacción: si algo falla, no cambia nada. Lanza RuntimeException con el motivo.
     * @param array<string, array{columnas: list<string>, filas: list<list<mixed>>}> $tablas
     * @return int filas restauradas
     */
    public function reemplazar(int $institucionId, array $tablas): int;

    /** @return list<string> migraciones aplicadas (sin las semillas): la versión de la estructura */
    public function version(): array;

    /** @return list<string> tablas de la base */
    public function tablas(): array;

    public function nombreInstitucion(int $institucionId): ?string;

    public function registrar(int $institucionId, string $evento, ?string $respaldo, ?string $detalle, ?string $usuario): void;

    /** @return list<array<string, mixed>> últimos eventos de la bitácora, del más reciente */
    public function eventos(int $institucionId, int $limite): array;
}
