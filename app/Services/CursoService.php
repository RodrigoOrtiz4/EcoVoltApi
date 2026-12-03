<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\ApiException;
use App\Models\Usuario;
use App\Repositories\CursoRepository;
use App\Repositories\GrupoRepository;
use App\Repositories\NotificacionRepository;
use App\Support\Fecha;
use App\Support\Fotos;
use App\Support\Texto;
use App\Support\Transaccion;

/**
 * Cursos de los docentes (RF-024, RF-025, RF-033 a RF-035; migración 010).
 *
 *   - Un curso tiene una EVALUACIÓN (un banco de preguntas) y LECCIONES en orden.
 *     El alumno contesta la evaluación al empezar (inicial), lee las lecciones y la vuelve
 *     a contestar al terminar (final): con las mismas preguntas se ve cuánto aprendió.
 *   - Cada lección tiene un resumen y su contenido en bloques (texto, nota, lista, imagen),
 *     y puede tener una pregunta rápida de repaso, opcional y sin calificación.
 *   - Terminar el curso da PUNTOS_CURSO puntos fijos.
 *   - Guardado = borrador: se puede editar todo. Al publicarlo se asigna a grupos y llega
 *     a la app de sus alumnos; desde ese momento el contenido ya no se edita (cambiaría
 *     el significado de las respuestas ya dadas), solo los grupos.
 *   - Un curso publicado vuelve a borrador solo si ningún alumno ha empezado.
 *   - Cada docente administra únicamente sus cursos.
 */
final class CursoService
{
    public const PUNTOS_CURSO = 25;
    public const PREGUNTAS_MINIMAS = 3;
    public const PALABRAS_POR_MINUTO = 120;     // lectura de un niño de primaria
    public const TONOS_NOTA = ['consejo', 'dato', 'aviso'];
    private const BLOQUES_MAXIMOS = 30;
    private const IMAGEN_BYTES = 600 * 1024;
    private const CARPETA_IMAGENES = 'lecciones';
    private const PATRON_IMAGEN = '/^[a-f0-9]{32}\.(jpg|png|webp)$/';
    private const OPCIONES_MINIMAS = 2;
    private const OPCIONES_MAXIMAS = 4;

    public function __construct(
        private readonly CursoRepository $cursos,
        private readonly GrupoRepository $grupos,
        private readonly ?NotificacionRepository $notificaciones = null,
        private readonly ?Fotos $fotos = null
    ) {
    }

    // ------------------------------------------------------------------ cursos

    public function listar(Usuario $docente): array
    {
        return array_map([self::class, 'resumen'], $this->cursos->listar($docente->institucionId, $docente->id));
    }

    /** GET /cursos/{id}: con su evaluación, sus lecciones, grupos y lo que falta para publicarlo. */
    public function obtener(Usuario $docente, int $id): array
    {
        $curso = $this->propio($docente, $id);
        $sesiones = $this->cursos->sesiones($id);
        $preguntas = count($this->cursos->preguntas($this->cursos->evaluacionId($id)));
        return self::resumen($curso) + [
            'puntos'      => self::PUNTOS_CURSO,
            'evaluacion'  => ['preguntas' => $preguntas, 'minimas' => self::PREGUNTAS_MINIMAS],
            'sesiones'    => array_map(static function (array $s): array {
                $bloques = self::bloquesDe($s['bloques'] ?? null);
                return [
                    'id'          => (int) $s['pkSesion'],
                    'numero'      => (int) $s['numero'],
                    'titulo'      => $s['titulo'],
                    'resumen'     => $s['resumen'],
                    'bloques'     => count($bloques),
                    'minutos'     => self::minutosLectura($bloques),
                    'tieneRepaso' => (bool) $s['tiene_repaso'],
                ];
            }, $sesiones),
            'grupos'      => array_map(static fn (array $g): array => ['id' => (int) $g['pkGrupo'], 'nombre' => $g['nombre']], $this->cursos->grupos($id)),
            'pendientes'  => $this->pendientesParaPublicar($sesiones, $preguntas),
            'tieneAvance' => $curso['estado'] === 'publicado' && $this->cursos->tieneProgreso($id),
        ];
    }

