<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Pide al backend Ktor de la app móvil que mande una notificación push con Firebase
 * Cloud Messaging (guía 7.9). La API no guarda credenciales de Firebase: las tiene Ktor.
 *
 * Configuración (.env):
 *   PUSH_URL   = http://127.0.0.1:3000/interno/push
 *   PUSH_CLAVE = la misma clave que el backend Ktor tiene en su variable PUSH_CLAVE
 *
 * Sin PUSH_URL o PUSH_CLAVE no se envía nada. Si Ktor no responde, se sigue igual:
 * el aviso ya quedó en la tabla notificaciones y la persona lo ve dentro de la app.
 */
class EnvioPush
{
    private const TIEMPO_SEGUNDOS = 2;

    public function activo(): bool
    {
        return Config::texto('PUSH_URL', '') !== '' && Config::texto('PUSH_CLAVE', '') !== '';
    }

    /**
     * @param list<string> $fids
     * @param array<string, string> $datos datos extra para la app (tipo, enlace...)
     * @return list<string> los FID que Firebase dijo que ya no existen
     */
    public function enviar(array $fids, string $titulo, string $mensaje, array $datos = []): array
    {
        if ($fids === [] || !$this->activo()) {
            return [];
        }
        $cuerpo = json_encode(
            ['fids' => array_values($fids), 'titulo' => $titulo, 'mensaje' => $mensaje, 'datos' => (object) $datos],
            JSON_UNESCAPED_UNICODE
        );
        $ch = curl_init(Config::texto('PUSH_URL'));
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $cuerpo,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'X-Clave-Interna: ' . Config::texto('PUSH_CLAVE')],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => self::TIEMPO_SEGUNDOS,
            CURLOPT_TIMEOUT        => self::TIEMPO_SEGUNDOS * 2,
        ]);
        $respuesta = curl_exec($ch);
        $estado = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (!is_string($respuesta) || $estado !== 200) {
            error_log("EcoVolt push: el backend no confirmó el envío (HTTP {$estado}).");
            return [];
        }
        $json = json_decode($respuesta, true);
        $invalidos = $json['datos']['invalidos'] ?? [];
        return is_array($invalidos) ? array_values(array_filter($invalidos, 'is_string')) : [];
    }
}
