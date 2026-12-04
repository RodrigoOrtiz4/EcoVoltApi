<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\ApiException;
use App\Models\Usuario;
use App\Repositories\MedidorRepository;
use App\Repositories\NotificacionRepository;
use App\Repositories\RespaldoRepository;
use App\Support\AlcanceRespaldo;
use App\Support\ArchivosRespaldo;
use App\Support\Constantes;
use App\Support\Fecha;
use App\Support\Fotos;
use RuntimeException;
use Throwable;

/**
 * Respaldos por institución.
 *
 *   - Cada noche (artisan respaldos:generar, a las 12:00 a. m.) se guarda un respaldo de cada
 *     institución activa; se conservan los últimos 7. Si falla, se avisa a sus Administrativos.
 *   - El Administrativo no genera ni sube respaldos: solo ve la lista y restaura uno. Confirma
 *     escribiendo el nombre de su institución; antes de restaurar se guarda una copia automática
 *     del estado actual (se conservan las últimas 3) para poder deshacerlo.
 *   - Restaurar reemplaza solo los datos de su institución (AlcanceRespaldo), en una transacción.
 *     Todo lo registrado después del respaldo se pierde y todas las sesiones de la escuela se
 *     cierran. Si algo falla, no cambia nada y se explica por qué.
 */
final class RespaldoService
{
    public const DIARIOS_CONSERVADOS = 7;
    public const PREVIOS_CONSERVADOS = 3;
    private const FORMATO = 1;

    public function __construct(
        private readonly RespaldoRepository $respaldos,
        private readonly ArchivosRespaldo $archivos,
        private readonly MedidorRepository $medidor,
        private readonly NotificacionRepository $notificaciones,
        private readonly Fotos $fotos
    ) {
    }