    public function crear(Usuario $docente, array $entrada): array
    {
        [$titulo, $descripcion] = $this->validarCurso($entrada);
        $id = Transaccion::ejecutar(fn (): int => $this->cursos->crear($docente->institucionId, $docente->id, $titulo, $descripcion));
        return $this->obtener($docente, $id);
    }

    public function actualizar(Usuario $docente, int $id, array $entrada): array
    {
        $this->editable($docente, $id);
        [$titulo, $descripcion] = $this->validarCurso($entrada);
        $this->cursos->actualizar($id, $titulo, $descripcion);
        return $this->obtener($docente, $id);
    }

    /** Solo borradores: un curso publicado tiene alumnos y resultados. */
    public function eliminar(Usuario $docente, int $id): void
    {
        $this->editable($docente, $id);
        $this->cursos->eliminar($id);
    }

    /** POST /cursos/{id}/publicar: lo asigna a los grupos (o actualiza los grupos si ya estaba publicado). */
    public function publicar(Usuario $docente, int $id, mixed $grupoIds): array
    {
        $curso = $this->propio($docente, $id);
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
        if ($curso['estado'] !== 'publicado') {
            $pendientes = $this->pendientesParaPublicar($this->cursos->sesiones($id), count($this->cursos->preguntas($this->cursos->evaluacionId($id))));
            if ($pendientes !== []) {
                throw ApiException::conflicto('CURSO_INCOMPLETO', 'Antes de publicar, completa el curso: ' . implode(' ', $pendientes));
            }
        }
        // Si ya estaba publicado, solo se avisa a los grupos que se agregan ahora.
        $antes = $curso['estado'] === 'publicado' ? array_map(static fn (array $g): int => (int) $g['pkGrupo'], $this->cursos->grupos($id)) : [];
        Transaccion::ejecutar(function () use ($id, $ids): void {
            $this->cursos->asignarGrupos($id, $ids);
            $this->cursos->cambiarEstado($id, 'publicado');
        });
        $this->avisarAlumnos($docente, $id, $curso['titulo'], array_values(array_diff($ids, $antes)));
        return $this->obtener($docente, $id);
    }

    /**
     * Aviso (y push) a los alumnos de los grupos donde se publicó el curso.
     * La clave única evita repetirlo si el curso se vuelve a publicar o se agrega otro grupo.
     *
     * @param list<int> $grupoIds
     */
    private function avisarAlumnos(Usuario $docente, int $cursoId, string $titulo, array $grupoIds): void
    {
        if ($this->notificaciones === null) {
            return;
        }
        $profesor = trim($docente->nombre . ' ' . ($docente->apellido ?? ''));
        foreach ($grupoIds as $grupoId) {
            foreach ($this->grupos->alumnos($grupoId) as $alumno) {
                $alumnoId = (int) $alumno['pkUsuario'];
                if (strtoupper((string) ($alumno['estado'] ?? 'ACTIVO')) !== 'ACTIVO') {
                    continue;
                }
                $this->notificaciones->crear($docente->institucionId, $alumnoId, 'curso_publicado', 'Nuevo curso: ' . $titulo,
                    $profesor . ' publicó un curso para tu grupo. ¡Empieza con la evaluación inicial!', "/mis-cursos/{$cursoId}", "curso:{$cursoId}:{$alumnoId}");
            }
        }
    }

    /** POST /cursos/{id}/borrador: deja de estar publicado (solo si nadie ha empezado). */
    public function volverABorrador(Usuario $docente, int $id): array
    {
        $curso = $this->propio($docente, $id);
        if ($curso['estado'] !== 'publicado') {
            throw ApiException::conflicto('CURSO_EN_BORRADOR', 'Este curso ya está en borrador.');
        }
        if ($this->cursos->tieneProgreso($id)) {
            throw ApiException::conflicto('CURSO_CON_AVANCE', 'Algunos alumnos ya empezaron este curso; ya no puede volver a borrador.');
        }
        Transaccion::ejecutar(function () use ($id): void {
            $this->cursos->asignarGrupos($id, []);
            $this->cursos->cambiarEstado($id, 'guardado');
        });
        return $this->obtener($docente, $id);
    }

