<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\BaseDatos;
use PDO;

final class PdoTarifaRepository implements TarifaRepository
{
    private readonly PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? BaseDatos::conexion();
    }

    public function precios(?string $codigo = null): array
    {
        $sql = 'SELECT codigo, campo, valor FROM tarifas_precios';
        $parametros = [];
        if ($codigo !== null) {
            $sql .= ' WHERE codigo = ?';
            $parametros[] = $codigo;
        }
        $consulta = $this->pdo->prepare($sql . ' ORDER BY pkTarifaPrecio');
        $consulta->execute($parametros);
        return $consulta->fetchAll();
    }

    public function actualizarPrecio(string $codigo, string $campo, float $valor): void
    {
        $this->pdo->prepare('UPDATE tarifas_precios SET valor = ? WHERE codigo = ? AND campo = ?')->execute([$valor, $codigo, $campo]);
    }

    public function registrarCambio(string $correoUsuario, string $fecha, string $codigo, string $campo, float $anterior, float $nuevo): void
    {
        $this->pdo->prepare(
            'INSERT INTO bitacora_precios_tarifa (correo_usuario, fecha, codigo_tarifa, campo, valor_anterior, valor_nuevo)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$correoUsuario, $fecha, $codigo, $campo, $anterior, $nuevo]);
    }

    public function bitacora(?string $codigo, int $desplazamiento, int $limite): array
    {
        $donde = $codigo !== null ? ' WHERE codigo_tarifa = ?' : '';
        $parametros = $codigo !== null ? [$codigo] : [];

        $total = $this->pdo->prepare('SELECT COUNT(*) FROM bitacora_precios_tarifa' . $donde);
        $total->execute($parametros);

        $consulta = $this->pdo->prepare(
            'SELECT pkBitacoraPrecioTarifa, correo_usuario, fecha, codigo_tarifa, campo, valor_anterior, valor_nuevo
               FROM bitacora_precios_tarifa' . $donde . '
           ORDER BY fecha DESC, pkBitacoraPrecioTarifa DESC
              LIMIT ' . max(1, $limite) . ' OFFSET ' . max(0, $desplazamiento)
        );
        $consulta->execute($parametros);
        return [$consulta->fetchAll(), (int) $total->fetchColumn()];
    }
}
