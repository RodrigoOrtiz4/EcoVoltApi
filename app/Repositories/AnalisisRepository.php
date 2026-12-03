<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Lectura de lo que ya analizó la app de escritorio (lecturas CFE, diagnósticos
 * e inventario de activos). La web solo lee: aquí no hay escrituras.
 */
interface AnalisisRepository
{
    /**
     * Lecturas del recibo CFE con su diagnóstico (si lo hay), de la más reciente a la más antigua.
     *
     * @return list<array<string, mixed>>
     */
    public function lecturasConDiagnostico(int $institucionId): array;

    /**
     * Activos con su área y su tipo.
     *
     * @return list<array<string, mixed>>
     */
    public function activos(int $institucionId): array;
}
