<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Request;
use App\Http\Response;
use App\Http\Validador;
use App\Services\AccesoGoogleService;
use App\Services\AuthService;
use App\Support\Constantes;
use App\Support\CorreosCuenta;

/**
 * Google (migraciones 012 y 013):
 *   GET /auth/google/configuracion, POST /auth/google,
 *   POST /auth/google/vincular, DELETE /auth/google/vincular,
 *   POST /cuentas/google/solicitudes (personal, web), POST /cuentas/google/alumnos (app)
 */
final class GoogleController
{
    public function __construct(private readonly AccesoGoogleService $google)
    {
    }

    public function configuracion(Request $request): Response
    {
        return Response::ok($this->google->configuracion());
    }

    public function entrar(Request $request): Response
    {
        $v = $this->validarToken($request);
        $v->enLista('cliente', AuthService::CLIENTES, 'Indica desde qué aplicación inicias sesión.', false);
        $v->validar();

        return Response::ok($this->google->iniciarSesion(
            $v->valor('idToken'),
            $v->valor('nonce'),
            $v->valor('cliente') ?? 'web'
        ));
    }

    public function vincular(Request $request): Response
    {
        $v = $this->validarToken($request);
        $v->validar();

        $usuario = $this->google->vincular($request->usuario(), $v->valor('idToken'), $v->valor('nonce'));
        return Response::ok(['usuario' => $usuario->aArreglo(), 'mensaje' => '¡Listo! Ya puedes entrar con tu cuenta de Google.']);
    }

    public function solicitar(Request $request): Response
    {
        $v = $this->validarToken($request);
        $v->texto('nombre', 'tu nombre', 1, 30)
            ->texto('apellido', 'tu apellido', 1, 30)
            ->enLista('rol', Constantes::ROLES_SOLICITABLES, 'Selecciona el rol que necesitas.')
            ->telefono()
            ->texto('claveInstitucion', 'la clave de tu institución', 1, 20);
        $v->validar();

        $usuario = $this->google->solicitarCuenta($v->valor('idToken'), $v->valor('nonce'), [
            'nombre'           => $v->valor('nombre'),
            'apellido'         => $v->valor('apellido'),
            'rol'              => $v->valor('rol'),
            'telefono'         => $v->valor('telefono'),
            'claveInstitucion' => $v->valor('claveInstitucion'),
        ]);
        CorreosCuenta::solicitudRecibida($usuario);
        return Response::creado([
            'usuario' => $usuario->aArreglo(),
            'mensaje' => 'Tu solicitud fue enviada. Podrás entrar con Google cuando el administrador de tu escuela la acepte.',
        ]);
    }

    public function registrarAlumno(Request $request): Response
    {
        $v = $this->validarToken($request);
        $v->texto('nombre', 'tu nombre', 1, 30)
            ->texto('apellido', 'tu apellido', 1, 30)
            ->telefono()
            ->texto('codigoGrupo', 'el código de tu grupo', 4, 10)
            ->enLista('cliente', AuthService::CLIENTES, 'Indica desde qué aplicación te registras.', false);
        $v->validar();

        $resultado = $this->google->registrarAlumno($v->valor('idToken'), $v->valor('nonce'), $v->valor('cliente') ?? 'movil', [
            'nombre'      => $v->valor('nombre'),
            'apellido'    => $v->valor('apellido'),
            'telefono'    => $v->valor('telefono'),
            'codigoGrupo' => $v->valor('codigoGrupo'),
        ]);
        CorreosCuenta::bienvenidaAlumno($resultado['usuario'], (string) $resultado['grupo']['nombre']);
        return Response::creado($resultado + ['mensaje' => '¡Cuenta creada!']);
    }

    public function desvincular(Request $request): Response
    {
        $usuario = $this->google->desvincular($request->usuario());
        return Response::ok(['usuario' => $usuario->aArreglo(), 'mensaje' => 'Desvinculaste tu cuenta de Google. Entra con tu correo y contraseña.']);
    }

    private function validarToken(Request $request): Validador
    {
        $v = new Validador($request->cuerpo());
        $v->texto('idToken', 'el comprobante de Google', 20, 4096);
        $v->texto('nonce', 'el nonce', 1, 128, false);
        return $v;
    }
}
