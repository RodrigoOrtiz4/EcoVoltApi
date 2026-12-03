<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Request;
use App\Http\Response;
use App\Http\Validador;
use App\Services\CuentaService;
use App\Support\Constantes;
use App\Support\CorreosCuenta;

/**
 * Creación pública de cuentas:
 *   POST /cuentas/solicitudes    personal (queda PENDIENTE)
 *   POST /cuentas/alumnos        alumno con código de grupo (queda ACTIVO)
 *   POST /cuentas/instituciones  institución nueva + su Administrativo (escritorio, queda ACTIVO)
 *   GET  /instituciones          lista de instituciones activas (registro del escritorio)
 */
final class CuentaController
{
    public function __construct(private readonly CuentaService $cuentas)
    {
    }

    public function solicitar(Request $request): Response
    {
        $v = new Validador($request->cuerpo());
        $v->texto('nombre', 'tu nombre', 1, 30)
            ->texto('apellido', 'tu apellido', 1, 30)
            ->correo()
            ->contrasenaNueva('contrasena')
            ->coincide('confirmacion', 'contrasena', 'Las contraseñas no coinciden.')
            ->enLista('rol', Constantes::ROLES_SOLICITABLES, 'Selecciona el rol que necesitas.')
            ->telefono();
        // La institución se indica con su clave (web y móvil) o con su id (escritorio).
        $porId = ($request->cuerpo()['institucionId'] ?? null) !== null;
        if ($porId) {
            $v->entero('institucionId', 'tu institución');
        } else {
            $v->texto('claveInstitucion', 'la clave de tu institución', 1, 20);
        }
        $v->validar();

        $datos = $v->valores() + ['institucionId' => null, 'claveInstitucion' => null];
        $usuario = $this->cuentas->solicitarCuenta($datos);
        // Desde la web, la app o el escritorio
        CorreosCuenta::solicitudRecibida($usuario);
        return Response::creado([
            'usuario' => $usuario->aArreglo(),
            'mensaje' => 'Tu solicitud fue enviada. Podrás entrar cuando el administrador de tu escuela la acepte.',
        ]);
    }

    public function registrarAlumno(Request $request): Response
    {
        $v = new Validador($request->cuerpo());
        $v->texto('nombre', 'tu nombre', 1, 30)
            ->texto('apellido', 'tu apellido', 1, 30)
            ->telefono()
            ->correo()
            ->contrasenaNueva('contrasena')
            ->coincide('confirmacion', 'contrasena', 'Las contraseñas no coinciden.')
            ->texto('codigoGrupo', 'el código de tu grupo', 4, 10);
        $v->validar();

        $resultado = $this->cuentas->registrarAlumno($v->valores());
        CorreosCuenta::bienvenidaAlumno($resultado['usuario'], (string) $resultado['grupo']['nombre']);
        return Response::creado($resultado + ['mensaje' => '¡Cuenta creada!']);
    }

    /** GET /instituciones: lista pública para el registro del escritorio. */
    public function instituciones(Request $request): Response
    {
        return Response::ok($this->cuentas->instituciones());
    }

    /** POST /cuentas/instituciones: institución nueva + su Administrativo (escritorio). */
    public function registrarInstitucion(Request $request): Response
    {
        $v = new Validador($request->cuerpo());
        $v->texto('nombreInstitucion', 'el nombre de la institución', 3, 100)
            ->texto('giro', 'el giro de la institución', 2, 50)
            ->texto('claveInstitucion', 'la clave de la institución', 4, 20, false)
            ->texto('nombre', 'tu nombre', 1, 30)
            ->texto('apellido', 'tu apellido', 1, 30)
            ->correo()
            ->contrasenaNueva('contrasena')
            ->coincide('confirmacion', 'contrasena', 'Las contraseñas no coinciden.')
            ->telefono();
        $clave = $v->valor('claveInstitucion');
        if (is_string($clave) && !preg_match('/^[A-Za-z0-9-]+$/', $clave)) {
            $v->errorEn('claveInstitucion', 'Usa solo letras, números y guiones.');
        }
        $v->validar();

        $resultado = $this->cuentas->registrarInstitucion($v->valores());
        $usuario = $resultado['usuario'];
        CorreosCuenta::bienvenidaInstitucion($usuario);

        return Response::creado([
            'institucion' => $resultado['institucion'],
            'usuario'     => $usuario->aArreglo(),
            'mensaje'     => '¡Cuenta creada!',
        ]);
    }
}
