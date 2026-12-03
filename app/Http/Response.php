<?php

declare(strict_types=1);

namespace App\Http;

/**
 * Respuesta JSON con la forma fija de la Guía (sección 3.2):
 *   { "ok": true,  "datos": ... }
 *   { "ok": false, "error": { "codigo": "...", "mensaje": "...", "campos": {...} } }
 */
final class Response
{
    /** @var array<string, string> */
    private array $encabezados = [];

    /** Archivo que se envía tal cual en lugar de JSON (p. ej. la foto de una lectura). */
    private ?string $archivo = null;
    private string $tipoArchivo = '';

    /** @param array<string, mixed>|null $cuerpo */
    private function __construct(
        private readonly int $estado,
        private readonly ?array $cuerpo
    ) {
    }

    public static function ok(mixed $datos = null, int $estado = 200): self
    {
        return new self($estado, ['ok' => true, 'datos' => $datos]);
    }

    public static function creado(mixed $datos): self
    {
        return self::ok($datos, 201);
    }

    /** Lista paginada: { elementos, pagina, porPagina, total, totalPaginas }. */
    public static function paginada(array $elementos, int $pagina, int $porPagina, int $total): self
    {
        return self::ok([
            'elementos'    => $elementos,
            'pagina'       => $pagina,
            'porPagina'    => $porPagina,
            'total'        => $total,
            'totalPaginas' => $porPagina > 0 ? (int) ceil($total / $porPagina) : 0,
        ]);
    }

    public static function sinContenido(): self
    {
        return new self(204, null);
    }

    /** @param array<string, string>|null $campos */
    public static function error(string $codigo, string $mensaje, int $estado, ?array $campos = null): self
    {
        $error = ['codigo' => $codigo, 'mensaje' => $mensaje];
        if ($campos !== null && $campos !== []) {
            $error['campos'] = $campos;
        }
        return new self($estado, ['ok' => false, 'error' => $error]);
    }

    /** Envía un archivo privado (solo después de validar permisos). */
    public static function archivo(string $ruta, string $tipo): self
    {
        $respuesta = new self(200, null);
        $respuesta->archivo = $ruta;
        $respuesta->tipoArchivo = $tipo;
        return $respuesta;
    }

    public function conEncabezado(string $nombre, string $valor): self
    {
        $copia = clone $this;
        $copia->encabezados[$nombre] = $valor;
        return $copia;
    }

    public function estado(): int
    {
        return $this->estado;
    }

    public function enviar(): void
    {
        http_response_code($this->estado);
        if ($this->archivo !== null) {
            header('Content-Type: ' . $this->tipoArchivo);
            header('Content-Length: ' . (string) filesize($this->archivo));
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, max-age=3600');
            readfile($this->archivo);
            return;
        }
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        foreach ($this->encabezados as $nombre => $valor) {
            header("{$nombre}: {$valor}");
        }
        if ($this->cuerpo !== null) {
            echo json_encode(
                $this->cuerpo,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR
            );
        }
    }
}
