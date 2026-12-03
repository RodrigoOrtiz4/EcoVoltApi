<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Códigos de recuperación de contraseña que se mandan por correo (tabla
 * recuperaciones_contrasena, la misma del escritorio). Se guardan con BCrypt.
 */
interface RecuperacionRepository
{
    /** Invalida los códigos anteriores del correo y guarda uno nuevo. */
    public function crear(string $correo, string $codigoHash, string $expiraEn): void;

    public function marcarUsado(int $id): void;

    /**
     * Último código enviado a ese correo.
     *
     * @return array{pkRecuperacionContrasena: int, codigo_hash: string, fecha_expiracion: string, usado: int, intentos: int}|null
     */
    public function ultimoCodigo(string $correo): ?array;

    public function incrementarIntentos(int $id): void;
}
