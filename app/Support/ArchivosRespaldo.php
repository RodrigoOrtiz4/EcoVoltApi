<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * Archivos de respaldo en storage/app/respaldos/{institución}/, fuera del alcance del navegador.
 *
 * Cada archivo (comprimido con gzip) es la firma HMAC-SHA256 (con APP_CLAVE), un salto de línea
 * y el contenido en JSON. Al leerlo se comprueba la firma: un archivo alterado o que no generó
 * este servidor no se restaura. Nunca se ejecuta SQL de un archivo.
 *
 * El id de un respaldo es su nombre sin extensión: diario_20261204-060000 (hora UTC) o
 * previo_... (la copia automática antes de restaurar). Solo se aceptan ids con ese formato,
 * así nadie puede pedir otra ruta.
 */
final class ArchivosRespaldo
{
    public const DIARIO = 'diario';
    public const PREVIO = 'previo';
    private const FORMATO_ID = '/^(diario|previo)_(\d{8})-(\d{6})$/';
    private const EXTENSION = '.json.gz';

    public function __construct(private readonly string $raiz, private readonly string $clave)
    {
    }

    public static function idValido(string $id): bool
    {
        return preg_match(self::FORMATO_ID, $id) === 1;
    }

    /** Guarda un respaldo y devuelve su id. */
    public function guardar(int $institucionId, string $tipo, string $json, \DateTimeImmutable $fecha): string
    {
        $this->exigirClave();
        $id = $tipo . '_' . $fecha->setTimezone(new \DateTimeZone('UTC'))->format('Ymd-His');
        $directorio = $this->directorio($institucionId);
        if (!is_dir($directorio) && !mkdir($directorio, 0770, true) && !is_dir($directorio)) {
            throw new RuntimeException('No se pudo crear la carpeta de respaldos.');
        }
        $comprimido = gzencode(hash_hmac('sha256', $json, $this->clave) . "\n" . $json, 6);
        $temporal = $directorio . '/.' . $id . '.tmp';
        // Primero a un temporal y luego se renombra: nunca queda un respaldo a medias con el nombre final
        if ($comprimido === false || file_put_contents($temporal, $comprimido, LOCK_EX) === false || !rename($temporal, $this->ruta($institucionId, $id))) {
            @unlink($temporal);
            throw new RuntimeException('No se pudo escribir el archivo de respaldo (¿hay espacio en el disco?).');
        }
        return $id;
    }

    /**
     * Contenido de un respaldo, o null si no existe. Lanza RuntimeException si está dañado o alterado.
     * @return array<string, mixed>|null
     */
    public function leer(int $institucionId, string $id): ?array
    {
        if (!self::idValido($id) || !is_file($this->ruta($institucionId, $id))) {
            return null;
        }
        $this->exigirClave();
        $crudo = @gzdecode((string) file_get_contents($this->ruta($institucionId, $id)));
        $salto = $crudo === false ? false : strpos($crudo, "\n");
        if ($crudo === false || $salto === false) {
            throw new RuntimeException('El archivo de respaldo está dañado.');
        }
        $firma = substr($crudo, 0, $salto);
        $json = substr($crudo, $salto + 1);
        if (!hash_equals(hash_hmac('sha256', $json, $this->clave), $firma)) {
            throw new RuntimeException('El archivo de respaldo fue modificado o no lo generó este servidor.');
        }
        $datos = json_decode($json, true);
        if (!is_array($datos)) {
            throw new RuntimeException('El archivo de respaldo está dañado.');
        }
        return $datos;
    }

    /**
     * Respaldos de una institución, del más reciente al más antiguo.
     * @return list<array{id: string, tipo: string, fecha: string, bytes: int}>  fecha en UTC ("Y-m-d H:i:s")
     */
    public function listar(int $institucionId): array
    {
        $lista = [];
        foreach (glob($this->directorio($institucionId) . '/*' . self::EXTENSION) ?: [] as $ruta) {
            $id = basename($ruta, self::EXTENSION);
            if (preg_match(self::FORMATO_ID, $id, $m) !== 1) {
                continue;
            }
            $fecha = \DateTimeImmutable::createFromFormat('Ymd His', $m[2] . ' ' . $m[3], new \DateTimeZone('UTC'));
            $lista[] = ['id' => $id, 'tipo' => $m[1], 'fecha' => $fecha ? $fecha->format('Y-m-d H:i:s') : '', 'bytes' => (int) filesize($ruta)];
        }
        usort($lista, static fn (array $a, array $b): int => strcmp($b['fecha'], $a['fecha']));
        return $lista;
    }

    /** Deja solo los $conservar más recientes de ese tipo. */
    public function podar(int $institucionId, string $tipo, int $conservar): void
    {
        $deTipo = array_values(array_filter($this->listar($institucionId), static fn (array $r): bool => $r['tipo'] === $tipo));
        foreach (array_slice($deTipo, $conservar) as $viejo) {
            @unlink($this->ruta($institucionId, $viejo['id']));
        }
    }

    private function directorio(int $institucionId): string
    {
        return $this->raiz . '/' . $institucionId;
    }

    private function ruta(int $institucionId, string $id): string
    {
        return $this->directorio($institucionId) . '/' . $id . self::EXTENSION;
    }

    private function exigirClave(): void
    {
        if (trim($this->clave) === '') {
            throw new RuntimeException('Falta APP_CLAVE en la configuración de la API: sin ella no se pueden firmar ni comprobar los respaldos.');
        }
    }
}