    /**
     * GET /cursos/{id}/avance?grupo=: avance de los alumnos de uno de sus grupos.
     *   - Terminado: contestó la evaluación final.  - En curso: contestó la inicial.
     *   - Sin empezar: no ha contestado la evaluación inicial.
     * Sin grupo se usa el primero en que está publicado.
     */
    public function avance(Usuario $docente, int $id, mixed $grupoId): array
    {
        $curso = $this->propio($docente, $id);
        if ($curso['estado'] !== 'publicado') {
            throw ApiException::conflicto('CURSO_EN_BORRADOR', 'El curso aún no está publicado; todavía no hay avance de alumnos.');
        }
        $grupos = array_map(static fn (array $g): array => ['id' => (int) $g['pkGrupo'], 'nombre' => $g['nombre']], $this->cursos->grupos($id));
        $grupo = $grupos[0] ?? null;
        if ($grupoId !== null && $grupoId !== '') {
            if (!is_numeric($grupoId)) {
                throw ApiException::validacion(['grupo' => 'El grupo no es válido.']);
            }
            $grupo = null;
            foreach ($grupos as $g) {
                if ($g['id'] === (int) $grupoId) {
                    $grupo = $g;
                }
            }
            if ($grupo === null) {
                throw ApiException::noEncontrado('Este curso no está publicado en ese grupo.');
            }
        }

        $redondear = static fn ($v): ?float => $v === null ? null : round((float) $v, 1);
        $alumnos = [];
        foreach ($grupo === null ? [] : $this->cursos->avanceAlumnos($id, $grupo['id']) as $a) {
            $inicial = $redondear($a['calificacion_inicial']);
            $final = $redondear($a['calificacion_final']);
            $estado = $final !== null ? 'terminado' : ($inicial !== null ? 'en_curso' : 'sin_empezar');
            $alumnos[] = [
                'id'          => (int) $a['pkUsuario'],
                'nombre'      => trim($a['nombre'] . ' ' . $a['apellido']),
                'correo'      => $a['correo'],
                'lecciones'   => (int) $a['lecciones'],
                'estado'      => $estado,
                'inicial'     => $inicial,
                'final'       => $final,
                'mejora'      => $inicial !== null && $final !== null ? round($final - $inicial, 1) : null,
                'terminadoEn' => $estado === 'terminado' ? Fecha::aIso($a['final_en']) : null,
            ];
        }
        $cuenta = static fn (string $e): int => count(array_filter($alumnos, static fn (array $a): bool => $a['estado'] === $e));
        $promedio = static function (string $campo) use ($alumnos): ?float {
            $valores = array_values(array_filter(array_column($alumnos, $campo), static fn ($v): bool => $v !== null));
            return $valores === [] ? null : round(array_sum($valores) / count($valores), 1);
        };
        return [
            'curso'   => ['id' => (int) $curso['pkCurso'], 'titulo' => $curso['titulo'], 'totalLecciones' => (int) $curso['total_sesiones']],
            'grupos'  => $grupos,
            'grupo'   => $grupo,
            'resumen' => [
                'alumnos' => count($alumnos), 'terminaron' => $cuenta('terminado'), 'enCurso' => $cuenta('en_curso'), 'sinEmpezar' => $cuenta('sin_empezar'),
                'promedioInicial' => $promedio('inicial'), 'promedioFinal' => $promedio('final'),
            ],
            'alumnos' => $alumnos,
        ];
    }

    // -------------------------------------------------------------- evaluación

    /** GET /cursos/{id}/evaluacion: sus preguntas con las respuestas correctas. */
    public function evaluacion(Usuario $docente, int $cursoId): array
    {
        $curso = $this->propio($docente, $cursoId);
        return [
            'curso'     => ['id' => (int) $curso['pkCurso'], 'titulo' => $curso['titulo'], 'estado' => $curso['estado']],
            'editable'  => $curso['estado'] === 'guardado',
            'minimas'   => self::PREGUNTAS_MINIMAS,
            'preguntas' => array_map([self::class, 'preguntaArreglo'], $this->cursos->preguntas($this->cursos->evaluacionId($cursoId))),
        ];
    }

