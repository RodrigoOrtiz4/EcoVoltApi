<?php

declare(strict_types=1);

namespace App\Repositories;

/** Avisos dentro de la web (tabla notificaciones), una fila por destinatario. */
interface NotificacionRepository
{
    /**
     * No duplica si ya existe una notificación con la misma clave única.
     * @return bool true si se creó (false si ya existía)
     */
    public function crear(
        int $institucionId,
        int $usuarioId,
        string $tipo,
        string $titulo,
        string $mensaje,
        ?string $enlace,
        ?string $claveUnica
    ): bool;

    /** Id de la última notificación creada con crear() (para mandarlo en el push). */
    public function ultimoId(): ?int;

    /** @return list<array> las más recientes primero */
    public function listar(int $usuarioId, int $limite): array;

    public function noLeidas(int $usuarioId): int;

    /** @return bool false si no es de esa persona */
    public function marcarLeida(int $id, int $usuarioId): bool;

    public function marcarTodasLeidas(int $usuarioId): void;

    /**
     * Avisos que ya no aplican (p. ej. la solicitud ya se respondió): se borran para todos.
     * $prefijo es el inicio de la clave única, p. ej. "solicitud:15:".
     */
    public function eliminarPorClave(string $prefijo): void;

    /** Marca como leídos, para todos, los avisos cuya clave empieza con $prefijo. */
    public function marcarLeidasPorClave(string $prefijo): void;
}
