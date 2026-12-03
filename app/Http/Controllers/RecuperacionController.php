<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Request;
use App\Http\Response;
use App\Http\Validador;
use App\Services\RecuperacionService;

/**
 * Recuperación de contraseña con código por correo:
 *   POST /auth/codigo-recuperacion, POST /auth/codigo-recuperacion/validar,
 *   POST /auth/codigo-recuperacion/restablecer
 */
final class RecuperacionController
{
    public function __construct(private readonly RecuperacionService $recuperacion)
    {
    }

    public function enviarCodigo(Request $request): Response
    {
        $v = new Validador($request->cuerpo());
        $v->correo();
        $v->validar();

        $this->recuperacion->enviarCodigo($v->valor('correo'), $request->ip);
        return Response::ok(['mensaje' => 'Si el correo está registrado, te enviamos un código de recuperación.']);
    }

    public function validarCodigo(Request $request): Response
    {
        $v = $this->validadorCodigo($request);
        $v->validar();

        $this->recuperacion->validarCodigo($v->valor('correo'), $v->valor('codigo'), $request->ip);
        return Response::ok(['valido' => true]);
    }

    public function restablecerConCodigo(Request $request): Response
    {
        $v = $this->validadorCodigo($request);
        $v->contrasenaNueva('contrasenaNueva')
            ->coincide('confirmacion', 'contrasenaNueva', 'Las contraseñas no coinciden.');
        $v->validar();

        $this->recuperacion->restablecerConCodigo($v->valor('correo'), $v->valor('codigo'), $v->valor('contrasenaNueva'), $request->ip);
        return Response::ok(['mensaje' => '¡Contraseña restablecida! Ya puedes iniciar sesión.']);
    }

    private function validadorCodigo(Request $request): Validador
    {
        $v = new Validador($request->cuerpo());
        $v->correo()->texto('codigo', 'el código', 6, 6);
        if (!$v->tieneError('codigo') && !ctype_digit((string) $v->valor('codigo'))) {
            $v->errorEn('codigo', 'El código tiene 6 dígitos.');
        }
        return $v;
    }
}