    /** POST /cursos/{id}/evaluacion/preguntas */
    public function crearPreguntaEvaluacion(Usuario $docente, int $cursoId, array $entrada): array
    {
        $this->editable($docente, $cursoId);
        [$enunciado, $tipo, $opciones] = $this->validarPregunta($entrada);
        $cuestionario = $this->cursos->evaluacionId($cursoId);
        $id = Transaccion::ejecutar(fn (): int => $this->cursos->crearPregunta($cuestionario, $enunciado, $tipo, $opciones));
        return self::preguntaArreglo($this->buscarPregunta($id));
    }

    // ---------------------------------------------------------------- lecciones

    /** GET /sesiones/{id} (docente): la lección con sus bloques y su pregunta rápida (con la respuesta). */
    public function sesion(Usuario $docente, int $id): array
    {
        [$sesion, $curso] = $this->sesionPropia($docente, $id);
        $repaso = $this->cursos->repasoId($id);
        $pregunta = $repaso === null ? null : ($this->cursos->preguntas($repaso)[0] ?? null);
        return self::sesionArreglo($sesion) + [
            'totalLecciones' => (int) $curso['total_sesiones'],
            'curso'          => ['id' => (int) $curso['pkCurso'], 'titulo' => $curso['titulo'], 'estado' => $curso['estado']],
            'editable'       => $curso['estado'] === 'guardado',
            'repaso'         => $pregunta === null ? null : self::preguntaArreglo($pregunta),
        ];
    }

    /** POST /cursos/{id}/sesiones  { titulo, resumen }: la lección empieza sin bloques. */
    public function crearSesion(Usuario $docente, int $cursoId, array $entrada): array
    {
        $this->editable($docente, $cursoId);
        $datos = $this->validarSesion($entrada, false);
        $id = Transaccion::ejecutar(fn (): int => $this->cursos->crearSesion($cursoId, $datos + ['bloques' => []]));
        return $this->sesion($docente, $id);
    }

    /** PUT /sesiones/{id}  { titulo, resumen, bloques: [...] } */
    public function actualizarSesion(Usuario $docente, int $id, array $entrada): array
    {
        [$sesion] = $this->sesionPropia($docente, $id, true);
        $this->cursos->actualizarSesion($id, $this->validarSesion($entrada, true));
        return $this->sesion($docente, (int) $sesion['pkSesion']);
    }

    public function eliminarSesion(Usuario $docente, int $id): void
    {
        [$sesion] = $this->sesionPropia($docente, $id, true);
        Transaccion::ejecutar(fn () => $this->cursos->eliminarSesion($id, (int) $sesion['fkCurso']));
    }

    public function moverSesion(Usuario $docente, int $id, mixed $direccion): array
    {
        if (!in_array($direccion, ['arriba', 'abajo'], true)) {
            throw ApiException::validacion(['direccion' => 'Indica "arriba" o "abajo".']);
        }
        [$sesion] = $this->sesionPropia($docente, $id, true);
        Transaccion::ejecutar(fn () => $this->cursos->moverSesion($id, (int) $sesion['fkCurso'], $direccion === 'arriba' ? -1 : 1));
        return $this->obtener($docente, (int) $sesion['fkCurso']);
    }

    /** PUT /sesiones/{id}/repaso: crea o reemplaza la pregunta rápida de la lección. */
    public function guardarRepaso(Usuario $docente, int $sesionId, array $entrada): array
    {
        $this->sesionPropia($docente, $sesionId, true);
        [$enunciado, $tipo, $opciones] = $this->validarPregunta($entrada);
        $id = Transaccion::ejecutar(function () use ($sesionId, $enunciado, $tipo, $opciones): int {
            $cuestionario = (int) $this->cursos->repasoId($sesionId, true);
            $actual = $this->cursos->preguntas($cuestionario)[0] ?? null;
            if ($actual !== null) {
                $this->cursos->actualizarPregunta((int) $actual['pkPregunta'], $enunciado, $tipo, $opciones);
                return (int) $actual['pkPregunta'];
            }
            return $this->cursos->crearPregunta($cuestionario, $enunciado, $tipo, $opciones);
        });
        return self::preguntaArreglo($this->buscarPregunta($id));
    }

