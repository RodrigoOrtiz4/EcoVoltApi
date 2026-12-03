<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Usuario;

/**
 * Correos de aviso sobre la cuenta. Se envían desde la API, así que salen igual sin importar
 * si la acción vino de la web, la app móvil o el escritorio.
 *
 * Son avisos: si el correo no sale, la acción ya quedó hecha de todas formas (solo se registra
 * el error). Nunca llevan contraseñas.
 */
final class CorreosCuenta
{
    private function __construct()
    {
    }

    /** Solicitud de cuenta recibida (web, app o escritorio). */
    public static function solicitudRecibida(Usuario $u): void
    {
        self::enviar($u->correo, 'Recibimos tu solicitud de cuenta - EcoVolt', self::plantilla(
            'Recibimos tu solicitud',
            '<p>Hola ' . self::e($u->nombre) . ', tu solicitud de cuenta en EcoVolt está en revisión.</p>'
            . self::tablaDatos($u)
            . '<p>Te avisaremos por correo cuando el administrador de tu institución la revise.</p>',
            'Si tú no enviaste esta solicitud, puedes ignorar este correo.'
        ));
    }

    public static function solicitudAceptada(Usuario $u): void
    {
        self::enviar($u->correo, 'Tu solicitud fue aceptada - EcoVolt', self::plantilla(
            '¡Tu solicitud fue aceptada!',
            '<p>Hola ' . self::e($u->nombre) . ', el administrador de tu institución aceptó tu solicitud. Tu cuenta ya está activa.</p>'
            . self::tablaDatos($u)
            . ($u->tieneContrasena()
                ? '<p>Ya puedes iniciar sesión con este correo y la contraseña que elegiste al solicitarla.</p>'
                : '<p>Ya puedes iniciar sesión con el botón <strong>Continuar con Google</strong>, usando esta misma cuenta de Google.</p>'),
            'Si tú no solicitaste esta cuenta, comunícate con el administrador de tu institución.'
        ));
    }

    public static function solicitudRechazada(Usuario $u): void
    {
        self::enviar($u->correo, 'Sobre tu solicitud de cuenta - EcoVolt', self::plantilla(
            'Tu solicitud no fue aceptada',
            '<p>Hola ' . self::e($u->nombre) . ', el administrador de ' . self::e($u->institucionNombre)
            . ' revisó tu solicitud de cuenta en EcoVolt y no la aceptó.</p>'
            . '<p>Si crees que es un error, comunícate con el administrador de tu institución.</p>',
            'Si tú no enviaste esta solicitud, puedes ignorar este correo.'
        ));
    }

    /** Institución nueva registrada desde el escritorio: su administrador eligió su contraseña. */
    public static function bienvenidaInstitucion(Usuario $u): void
    {
        self::enviar($u->correo, 'Tu cuenta en EcoVolt fue creada', self::plantilla(
            '¡Tu cuenta fue creada!',
            '<p>Hola ' . self::e($u->nombre) . ', tu cuenta en EcoVolt ya está lista.</p>'
            . self::tablaDatos($u)
            . '<p>Ya puedes iniciar sesión con este correo y la contraseña que elegiste.</p>',
            'Si tú no creaste esta cuenta, puedes ignorar este correo.'
        ));
    }

    /**
     * Alumno registrado desde la app con el código de su grupo (con contraseña o con Google).
     * Recibe el usuario como lo devuelve la API (`Usuario::aArreglo`) y el nombre del grupo.
     */
    public static function bienvenidaAlumno(array $u, string $grupo): void
    {
        $fila = static fn (string $etiqueta, string $valor): string =>
            '<tr><td style="color:#6b7280;padding-right:10px">' . $etiqueta . '</td><td><b>' . self::e($valor) . '</b></td></tr>';
        $conGoogle = !($u['tieneContrasena'] ?? true);
        self::enviar((string) $u['correo'], '¡Bienvenido a EcoVolt!', self::plantilla(
            '¡Ya tienes cuenta en EcoVolt!',
            '<p>Hola ' . self::e((string) $u['nombre']) . ', tu cuenta de alumno quedó lista y ya estás en tu grupo.</p>'
            . '<table style="font-size:14px;margin:12px 0">'
            . $fila('Escuela', (string) ($u['institucion']['nombre'] ?? ''))
            . $fila('Grupo', $grupo)
            . $fila('Correo', (string) $u['correo'])
            . '</table>'
            . ($conGoogle
                ? '<p>Para entrar a la app usa el botón <strong>Continuar con Google</strong> con esta misma cuenta de Google.</p>'
                : '<p>Para entrar a la app usa este correo y la contraseña que elegiste.</p>')
            . '<p>En la app encontrarás cursos para aprender a ahorrar energía, los retos de tu docente y la posición de tu grupo.</p>',
            'Si tú no creaste esta cuenta, avísale a tu docente.'
        ));
    }

    /** Aviso de seguridad: se vinculó una cuenta de Google (desde el perfil o al entrar por primera vez con Google). */
    public static function googleVinculado(Usuario $u, string $correoGoogle): void
    {
        self::enviar($u->correo, 'Se vinculó una cuenta de Google - EcoVolt', self::plantilla(
            'Se vinculó una cuenta de Google',
            '<p>Hola ' . self::e($u->nombre) . ', tu cuenta de EcoVolt quedó vinculada con la cuenta de Google <b>'
            . self::e($correoGoogle) . '</b>.</p>'
            . '<p>Desde ahora puedes entrar con «Continuar con Google», sin escribir tu contraseña.</p>',
            '<b>Si no fuiste tú</b>, entra a EcoVolt con tu contraseña, desvincula Google desde tu perfil y cambia tu contraseña.'
        ));
    }

    // ------------------------------------------------------------------ privado

    private static function enviar(string $para, string $asunto, string $html): void
    {
        try {
            Correo::enviar($para, $asunto, $html);
        } catch (\Throwable $e) {
            error_log('EcoVolt: no se pudo enviar el correo "' . $asunto . '" a ' . $para . ': ' . $e->getMessage());
        }
    }

    private static function plantilla(string $titulo, string $cuerpo, string $pie): string
    {
        return '<div style="font-family:sans-serif;color:#1f2937;max-width:560px">'
            . '<h2 style="color:#0b3d2e">' . self::e($titulo) . '</h2>'
            . $cuerpo
            . '<p style="color:#6b7280;font-size:13px;margin-top:20px">' . $pie . '</p></div>';
    }

    private static function tablaDatos(Usuario $u): string
    {
        $fila = static fn (string $etiqueta, string $valor): string =>
            '<tr><td style="color:#6b7280;padding-right:10px">' . $etiqueta . '</td><td><b>' . self::e($valor) . '</b></td></tr>';
        return '<table style="font-size:14px;margin:12px 0">'
            . $fila('Institución', $u->institucionNombre)
            . $fila('Correo', $u->correo)
            . $fila('Rol', Constantes::ETIQUETAS_ROL[$u->rol] ?? $u->rol)
            . '</table>';
    }

    private static function e(string $texto): string
    {
        return htmlspecialchars($texto, ENT_QUOTES, 'UTF-8');
    }
}
