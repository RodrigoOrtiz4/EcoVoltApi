<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\ApiException;
use App\Models\Usuario;
use App\Repositories\UsuarioRepository;
use App\Support\Constantes;
use App\Support\CorreosCuenta;
use App\Support\TokenGoogle;

/**
 * Google (migraciones 012 y 013). Google solo confirma quién es la persona; el rol y la
 * institución son los de EcoVolt.
 *
 * Entrar: se encuentra la cuenta por el identificador de Google ya vinculado o, la primera
 * vez, por el correo de Google (que entonces queda vinculado). Quien usa otro correo de
 * Google la vincula desde su perfil después de entrar con su contraseña. Después todo sigue
 * igual que con contraseña: estado de la cuenta, institución activa y aplicación permitida.
 *
 * Crear cuenta: el personal la solicita desde la web y el alumno se registra desde la app,
 * con los mismos datos que con contraseña salvo el correo (es el de Google) y la contraseña
 * (no tiene). Si después quiere una, la crea con un código por correo.
 */
final class AccesoGoogleService
{
    public function __construct(
        private readonly TokenGoogle $google,
        private readonly UsuarioRepository $usuarios,
        private readonly AuthService $auth,
        private readonly CuentaService $cuentas,
        private readonly ?string $clienteWeb
    ) {
    }

    /** Lo que necesitan las aplicaciones para mostrar el botón (la app móvil usa el ID de cliente web). */
    public function configuracion(): array
    {
        return ['habilitado' => $this->google->habilitado(), 'clienteWeb' => $this->google->habilitado() ? $this->clienteWeb : null];
    }

    /** @return array respuesta igual a la de POST /auth/login */
    public function iniciarSesion(string $idToken, ?string $nonce, string $cliente): array
    {
        $google = $this->verificar($idToken, $nonce);

        $usuario = $this->usuarios->buscarPorGoogle($google['sub']);
        if ($usuario === null) {
            $usuario = $this->usuarios->buscarPorCorreo($google['email']);
            if ($usuario === null) {
                throw new ApiException(
                    404,
                    'CUENTA_GOOGLE_NO_ENCONTRADA',
                    "No hay una cuenta de EcoVolt con el correo {$google['email']}. Si tienes cuenta con otro correo, "
                    . 'entra con tu contraseña y vincula tu cuenta de Google desde tu perfil.'
                );
            }
            if ($usuario->googleSub !== null) {
                throw new ApiException(
                    403,
                    'GOOGLE_OTRA_CUENTA',
                    'Tu cuenta de EcoVolt está vinculada a otra cuenta de Google. Entra con esa o con tu contraseña.'
                );
            }
            // Primera vez: se vincula solo si la cuenta puede entrar
            $this->auth->verificarAcceso($usuario, $cliente);
            $this->usuarios->vincularGoogle($usuario->id, $google['sub'], $google['email']);
            $usuario = $this->usuarios->buscarPorId($usuario->id);
            CorreosCuenta::googleVinculado($usuario, $google['email']);
        }

        return $this->auth->abrirSesion($usuario, $cliente);
    }

    /** Vincula la cuenta de Google de quien ya inició sesión (puede ser un correo distinto). */
    public function vincular(Usuario $usuario, string $idToken, ?string $nonce): Usuario
    {
        $google = $this->verificar($idToken, $nonce);
        $otro = $this->usuarios->buscarPorGoogle($google['sub']);
        if ($otro !== null && $otro->id !== $usuario->id) {
            throw ApiException::conflicto(
                'GOOGLE_YA_VINCULADA',
                'Esa cuenta de Google ya está vinculada a otra cuenta de EcoVolt.'
            );
        }
        $this->usuarios->vincularGoogle($usuario->id, $google['sub'], $google['email']);
        $vinculado = $this->usuarios->buscarPorId($usuario->id);
        if ($usuario->googleSub !== $google['sub']) {   // volver a vincular la misma no avisa otra vez
            CorreosCuenta::googleVinculado($vinculado, $google['email']);
        }
        return $vinculado;
    }