    /** DELETE /sesiones/{id}/repaso */
    public function eliminarRepaso(Usuario $docente, int $sesionId): void
    {
        $this->sesionPropia($docente, $sesionId, true);
        $this->cursos->eliminarRepaso($sesionId);
    }

    /**
     * POST /sesiones/{id}/imagenes  { imagenBase64 }: guarda una imagen para un bloque.
     * Devuelve su nombre; se usa en el bloque {"tipo":"imagen","imagen": nombre}.
     */
    public function subirImagen(Usuario $docente, int $sesionId, mixed $base64): array
    {
        $this->sesionPropia($docente, $sesionId, true);
        if (!is_string($base64) || $base64 === '' || $this->fotos === null) {
            throw ApiException::validacion(['imagenBase64' => 'Elige una imagen JPG, PNG o WebP.']);
        }
        $ruta = $this->fotos->guardar($base64, self::CARPETA_IMAGENES, bin2hex(random_bytes(16)), 'imagenBase64', self::IMAGEN_BYTES);
        return ['imagen' => basename($ruta)];
    }

    /**
     * GET /lecciones/imagenes/{nombre}: imagen de un bloque, para cualquier usuario con sesión.
     * Los nombres son aleatorios (32 caracteres), así que no se pueden adivinar.
     *
     * @return array{ruta: string, tipo: string}
     */
    public function rutaImagen(string $nombre): array
    {
        $foto = preg_match(self::PATRON_IMAGEN, $nombre) === 1 && $this->fotos !== null
            ? $this->fotos->ubicar(self::CARPETA_IMAGENES . '/' . $nombre) : null;
        if ($foto === null) {
            throw ApiException::noEncontrado('No encontramos esa imagen.');
        }
        return $foto;
    }

    // --------------------------------------------------------------- preguntas

    public function actualizarPregunta(Usuario $docente, int $id, array $entrada): array
    {
        $pregunta = $this->preguntaPropia($docente, $id);
        [$enunciado, $tipo, $opciones] = $this->validarPregunta($entrada);
        Transaccion::ejecutar(fn () => $this->cursos->actualizarPregunta($id, $enunciado, $tipo, $opciones));
        return self::preguntaArreglo($this->buscarPregunta((int) $pregunta['pkPregunta']));
    }

    public function eliminarPregunta(Usuario $docente, int $id): void
    {
        $this->preguntaPropia($docente, $id);
        Transaccion::ejecutar(fn () => $this->cursos->eliminarPregunta($id));
    }

    // ------------------------------------------------------------ formatos

    public static function resumen(array $c): array
    {
        return [
            'id'            => (int) $c['pkCurso'],
            'titulo'        => $c['titulo'],
            'descripcion'   => $c['descripcion'],
            'estado'        => $c['estado'],
            'totalLecciones' => (int) $c['total_sesiones'],
            'gruposNombres' => $c['grupos_nombres'],
            'docente'       => ['id' => (int) $c['fkDocente'], 'nombre' => trim($c['docente_nombre'] . ' ' . $c['docente_apellido'])],
        ];
    }

    public static function sesionArreglo(array $s): array
    {
        $bloques = self::bloquesDe($s['bloques'] ?? null);
        return [
            'id'      => (int) $s['pkSesion'],
            'numero'  => (int) $s['numero'],
            'titulo'  => $s['titulo'],
            'resumen' => $s['resumen'],
            'minutos' => self::minutosLectura($bloques),
            'bloques' => $bloques,
        ];
    }

    /** @return list<array> bloques guardados (JSON) como arreglos; vacío si no hay */
    public static function bloquesDe(?string $json): array
    {
        $bloques = $json === null || $json === '' ? [] : json_decode($json, true);
        return is_array($bloques) ? array_values(array_filter($bloques, 'is_array')) : [];
    }

