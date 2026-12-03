<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use App\Http\ApiException;
use App\Models\Usuario;
use App\Repositories\GrupoRepository;
use App\Repositories\NotificacionRepository;
use App\Repositories\ProgresoRepository;
use App\Repositories\RetoRepository;
use App\Support\Fecha;
use App\Support\Fotos;
use App\Support\Texto;
use App\Support\Transaccion;

/**
 * Retos de ahorro (RF-026, RF-032; migración 009).
 *
 *   - El DOCENTE crea sus retos. En borrador se edita todo; al publicarlo en sus grupos llega
 *     a la app de sus alumnos y su contenido ya no cambia (solo sus grupos y la fecha límite).
 *     Vuelve a borrador solo si nadie lo ha enviado. Cada reto nuevo empieza en blanco; los retos
 *     sin docente (los de antes de la migración 009) se conservan solo por los puntos ya dados.
 *   - Los puntos dependen del tipo: escuela 10, hogar 15.
 *   - El ALUMNO envía el reto con una foto de evidencia (obligatoria desde el 03/12/2026) y un
 *     comentario opcional. El docente lo
 *     valida (ahí se dan los puntos, una sola vez) o lo rechaza con un motivo; uno rechazado
 *     se puede volver a enviar. La foto se borra al validarlo (privacidad de los alumnos); la de
 *     uno rechazado se queda para que el docente vea qué rechazó y se borra cuando se reenvía.
 *   - Avisos (y push): reto nuevo y resultado de la revisión al alumno; retos por validar
 *     al docente (uno por grupo mientras haya pendientes).
 */
final class RetoService
{
    public const PUNTOS = ['escuela' => 10, 'hogar' => 15];
    public const ESTADOS_ENVIO = ['por_validar', 'validado', 'rechazado'];
    public const VALIDAR_MAXIMO = 300;

    public function __construct(
        private readonly RetoRepository $retos,
        private readonly GrupoRepository $grupos,
        private readonly ProgresoRepository $progreso,
        private readonly Fotos $fotos,
        private readonly ?NotificacionRepository $notificaciones = null
    ) {
    }

    // ================================================================ docente: retos

    /** GET /retos: los del docente y cuántos envíos esperan revisión. */
    public function listar(Usuario $docente): array
    {
        $retos = array_map([self::class, 'resumen'], $this->retos->delDocente($docente->institucionId, $docente->id));
        return [
            'retos'      => $retos,
            'porValidar' => array_sum(array_column($retos, 'porValidar')),
        ];
    }

    /** GET /retos/{id} */
    public function obtener(Usuario $docente, int $id): array
    {
        $reto = $this->propio($docente, $id);
        return self::resumen($reto) + [
            'grupos'      => array_map(static fn (array $g): array => ['id' => (int) $g['pkGrupo'], 'nombre' => $g['nombre']], $this->retos->grupos($id)),
            'tieneEnvios' => $this->retos->tieneEnvios($id),
        ];
    }

    /** POST /retos */
    public function crear(Usuario $docente, array $entrada): array
    {
        $id = $this->retos->crear($docente->institucionId, $docente->id, $this->validarReto($entrada));
        return $this->obtener($docente, $id);
    }

    /** PUT /retos/{id}: solo en borrador. */
    public function actualizar(Usuario $docente, int $id, array $entrada): array
    {
        $reto = $this->propio($docente, $id);
        if ($reto['estado'] !== 'guardado') {
            throw ApiException::conflicto('RETO_PUBLICADO', 'El reto ya está publicado y su contenido no se puede cambiar. Solo puedes cambiar sus grupos y su fecha límite.');
        }
        $this->retos->actualizar($id, $this->validarReto($entrada, $reto['fecha_limite']));
        return $this->obtener($docente, $id);
    }

    /** PUT /retos/{id}/fecha-limite  { fechaLimite: "AAAA-MM-DD" | null } */
    public function cambiarFechaLimite(Usuario $docente, int $id, array $entrada): array
    {
        $reto = $this->propio($docente, $id);
        $this->retos->cambiarFechaLimite($id, $this->validarFechaLimite($entrada['fechaLimite'] ?? null, $reto['fecha_limite']));
        return $this->obtener($docente, $id);
    }

