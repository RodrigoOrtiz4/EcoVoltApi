<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Hash y reglas de contraseñas (RNF-S-001).
 *
 * Compatibilidad con el escritorio: jbcrypt 0.4 solo acepta hashes "$2a$",
 * mientras PHP genera "$2y$". Ambos son el mismo algoritmo, así que se
 * cambia el prefijo al guardar; password_verify acepta los dos.
 */
final class Contrasena
{
    /** Mismos caracteres especiales que PasswordStrengthMeter del escritorio. */
    public const CARACTERES_ESPECIALES = '!@#$%^&*()_+-=[]{};:\'",.<>/?';

    private const COSTO = 10;

    /** BCrypt ignora lo que pase de 72 bytes; se limita para no dar falsa seguridad. */
    private const MAXIMO_BYTES = 72;

    /** Hash ficticio para igualar tiempos cuando el usuario no existe. */
    private const HASH_FICTICIO = '$2a$10$xXp8V1gOnY0ubA2Jh0Gbh.xvCmATySUWvvTR8MGHQVDEvMoIjwsjK';

    private function __construct()
    {
    }

    public static function hash(string $plano): string
    {
        $hash = password_hash($plano, PASSWORD_BCRYPT, ['cost' => self::COSTO]);
        return str_starts_with($hash, '$2y$') ? '$2a$' . substr($hash, 4) : $hash;
    }

    public static function verificar(string $plano, ?string $hash): bool
    {
        if ($hash === null || $hash === '') {
            password_verify($plano, self::HASH_FICTICIO);
            return false;
        }
        return password_verify($plano, $hash);
    }

    /** Mismos 4 requisitos que el escritorio. Devuelve el primer requisito que falta o null. */
    public static function errorFortaleza(string $contrasena): ?string
    {
        if (mb_strlen($contrasena) < 8) {
            return 'La contraseña debe tener al menos 8 caracteres.';
        }
        if (strlen($contrasena) > self::MAXIMO_BYTES) {
            return 'La contraseña debe tener como máximo 72 caracteres.';
        }
        if (!preg_match('/\p{Lu}/u', $contrasena)) {
            return 'La contraseña debe tener al menos una letra mayúscula.';
        }
        if (!preg_match('/\d/', $contrasena)) {
            return 'La contraseña debe tener al menos un número.';
        }
        if (strpbrk($contrasena, self::CARACTERES_ESPECIALES) === false) {
            return 'La contraseña debe tener al menos un carácter especial, por ejemplo # o !.';
        }
        return null;
    }

    /** Token aleatorio de 64 caracteres hexadecimales (256 bits). */
    public static function tokenAleatorio(): string
    {
        return bin2hex(random_bytes(32));
    }

    /** Lo que se guarda en la base para un token: su SHA-256. */
    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }
}