    /** Minutos aproximados de lectura de los bloques (al menos 1). */
    public static function minutosLectura(array $bloques): int
    {
        $palabras = 0;
        foreach ($bloques as $b) {
            $texto = implode(' ', array_filter([$b['titulo'] ?? '', $b['texto'] ?? '', $b['pie'] ?? '', implode(' ', $b['elementos'] ?? [])], 'is_string'));
            $palabras += count(preg_split('/\s+/u', trim($texto), -1, PREG_SPLIT_NO_EMPTY));
        }
        return max(1, (int) ceil($palabras / self::PALABRAS_POR_MINUTO));
    }

    public static function preguntaArreglo(array $p, bool $conRespuestas = true): array
    {
        return [
            'id'        => (int) $p['pkPregunta'],
            'enunciado' => $p['enunciado'],
            'tipo'      => $p['tipo'],
            'orden'     => (int) $p['orden'],
            'opciones'  => array_map(static fn (array $o): array => ['id' => (int) $o['pkOpcionPregunta'], 'texto' => $o['texto']]
                + ($conRespuestas ? ['correcta' => (bool) $o['es_correcta']] : []), $p['opciones'] ?? []),
        ];
    }

    // ---------------------------------------------------------------- privado

    private function propio(Usuario $docente, int $id): array
    {
        $curso = $this->cursos->porId($id, $docente->institucionId);
        if ($curso === null || (int) $curso['fkDocente'] !== $docente->id) {
            throw ApiException::noEncontrado('No encontramos ese curso entre los tuyos.');
        }
        return $curso;
    }

    private function editable(Usuario $docente, int $id): array
    {
        $curso = $this->propio($docente, $id);
        if ($curso['estado'] !== 'guardado') {
            throw ApiException::conflicto('CURSO_PUBLICADO', 'El curso ya está publicado y su contenido no se puede cambiar. Vuélvelo a borrador si nadie lo ha empezado.');
        }
        return $curso;
    }

    /** @return array{0: array, 1: array} lección y su curso */
    private function sesionPropia(Usuario $docente, int $id, bool $paraEditar = false): array
    {
        $sesion = $this->cursos->sesion($id);
        if ($sesion === null) {
            throw ApiException::noEncontrado('No encontramos esa lección.');
        }
        $curso = $paraEditar ? $this->editable($docente, (int) $sesion['fkCurso']) : $this->propio($docente, (int) $sesion['fkCurso']);
        return [$sesion, $curso];
    }

    private function preguntaPropia(Usuario $docente, int $id): array
    {
        $pregunta = $this->cursos->pregunta($id);
        if ($pregunta === null) {
            throw ApiException::noEncontrado('No encontramos esa pregunta.');
        }
        $this->editable($docente, (int) $pregunta['fkCurso']);
        return $pregunta;
    }

    private function buscarPregunta(int $id): array
    {
        $pregunta = $this->cursos->pregunta($id);
        foreach ($this->cursos->preguntas((int) $pregunta['fkCuestionario']) as $p) {
            if ((int) $p['pkPregunta'] === $id) {
                return $p;
            }
        }
        return $pregunta + ['opciones' => []];
    }

    /** @return list<string> frases de lo que falta, vacía si se puede publicar */
    private function pendientesParaPublicar(array $sesiones, int $preguntas): array
    {
        $faltan = [];
        if ($preguntas < self::PREGUNTAS_MINIMAS) {
            $faltan[] = 'La evaluación necesita al menos ' . self::PREGUNTAS_MINIMAS . ' preguntas (tiene ' . $preguntas . ').';
        }
        if ($sesiones === []) {
            $faltan[] = 'Agrega al menos una lección.';
        }
        foreach ($sesiones as $s) {
            if (self::bloquesDe($s['bloques'] ?? null) === []) {
                $faltan[] = "La lección {$s['numero']} no tiene contenido.";
            }
        }
        return $faltan;
    }

    /** @return array{0: string, 1: ?string} */
    private function validarCurso(array $e): array
    {
        $errores = [];
        $titulo = is_string($e['titulo'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $e['titulo'])) : '';
        $descripcion = is_string($e['descripcion'] ?? null) ? Texto::textoPlano($e['descripcion']) : '';
        if (mb_strlen($titulo) < 3 || mb_strlen($titulo) > 100) {
            $errores['titulo'] = 'Escribe un título de 3 a 100 caracteres.';
        }
        if (mb_strlen($descripcion) > 1000) {
            $errores['descripcion'] = 'La descripción debe tener como máximo 1000 caracteres.';
        }
        if ($errores !== []) {
            throw ApiException::validacion($errores);
        }
        return [$titulo, $descripcion === '' ? null : $descripcion];
    }

