<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\BaseDatos;
use App\Support\Fecha;
use PDO;

final class PdoIntentoAccesoRepository implements IntentoAccesoRepository
{
    private readonly PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? BaseDatos::conexion();
    }

    public function registrar(string $tipo, string $correo, string $ip, bool $exitoso): void
    {
        $this->pdo->prepare('INSERT INTO intentos_acceso (tipo, correo, ip, exitoso, fecha) VALUES (?, ?, ?, ?, ?)')
            ->execute([$tipo, mb_substr($correo, 0, 50), $ip, $exitoso ? 1 : 0, Fecha::ahoraBd()]);
    }

    public function fallidosDeCorreo(string $tipo, string $correo, string $desde): int
    {
        $consulta = $this->pdo->prepare(
            "SELECT COUNT(*) FROM intentos_acceso
              WHERE tipo = ? AND correo = ? AND exitoso = FALSE AND fecha >= ?
                AND fecha > COALESCE((SELECT MAX(fecha) FROM intentos_acceso
                                       WHERE tipo = ? AND correo = ? AND exitoso = TRUE), '1970-01-01')"
        );
        $consulta->execute([$tipo, $correo, $desde, $tipo, $correo]);
        return (int) $consulta->fetchColumn();
    }

    public function fallidosDeIp(string $tipo, string $ip, string $desde): int
    {
        $consulta = $this->pdo->prepare(
            'SELECT COUNT(*) FROM intentos_acceso WHERE tipo = ? AND ip = ? AND exitoso = FALSE AND fecha >= ?'
        );
        $consulta->execute([$tipo, $ip, $desde]);
        return (int) $consulta->fetchColumn();
    }
}