    /**
     * Solicitud de cuenta del personal (web) con Google: queda PENDIENTE como cualquier otra.
     *
     * @param array{nombre: string, apellido: string, rol: string, telefono: ?string, claveInstitucion: string} $datos
     */
    public function solicitarCuenta(string $idToken, ?string $nonce, array $datos): Usuario
    {
        $google = $this->googleSinCuenta($idToken, $nonce);
        return $this->cuentas->solicitarCuenta(self::nombreDeGoogle($google) + $datos + [
            'correo' => $google['email'], 'contrasena' => null, 'institucionId' => null,
            'google' => [$google['sub'], $google['email']],
        ]);
    }

    /**
     * Registro de alumno (app) con Google: queda activo en su grupo y con la sesión abierta.
     *
     * @param array{nombre: string, apellido: string, telefono: string, codigoGrupo: string} $datos
     * @return array respuesta de POST /auth/login + grupo
     */
    public function registrarAlumno(string $idToken, ?string $nonce, string $cliente, array $datos): array
    {
        $google = $this->googleSinCuenta($idToken, $nonce);
        $registro = $this->cuentas->registrarAlumno(self::nombreDeGoogle($google) + $datos + [
            'correo' => $google['email'], 'contrasena' => null,
            'google' => [$google['sub'], $google['email']],
        ]);
        $usuario = $this->usuarios->buscarPorId((int) $registro['usuario']['id']);
        return $this->auth->abrirSesion($usuario, $cliente) + ['grupo' => $registro['grupo']];
    }

    /** Quita el vínculo; la persona sigue entrando con su contraseña. */
    public function desvincular(Usuario $usuario): Usuario
    {
        if (!$usuario->tieneContrasena()) {
            throw ApiException::conflicto(
                'GOOGLE_UNICO_ACCESO',
                'Tu cuenta entra solo con Google. Antes de desvincularla, crea una contraseña con «¿Olvidaste tu contraseña?».'
            );
        }
        $this->usuarios->vincularGoogle($usuario->id, null, null);
        return $this->usuarios->buscarPorId($usuario->id);
    }

    /**
     * Si Google da nombre y apellido, la cuenta usa esos (aunque el formulario mande otros) y
     * quedan sin poder editarse. Si falta alguno, se usan los que escribió la persona.
     *
     * @return array{nombre?: string, apellido?: string, nombreDeGoogle?: true}
     */
    private static function nombreDeGoogle(array $google): array
    {
        if (($google['nombre'] ?? null) === null || ($google['apellido'] ?? null) === null) {
            return [];
        }
        return ['nombre' => $google['nombre'], 'apellido' => $google['apellido'], 'nombreDeGoogle' => true];
    }

    /**
     * Verifica el comprobante y revisa que esa cuenta de Google todavía no tenga cuenta en EcoVolt.
     * @return array{sub: string, email: string, name: ?string}
     */
    private function googleSinCuenta(string $idToken, ?string $nonce): array
    {
        $google = $this->verificar($idToken, $nonce);
        $existente = $this->usuarios->buscarPorGoogle($google['sub']) ?? $this->usuarios->buscarPorCorreo($google['email']);
        if ($existente !== null) {
            throw ApiException::conflicto(...match ($existente->estado) {
                Constantes::ESTADO_PENDIENTE => ['SOLICITUD_EN_REVISION', 'Ya enviaste una solicitud con esta cuenta de Google. Te avisaremos por correo cuando el administrador la revise.'],
                Constantes::ESTADO_RECHAZADO => ['SOLICITUD_RECHAZADA', 'Ya hubo una solicitud con esta cuenta de Google y no fue aceptada. Comunícate con el administrador de tu escuela.'],
                default                      => ['CUENTA_EXISTENTE', 'Ya tienes una cuenta en EcoVolt con este correo. Inicia sesión con Google.'],
            });
        }
        return $google;
    }

    /** @return array{sub: string, email: string, name: ?string} */
    private function verificar(string $idToken, ?string $nonce): array
    {
        if (!$this->google->habilitado()) {
            throw new ApiException(
                503,
                'GOOGLE_NO_CONFIGURADO',
                'El inicio de sesión con Google no está disponible. Entra con tu correo y contraseña.'
            );
        }
        return $this->google->verificar($idToken, $nonce);
    }
}