    /** DELETE /retos/{id}: solo en borrador. */
    public function eliminar(Usuario $docente, int $id): void
    {
        $reto = $this->propio($docente, $id);
        if ($reto['estado'] !== 'guardado') {
            throw ApiException::conflicto('RETO_PUBLICADO', 'Un reto publicado no se elimina. Vuélvelo a borrador si nadie lo ha enviado.');
        }
        $this->retos->eliminar($id);
    }

    /** POST /retos/{id}/publicar  { grupos: [ids] }: también cambia los grupos de uno publicado. */
    public function publicar(Usuario $docente, int $id, mixed $grupoIds): array
    {
        $reto = $this->propio($docente, $id);
        if (!is_array($grupoIds) || $grupoIds === []) {
            throw ApiException::validacion(['grupos' => 'Elige al menos un grupo.']);
        }
        $propios = [];
        foreach ($this->grupos->listar($docente->institucionId, $docente->id) as $g) {
            if ($g['activo']) {
                $propios[(int) $g['pkGrupo']] = true;
            }
        }
        $ids = array_values(array_unique(array_map('intval', $grupoIds)));
        foreach ($ids as $g) {
            if (!isset($propios[$g])) {
                throw ApiException::validacion(['grupos' => 'Solo puedes publicar en tus grupos activos.']);
            }
        }
        if ($reto['estado'] !== 'publicado' && $this->vencido($reto['fecha_limite'])) {
            throw ApiException::validacion(['fechaLimite' => 'La fecha límite ya pasó. Cámbiala antes de publicar.']);
        }
        $antes = $reto['estado'] === 'publicado' ? array_map(static fn (array $g): int => (int) $g['pkGrupo'], $this->retos->grupos($id)) : [];
        Transaccion::ejecutar(function () use ($id, $ids): void {
            $this->retos->asignarGrupos($id, $ids);
            $this->retos->cambiarEstado($id, 'publicado');
        });
        $this->avisarPublicado($docente, $reto, array_values(array_diff($ids, $antes)));
        return $this->obtener($docente, $id);
    }

    /** POST /retos/{id}/borrador: solo si ningún alumno lo ha enviado. */
    public function volverABorrador(Usuario $docente, int $id): array
    {
        $reto = $this->propio($docente, $id);
        if ($reto['estado'] !== 'publicado') {
            throw ApiException::conflicto('RETO_EN_BORRADOR', 'Este reto ya está en borrador.');
        }
        if ($this->retos->tieneEnvios($id)) {
            throw ApiException::conflicto('RETO_CON_ENVIOS', 'Algunos alumnos ya enviaron este reto; ya no puede volver a borrador.');
        }
        Transaccion::ejecutar(function () use ($id): void {
            $this->retos->asignarGrupos($id, []);
            $this->retos->cambiarEstado($id, 'guardado');
        });
        return $this->obtener($docente, $id);
    }

    // ================================================================ docente: envíos

    /** GET /envios-reto?estado=&grupo=&reto= */
    public function envios(Usuario $docente, mixed $estado, mixed $grupo, mixed $reto): array
    {
        $estado = is_string($estado) && $estado !== '' ? $estado : null;
        if ($estado !== null && !in_array($estado, self::ESTADOS_ENVIO, true)) {
            throw ApiException::validacion(['estado' => 'El estado no es válido.']);
        }
        foreach (['grupo' => $grupo, 'reto' => $reto] as $campo => $valor) {
            if ($valor !== null && $valor !== '' && !ctype_digit((string) $valor)) {
                throw ApiException::validacion([$campo => 'El filtro no es válido.']);
            }
        }
        $filtros = ['estado' => $estado, 'grupo' => $grupo !== null && $grupo !== '' ? (int) $grupo : null, 'reto' => $reto !== null && $reto !== '' ? (int) $reto : null];
        return array_map([self::class, 'envioArreglo'], $this->retos->envios($docente->id, $filtros));
    }

