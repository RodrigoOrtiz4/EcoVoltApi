<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * Envío de correos HTML (sin librerías externas), de dos formas:
 *
 *  1. API de Brevo por HTTPS, si está CORREO_BREVO_CLAVE. Para hostings que bloquean el
 *     SMTP (Railway en sus planes Free, Trial y Hobby). Remitente: CORREO_REMITENTE, un
 *     correo verificado en Brevo (Senders & IP > Senders).
 *  2. SMTP con STARTTLS: CORREO_SMTP_HOST, CORREO_SMTP_PUERTO (587), CORREO_SMTP_USUARIO,
 *     CORREO_SMTP_CONTRASENA.
 *  En ambos, CORREO_REMITENTE_NOMBRE es el nombre que ve quien recibe (EcoVolt).
 *
 * Si no hay ninguno, en desarrollo el mensaje se guarda en storage/app/correos/ como
 * archivo .eml; en producción es un error de configuración.
 */
final class Correo
{
    private const TIEMPO_ESPERA = 15;

    /** @throws RuntimeException si falta el servidor SMTP en producción o si rechaza el envío */
    public static function enviar(string $para, string $asunto, string $html): void
    {
        $nombre = Config::texto('CORREO_REMITENTE_NOMBRE', 'EcoVolt');
        $claveBrevo = Config::texto('CORREO_BREVO_CLAVE', '');
        if ($claveBrevo !== '') {
            self::enviarBrevo($claveBrevo, Config::texto('CORREO_REMITENTE', ''), $nombre, $para, $asunto, $html);
            return;
        }

        $host = Config::texto('CORREO_SMTP_HOST', '');
        $remitente = Config::texto('CORREO_SMTP_USUARIO', 'no-responder@ecovolt.local');
        $mensaje = self::construir($remitente, $nombre, $para, $asunto, $html);

        if ($host === '') {
            if (!Config::esDesarrollo()) {
                throw new RuntimeException('Falta CORREO_BREVO_CLAVE o CORREO_SMTP_HOST en la configuración: el correo no se envió.');
            }
            self::guardarLocal($para, $mensaje);
            return;
        }
        self::enviarSmtp($host, Config::entero('CORREO_SMTP_PUERTO', 587), $remitente,
            Config::texto('CORREO_SMTP_CONTRASENA', ''), $para, $mensaje);
    }

    private static function construir(string $de, string $nombre, string $para, string $asunto, string $html): string
    {
        $encabezados = [
            'Date: ' . date('r'),
            'From: =?UTF-8?B?' . base64_encode($nombre) . "?= <{$de}>",
            "To: <{$para}>",
            'Subject: =?UTF-8?B?' . base64_encode($asunto) . '?=',
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@ecovolt>',
            'MIME-Version: 1.0',
            'Content-Type: text/html; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
        ];
        return implode("\r\n", $encabezados) . "\r\n\r\n" . rtrim(chunk_split(base64_encode($html), 76, "\r\n"));
    }

    private static function guardarLocal(string $para, string $mensaje): void
    {
        $carpeta = API_RAIZ . '/storage/app/correos';
        if (!is_dir($carpeta)) {
            mkdir($carpeta, 0770, true);
        }
        $archivo = $carpeta . '/' . gmdate('Ymd_His') . '_' . preg_replace('/[^a-z0-9._-]/i', '_', $para) . '.eml';
        file_put_contents($archivo, $mensaje);
    }

    private static function enviarBrevo(string $clave, string $remitente, string $nombre, string $para, string $asunto, string $html): void
    {
        if ($remitente === '') {
            throw new RuntimeException('Falta CORREO_REMITENTE (el correo verificado en Brevo): el correo no se envió.');
        }
        $cuerpo = json_encode([
            'sender'      => ['name' => $nombre, 'email' => $remitente],
            'to'          => [['email' => $para]],
            'subject'     => $asunto,
            'htmlContent' => $html,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $ch = curl_init('https://api.brevo.com/v3/smtp/email');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $cuerpo,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json', 'api-key: ' . $clave],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => self::TIEMPO_ESPERA,
        ]);
        $respuesta = curl_exec($ch);
        $estado = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($respuesta === false) {
            throw new RuntimeException("No se pudo conectar con Brevo: {$error}");
        }
        if ($estado < 200 || $estado >= 300) {
            $detalle = json_decode((string) $respuesta, true)['message'] ?? 'sin detalle';
            throw new RuntimeException("Brevo rechazó el correo (HTTP {$estado}): {$detalle}");
        }
    }

    private static function enviarSmtp(string $host, int $puerto, string $usuario, string $contrasena, string $para, string $mensaje): void
    {
        $conexion = @stream_socket_client("tcp://{$host}:{$puerto}", $errno, $error, self::TIEMPO_ESPERA);
        if ($conexion === false) {
            throw new RuntimeException("No se pudo conectar al servidor de correo: {$error}");
        }
        stream_set_timeout($conexion, self::TIEMPO_ESPERA);
        try {
            self::esperar($conexion, 220);
            self::comando($conexion, 'EHLO ecovolt', 250);
            self::comando($conexion, 'STARTTLS', 220);
            if (!stream_socket_enable_crypto($conexion, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                throw new RuntimeException('No se pudo cifrar la conexión con el servidor de correo.');
            }
            self::comando($conexion, 'EHLO ecovolt', 250);
            self::comando($conexion, 'AUTH LOGIN', 334);
            self::comando($conexion, base64_encode($usuario), 334);
            self::comando($conexion, base64_encode($contrasena), 235);
            self::comando($conexion, "MAIL FROM:<{$usuario}>", 250);
            self::comando($conexion, "RCPT TO:<{$para}>", 250);
            self::comando($conexion, 'DATA', 354);
            // Un punto al inicio de línea se duplica (RFC 5321, 4.5.2).
            $cuerpo = preg_replace('/^\./m', '..', $mensaje);
            self::comando($conexion, $cuerpo . "\r\n.", 250);
            fwrite($conexion, "QUIT\r\n");
        } finally {
            fclose($conexion);
        }
    }

    /** @param resource $conexion */
    private static function comando($conexion, string $linea, int $esperado): void
    {
        fwrite($conexion, $linea . "\r\n");
        self::esperar($conexion, $esperado);
    }

    /** @param resource $conexion */
    private static function esperar($conexion, int $esperado): void
    {
        $respuesta = '';
        while (($linea = fgets($conexion, 1024)) !== false) {
            $respuesta .= $linea;
            // Las respuestas de varias líneas usan "250-"; la última, "250 ".
            if (strlen($linea) < 4 || $linea[3] !== '-') {
                break;
            }
        }
        if ((int) substr($respuesta, 0, 3) !== $esperado) {
            throw new RuntimeException('El servidor de correo respondió: ' . trim($respuesta));
        }
    }
}
