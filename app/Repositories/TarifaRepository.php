<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Precios de tarifa CFE (tabla "tarifas_precios", catálogo general) y su
 * bitácora de cambios ("bitacora_precios_tarifa").
 */
interface TarifaRepository
{
    /** @return list<array{codigo: string, campo: string, valor: string}> en el orden en que se sembraron */
    public function precios(?string $codigo = null): array;

    public function actualizarPrecio(string $codigo, string $campo, float $valor): void;

    public function registrarCambio(string $correoUsuario, string $fecha, string $codigo, string $campo, float $anterior, float $nuevo): void;

    /** @return array{0: list<array<string, mixed>>, 1: int} filas (de la más reciente a la más antigua) y total */
    public function bitacora(?string $codigo, int $desplazamiento, int $limite): array;
}
