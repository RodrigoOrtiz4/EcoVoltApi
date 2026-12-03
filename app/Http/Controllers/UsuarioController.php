<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Request;
use App\Http\Response;
use App\Http\Validador;
use App\Services\UsuarioService;
use App\Support\CorreosCuenta;
use App\Support\Constantes;

/**
 * Administración de usuarios (ADMINISTRATIVO):
 *   GET /usuarios, GET /usuarios/{id}, PUT /usuarios/{id}/estado,
 *   POST /usuarios/{id}/aceptar, POST /usuarios/{id}/rechazar
 *
 * El administrador atiende solicitudes y activa o desactiva cuentas. No crea cuentas (cada quien
 * la solicita), no edita los datos de otras personas ni restablece contraseñas.
 */
final class UsuarioController
{
    private const ESTADOS = [
        Constantes::ESTADO_ACTIVO, Constantes::ESTADO_INACTIVO, Constantes::ESTADO_PENDIENTE, Constantes::ESTADO_RECHAZADO,
    ];

    public function __construct(private readonly UsuarioService $usuarios)
    {
    }

    public function listar(Request $request): Response
    {
        $filtros = [
            'estado' => in_array($request->consulta('estado'), self::ESTADOS, true) ? $request->consulta('estado') : null,
            'rol'    => array_key_exists((string) $request->consulta('rol'), Constantes::ETIQUETAS_ROL) ? $request->consulta('rol') : null,
            'buscar' => is_string($request->consulta('buscar')) ? mb_substr(trim($request->consulta('buscar')), 0, 60) : null,
        ];
        $p = $request->paginacion();
        [$elementos, $total] = $this->usuarios->listar($request->usuario(), $filtros, $p['desplazamiento'], $p['porPagina']);
        return Response::paginada($elementos, $p['pagina'], $p['porPagina'], $total);
    }

    public function ver(Request $request): Response
    {
        return Response::ok($this->usuarios->obtener($request->usuario(), $request->parametroEntero('id'))->aArreglo());
    }

    public function cambiarEstado(Request $request): Response
    {
        $v = new Validador($request->cuerpo());
        $v->enLista('estado', [Constantes::ESTADO_ACTIVO, Constantes::ESTADO_INACTIVO], 'Indica si la cuenta queda activa o inactiva.');
        $v->validar();

        $usuario = $this->usuarios->cambiarEstado($request->usuario(), $request->parametroEntero('id'), $v->valor('estado'));
        $mensaje = $usuario->esActivo() ? '¡Cuenta activada!' : 'Cuenta desactivada.';
        return Response::ok(['usuario' => $usuario->aArreglo(), 'mensaje' => $mensaje]);
    }

    public function aceptar(Request $request): Response
    {
        $v = new Validador($request->cuerpo());
        $v->enLista('rol', Constantes::ROLES_ALTA_ADMINISTRADOR, 'Selecciona un rol de la lista.', false);
        $v->validar();

        $usuario = $this->usuarios->aceptarSolicitud($request->usuario(), $request->parametroEntero('id'), $v->valor('rol'));
        CorreosCuenta::solicitudAceptada($usuario);
        return Response::ok(['usuario' => $usuario->aArreglo(), 'mensaje' => '¡Solicitud aceptada!']);
    }

    public function rechazar(Request $request): Response
    {
        $usuario = $this->usuarios->rechazarSolicitud($request->usuario(), $request->parametroEntero('id'));
        CorreosCuenta::solicitudRechazada($usuario);
        return Response::ok(['usuario' => $usuario->aArreglo(), 'mensaje' => 'Solicitud rechazada.']);
    }
}
