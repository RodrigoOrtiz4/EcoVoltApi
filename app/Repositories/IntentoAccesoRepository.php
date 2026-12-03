<?php

declare(strict_types=1);

namespace App\Repositories;

/** Bitácora de intentos de inicio de sesión y de recuperación (tabla intentos_acceso). */
interface IntentoAccesoRepository
{
    public const TIPO_LOGIN = 'login';
    public const TIPO_RECUPERACION = 'recuperacion';

    public function registrar(string $tipo, string $correo, string $ip, bool $exitoso): void;

    /** Fallos del correo desde $desde y posteriores a su último acierto. */
    public function fallidosDeCorreo(string $tipo, string $correo, string $desde): int;

    /** Fallos de una IP desde $desde (frena a quien prueba muchas cuentas). */
    public function fallidosDeIp(string $tipo, string $ip, string $desde): int;
}
