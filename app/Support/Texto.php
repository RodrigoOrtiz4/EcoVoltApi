<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Normalización y validación de textos compartida por toda la API.
 */
final class Texto
{
    /** Mismo patrón de correo que ValidationUtil del escritorio. */
    private const PATRON_CORREO = '/^[\w.+-]+@[\w-]+(\.[\w-]+)*\.[a-zA-Z]{2,}$/';

    private function __construct()
    {
    }

    /** Recorta espacios y elimina caracteres de control. */
    public static function limpiar(string $valor): string
    {
        $sinControl = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $valor) ?? '';
        return trim($sinControl);
    }

    public static function normalizarCorreo(string $correo): string
    {
        return mb_strtolower(self::limpiar($correo));
    }

    /** Devuelve el mensaje de error del correo o null si es válido. Todas las cuentas entran con correo. */
    public static function errorCorreo(string $correo): ?string
    {
        $valor = self::normalizarCorreo($correo);
        if (mb_strlen($valor) > 50) {
            return 'Debe tener como máximo 50 caracteres.';
        }
        return preg_match(self::PATRON_CORREO, $valor)
            ? null
            : 'El correo no es válido. Revisa que esté bien escrito, por ejemplo nombre@escuela.edu.mx.';
    }

    /**
     * Contenido de una sesión como texto plano con párrafos separados por una línea en blanco.
     * Acepta el HTML de las sesiones de ejemplo (<p>, <br>, <strong>...) y lo deja sin etiquetas:
     * así nunca se guarda ni se muestra HTML escrito por alguien.
     */
    public static function textoPlano(string $texto): string
    {
        $texto = preg_replace('#<br\s*/?>#i', "
", $texto) ?? $texto;
        $texto = preg_replace('#</p\s*>#i', "

", $texto) ?? $texto;
        $texto = html_entity_decode(strip_tags($texto), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $texto = str_replace(["
", "
"], "
", $texto);
        $texto = preg_replace('/[ 	]+/u', ' ', $texto) ?? $texto;
        $texto = preg_replace('/ *
 */u', "
", $texto) ?? $texto;
        $texto = preg_replace('/
{3,}/u', "

", $texto) ?? $texto;
        return trim($texto);
    }
}
