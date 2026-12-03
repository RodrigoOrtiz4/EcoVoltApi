<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\ApiException;
use App\Models\Usuario;
use App\Repositories\IntentoAccesoRepository;
use App\Repositories\TokenRepository;
use App\Repositories\UsuarioRepository;
use App\Support\Config;
use App\Support\Constantes;
use App\Support\Contrasena;
use App\Support\Fecha;

/**
 * Inicio y cierre de sesión, validación de tokens y cambio de contraseña.
 *
 * El rol NO se elige al entrar (Guía 2.6 a): se toma de la cuenta.
 */
final class AuthService
{
    public const CLIENTES = ['web', 'movil', 'escritorio'];

    /** Solo se actualiza "ultimo_uso" del token si pasaron estos minutos (evita escribir en cada solicitud). */
    private const MINUTOS_ENTRE_REGISTROS_DE_USO = 5;

    private const MENSAJE_CREDENCIALES = 'Correo o contraseña incorrectos. Revísalos e intenta de nuevo.';

    public const MENSAJE_CUENTA_GOOGLE = 'Esta cuenta entra con Google, desde la web o la app. Si necesitas una contraseña, '
        . 'créala en «¿Olvidaste tu contraseña?» con un código que te enviamos a tu correo.';

    public const MENSAJE_SIN_CONTRASENA = 'Tu cuenta entra con Google y todavía no tiene contraseña. Para crear una, cierra sesión '
        . 'y usa «¿Olvidaste tu contraseña?»: te enviaremos un código a tu correo.';

    public function __construct(
        private readonly UsuarioRepository $usuarios,
        private readonly TokenRepository $tokens,
        private readonly LimiteAccesoService $limite
    ) {
    }

    /**
     * @return array{token: string, expiraEn: string, usuario: array}
     */
    public function iniciarSesion(string $correo, string $contrasena, string $cliente, string $ip): array
    {
        $tipo = IntentoAccesoRepository::TIPO_LOGIN;
        $this->limite->verificar($tipo, $correo, $ip);

        $usuario = $this->usuarios->buscarPorCorreo($correo);
        if ($usuario !== null && !$usuario->tieneContrasena()) {
            $this->limite->registrarFallo($tipo, $correo, $ip);
            throw new ApiException(401, 'CUENTA_CON_GOOGLE', self::MENSAJE_CUENTA_GOOGLE);
        }
        // Contrasena::verificar gasta el mismo tiempo aunque el usuario no exista.
        if (!Contrasena::verificar($contrasena, $usuario?->contrasenaHash)) {
            $this->limite->registrarFallo($tipo, $correo, $ip);
            throw new ApiException(401, 'CREDENCIALES_INVALIDAS', self::MENSAJE_CREDENCIALES);
        }

        $this->limite->registrarExito($tipo, $correo, $ip);
        return $this->abrirSesion($usuario, $cliente);
    }

    /**
     * Revisa que la cuenta pueda entrar desde esa aplicación y le abre una sesión. La usan
     * el inicio de sesión con contraseña y el de Google (AccesoGoogleService).
     *
     * @return array{token: string, expiraEn: string, usuario: array}
     */
    public function abrirSesion(Usuario $usuario, string $cliente): array
    {
        $this->verificarAcceso($usuario, $cliente);

        $token = Contrasena::tokenAleatorio();
        $expiraEn = Fecha::enMinutosBd(Config::entero('TOKEN_DURACION_HORAS', 12) * 60);
        $this->tokens->crear($usuario->id, Contrasena::hashToken($token), $cliente, $expiraEn);

        return [
            'token'                  => $token,
            'expiraEn'               => Fecha::aIso($expiraEn),
            'usuario'                => $usuario->aArreglo(),
        ];
    }

