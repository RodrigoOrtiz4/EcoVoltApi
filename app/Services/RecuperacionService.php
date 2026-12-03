<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\ApiException;
use App\Repositories\IntentoAccesoRepository;
use App\Repositories\RecuperacionRepository;
use App\Repositories\TokenRepository;
use App\Repositories\UsuarioRepository;
use App\Support\Constantes;
use App\Support\Contrasena;
use App\Support\Correo;
use App\Support\Fecha;
use App\Support\Transaccion;

/**
 * Recuperación de contraseña con un código enviado al correo (6 dígitos, 15 min, 5 intentos),
 * igual en la web, el móvil y el escritorio:
 *   1. POST /auth/codigo-recuperacion              correo
 *   2. POST /auth/codigo-recuperacion/validar      correo + código
 *   3. POST /auth/codigo-recuperacion/restablecer  correo + código + nueva contraseña
 *
 * Nunca revela si la cuenta existe: responde igual a un correo desconocido.
 */
final class RecuperacionService
{
    private const MAX_INTENTOS_CODIGO = 5;

    public function __construct(
        private readonly UsuarioRepository $usuarios,
        private readonly RecuperacionRepository $recuperaciones,
        private readonly TokenRepository $tokens,
        private readonly LimiteAccesoService $limite
    ) {
    }

    /**
     * POST /auth/codigo-recuperacion: envía un código de 6 dígitos (15 min) al correo.
     * Responde igual exista o no la cuenta, para no revelar qué correos están registrados.
     */
    public function enviarCodigo(string $correo, string $ip): void
    {
        $tipo = IntentoAccesoRepository::TIPO_RECUPERACION;
        // Pedir códigos no es un "intento fallido": el aviso lo dice como es
        $this->limite->verificar($tipo, $correo, $ip,
            'Ya pediste varios códigos seguidos. Revisa tu correo (también la carpeta de spam) '
            . 'o espera {minutos} minutos para pedir uno nuevo.');

        // Cada envío cuenta como intento: evita usar la API para llenar un buzón de correos.
        $this->limite->registrarFallo($tipo, $correo, $ip);

        $usuario = $this->usuarios->buscarPorCorreo($correo);
        if ($usuario === null || !$usuario->esActivo()) {
            return;
        }
        $codigo = sprintf('%06d', random_int(0, 999_999));
        $this->recuperaciones->crear(
            $correo,
            Contrasena::hash($codigo),
            Fecha::enMinutosBd(Constantes::MINUTOS_TOKEN_RECUPERACION)
        );
        try {
            Correo::enviar($correo, 'Tu código de recuperación - EcoVolt', $this->correoCodigo($codigo));
        } catch (\Throwable $e) {
            // No se informa al cliente: la respuesta debe ser igual exista o no la cuenta.
            error_log('EcoVolt: no se pudo enviar el código de recuperación a ' . $correo . ': ' . $e->getMessage());
        }
    }

    /** POST /auth/codigo-recuperacion/validar: comprueba el código sin gastarlo. */
    public function validarCodigo(string $correo, string $codigo, string $ip): void
    {
        $this->codigoVigente($correo, $codigo, $ip);
    }

    /** POST /auth/codigo-recuperacion/restablecer: código válido + nueva contraseña. */
    public function restablecerConCodigo(string $correo, string $codigo, string $nueva, string $ip): void
    {
        $id = $this->codigoVigente($correo, $codigo, $ip);
        $usuario = $this->usuarios->buscarPorCorreo($correo);
        if ($usuario === null || !$usuario->esActivo()) {
            throw $this->codigoInvalido('Código incorrecto.');
        }
        Transaccion::ejecutar(function () use ($id, $usuario, $nueva): void {
            $this->usuarios->actualizarContrasena($usuario->id, Contrasena::hash($nueva));
            $this->recuperaciones->marcarUsado($id);
            $this->tokens->revocarTodos($usuario->id);
        });
    }

    /** @return int id del código si es válido */
    private function codigoVigente(string $correo, string $codigo, string $ip): int
    {
        $tipo = IntentoAccesoRepository::TIPO_RECUPERACION;
        $this->limite->verificar($tipo, $correo, $ip);

        $fila = $this->recuperaciones->ultimoCodigo($correo);
        if ($fila === null) {
            $this->limite->registrarFallo($tipo, $correo, $ip);
            throw $this->codigoInvalido('Código incorrecto.');
        }
        if ((bool) $fila['usado']) {
            throw $this->codigoInvalido('Ese código ya se usó. Solicita uno nuevo.');
        }
        if ($fila['fecha_expiracion'] < Fecha::ahoraBd()) {
            throw $this->codigoInvalido('El código expiró. Solicita uno nuevo.');
        }
        if ((int) $fila['intentos'] >= self::MAX_INTENTOS_CODIGO) {
            throw $this->codigoInvalido('Demasiados intentos. Solicita un código nuevo.');
        }
        if (!Contrasena::verificar($codigo, (string) $fila['codigo_hash'])) {
            $this->recuperaciones->incrementarIntentos((int) $fila['pkRecuperacionContrasena']);
            $this->limite->registrarFallo($tipo, $correo, $ip);
            throw $this->codigoInvalido('Código incorrecto.');
        }
        return (int) $fila['pkRecuperacionContrasena'];
    }

    private function codigoInvalido(string $mensaje): ApiException
    {
        return ApiException::validacion(['codigo' => $mensaje], $mensaje);
    }

    private function correoCodigo(string $codigo): string
    {
        return '<div style="font-family:sans-serif;color:#1f2937">'
            . '<h2 style="color:#0b3d2e">Tu código de recuperación</h2>'
            . '<p>Usa este código en EcoVolt para restablecer tu contraseña:</p>'
            . '<p style="font-size:28px;font-weight:bold;letter-spacing:6px">' . $codigo . '</p>'
            . '<p>Expira en ' . Constantes::MINUTOS_TOKEN_RECUPERACION . ' minutos. Si tú no solicitaste esto, puedes ignorar este correo.</p>'
            . '</div>';
    }
}