    /** @return array{titulo: string, resumen: ?string, bloques?: list<array>} */
    private function validarSesion(array $e, bool $conBloques): array
    {
        $errores = [];
        $titulo = is_string($e['titulo'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $e['titulo'])) : '';
        $resumen = is_string($e['resumen'] ?? null) ? trim(preg_replace('/\s+/u', ' ', Texto::textoPlano($e['resumen']))) : '';
        if (mb_strlen($titulo) < 3 || mb_strlen($titulo) > 100) {
            $errores['titulo'] = 'Escribe un título de 3 a 100 caracteres.';
        }
        if (mb_strlen($resumen) > 150) {
            $errores['resumen'] = 'El resumen debe tener como máximo 150 caracteres.';
        }
        $datos = ['titulo' => $titulo, 'resumen' => $resumen === '' ? null : $resumen];
        if ($conBloques) {
            $bloques = $e['bloques'] ?? [];
            if (is_string($bloques)) {
                $bloques = json_decode($bloques, true);
            }
            try {
                $datos['bloques'] = $this->validarBloques($bloques);
            } catch (ApiException $ex) {
                $errores += $ex->campos ?? [];
            }
        }
        if ($errores !== []) {
            throw ApiException::validacion($errores);
        }
        return $datos;
    }

    /**
     * Bloques de una lección:
     *   texto  { texto }                       hasta 3000 caracteres
     *   nota   { tono: consejo|dato|aviso, titulo?, texto }
     *   lista  { titulo?, elementos: [1 a 10] }
     *   imagen { imagen: nombre devuelto al subirla, pie? }
     *
     * @return list<array>
     */
    private function validarBloques(mixed $bloques): array
    {
        if (!is_array($bloques) || !array_is_list($bloques)) {
            throw ApiException::validacion(['bloques' => 'El contenido de la lección no es válido.']);
        }
        if (count($bloques) > self::BLOQUES_MAXIMOS) {
            throw ApiException::validacion(['bloques' => 'Una lección puede tener como máximo ' . self::BLOQUES_MAXIMOS . ' bloques.']);
        }
        $limpio = static fn ($v, bool $parrafos = false): string => is_string($v)
            ? ($parrafos ? Texto::textoPlano($v) : trim(preg_replace('/\s+/u', ' ', Texto::textoPlano($v)))) : '';
        $salida = [];
        foreach ($bloques as $i => $b) {
            $n = $i + 1;
            $tipo = is_array($b) ? ($b['tipo'] ?? null) : null;
            $error = null;
            switch ($tipo) {
                case 'texto':
                    $texto = $limpio($b['texto'] ?? null, true);
                    if ($texto === '' || mb_strlen($texto) > 3000) {
                        $error = 'escribe el texto (hasta 3000 caracteres).';
                    }
                    $salida[] = ['tipo' => 'texto', 'texto' => $texto];
                    break;
                case 'nota':
                    $tono = in_array($b['tono'] ?? null, self::TONOS_NOTA, true) ? $b['tono'] : 'dato';
                    $titulo = $limpio($b['titulo'] ?? null);
                    $texto = $limpio($b['texto'] ?? null, true);
                    if ($texto === '' || mb_strlen($texto) > 500 || mb_strlen($titulo) > 60) {
                        $error = 'la nota necesita un texto de hasta 500 caracteres (y un título de hasta 60).';
                    }
                    $salida[] = ['tipo' => 'nota', 'tono' => $tono, 'titulo' => $titulo, 'texto' => $texto];
                    break;
                case 'lista':
                    $titulo = $limpio($b['titulo'] ?? null);
                    $elementos = array_values(array_filter(array_map($limpio, is_array($b['elementos'] ?? null) ? $b['elementos'] : []), static fn (string $x): bool => $x !== ''));
                    if ($elementos === [] || count($elementos) > 10 || mb_strlen($titulo) > 80
                        || max(array_map('mb_strlen', $elementos ?: [''])) > 150) {
                        $error = 'la lista necesita de 1 a 10 elementos de hasta 150 caracteres.';
                    }
                    $salida[] = ['tipo' => 'lista', 'titulo' => $titulo, 'elementos' => $elementos];
                    break;
                case 'imagen':
                    $imagen = is_string($b['imagen'] ?? null) ? $b['imagen'] : '';
                    $pie = $limpio($b['pie'] ?? null);
                    if (preg_match(self::PATRON_IMAGEN, $imagen) !== 1 || $this->fotos?->ubicar(self::CARPETA_IMAGENES . '/' . $imagen) === null) {
                        $error = 'sube la imagen otra vez.';
                    } elseif (mb_strlen($pie) > 150) {
                        $error = 'el pie de la imagen debe tener como máximo 150 caracteres.';
                    }
                    $salida[] = ['tipo' => 'imagen', 'imagen' => $imagen, 'pie' => $pie];
                    break;
                default:
                    $error = 'tipo de bloque desconocido.';
            }
            if ($error !== null) {
                throw ApiException::validacion(['bloques' => "Bloque {$n}: {$error}"]);
            }
        }
        return $salida;
    }

