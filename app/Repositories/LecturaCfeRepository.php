<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Escritura de las lecturas del recibo CFE (tabla "lecturas") y de su
 * diagnóstico (tabla "diagnosticos", uno por lectura, se borra en cascada).
 */
interface LecturaCfeRepository
{
    /** Lectura con su diagnóstico (mismas columnas que AnalisisRepository::lecturasConDiagnostico). */
    public function lectura(int $lecturaId, int $institucionId): ?array;

    public function porFecha(string $fecha, int $institucionId, int $excluirId = 0): ?array;

    /** @param array<string, mixed> $datos tarifa, fecha, lecturaAnterior, lecturaActual, consumoKwh, reactivaKvarh, factorPotencia, multiplicador, dap, monto */
    public function crear(array $datos, int $institucionId): int;

    /** @param array<string, mixed> $datos mismos campos que crear() */
    public function actualizar(int $lecturaId, array $datos): void;

    public function eliminar(int $lecturaId): void;

    /** @param array{esperadoKwh: float, realKwh: float, montoEsperado: ?float, ahorroKwh: ?float} $diagnostico */
    public function guardarDiagnostico(int $lecturaId, int $institucionId, string $fecha, array $diagnostico): void;

    public function eliminarDiagnostico(int $lecturaId): void;

    /** El diagnóstico lleva la fecha de su lectura. */
    public function sincronizarFechaDiagnostico(int $lecturaId, string $fecha): void;
}
