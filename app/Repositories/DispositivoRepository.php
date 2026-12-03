<?php

declare(strict_types=1);

namespace App\Repositories;

/** Teléfonos que reciben notificaciones push (tabla dispositivos, migración 007). */
interface DispositivoRepository
{
    /** Da de alta el FID para esa persona; si ya existía (aunque fuera de otra persona), se le reasigna. */
    public function registrar(int $usuarioId, string $fid, string $plataforma): void;

    /** @return bool false si ese FID no era de esa persona */
    public function eliminar(int $usuarioId, string $fid): bool;

    /** @return list<string> */
    public function fidsDe(int $usuarioId): array;

    /** Los que Firebase dijo que ya no existen. @param list<string> $fids */
    public function eliminarFids(array $fids): void;
}
