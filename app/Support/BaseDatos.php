<?php

declare(strict_types=1);

namespace App\Support;

use PDO;

/**
 * Conexión única (PDO) a la base de datos central.
 *
 * Solo los repositorios deben usarla. Las consultas siempre son preparadas
 * (RNF-S-003) y la sesión de base de datos trabaja en UTC (sección 3.3 de la Guía).
 */
final class BaseDatos
{
    private static ?PDO $conexion = null;

    private function __construct()
    {
    }

    public static function conexion(): PDO
    {
        if (self::$conexion === null) {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                Config::texto('DB_HOST'),
                Config::entero('DB_PUERTO'),
                Config::texto('DB_NOMBRE')
            );

            self::$conexion = new PDO($dsn, Config::texto('DB_USUARIO'), Config::texto('DB_CONTRASENA', ''), [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_STRINGIFY_FETCHES  => false,
            ]);
            self::$conexion->exec("SET time_zone = '+00:00'");
        }
        return self::$conexion;
    }
}
