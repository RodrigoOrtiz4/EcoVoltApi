<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\EnvioPush;

/**
 * Avisos dentro de la app + notificación push al teléfono (guía 7.9).
 * Envuelve al repositorio normal: cada aviso nuevo (no los repetidos por su clave única)
 * se manda también a los teléfonos de esa persona. Todo lo demás pasa tal cual.
 */
final class NotificacionConPush implements NotificacionRepository
{
    public function __construct(
        private readonly NotificacionRepository $notificaciones,
        private readonly DispositivoRepository $dispositivos,
        private readonly EnvioPush $push
    ) {
    }

    public function crear(int $institucionId, int $usuarioId, string $tipo, string $titulo, string $mensaje, ?string $enlace, ?string $claveUnica): bool
    {
        $nueva = $this->notificaciones->crear($institucionId, $usuarioId, $tipo, $titulo, $mensaje, $enlace, $claveUnica);
        if ($nueva && $this->push->activo()) {
            // Se lee antes de cualquier otra consulta (después de un SELECT, MySQL lo regresa en 0)
            $avisoId = $this->notificaciones->ultimoId();
            $fids = $this->dispositivos->fidsDe($usuarioId);
            if ($fids !== []) {
                // Con el tipo, el enlace y el id, la app abre la sección del aviso y lo marca como leído
                $datos = ['tipo' => $tipo, 'enlace' => (string) $enlace, 'avisoId' => (string) ($avisoId ?? '')];
                $invalidos = $this->push->enviar($fids, $titulo, $mensaje, $datos);
                $this->dispositivos->eliminarFids($invalidos);
            }
        }
        return $nueva;
    }

    public function ultimoId(): ?int
    {
        return $this->notificaciones->ultimoId();
    }

    public function listar(int $usuarioId, int $limite): array
    {
        return $this->notificaciones->listar($usuarioId, $limite);
    }

    public function noLeidas(int $usuarioId): int
    {
        return $this->notificaciones->noLeidas($usuarioId);
    }

    public function marcarLeida(int $id, int $usuarioId): bool
    {
        return $this->notificaciones->marcarLeida($id, $usuarioId);
    }

    public function marcarTodasLeidas(int $usuarioId): void
    {
        $this->notificaciones->marcarTodasLeidas($usuarioId);
    }

    public function eliminarPorClave(string $prefijo): void
    {
        $this->notificaciones->eliminarPorClave($prefijo);
    }

    public function marcarLeidasPorClave(string $prefijo): void
    {
        $this->notificaciones->marcarLeidasPorClave($prefijo);
    }
}
