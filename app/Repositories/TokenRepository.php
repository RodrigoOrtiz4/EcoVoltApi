<?php

declare(strict_types=1);

namespace App\Repositories;

/** Sesiones de la API (tabla tokens_api). Solo maneja hashes, nunca el token en claro. */
interface TokenRepository
{
    public function crear(int $usuarioId, string $tokenHash, string $cliente, string $expiraEn): void;

    /** @return array{pkTokenApi: int, fkUsuario: int, ultimo_uso: ?string}|null token vigente (no revocado ni expirado) */
    public function buscarVigente(string $tokenHash): ?array;

    public function registrarUso(int $tokenId): void;

    public function revocar(string $tokenHash): void;

    /** Cierra todas las sesiones del usuario, salvo (opcionalmente) la actual. */
    public function revocarTodos(int $usuarioId, ?string $exceptoHash = null): void;
}