    /** GET /envios-reto/{id}/foto */
    public function rutaFoto(Usuario $docente, int $id): array
    {
        $foto = $this->fotos->ubicar($this->envioPropio($docente, $id)['foto_url']);
        if ($foto === null) {
            throw ApiException::noEncontrado('Este envío no tiene foto.');
        }
        return $foto;
    }

    /** POST /envios-reto/{id}/validar */
    public function validar(Usuario $docente, int $id): array
    {
        $envio = $this->envioPropio($docente, $id);
        if (!$this->validarUno($docente, $envio)) {
            throw ApiException::conflicto('ENVIO_REVISADO', 'Este envío ya se había revisado.');
        }
        $this->despejarAvisoDocente($docente, $envio['fkGrupo']);
        return self::envioArreglo($this->retos->envio($id));
    }

    /** POST /envios-reto/{id}/rechazar  { motivo } */
    public function rechazar(Usuario $docente, int $id, mixed $motivo): array
    {
        $envio = $this->envioPropio($docente, $id);
        $motivo = is_string($motivo) ? trim(preg_replace('/\s+/u', ' ', Texto::textoPlano($motivo))) : '';
        if (mb_strlen($motivo) < 5 || mb_strlen($motivo) > 200) {
            throw ApiException::validacion(['motivo' => 'Escribe el motivo en 5 a 200 caracteres para que tu alumno sepa qué corregir.']);
        }
        if (!$this->retos->revisar($id, 'rechazado', $motivo, $docente->id)) {
            throw ApiException::conflicto('ENVIO_REVISADO', 'Este envío ya se había revisado.');
        }
        // La foto se queda: el docente puede volver a ver qué rechazó. Se borra cuando el alumno lo reenvía.
        $this->avisarAlumno($envio, 'reto_rechazado', 'Revisa tu reto',
            '«' . $envio['reto_titulo'] . '» no se validó: ' . $motivo . ' Puedes enviarlo otra vez.', 'reto-rechazado:' . $id . ':' . $envio['veces']);
        $this->despejarAvisoDocente($docente, $envio['fkGrupo']);
        return self::envioArreglo($this->retos->envio($id));
    }