    /**
     * Respaldo de una institución. Devuelve su id. Lanza RuntimeException si no se pudo.
     * Con $datos (ya exportados) no vuelve a leer la base.
     */
    public function generar(int $institucionId, string $tipo = ArchivosRespaldo::DIARIO, ?array $datos = null): string
    {
        $nombre = $this->respaldos->nombreInstitucion($institucionId);
        if ($nombre === null) {
            throw new RuntimeException('La institución no existe.');
        }
        $ahora = Fecha::ahora();
        $contenido = [
            'formato'     => self::FORMATO,
            'institucion' => ['id' => $institucionId, 'nombre' => $nombre],
            'generadoEn'  => $ahora->format('Y-m-d H:i:s'),
            'version'     => $this->respaldos->version(),
            'tablas'      => $datos ?? $this->respaldos->exportar($institucionId),
        ];
        try {
            $json = json_encode($contenido, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new RuntimeException('No se pudieron convertir los datos para el respaldo.', 0, $e);
        }
        $id = $this->archivos->guardar($institucionId, $tipo, $json, $ahora);
        $this->archivos->podar($institucionId, $tipo, $tipo === ArchivosRespaldo::DIARIO ? self::DIARIOS_CONSERVADOS : self::PREVIOS_CONSERVADOS);
        // La copia previa ya queda dicha en el evento de la restauración
        if ($tipo === ArchivosRespaldo::DIARIO) {
            $this->respaldos->registrar($institucionId, 'generado', $id, $this->resumenFilas($contenido['tablas']), null);
        }
        return $id;
    }

    /**
     * El respaldo nocturno de todas las instituciones activas. Una que falle no detiene a las demás:
     * queda en la bitácora y sus Administrativos reciben un aviso (y push).
     * @return array{generados: int, fallidos: list<array{institucion: int, motivo: string}>}
     */
    public function generarTodos(?int $soloInstitucion = null): array
    {
        $resultado = ['generados' => 0, 'fallidos' => []];
        $instituciones = $soloInstitucion !== null ? [$soloInstitucion] : $this->medidor->institucionesActivas();
        foreach ($instituciones as $institucionId) {
            try {
                $this->generar($institucionId);
                $resultado['generados']++;
            } catch (Throwable $e) {
                $motivo = $this->motivo($e);
                $resultado['fallidos'][] = ['institucion' => $institucionId, 'motivo' => $motivo];
                $this->registrarSinFallar($institucionId, 'error_generar', null, $motivo, null);
                $this->avisarAdministrativos($institucionId, 'respaldo_error', 'No se pudo generar el respaldo',
                    'El respaldo automático de esta noche falló: ' . $motivo . ' Los respaldos anteriores siguen disponibles.',
                    'respaldo-error:' . Fecha::ahora()->format('Ymd'));
            }
        }
        return $resultado;
    }

    /** GET /respaldos: respaldos disponibles de su institución y lo último que pasó. */
    public function listar(Usuario $admin): array
    {
        return [
            'institucion' => $admin->institucionNombre,
            'respaldos'   => array_map(static fn (array $r): array => [
                'id'         => $r['id'],
                'tipo'       => $r['tipo'],
                'generadoEn' => Fecha::aIso($r['fecha']),
                'tamanoKb'   => (int) max(1, round($r['bytes'] / 1024)),
            ], $this->archivos->listar($admin->institucionId)),
            'conservados' => ['diarios' => self::DIARIOS_CONSERVADOS, 'previos' => self::PREVIOS_CONSERVADOS],
            'eventos'     => array_map(static fn (array $e): array => [
                'evento'   => $e['evento'],
                'respaldo' => $e['respaldo'],
                'detalle'  => $e['detalle'],
                'usuario'  => $e['usuario'],
                'fecha'    => Fecha::aIso($e['fecha']),
            ], $this->respaldos->eventos($admin->institucionId, 10)),
        ];
    }

    /** POST /respaldos/{id}/restaurar  { confirmacion: nombre de la institución } */
    public function restaurar(Usuario $admin, string $id, mixed $confirmacion): array
    {
        $institucionId = $admin->institucionId;
        $confirmacion = is_string($confirmacion) ? trim(preg_replace('/\s+/u', ' ', $confirmacion)) : '';
        if ($confirmacion === '' || mb_strtolower($confirmacion) !== mb_strtolower(trim($admin->institucionNombre))) {
            throw ApiException::validacion(['confirmacion' => 'Escribe el nombre de tu institución tal como aparece: ' . $admin->institucionNombre . '.']);
        }

        try {
            $respaldo = $this->archivos->leer($institucionId, $id);
        } catch (RuntimeException $e) {
            $this->registrarSinFallar($institucionId, 'error_restaurar', $id, $e->getMessage(), $this->quien($admin));
            throw ApiException::conflicto('RESPALDO_INVALIDO', 'No se puede restaurar ese respaldo: ' . $e->getMessage() . ' No se cambió nada.');
        }
        if ($respaldo === null) {
            throw ApiException::noEncontrado('No encontramos ese respaldo. Puede que ya se haya borrado por ser antiguo.');
        }
        $this->revisarRespaldo($respaldo, $admin);

        @set_time_limit(300);
        // Copia del estado actual: deshace la restauración si se eligió el respaldo equivocado
        try {
            $actuales = $this->respaldos->exportar($institucionId);
            $previo = $this->generar($institucionId, ArchivosRespaldo::PREVIO, $actuales);
        } catch (Throwable $e) {
            $motivo = 'No se pudo guardar la copia del estado actual antes de restaurar: ' . $this->motivo($e);
            $this->registrarSinFallar($institucionId, 'error_restaurar', $id, $motivo, $this->quien($admin));
            throw new ApiException(500, 'RESTAURACION_FALLIDA', $motivo . ' No se cambió nada.');
        }

        try {
            $filas = $this->respaldos->reemplazar($institucionId, $respaldo['tablas']);
        } catch (Throwable $e) {
            $motivo = $this->motivo($e);
            $this->registrarSinFallar($institucionId, 'error_restaurar', $id, $motivo, $this->quien($admin));
            throw new ApiException(500, 'RESTAURACION_FALLIDA', 'No se pudo restaurar el respaldo: ' . $motivo . ' No se cambió nada.');
        }

        $this->quitarFotosHuerfanas($actuales, $respaldo['tablas']);
        $fecha = Fecha::aLocal((string) $respaldo['generadoEn'])->format('d/m/Y \a \l\a\s H:i');
        $this->registrarSinFallar($institucionId, 'restaurado', $id, 'Copia previa: ' . $previo . '. ' . number_format($filas) . ' registros restaurados.', $this->quien($admin));
        $this->avisarAdministrativos($institucionId, 'respaldo_restaurado', 'Se restauraron los datos',
            "{$this->quien($admin)} restauró el respaldo del {$fecha}. Lo registrado después se eliminó. Si fue un error, se puede restaurar la copia automática previa.",
            'respaldo-restaurado:' . $previo);

        return [
            'restaurado' => $id,
            'generadoEn' => Fecha::aIso((string) $respaldo['generadoEn']),
            'copiaPrevia' => $previo,
            'filas'      => $filas,
            'mensaje'    => "Listo: los datos volvieron al respaldo del {$fecha}. Todas las sesiones de tu institución se cerraron; vuelve a iniciar sesión.",
        ];
    }

    // ------------------------------------------------------------------ privado

    private function revisarRespaldo(array $respaldo, Usuario $admin): void
    {
        $tablas = $respaldo['tablas'] ?? null;
        if (($respaldo['formato'] ?? null) !== self::FORMATO || !is_array($tablas) || (int) ($respaldo['institucion']['id'] ?? 0) !== $admin->institucionId) {
            throw ApiException::conflicto('RESPALDO_INVALIDO', 'Ese respaldo no es de tu institución o tiene un formato que no se reconoce. No se cambió nada.');
        }
        if (($respaldo['version'] ?? null) !== $this->respaldos->version()) {
            throw ApiException::conflicto('RESPALDO_OTRA_VERSION',
                'Ese respaldo se hizo con una versión anterior de la base de datos (antes de una actualización del sistema) y no se puede restaurar. Elige uno más reciente. No se cambió nada.');
        }
        // Si su propia cuenta no existía en el respaldo, se quedaría sin cuenta al restaurar
        $usuarios = $tablas['usuarios'] ?? ['columnas' => [], 'filas' => []];
        $columna = array_search('pkUsuario', $usuarios['columnas'], true);
        $ids = $columna === false ? [] : array_map(static fn (array $f): int => (int) $f[$columna], $usuarios['filas']);
        if (!in_array($admin->id, $ids, true)) {
            throw ApiException::conflicto('RESPALDO_SIN_TU_CUENTA',
                'Tu cuenta se creó después de ese respaldo: al restaurarlo se eliminaría. Pide a otro Administrativo que lo restaure o elige uno más reciente. No se cambió nada.');
        }
    }

    /** Fotos que tenía la institución y que ya no usa ningún registro del respaldo restaurado. */
    private function quitarFotosHuerfanas(array $antes, array $despues): void
    {
        $rutas = static function (array $tablas): array {
            $lista = [];
            foreach (AlcanceRespaldo::FOTOS as $tabla => $columna) {
                $i = array_search($columna, $tablas[$tabla]['columnas'] ?? [], true);
                if ($i === false) {
                    continue;
                }
                foreach ($tablas[$tabla]['filas'] as $fila) {
                    if (is_string($fila[$i]) && $fila[$i] !== '') {
                        $lista[$fila[$i]] = true;
                    }
                }
            }
            return $lista;
        };
        foreach (array_keys(array_diff_key($rutas($antes), $rutas($despues))) as $ruta) {
            $this->fotos->borrar($ruta);
        }
    }

    private function avisarAdministrativos(int $institucionId, string $tipo, string $titulo, string $mensaje, string $clave): void
    {
        try {
            foreach ($this->medidor->usuariosActivos($institucionId, [Constantes::ROL_ADMINISTRATIVO]) as $usuarioId) {
                $this->notificaciones->crear($institucionId, $usuarioId, $tipo, $titulo, $mensaje, '/respaldos', $clave . ':' . $usuarioId);
            }
        } catch (Throwable $e) {
            error_log('EcoVolt respaldo: no se pudo avisar a los administrativos: ' . $e->getMessage());
        }
    }

    private function registrarSinFallar(int $institucionId, string $evento, ?string $respaldo, ?string $detalle, ?string $usuario): void
    {
        try {
            $this->respaldos->registrar($institucionId, $evento, $respaldo, $detalle, $usuario);
        } catch (Throwable $e) {
            error_log('EcoVolt respaldo: no se pudo escribir en la bitácora: ' . $e->getMessage());
        }
    }

    /** Motivo entendible: los RuntimeException ya vienen redactados; lo demás se registra en el log. */
    private function motivo(Throwable $e): string
    {
        if ($e instanceof RuntimeException && !$e instanceof \PDOException) {
            return rtrim($e->getMessage(), '.') . '.';
        }
        error_log('EcoVolt respaldo: ' . $e->getMessage());
        return 'Ocurrió un error inesperado en el servidor.';
    }

    private function quien(Usuario $admin): string
    {
        return trim($admin->nombre . ' ' . $admin->apellido) . ' (' . $admin->correo . ')';
    }

    private function resumenFilas(array $tablas): string
    {
        $filas = array_sum(array_map(static fn (array $t): int => count($t['filas']), $tablas));
        return number_format($filas) . ' registros guardados.';
    }
}
