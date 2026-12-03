<?php

declare(strict_types=1);

namespace App\Support;

use Closure;
use App\Http\ApiException;

/**
 * Verifica un ID token de Google (JWT firmado con RS256) sin librerías externas.
 *
 * Revisa la firma con las llaves públicas de Google, que el token sea para alguno de
 * nuestros IDs de cliente (`aud`), que lo haya emitido Google (`iss`), que no haya vencido
 * y que el correo esté verificado. Nunca se confía en datos que mande el cliente aparte.
 *
 * Las llaves se piden a Google y se guardan en un archivo mientras Google indique
 * (Cache-Control: max-age). En las pruebas se inyectan llaves propias.
 */
final class TokenGoogle
{
    public const URL_LLAVES = 'https://www.googleapis.com/oauth2/v3/certs';
    private const EMISORES = ['accounts.google.com', 'https://accounts.google.com'];
    /** Tolerancia por relojes desfasados. */
    private const SEGUNDOS_TOLERANCIA = 120;

    /** @var Closure(bool): array{keys: list<array<string, string>>} */
    private readonly Closure $llaves;

    /**
     * @param list<string> $clientes IDs de cliente de OAuth aceptados como `aud`
     * @param ?Closure(bool $renovar): array $llaves JWKS; null = las de Google con caché en $archivoCache
     */
    public function __construct(
        private readonly array $clientes,
        ?Closure $llaves = null,
        private readonly ?string $archivoCache = null
    ) {
        $this->llaves = $llaves ?? fn (bool $renovar): array => $this->llavesDeGoogle($renovar);
    }

    /** Google está configurado si hay al menos un ID de cliente. */
    public function habilitado(): bool
    {
        return $this->clientes !== [];
    }

    /**
     * @param ?string $nonce si se manda, debe coincidir con el del token (flujo web)
     * @return array{sub: string, email: string, name: ?string, nombre: ?string, apellido: ?string} datos de la cuenta de Google
     */
    public function verificar(string $token, ?string $nonce = null): array
    {
        $partes = explode('.', $token);
        if (count($partes) !== 3) {
            throw self::invalido();
        }
        [$h64, $p64, $f64] = $partes;
        $encabezado = json_decode(self::base64Url($h64), true);
        $datos = json_decode(self::base64Url($p64), true);
        $firma = self::base64Url($f64);
        if (!is_array($encabezado) || !is_array($datos) || ($encabezado['alg'] ?? '') !== 'RS256') {
            throw self::invalido();
        }

        $llave = $this->llave((string) ($encabezado['kid'] ?? ''));
        if ($llave === null || openssl_verify("{$h64}.{$p64}", $firma, $llave, OPENSSL_ALGO_SHA256) !== 1) {
            throw self::invalido();
        }

        $ahora = time();
        $audiencias = (array) ($datos['aud'] ?? []);
        $correoVerificado = ($datos['email_verified'] ?? false) === true || ($datos['email_verified'] ?? '') === 'true';
        $valido = in_array($datos['iss'] ?? '', self::EMISORES, true)
            && array_intersect($audiencias, $this->clientes) !== []
            && (int) ($datos['exp'] ?? 0) > $ahora - self::SEGUNDOS_TOLERANCIA
            && (int) ($datos['iat'] ?? PHP_INT_MAX) < $ahora + self::SEGUNDOS_TOLERANCIA
            && is_string($datos['sub'] ?? null) && $datos['sub'] !== ''
            && ($nonce === null || hash_equals($nonce, (string) ($datos['nonce'] ?? '')));
        if (!$valido) {
            throw self::invalido();
        }
        if (!$correoVerificado || !is_string($datos['email'] ?? null)) {
            throw new ApiException(
                401,
                'GOOGLE_CORREO_SIN_VERIFICAR',
                'Tu cuenta de Google no tiene un correo verificado. Verifícalo en Google o entra con tu contraseña.'
            );
        }

        return [
            'sub'   => $datos['sub'],
            'email' => mb_strtolower(trim($datos['email'])),
            'name'  => isset($datos['name']) ? (string) $datos['name'] : null,
            // Nombre y apellido (given_name / family_name), recortados al tamaño de las columnas
            'nombre'   => self::parteNombre($datos['given_name'] ?? null),
            'apellido' => self::parteNombre($datos['family_name'] ?? null),
        ];
    }

