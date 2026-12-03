<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\BaseDatos;
use App\Support\Fecha;
use PDO;

final class PdoTokenRepository implements TokenRepository
{
    private readonly PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? BaseDatos::conexion();
    }

    public function crear(int $usuarioId, string $tokenHash, string $cliente, string $expiraEn): void
    {
        $this->pdo->prepare(
            'INSERT INTO tokens_api (fkUsuario, token_hash, cliente, creado_en, expira_en, ultimo_uso) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$usuarioId, $tokenHash, $cliente, Fecha::ahoraBd(), $expiraEn, Fecha::ahoraBd()]);
    }

    public function buscarVigente(string $tokenHash): ?array
    {
        $consulta = $this->pdo->prepare(
            'SELECT pkTokenApi, fkUsuario, ultimo_uso FROM tokens_api
              WHERE token_hash = ? AND revocado = FALSE AND expira_en > ?'
        );
        $consulta->execute([$tokenHash, Fecha::ahoraBd()]);
        $fila = $consulta->fetch();
        return $fila === false ? null : $fila;
    }

    public function registrarUso(int $tokenId): void
    {
        $this->pdo->prepare('UPDATE tokens_api SET ultimo_uso = ? WHERE pkTokenApi = ?')->execute([Fecha::ahoraBd(), $tokenId]);
    }

    public function revocar(string $tokenHash): void
    {
        $this->pdo->prepare('UPDATE tokens_api SET revocado = TRUE WHERE token_hash = ?')->execute([$tokenHash]);
    }

    public function revocarTodos(int $usuarioId, ?string $exceptoHash = null): void
    {
        if ($exceptoHash === null) {
            $this->pdo->prepare('UPDATE tokens_api SET revocado = TRUE WHERE fkUsuario = ? AND revocado = FALSE')
                ->execute([$usuarioId]);
            return;
        }
        $this->pdo->prepare('UPDATE tokens_api SET revocado = TRUE WHERE fkUsuario = ? AND revocado = FALSE AND token_hash <> ?')
            ->execute([$usuarioId, $exceptoHash]);
    }
}
