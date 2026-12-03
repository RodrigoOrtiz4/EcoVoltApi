<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Lecturas semanales del medidor (cierre/inicio), consumos calculados con ellas,
 * umbrales y alertas de consumo. Las fechas van en UTC ("Y-m-d H:i:s").
 */
interface MedidorRepository
{
    // ------------------------------------------------------------- lecturas

    public function lecturaPorUuid(string $uuid): ?array;

    public function lecturaPorId(int $id, int $institucionId): ?array;

    /** @param array<string, mixed> $datos */
    public function insertarLectura(array $datos): int;

    /** Lectura válida (no omitida) inmediatamente antes o después de una fecha. */
    public function lecturaVecina(int $institucionId, string $capturadaEn, int $excluirId, bool $anterior): ?array;

    /**
     * Diferencias recientes entre lecturas consecutivas con la misma transición
     * (p. ej. inicio -> cierre), para detectar valores fuera de rango.
     *
     * @return list<float>
     */
    public function diferenciasRecientes(int $institucionId, string $tipoAnterior, string $tipo, int $limite): array;

    /** @param list<int> $ids */
    public function marcarUsadas(array $ids): void;

    /** @return array{0: list<array>, 1: int} */
    public function listarLecturas(int $institucionId, array $filtros, int $desplazamiento, int $limite): array;

    public function ultimaLectura(int $institucionId, ?string $tipo = null): ?array;

    /** @return list<array{capturada_en: string, tipo: string}> */
    public function lecturasDesde(int $institucionId, string $desde): array;

    /** Multiplicador del medidor: el del último recibo CFE (1 si no hay). */
    public function multiplicadorVigente(int $institucionId): float;

    // ------------------------------------------------------------- consumos

    /** @return int id creado, o 0 si ya existía para ese par de lecturas */
    public function crearConsumoFinSemana(int $institucionId, int $cierreId, int $inicioId, float $kwh, float $multiplicador, string $desde, string $hasta): int;

    /** @return int id creado, o 0 si ya existía para ese par de lecturas */
    public function crearConsumoSemana(int $institucionId, int $inicioId, int $cierreId, float $kwh, float $multiplicador, string $desde, string $hasta): int;

    /**
     * Promedio del consumo de las semanas de clases anteriores a una fecha.
     *
     * @param int $semanas 0 = todo el historial
     * @return array{promedio: ?float, semanas: int}
     */
    public function promedioSemanal(int $institucionId, string $antesDe, int $semanas, int $excluirId): array;

    /**
     * Semanas de clases, de la más reciente a la más antigua. Con $desde y $hasta ("Y-m-d", hora local)
     * trae las que empiezan dentro de ese periodo (hasta $limite).
     *
     * @return list<array>
     */
    public function consumosSemana(int $institucionId, int $limite, ?string $desde = null, ?string $hasta = null): array;

    /** @return list<array> fines de semana, del más reciente al más antiguo (mismo periodo que consumosSemana) */
    public function consumosFinSemana(int $institucionId, int $limite, ?string $desde = null, ?string $hasta = null): array;

    // ------------------------------------------------------------- umbrales

    public function umbrales(int $institucionId): ?array;

    /** @param array{fantasma_kwh: float, excesivo_pct: float, semanas_comparacion: int, semanas_minimas: int} $datos */
    public function guardarUmbrales(int $institucionId, array $datos, int $usuarioId): void;

    // -------------------------------------------------------------- alertas

    /** @return int id creado, o 0 si ya existía */
    public function crearAlerta(array $datos): int;

    /** @return array{0: list<array>, 1: int} */
    public function listarAlertas(int $institucionId, array $filtros, int $desplazamiento, int $limite): array;

    public function alertaPorId(int $id, int $institucionId): ?array;

    public function marcarVista(int $id, int $usuarioId): void;

    /** @return list<int> ids de las alertas que estaban nuevas */
    public function marcarTodasVistas(int $institucionId, int $usuarioId): array;

    /** @return array{nuevas: int, fantasma: int, excesivo: int, total: int} */
    public function resumenAlertas(int $institucionId): array;

    // ------------------------------------------------------------- personas

    /**
     * @param list<string> $roles
     * @return list<int>
     */
    public function usuariosActivos(int $institucionId, array $roles): array;

    /** @return list<int> */
    public function institucionesActivas(): array;
}