    private static function parteNombre(mixed $valor): ?string
    {
        $texto = is_string($valor) ? trim(mb_substr(trim($valor), 0, 30)) : '';
        return $texto === '' ? null : $texto;
    }

    // ------------------------------------------------------------------ llaves

    private function llave(string $kid): ?\OpenSSLAsymmetricKey
    {
        // Google rota sus llaves: si no está el kid, se piden de nuevo una vez.
        foreach ([false, true] as $renovar) {
            foreach ((($this->llaves)($renovar))['keys'] ?? [] as $jwk) {
                if (($jwk['kid'] ?? null) === $kid && ($jwk['kty'] ?? '') === 'RSA') {
                    return openssl_pkey_get_public(self::pemDeJwk($jwk)) ?: null;
                }
            }
        }
        return null;
    }

    private function llavesDeGoogle(bool $renovar): array
    {
        $archivo = $this->archivoCache;
        if (!$renovar && $archivo !== null && is_file($archivo)) {
            $guardado = json_decode((string) file_get_contents($archivo), true);
            if (is_array($guardado) && ($guardado['expira'] ?? 0) > time()) {
                return $guardado['llaves'];
            }
        }

        $maxAge = 3600;
        $curl = curl_init(self::URL_LLAVES);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_HEADERFUNCTION => static function ($c, string $linea) use (&$maxAge): int {
                if (preg_match('/^cache-control:.*max-age=(\d+)/i', $linea, $m)) {
                    $maxAge = (int) $m[1];
                }
                return strlen($linea);
            },
        ]);
        $cuerpo = curl_exec($curl);
        $estado = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        $llaves = is_string($cuerpo) && $estado === 200 ? json_decode($cuerpo, true) : null;
        if (!is_array($llaves) || !isset($llaves['keys'])) {
            throw new ApiException(
                503,
                'GOOGLE_NO_DISPONIBLE',
                'No pudimos comunicarnos con Google. Intenta de nuevo o entra con tu contraseña.'
            );
        }
        if ($archivo !== null) {
            @file_put_contents($archivo, json_encode(['expira' => time() + $maxAge, 'llaves' => $llaves]), LOCK_EX);
        }
        return $llaves;
    }

    /** Llave pública RSA (n, e en base64url) en formato PEM. */
    public static function pemDeJwk(array $jwk): string
    {
        $entero = static function (string $bytes): string {
            if (ord($bytes[0]) > 0x7f) {
                $bytes = "\0" . $bytes; // positivo
            }
            return "\x02" . self::largo(strlen($bytes)) . $bytes;
        };
        $rsa = $entero(self::base64Url($jwk['n'])) . $entero(self::base64Url($jwk['e']));
        $rsa = "\x30" . self::largo(strlen($rsa)) . $rsa;
        $algoritmo = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00"; // rsaEncryption
        $bits = "\x03" . self::largo(strlen($rsa) + 1) . "\0" . $rsa;
        $spki = "\x30" . self::largo(strlen($algoritmo . $bits)) . $algoritmo . $bits;
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private static function largo(int $n): string
    {
        if ($n < 0x80) {
            return chr($n);
        }
        $bytes = ltrim(pack('N', $n), "\0");
        return chr(0x80 | strlen($bytes)) . $bytes;
    }

    private static function base64Url(string $texto): string
    {
        return (string) base64_decode(strtr($texto, '-_', '+/') . str_repeat('=', (4 - strlen($texto) % 4) % 4));
    }

    private static function invalido(): ApiException
    {
        return new ApiException(401, 'GOOGLE_TOKEN_INVALIDO', 'No pudimos confirmar tu cuenta de Google. Intenta de nuevo.');
    }
}
