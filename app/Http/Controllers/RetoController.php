<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Request;
use App\Http\Response;
use App\Services\RetoService;

/**
 * Retos de ahorro (migración 009). Rutas y permisos en routes/api.php:
 *   Docente:  GET|POST /retos, GET|PUT|DELETE /retos/{id}, PUT /retos/{id}/fecha-limite,
 *             POST /retos/{id}/publicar | /borrador,
 *             GET /envios-reto, GET /envios-reto/{id}/foto, POST /envios-reto/{id}/validar | /rechazar,
 *             POST /envios-reto/validar (varios a la vez)
 *   Alumno:   GET /mis-retos, POST /mis-retos/{id}/envios
 */
final class RetoController
{
    public function __construct(private readonly RetoService $retos)
    {
    }

    // ------------------------------------------------------------------ docente

    public function listar(Request $r): Response
    {
        return Response::ok($this->retos->listar($r->usuario()));
    }

    public function ver(Request $r): Response
    {
        return Response::ok($this->retos->obtener($r->usuario(), $r->parametroEntero('id')));
    }

    public function crear(Request $r): Response
    {
        return Response::creado(['reto' => $this->retos->crear($r->usuario(), $r->cuerpo()), 'mensaje' => '¡Reto creado!']);
    }

    public function actualizar(Request $r): Response
    {
        return Response::ok(['reto' => $this->retos->actualizar($r->usuario(), $r->parametroEntero('id'), $r->cuerpo()), 'mensaje' => '¡Datos guardados correctamente!']);
    }

    public function fechaLimite(Request $r): Response
    {
        return Response::ok(['reto' => $this->retos->cambiarFechaLimite($r->usuario(), $r->parametroEntero('id'), $r->cuerpo()), 'mensaje' => '¡Fecha límite guardada!']);
    }

    public function eliminar(Request $r): Response
    {
        $this->retos->eliminar($r->usuario(), $r->parametroEntero('id'));
        return Response::ok(['mensaje' => 'Reto eliminado.']);
    }

    public function publicar(Request $r): Response
    {
        return Response::ok(['reto' => $this->retos->publicar($r->usuario(), $r->parametroEntero('id'), $r->entrada('grupos')), 'mensaje' => '¡Reto publicado!']);
    }

    public function borrador(Request $r): Response
    {
        return Response::ok(['reto' => $this->retos->volverABorrador($r->usuario(), $r->parametroEntero('id')), 'mensaje' => 'El reto volvió a borrador.']);
    }

    public function envios(Request $r): Response
    {
        return Response::ok($this->retos->envios($r->usuario(), $r->consulta('estado'), $r->consulta('grupo'), $r->consulta('reto')));
    }

    public function foto(Request $r): Response
    {
        $foto = $this->retos->rutaFoto($r->usuario(), $r->parametroEntero('id'));
        return Response::archivo($foto['ruta'], $foto['tipo']);
    }

    public function validar(Request $r): Response
    {
        return Response::ok(['envio' => $this->retos->validar($r->usuario(), $r->parametroEntero('id')), 'mensaje' => '¡Reto validado! Se dieron sus puntos.']);
    }

    public function rechazar(Request $r): Response
    {
        return Response::ok(['envio' => $this->retos->rechazar($r->usuario(), $r->parametroEntero('id'), $r->entrada('motivo')), 'mensaje' => 'Reto rechazado. Tu alumno puede enviarlo otra vez.']);
    }

    public function validarVarios(Request $r): Response
    {
        $resultado = $this->retos->validarVarios($r->usuario(), $r->entrada('envios'));
        $n = $resultado['validados'];
        $mensaje = $n === 0 ? 'No había envíos por validar.'
            : ($n === 1 ? '¡1 reto validado! Se dieron ' : "¡{$n} retos validados! Se dieron ") . $resultado['puntos'] . ' puntos.';
        return Response::ok($resultado + ['mensaje' => $mensaje]);
    }

    // ------------------------------------------------------------------ alumno

    public function misRetos(Request $r): Response
    {
        return Response::ok($this->retos->delAlumno($r->usuario()));
    }

    public function enviar(Request $r): Response
    {
        return Response::creado(['reto' => $this->retos->enviar($r->usuario(), $r->parametroEntero('id'), $r->cuerpo()),
            'mensaje' => '¡Reto enviado! Tu docente lo revisará para darte tus puntos.']);
    }
}