    /**
     * POST /envios-reto/validar  { envios: [ids] } ("Validar todos" o los seleccionados).
     * Se saltan los que ya no están por validar o no son de sus retos.
     */
    public function validarVarios(Usuario $docente, mixed $ids): array
    {
        if (!is_array($ids) || $ids === []) {
            throw ApiException::validacion(['envios' => 'Elige al menos un envío.']);
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
        if (count($ids) > self::VALIDAR_MAXIMO) {
            throw ApiException::validacion(['envios' => 'Valida como máximo ' . self::VALIDAR_MAXIMO . ' envíos a la vez.']);
        }
        $validados = 0;
        $puntos = 0;
        $grupos = [];
        foreach ($ids as $id) {
            $envio = $this->retos->envio($id);
            if ($envio === null || (int) $envio['fkDocente'] !== $docente->id || $envio['estado'] !== 'por_validar') {
                continue;
            }
            if ($this->validarUno($docente, $envio)) {
                $validados++;
                $puntos += (int) $envio['reto_puntos'];
                $grupos[(int) $envio['fkGrupo']] = $envio['fkGrupo'];
            }
        }
        foreach ($grupos as $grupo) {
            $this->despejarAvisoDocente($docente, $grupo);
        }
        return ['validados' => $validados, 'puntos' => $puntos, 'omitidos' => count($ids) - $validados];
    }

    // ================================================================ alumno

    /** GET /mis-retos: los retos de su grupo y en qué va cada uno. */
    public function delAlumno(Usuario $alumno): array
    {
        $retos = array_map(fn (array $r): array => $this->retoAlumno($r), $this->retos->delAlumno($alumno->id));
        return [
            'retos'  => $retos,
            'puntos' => array_sum(array_map(static fn (array $r): int => $r['estado'] === 'validado' ? $r['puntos'] : 0, $retos)),
        ];
    }

    /** POST /mis-retos/{id}/envios  { fotoBase64, comentario? } */
    public function enviar(Usuario $alumno, int $retoId, array $entrada): array
    {
        $reto = $this->retos->paraAlumno($retoId, $alumno->id);
        if ($reto === null) {
            throw ApiException::noEncontrado('No encontramos ese reto en tu grupo.');
        }
        if ($reto['envio_estado'] === 'por_validar') {
            throw ApiException::conflicto('RETO_ENVIADO', 'Ya enviaste este reto. Tu docente lo está revisando.');
        }
        if ($reto['envio_estado'] === 'validado') {
            throw ApiException::conflicto('RETO_VALIDADO', 'Este reto ya está validado.');
        }
        if ($this->vencido($reto['fecha_limite'])) {
            throw ApiException::conflicto('RETO_VENCIDO', 'La fecha límite de este reto ya pasó.');
        }
        $comentario = is_string($entrada['comentario'] ?? null) ? trim(preg_replace('/\s+/u', ' ', Texto::textoPlano($entrada['comentario']))) : '';
        if (mb_strlen($comentario) > 300) {
            throw ApiException::validacion(['comentario' => 'El comentario debe tener como máximo 300 caracteres.']);
        }
        $base64 = $entrada['fotoBase64'] ?? null;
        if (!is_string($base64) || trim($base64) === '') {
            throw ApiException::validacion(['fotoBase64' => 'Toma una foto de evidencia para enviar el reto.']);
        }
        $foto = $this->fotos->guardar($base64, 'retos', 'reto' . $retoId . '_alumno' . $alumno->id . '_' . bin2hex(random_bytes(4)));
        try {
            $this->retos->enviar($retoId, $alumno->id, (int) $reto['fkGrupo'], $comentario === '' ? null : $comentario, $foto);
        } catch (\Throwable $e) {
            $this->fotos->borrar($foto);
            throw $e;
        }
        // Al reenviar un rechazado, la foto anterior ya no se usa.
        $this->fotos->borrar($reto['envio_foto'] ?? null);
        $this->avisarDocente($reto, (int) $reto['fkGrupo']);
        return $this->retoAlumno($this->retos->paraAlumno($retoId, $alumno->id));
    }

    // ================================================================ arreglos

    public static function resumen(array $r): array
    {
        return [
            'id'            => (int) $r['pkRetoAhorro'],
            'titulo'        => $r['titulo'],
            'descripcion'   => (string) $r['descripcion'],
            'tipo'          => $r['tipo'],
            'puntos'        => (int) $r['puntos'],
            'estado'        => $r['estado'],
            'fechaLimite'   => $r['fecha_limite'],
            'gruposNombres' => $r['grupos_nombres'],
            'porValidar'    => (int) ($r['por_validar'] ?? 0),
            'validados'     => (int) ($r['validados'] ?? 0),
            'rechazados'    => (int) ($r['rechazados'] ?? 0),
        ];
    }

    public static function envioArreglo(array $e): array
    {
        return [
            'id'         => (int) $e['pkEnvioReto'],
            'estado'     => $e['estado'],
            'reto'       => ['id' => (int) $e['fkReto'], 'titulo' => $e['reto_titulo'], 'tipo' => $e['reto_tipo'], 'puntos' => (int) $e['reto_puntos']],
            'alumno'     => ['id' => (int) $e['fkAlumno'], 'nombre' => trim($e['alumno_nombre'] . ' ' . $e['alumno_apellido']), 'correo' => $e['alumno_correo']],
            'grupo'      => $e['fkGrupo'] === null ? null : ['id' => (int) $e['fkGrupo'], 'nombre' => $e['grupo_nombre']],
            'comentario' => $e['comentario'],
            'tieneFoto'  => !empty($e['foto_url']),
            'motivo'     => $e['motivo'],
            'veces'      => (int) $e['veces'],
            'enviadoEn'  => Fecha::aIso($e['enviado_en']),
            'revisadoEn' => Fecha::aIso($e['revisado_en']),
        ];
    }

    private function retoAlumno(array $r): array
    {
        $estado = $r['envio_estado'] ?? null;
        $vencido = $this->vencido($r['fecha_limite']);
        return [
            'id'          => (int) $r['pkRetoAhorro'],
            'titulo'      => $r['titulo'],
            'descripcion' => (string) $r['descripcion'],
            'tipo'        => $r['tipo'],
            'puntos'      => (int) $r['puntos'],
            'fechaLimite' => $r['fecha_limite'],
            'vencido'     => $vencido,
            'docente'     => trim(($r['docente_nombre'] ?? '') . ' ' . ($r['docente_apellido'] ?? '')),
            // pendiente (no lo ha enviado), por_validar, validado o rechazado
            'estado'      => $estado ?? 'pendiente',
            'motivo'      => $estado === 'rechazado' ? $r['motivo'] : null,
            'comentario'  => $r['comentario'] ?? null,
            'enviadoEn'   => Fecha::aIso($r['enviado_en'] ?? null),
            'revisadoEn'  => Fecha::aIso($r['revisado_en'] ?? null),
            'puedeEnviar' => !$vencido && ($estado === null || $estado === 'rechazado'),
        ];
    }

    // ================================================================ privado

    private function validarUno(Usuario $docente, array $envio): bool
    {
        $id = (int) $envio['pkEnvioReto'];
        $hecho = Transaccion::ejecutar(function () use ($docente, $envio, $id): bool {
            if (!$this->retos->revisar($id, 'validado', null, $docente->id)) {
                return false;
            }
            $this->progreso->otorgarPuntos((int) $envio['fkAlumno'], 'reto', (int) $envio['fkReto'], (int) $envio['reto_puntos']);
            return true;
        });
        if ($hecho) {
            $this->fotos->borrar($envio['foto_url']);
            $this->avisarAlumno($envio, 'reto_validado', '¡Reto validado!',
                'Tu docente validó «' . $envio['reto_titulo'] . '». Ganaste ' . (int) $envio['reto_puntos'] . ' puntos.', 'reto-validado:' . $id);
        }
        return $hecho;
    }

    private function propio(Usuario $docente, int $id): array
    {
        $reto = $this->retos->porId($id, $docente->institucionId);
        if ($reto === null || (int) $reto['fkDocente'] !== $docente->id) {
            throw ApiException::noEncontrado('No encontramos ese reto entre los tuyos.');
        }
        return $reto;
    }

    private function envioPropio(Usuario $docente, int $id): array
    {
        $envio = $this->retos->envio($id);
        if ($envio === null || (int) $envio['fkDocente'] !== $docente->id) {
            throw ApiException::noEncontrado('No encontramos ese envío en tus retos.');
        }
        return $envio;
    }

    /** @return array{titulo: string, descripcion: string, tipo: string, puntos: int, fechaLimite: ?string} */
    private function validarReto(array $e, ?string $fechaActual = null): array
    {
        $errores = [];
        $titulo = is_string($e['titulo'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $e['titulo'])) : '';
        $descripcion = is_string($e['descripcion'] ?? null) ? trim(Texto::textoPlano($e['descripcion'])) : '';
        $tipo = $e['tipo'] ?? null;
        if (mb_strlen($titulo) < 3 || mb_strlen($titulo) > 100) {
            $errores['titulo'] = 'Escribe un título de 3 a 100 caracteres.';
        }
        if (mb_strlen($descripcion) < 10 || mb_strlen($descripcion) > 500) {
            $errores['descripcion'] = 'Explica qué deben hacer en 10 a 500 caracteres.';
        }
        if (!is_string($tipo) || !isset(self::PUNTOS[$tipo])) {
            $errores['tipo'] = 'Elige si el reto es para la escuela o para el hogar.';
        }
        try {
            $fecha = $this->validarFechaLimite($e['fechaLimite'] ?? null, $fechaActual);
        } catch (ApiException $ex) {
            $errores += $ex->campos ?? [];
            $fecha = null;
        }
        if ($errores !== []) {
            throw ApiException::validacion($errores);
        }
        return ['titulo' => $titulo, 'descripcion' => $descripcion, 'tipo' => $tipo, 'puntos' => self::PUNTOS[$tipo], 'fechaLimite' => $fecha];
    }

    /** Fecha límite opcional: AAAA-MM-DD, de hoy en adelante (si no cambia, se acepta aunque ya haya pasado). */
    private function validarFechaLimite(mixed $valor, ?string $actual): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        $fecha = is_string($valor) ? DateTimeImmutable::createFromFormat('!Y-m-d', $valor) : false;
        if ($fecha === false || $fecha->format('Y-m-d') !== $valor) {
            throw ApiException::validacion(['fechaLimite' => 'Escribe la fecha límite como AAAA-MM-DD.']);
        }
        if ($valor !== $actual && $valor < $this->hoy()) {
            throw ApiException::validacion(['fechaLimite' => 'La fecha límite no puede ser anterior a hoy.']);
        }
        return $valor;
    }