    /**
     * opcion_multiple: 2 a 4 opciones distintas y una correcta ("correcta" = índice de la correcta).
     * verdadero_falso: "correcta" = "verdadero" o "falso".
     *
     * @return array{0: string, 1: string, 2: list<array{texto: string, correcta: bool}>}
     */
    private function validarPregunta(array $e): array
    {
        $errores = [];
        $enunciado = is_string($e['enunciado'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $e['enunciado'])) : '';
        $tipo = $e['tipo'] ?? null;
        if (mb_strlen($enunciado) < 5 || mb_strlen($enunciado) > 500) {
            $errores['enunciado'] = 'Escribe la pregunta (de 5 a 500 caracteres).';
        }

        $opciones = [];
        if ($tipo === 'verdadero_falso') {
            $correcta = $e['correcta'] ?? null;
            if (!in_array($correcta, ['verdadero', 'falso'], true)) {
                $errores['correcta'] = 'Indica si la respuesta correcta es Verdadero o Falso.';
            }
            $opciones = [
                ['texto' => 'Verdadero', 'correcta' => $correcta === 'verdadero'],
                ['texto' => 'Falso', 'correcta' => $correcta === 'falso'],
            ];
        } elseif ($tipo === 'opcion_multiple') {
            $textos = is_array($e['opciones'] ?? null) ? $e['opciones'] : [];
            $limpias = [];
            foreach ($textos as $indice => $texto) {
                $texto = is_string($texto) ? trim(preg_replace('/\s+/u', ' ', $texto)) : '';
                if ($texto !== '') {
                    $limpias[(int) $indice] = $texto;
                }
            }
            $correcta = filter_var($e['correcta'] ?? null, FILTER_VALIDATE_INT);
            if (count($limpias) < self::OPCIONES_MINIMAS || count($limpias) > self::OPCIONES_MAXIMAS) {
                $errores['opciones'] = 'Escribe de ' . self::OPCIONES_MINIMAS . ' a ' . self::OPCIONES_MAXIMAS . ' opciones.';
            } elseif (count(array_unique(array_map('mb_strtolower', $limpias))) !== count($limpias)) {
                $errores['opciones'] = 'Las opciones no deben repetirse.';
            } elseif (max(array_map('mb_strlen', $limpias)) > 255) {
                $errores['opciones'] = 'Cada opción debe tener como máximo 255 caracteres.';
            }
            if ($correcta === false || !isset($limpias[$correcta])) {
                $errores['correcta'] = 'Marca cuál de las opciones escritas es la correcta.';
            }
            foreach ($limpias as $indice => $texto) {
                $opciones[] = ['texto' => $texto, 'correcta' => $indice === $correcta];
            }
        } else {
            $errores['tipo'] = 'Elige el tipo de pregunta: opción múltiple o verdadero/falso.';
        }

        if ($errores !== []) {
            throw ApiException::validacion($errores);
        }
        return [$enunciado, $tipo, $opciones];
    }
}
