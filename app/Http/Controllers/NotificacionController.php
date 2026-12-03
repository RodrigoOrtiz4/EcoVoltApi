<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\ApiException;
use App\Http\Request;
use App\Http\Response;
use App\Repositories\NotificacionRepository;
use App\Support\Fecha;

/**
 * Avisos de quien consulta (lecturas faltantes, alertas, solicitudes de cuenta):
 *   GET  /notificaciones?limite=   las más recientes y cuántas no se han leído
 *   PUT  /notificaciones/{id}/leida
 *   POST /notificaciones/leer-todas
 */
final class NotificacionController
{
    public function __construct(private readonly NotificacionRepository $notificaciones)
    {
    }

    public function listar(Request $request): Response
    {
        $usuarioId = $request->usuario()->id;
        $limite = filter_var($request->consulta('limite', 10), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 50]]) ?: 10;
        return Response::ok([
            'noLeidas'  => $this->notificaciones->noLeidas($usuarioId),
            'elementos' => array_map(static fn (array $n): array => [
                'id'       => (int) $n['pkNotificacion'],
                'tipo'     => $n['tipo'],
                'titulo'   => $n['titulo'],
                'mensaje'  => $n['mensaje'],
                'enlace'   => $n['enlace'],
                'leida'    => (bool) $n['leida'],
                'creadaEn' => Fecha::aIso($n['creada_en']),
            ], $this->notificaciones->listar($usuarioId, $limite)),
        ]);
    }

    public function marcarLeida(Request $request): Response
    {
        if (!$this->notificaciones->marcarLeida($request->parametroEntero('id'), $request->usuario()->id)) {
            throw ApiException::noEncontrado('No encontramos ese aviso.');
        }
        return Response::sinContenido();
    }

    public function leerTodas(Request $request): Response
    {
        $this->notificaciones->marcarTodasLeidas($request->usuario()->id);
        return Response::sinContenido();
    }
}
