<?php

declare(strict_types=1);

namespace App\Support;

use App\Http\ApiException;
use RuntimeException;

/**
 * Fotos que llegan en base64 desde la app móvil (lecturas del medidor y reportes).
 * Reglas (RF-014): JPG, PNG o WebP de 200 KB como máximo. Se guardan en
 * api/storage/app/fotos/{carpeta}/{nombre}.{ext}, fuera del alcance del navegador.
 */
final class Fotos
{
    public const BYTES_MAXIMOS = 200 * 1024;
    public const TIPOS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public function __construct(private readonly string $raiz)
    {
    }

    /**
     * Valida y guarda la foto. Devuelve la ruta relativa ("reportes/uuid.jpg").
     *
     * @param string $campo nombre del campo para el error de validación
     * @param int $maximo bytes permitidos (las imágenes de las lecciones admiten más)
     */
    public function guardar(string $base64, string $carpeta, string $nombre, string $campo = 'fotoBase64', int $maximo = self::BYTES_MAXIMOS): string
    {
        if (str_starts_with($base64, 'data:') && str_contains($base64, ',')) {
            $base64 = substr($base64, strpos($base64, ',') + 1);
        }
        $binario = base64_decode($base64, true);
        if ($binario === false || $binario === '') {
            throw ApiException::validacion([$campo => 'No se pudo leer la foto. Vuelve a tomarla.']);
        }
        if (strlen($binario) > $maximo) {
            throw ApiException::validacion([$campo => 'La foto pesa más de ' . intdiv($maximo, 1024) . ' KB. Comprímela antes de enviarla.']);
        }
        $tipo = (new \finfo(FILEINFO_MIME_TYPE))->buffer($binario);
        if (!isset(self::TIPOS[$tipo])) {
            throw ApiException::validacion([$campo => 'La foto debe ser JPG, PNG o WebP.']);
        }
        $directorio = $this->raiz . '/' . $carpeta;
        if (!is_dir($directorio) && !mkdir($directorio, 0775, true) && !is_dir($directorio)) {
            throw new RuntimeException('No se pudo crear la carpeta de fotos.');
        }
        $relativa = $carpeta . '/' . $nombre . '.' . self::TIPOS[$tipo];
        if (file_put_contents($this->raiz . '/' . $relativa, $binario) === false) {
            throw new RuntimeException('No se pudo guardar la foto.');
        }
        return $relativa;
    }

    public function borrar(?string $relativa): void
    {
        if ($relativa !== null && $relativa !== '') {
            @unlink($this->raiz . '/' . $relativa);
        }
    }

    /**
     * Ruta absoluta y tipo de una foto guardada, o null si no existe.
     *
     * @return array{ruta: string, tipo: string}|null
     */
    public function ubicar(?string $relativa): ?array
    {
        if ($relativa === null || $relativa === '' || str_contains($relativa, '..')) {
            return null;
        }
        $ruta = $this->raiz . '/' . $relativa;
        if (!is_file($ruta)) {
            return null;
        }
        $extension = strtolower(pathinfo($ruta, PATHINFO_EXTENSION));
        $tipo = array_search($extension, self::TIPOS, true);
        return $tipo === false ? null : ['ruta' => $ruta, 'tipo' => $tipo];
    }
}
