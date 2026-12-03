<?php

declare(strict_types=1);

namespace App\Http;

use App\Models\Usuario;
use App\Support\Config;

/**
 * Solicitud HTTP ya interpretada: método, ruta relativa a /v1, consulta,
 * cuerpo JSON, encabezados, IP y, tras el middleware de autenticación,
 * el usuario autenticado.
 */
final class Request
{
    private const TAMANO_MAXIMO_CUERPO = 4_194_304; // 4 MB de JSON (la sincronización puede traer varias fotos de 200 KB)
    private const POR_PAGINA_DEFECTO = 20;
    private const POR_PAGINA_MAXIMO = 100;

    /** @var array<string, string> */
    private array $parametros = [];
    private ?Usuario $usuario = null;
    private ?string $tokenHash = null;

    /**
     * @param array<string, mixed>  $consulta
     * @param array<string, mixed>  $cuerpo
     * @param array<string, string> $encabezados nombres en minúsculas
     */
    public function __construct(
        public readonly string $metodo,
        public readonly string $ruta,
        private readonly array $consulta,
        private readonly array $cuerpo,
        private readonly array $encabezados,
        public readonly string $ip
    ) {
    }

    public static function desdeGlobales(): self
    {
        $metodo = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

        $encabezados = [];
        foreach ($_SERVER as $clave => $valor) {
            if (str_starts_with($clave, 'HTTP_')) {
                $encabezados[strtolower(str_replace('_', '-', substr($clave, 5)))] = (string) $valor;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $encabezados['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
        }
        // Apache puede entregar Authorization solo como REDIRECT_HTTP_AUTHORIZATION tras el rewrite.
        if (!isset($encabezados['authorization']) && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $encabezados['authorization'] = (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }

        $cuerpo = [];
        if (in_array($metodo, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $crudo = file_get_contents('php://input', false, null, 0, self::TAMANO_MAXIMO_CUERPO + 1) ?: '';
            if (strlen($crudo) > self::TAMANO_MAXIMO_CUERPO) {
                throw new ApiException(413, 'CUERPO_DEMASIADO_GRANDE', 'La información enviada es demasiado grande.');
            }
            if (trim($crudo) !== '') {
                $decodificado = json_decode($crudo, true);
                if (!is_array($decodificado)) {
                    throw ApiException::solicitudInvalida('El cuerpo de la solicitud no es JSON válido.');
                }
                $cuerpo = $decodificado;
            }
        }

        return new self(
            $metodo,
            self::rutaRelativa((string) ($_SERVER['REQUEST_URI'] ?? '/')),
            $_GET,
            $cuerpo,
            $encabezados,
            self::ipCliente($encabezados)
        );
    }

    /**
     * IP real de quien usa el sistema. La app web y el backend Ktor de la app móvil llaman
     * a la API desde su servidor, así que reenvían la IP del usuario en X-Forwarded-For.
     * Solo se le cree a quien está en PROXIES_CONFIABLES (misma computadora) o a quien
     * manda la clave CLAVE_PROXY en X-Clave-Proxy (web o Ktor en otro servidor, como Render).
     * Detrás del proxy de un hosting (Railway), ENCABEZADO_IP=X-Real-IP indica de dónde tomar
     * la IP de quien llama directo (la app de escritorio); si no, se vería la IP del proxy.
     *
     * @param array<string, string> $encabezados
     */
    private static function ipCliente(array $encabezados): string
    {
        $remota = self::ipConexion($encabezados);
        if (empty($encabezados['x-forwarded-for']) || !self::esProxyConfiable($remota, $encabezados)) {
            return $remota;
        }
        $reenviada = trim(explode(',', $encabezados['x-forwarded-for'])[0]);
        return filter_var($reenviada, FILTER_VALIDATE_IP) !== false ? $reenviada : $remota;
    }

    /** @param array<string, string> $encabezados */
    private static function ipConexion(array $encabezados): string
    {
        $remota = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
        $encabezado = strtolower(Config::texto('ENCABEZADO_IP', ''));
        if ($encabezado === '') {
            return $remota;
        }
        $valor = trim($encabezados[$encabezado] ?? '');
        return filter_var($valor, FILTER_VALIDATE_IP) !== false ? $valor : $remota;
    }

    /** @param array<string, string> $encabezados */
    private static function esProxyConfiable(string $remota, array $encabezados): bool
    {
        $confiables = array_filter(array_map('trim', explode(',', Config::texto('PROXIES_CONFIABLES', ''))));
        if (in_array($remota, $confiables, true)) {
            return true;
        }
        $clave = Config::texto('CLAVE_PROXY', '');
        $recibida = $encabezados['x-clave-proxy'] ?? '';
        return strlen($clave) >= 32 && $recibida !== '' && hash_equals($clave, $recibida);
    }

    /**
     * Convierte "/EcoVolt/api/v1/auth/login?x=1" en "/auth/login".
     * Funciona sin importar en qué carpeta esté instalada la API.
     */
    private static function rutaRelativa(string $uri): string
    {
        $ruta = rawurldecode(parse_url($uri, PHP_URL_PATH) ?: '/');
        $posicion = strpos($ruta, '/v1/');
        if ($posicion === false) {
            return str_ends_with($ruta, '/v1') ? '/' : '';
        }
        $relativa = '/' . trim(substr($ruta, $posicion + 4), '/');
        return $relativa;
    }

    // ----------------------------------------------------------------- datos

    public function consulta(string $clave, mixed $porDefecto = null): mixed
    {
        return $this->consulta[$clave] ?? $porDefecto;
    }

    /** @return array<string, mixed> */
    public function cuerpo(): array
    {
        return $this->cuerpo;
    }

    public function entrada(string $clave, mixed $porDefecto = null): mixed
    {
        return $this->cuerpo[$clave] ?? $porDefecto;
    }

    public function encabezado(string $nombre): ?string
    {
        return $this->encabezados[strtolower($nombre)] ?? null;
    }

    public function tokenBearer(): ?string
    {
        $valor = $this->encabezado('authorization');
        if ($valor === null || !preg_match('/^Bearer\s+([A-Fa-f0-9]{64})$/', trim($valor), $m)) {
            return null;
        }
        return strtolower($m[1]);
    }

    // ------------------------------------------------------ parámetros de ruta

    /** @param array<string, string> $parametros */
    public function conParametros(array $parametros): self
    {
        $copia = clone $this;
        $copia->parametros = $parametros;
        return $copia;
    }

    /** Parámetro de texto de la ruta (p. ej. {tipo} en /sesiones/{id}/cuestionarios/{tipo}/preguntas). */
    public function parametro(string $nombre): ?string
    {
        return $this->parametros[$nombre] ?? null;
    }

    public function parametroEntero(string $nombre): int
    {
        $valor = $this->parametros[$nombre] ?? '';
        if (!ctype_digit($valor) || (int) $valor < 1) {
            throw ApiException::noEncontrado();
        }
        return (int) $valor;
    }

    // ------------------------------------------------------------ paginación

    /** @return array{pagina: int, porPagina: int, desplazamiento: int} */
    public function paginacion(): array
    {
        $pagina = filter_var($this->consulta('pagina', 1), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1;
        $porPagina = filter_var(
            $this->consulta('porPagina', self::POR_PAGINA_DEFECTO),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => self::POR_PAGINA_MAXIMO]]
        ) ?: self::POR_PAGINA_DEFECTO;

        return ['pagina' => $pagina, 'porPagina' => $porPagina, 'desplazamiento' => ($pagina - 1) * $porPagina];
    }

    // ------------------------------------------------------ usuario autenticado

    public function autenticar(Usuario $usuario, string $tokenHash): self
    {
        $copia = clone $this;
        $copia->usuario = $usuario;
        $copia->tokenHash = $tokenHash;
        return $copia;
    }

    public function usuario(): Usuario
    {
        if ($this->usuario === null) {
            throw ApiException::noAutenticado();
        }
        return $this->usuario;
    }

    public function tokenHash(): ?string
    {
        return $this->tokenHash;
    }
}
