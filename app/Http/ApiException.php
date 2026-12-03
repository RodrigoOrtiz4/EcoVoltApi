<?php

declare(strict_types=1);

namespace App\Http;

use RuntimeException;

/**
 * Error controlado de la API. Se convierte en una respuesta JSON
 * { "ok": false, "error": { "codigo", "mensaje", "campos"? } }.
 *
 * Los mensajes siguen la Guía de Estilo: dicen qué pasó y qué hacer, con punto final.
 */
final class ApiException extends RuntimeException
{
    /**
     * @param array<string, string>|null $campos errores por campo (validación)
     */
    public function __construct(
        public readonly int $estadoHttp,
        public readonly string $codigo,
        string $mensaje,
        public readonly ?array $campos = null
    ) {
        parent::__construct($mensaje);
    }

    public static function solicitudInvalida(string $mensaje): self
    {
        return new self(400, 'SOLICITUD_INVALIDA', $mensaje);
    }

    public static function noAutenticado(string $mensaje = 'Tu sesión no es válida o ya expiró. Inicia sesión de nuevo.'): self
    {
        return new self(401, 'NO_AUTENTICADO', $mensaje);
    }

    public static function prohibido(string $mensaje = 'No tienes permiso para realizar esta acción.'): self
    {
        return new self(403, 'PROHIBIDO', $mensaje);
    }

    public static function noEncontrado(string $mensaje = 'No encontramos lo que buscas. Revisa los datos e intenta de nuevo.'): self
    {
        return new self(404, 'NO_ENCONTRADO', $mensaje);
    }

    public static function conflicto(string $codigo, string $mensaje, ?array $campos = null): self
    {
        return new self(409, $codigo, $mensaje, $campos);
    }

    /** @param array<string, string> $campos */
    public static function validacion(array $campos, string $mensaje = 'Revisa los campos marcados e intenta de nuevo.'): self
    {
        return new self(422, 'VALIDACION', $mensaje, $campos);
    }

    /** @param ?string $mensaje texto propio de la acción; {minutos} se reemplaza por los minutos de espera */
    public static function demasiadosIntentos(int $minutos, ?string $mensaje = null): self
    {
        return new self(
            429,
            'DEMASIADOS_INTENTOS',
            $mensaje !== null
                ? str_replace('{minutos}', (string) $minutos, $mensaje)
                : "Hubo demasiados intentos fallidos. Espera {$minutos} minutos e intenta de nuevo."
        );
    }

    /** Forma { codigo, mensaje, campos? } (p. ej. para el resultado de cada lectura sincronizada). */
    public function aArreglo(): array
    {
        $error = ['codigo' => $this->codigo, 'mensaje' => $this->getMessage()];
        if ($this->campos) {
            $error['campos'] = $this->campos;
        }
        return $error;
    }

    public function aRespuesta(): Response
    {
        return Response::error($this->codigo, $this->getMessage(), $this->estadoHttp, $this->campos);
    }
}
