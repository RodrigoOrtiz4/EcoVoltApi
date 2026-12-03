<?php

declare(strict_types=1);

namespace App\Support;

use Throwable;

/**
 * Ejecuta un bloque dentro de una transacción: todo se guarda o nada se guarda.
 * Permite a los servicios agrupar varias operaciones de repositorio sin usar PDO directamente.
 */
final class Transaccion
{
    private function __construct()
    {
    }

    /**
     * @template T
     * @param callable(): T $bloque
     * @return T
     */
    public static function ejecutar(callable $bloque): mixed
    {
        $pdo = BaseDatos::conexion();
        $pdo->beginTransaction();
        try {
            $resultado = $bloque();
            $pdo->commit();
            return $resultado;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
