<?php

declare(strict_types=1);

namespace App\Support;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Fechas: se guardan en UTC ("Y-m-d H:i:s") y la API las entrega en
 * ISO 8601 con "Z". Cada cliente las muestra en America/Mexico_City.
 */
final class Fecha
{
    private const FORMATO_BD = 'Y-m-d H:i:s';

    private function __construct()
    {
    }

    public static function ahora(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public static function ahoraBd(): string
    {
        return self::ahora()->format(self::FORMATO_BD);
    }

    public static function enMinutosBd(int $minutos): string
    {
        return self::ahora()->add(new DateInterval("PT{$minutos}M"))->format(self::FORMATO_BD);
    }

    public static function haceMinutosBd(int $minutos): string
    {
        return self::ahora()->sub(new DateInterval("PT{$minutos}M"))->format(self::FORMATO_BD);
    }

    /** "2026-11-21 18:30:00" (UTC) -> "2026-11-21T18:30:00Z". */
    public static function aIso(?string $fechaBd): ?string
    {
        if ($fechaBd === null || $fechaBd === '') {
            return null;
        }
        $fecha = DateTimeImmutable::createFromFormat(self::FORMATO_BD, $fechaBd, new DateTimeZone('UTC'));
        return $fecha === false ? $fechaBd : $fecha->format('Y-m-d\TH:i:s\Z');
    }

    /** Zona horaria de la escuela (ZONA_HORARIA_LOCAL), para contar días y semanas. */
    public static function zonaLocal(): DateTimeZone
    {
        return new DateTimeZone(Config::texto('ZONA_HORARIA_LOCAL', 'America/Mexico_City'));
    }

    /** Fecha UTC de la base ("Y-m-d H:i:s") en hora local. */
    public static function aLocal(string $fechaBd): DateTimeImmutable
    {
        return (new DateTimeImmutable($fechaBd, new DateTimeZone('UTC')))->setTimezone(self::zonaLocal());
    }

    /** Cualquier fecha a texto de la base en UTC. */
    public static function aBd(DateTimeImmutable $fecha): string
    {
        return $fecha->setTimezone(new DateTimeZone('UTC'))->format(self::FORMATO_BD);
    }
}
