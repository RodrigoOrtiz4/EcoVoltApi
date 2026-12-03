<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Request;
use App\Http\Response;
use App\Http\Validador;
use App\Services\AuthService;
use App\Services\UsuarioService;

/**
 * Sesión y cuenta propia:
 *   POST /auth/login, POST /auth/logout, GET /auth/yo, PUT /perfil,
 *   POST /auth/cambiar-contrasena
 */
final class AuthController
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly UsuarioService $usuarios
    ) {
    }

    public function login(Request $request): Response
    {
        $v = new Validador($request->cuerpo());
        $v->correo()
            ->contrasena('contrasena')
            ->enLista('cliente', AuthService::CLIENTES, 'Indica desde qué aplicación inicias sesión.', false);
        $v->validar();

        $sesion = $this->auth->iniciarSesion(
            $v->valor('correo'),
            $v->valor('contrasena'),
            $v->valor('cliente') ?? 'web',
            $request->ip
        );
        return Response::ok($sesion);
    }

    public function logout(Request $request): Response
    {
        $this->auth->cerrarSesion((string) $request->tokenHash());
        return Response::ok(['mensaje' => 'Cerraste sesión.']);
    }

    public function yo(Request $request): Response
    {
        return Response::ok($this->auth->sesion($request->usuario()));
    }

    public function actualizarPerfil(Request $request): Response
    {
        $v = new Validador($request->cuerpo());
        // Nombre, apellido y teléfono son obligatorios para todos los roles. Si el nombre se tomó
        // de Google no se puede cambiar: se ignora lo que llegue (UsuarioService::actualizarPerfil).
        $deGoogle = $request->usuario()->nombreDeGoogle;
        $v->texto('nombre', 'tu nombre', 1, 30, !$deGoogle)
            ->texto('apellido', 'tu apellido', 1, 30, !$deGoogle)
            ->telefono();
        $v->validar();

        $usuario = $this->usuarios->actualizarPerfil($request->usuario(), $v->valores());
        return Response::ok(['usuario' => $usuario->aArreglo(), 'mensaje' => '¡Datos guardados correctamente!']);
    }

    public function cambiarContrasena(Request $request): Response
    {
        $usuario = $request->usuario();
        AuthService::exigirContrasena($usuario);   // antes de validar: no tiene "contraseña actual"
        $v = new Validador($request->cuerpo());
        $v->contrasena('contrasenaActual', 'Ingresa tu contraseña actual.')
            ->contrasenaNueva('contrasenaNueva')
            ->coincide('confirmacion', 'contrasenaNueva', 'Las contraseñas no coinciden.');
        $v->validar();

        $this->auth->cambiarContrasena(
            $usuario,
            $v->valor('contrasenaActual'),
            $v->valor('contrasenaNueva'),
            $request->tokenHash()
        );
        return Response::ok(['mensaje' => '¡Contraseña actualizada!']);
    }
}
