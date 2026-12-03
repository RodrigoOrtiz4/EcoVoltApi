<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use App\Http\ApiException;

/**
 * Periodo de consulta en días completos de hora local: de "desde" a "hasta" inclusive (AAAA-MM-DD).
 * Si no llega ninguna de las dos fechas, el periodo es "todo" (null).
 */
final class Periodo
{
    private function __construct()
    {
    }

    /**
     * @return array{desde: string, hasta: string, desdeBd: string, hastaBd: string, dias: int}|null
     * @throws ApiException 422 si alguna fecha no es válida
     */
    public static function opcional(mixed $desde, mixed $hasta): ?array
    {
        $vacio = static fn (mixed $v): bool => $v === null || $v === '';
        if ($vacio($desde) && $vacio($hasta)) {
            return null;
        }

        $zona = Fecha::zonaLocal();
        $hoy = Fecha::ahora()->setTimezone($zona)->format('Y-m-d');
        $leer = static function (mixed $valor) use ($zona): ?DateTimeImmutable {
            if (!is_string($valor)) {
                return null;
            }
            $f = DateTimeImmutable::createFromFormat('!Y-m-d', $valor, $zona);
            return $f !== false && $f->format('Y-m-d') === $valor ? $f : null;
        };
        $inicio = $leer($desde);
        $fin = $leer($hasta);
        $errores = [];
        if ($inicio === null) {
            $errores['desde'] = 'Elige la fecha de inicio del periodo.';
        }
        if ($fin === null) {
            $errores['hasta'] = 'Elige la fecha de fin del periodo.';
        } elseif ($fin->format('Y-m-d') > $hoy) {
            $errores['hasta'] = 'La fecha de fin no puede ser posterior a hoy.';
        }
        if ($errores === [] && $inicio > $fin) {
            $errores['desde'] = 'La fecha de inicio debe ser anterior o igual a la fecha de fin.';
        }
        if ($errores !== []) {
            throw ApiException::validacion($errores);
        }
        return [
            'desde'   => $inicio->format('Y-m-d'),
            'hasta'   => $fin->format('Y-m-d'),
            'desdeBd' => Fecha::aBd($inicio),
            'hastaBd' => Fecha::aBd($fin->modify('+1 day')),
            'dias'    => (int) $inicio->diff($fin)->days + 1,
        ];
    }
}