    /**
     * Valida el token del encabezado Authorization (lo usa el middleware).
     *
     * @return array{0: Usuario, 1: string} usuario y hash del token
     */
    public function usuarioDeToken(string $token): array
    {
        $hash = Contrasena::hashToken($token);
        $registro = $this->tokens->buscarVigente($hash);
        if ($registro === null) {
            throw ApiException::noAutenticado();
        }

        $usuario = $this->usuarios->buscarPorId((int) $registro['fkUsuario']);
        if ($usuario === null || !$usuario->esActivo() || !$usuario->institucionActiva) {
            $this->tokens->revocar($hash);
            throw ApiException::noAutenticado();
        }

        $ultimoUso = $registro['ultimo_uso'] ?? null;
        if ($ultimoUso === null || $ultimoUso < Fecha::haceMinutosBd(self::MINUTOS_ENTRE_REGISTROS_DE_USO)) {
            $this->tokens->registrarUso((int) $registro['pkTokenApi']);
        }

        return [$usuario, $hash];
    }

    public function cerrarSesion(string $tokenHash): void
    {
        $this->tokens->revocar($tokenHash);
    }

    /** Cambia la contraseña propia y cierra las demás sesiones abiertas. */
    public function cambiarContrasena(Usuario $usuario, string $actual, string $nueva, ?string $tokenHashActual): void
    {
        self::exigirContrasena($usuario);
        if (!Contrasena::verificar($actual, $usuario->contrasenaHash)) {
            throw ApiException::validacion(['contrasenaActual' => 'Tu contraseña actual es incorrecta.']);
        }
        if ($actual === $nueva) {
            throw ApiException::validacion(['contrasenaNueva' => 'La nueva contraseña debe ser distinta de la actual.']);
        }
        $this->usuarios->actualizarContrasena($usuario->id, Contrasena::hash($nueva));
        $this->tokens->revocarTodos($usuario->id, $tokenHashActual);
    }

    /** Las cuentas creadas con Google solo crean su contraseña con un código por correo. */
    public static function exigirContrasena(Usuario $usuario): void
    {
        if (!$usuario->tieneContrasena()) {
            throw ApiException::conflicto('SIN_CONTRASENA', self::MENSAJE_SIN_CONTRASENA);
        }
    }

    /** Datos de la sesión actual (GET /auth/yo). */
    public function sesion(Usuario $usuario): array
    {
        return [
            'usuario'                => $usuario->aArreglo(),
        ];
    }

    /** Estado de la cuenta, institución activa y aplicación permitida para su rol. */
    public function verificarAcceso(Usuario $usuario, string $cliente): void
    {
        $this->verificarPuedeEntrar($usuario);
        // La app de escritorio es solo para el personal administrativo y operativo.
        if ($cliente === 'escritorio' && !$usuario->tieneRol(Constantes::ROL_ADMINISTRATIVO, Constantes::ROL_OPERATIVO)) {
            throw new ApiException(
                403,
                'APLICACION_NO_PERMITIDA',
                'La aplicación de escritorio es para administrativos y operativos. Entra desde la web o la app móvil.'
            );
        }
    }

    private function verificarPuedeEntrar(Usuario $usuario): void
    {
        // Estos mensajes solo se muestran cuando la contraseña ya fue correcta.
        match ($usuario->estado) {
            Constantes::ESTADO_ACTIVO => null,
            Constantes::ESTADO_PENDIENTE => throw new ApiException(
                403,
                'SOLICITUD_EN_REVISION',
                'Tu solicitud está en revisión. Podrás entrar cuando el administrador la acepte.'
            ),
            Constantes::ESTADO_RECHAZADO => throw new ApiException(
                403,
                'SOLICITUD_RECHAZADA',
                'Tu solicitud de cuenta no fue aceptada. Comunícate con el administrador de tu escuela.'
            ),
            default => throw new ApiException(
                403,
                'CUENTA_DESACTIVADA',
                'Cuenta desactivada. Comunícate con el administrador de tu escuela.'
            ),
        };

        if (!$usuario->institucionActiva) {
            throw new ApiException(
                403,
                'INSTITUCION_INACTIVA',
                'Tu institución no está activa en EcoVolt. Comunícate con el administrador.'
            );
        }
    }
}