    private function hoy(): string
    {
        return Fecha::ahora()->setTimezone(Fecha::zonaLocal())->format('Y-m-d');
    }

    /** El último día para enviarlo es la fecha límite (incluida). */
    private function vencido(?string $fechaLimite): bool
    {
        return $fechaLimite !== null && $fechaLimite !== '' && $fechaLimite < $this->hoy();
    }

    /** @param list<int> $grupoIds grupos que se acaban de agregar */
    private function avisarPublicado(Usuario $docente, array $reto, array $grupoIds): void
    {
        if ($this->notificaciones === null) {
            return;
        }
        $id = (int) $reto['pkRetoAhorro'];
        $profesor = trim($docente->nombre . ' ' . ($docente->apellido ?? ''));
        foreach ($grupoIds as $grupoId) {
            foreach ($this->grupos->alumnos($grupoId) as $alumno) {
                $alumnoId = (int) $alumno['pkUsuario'];
                if (strtoupper((string) ($alumno['estado'] ?? 'ACTIVO')) !== 'ACTIVO') {
                    continue;
                }
                $this->notificaciones->crear($docente->institucionId, $alumnoId, 'reto_publicado', self::corto('Nuevo reto: ' . $reto['titulo'], 100),
                    self::corto($profesor . ' publicó un reto para tu grupo. ¡Cúmplelo y gana ' . (int) $reto['puntos'] . ' puntos!', 255),
                    "/mis-retos/{$id}", "reto:{$id}:{$alumnoId}");
            }
        }
    }

