<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * Lee la configuración desde .env (formato CLAVE=valor).
 *
 * Las credenciales viven fuera del código y del repositorio; si falta el
 * archivo, la API no arranca y lo indica con claridad.
 */
final class Config
{
    /** @var array<string, string> */
    private static array $valores = [];
    private static bool $cargado = false;

    private function __construct()
    {
    }

    public static function cargar(string $rutaEnv): void
    {
        if (!is_file($rutaEnv)) {
            throw new RuntimeException(
                "No se encontró el archivo de configuración: {$rutaEnv}."
            );
        }

        $lineas = file($rutaEnv, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        foreach ($lineas as $linea) {
            $linea = trim($linea);
            if ($linea === '' || str_starts_with($linea, '#') || !str_contains($linea, '=')) {
                continue;
            }
            [$clave, $valor] = array_map('trim', explode('=', $linea, 2));
            // Permite valores entre comillas: CLAVE="valor con espacios"
            if (strlen($valor) >= 2 && ($valor[0] === '"' || $valor[0] === "'") && $valor[-1] === $valor[0]) {
                $valor = substr($valor, 1, -1);
            }
            self::$valores[$clave] = $valor;
        }
        self::$cargado = true;
    }

    public static function texto(string $clave, ?string $porDefecto = null): string
    {
        self::verificarCarga();
        if (array_key_exists($clave, self::$valores)) {
            return self::$valores[$clave];
        }
        if ($porDefecto === null) {
            throw new RuntimeException("Falta la clave de configuración {$clave} en .env.");
        }
        return $porDefecto;
    }

    public static function entero(string $clave, ?int $porDefecto = null): int
    {
        $valor = self::texto($clave, $porDefecto === null ? null : (string) $porDefecto);
        if (!is_numeric($valor)) {
            throw new RuntimeException("La clave de configuración {$clave} debe ser un número.");
        }
        return (int) $valor;
    }

    public static function esDesarrollo(): bool
    {
        return self::texto('APP_ENTORNO', 'produccion') === 'desarrollo';
    }

    private static function verificarCarga(): void
    {
        if (!self::$cargado) {
            throw new RuntimeException('La configuración no se ha cargado. Llama a Config::cargar() primero.');
        }
    }
}
