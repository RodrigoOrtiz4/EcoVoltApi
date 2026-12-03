<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\BaseDatos;
use PDO;

final class PdoRecuperacionRepository implements RecuperacionRepository
{
    private readonly PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? BaseDatos::conexion();
    }

    public function crear(string $correo, string $codigoHash, string $expiraEn): void
    {
        $this->pdo->prepare('UPDATE recuperaciones_contrasena SET usado = TRUE WHERE correo = ? AND usado = FALSE')
            ->execute([$correo]);
        $this->pdo->prepare(
            'INSERT INTO recuperaciones_contrasena (correo, codigo_hash, fecha_expiracion, usado, intentos) VALUES (?, ?, ?, FALSE, 0)'
        )->execute([$correo, $codigoHash, $expiraEn]);
    }

    public function ultimoCodigo(string $correo): ?array
    {
        $consulta = $this->pdo->prepare(
            "SELECT pkRecuperacionContrasena, codigo_hash, fecha_expiracion, usado, intentos
               FROM recuperaciones_contrasena
              WHERE correo = ? AND codigo_hash LIKE '\$2%'
              ORDER BY pkRecuperacionContrasena DESC LIMIT 1"
        );
        $consulta->execute([$correo]);
        $fila = $consulta->fetch();
        return $fila === false ? null : $fila;
    }

    public function incrementarIntentos(int $id): void
    {
        $this->pdo->prepare('UPDATE recuperaciones_contrasena SET intentos = intentos + 1 WHERE pkRecuperacionContrasena = ?')
            ->execute([$id]);
    }

    public function marcarUsado(int $id): void
    {
        $this->pdo->prepare('UPDATE recuperaciones_contrasena SET usado = TRUE WHERE pkRecuperacionContrasena = ?')
            ->execute([$id]);
    }
}