    private function avisarAlumno(array $envio, string $tipo, string $titulo, string $mensaje, string $clave): void
    {
        $this->notificaciones?->crear((int) $envio['fkInstitucion'], (int) $envio['fkAlumno'], $tipo, $titulo, self::corto($mensaje, 255),
            '/mis-retos/' . (int) $envio['fkReto'], $clave);
    }

    /** Un aviso por grupo mientras haya envíos por validar (la clave única evita repetirlo). */
    private function avisarDocente(array $reto, int $grupoId): void
    {
        if ($this->notificaciones === null || $reto['fkDocente'] === null) {
            return;
        }
        $docenteId = (int) $reto['fkDocente'];
        $grupo = $this->grupos->porId($grupoId, (int) $reto['fkInstitucion']);
        $nombre = $grupo['nombre'] ?? 'tu grupo';
        $this->notificaciones->crear((int) $reto['fkInstitucion'], $docenteId, 'retos_por_validar', self::corto('Retos por validar en ' . $nombre, 100),
            'Tus alumnos de ' . $nombre . ' enviaron retos. Revísalos para darles sus puntos.',
            '/retos/validar?grupo=' . $grupoId, "retos-validar:{$docenteId}:{$grupoId}:");
    }

    /** Sin pendientes en el grupo, el aviso ya no aplica: se borra (el siguiente envío crea uno nuevo). */
    private function despejarAvisoDocente(Usuario $docente, mixed $grupoId): void
    {
        if ($this->notificaciones !== null && $grupoId !== null && $this->retos->porValidarEnGrupo($docente->id, (int) $grupoId) === 0) {
            $this->notificaciones->eliminarPorClave("retos-validar:{$docente->id}:{$grupoId}:");
        }
    }

    private static function corto(string $texto, int $maximo): string
    {
        return mb_strlen($texto) <= $maximo ? $texto : rtrim(mb_substr($texto, 0, $maximo - 1)) . '…';
    }
}
