<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\ApiException;
use App\Models\Usuario;
use App\Repositories\CatalogoAccesoRepository;
use App\Repositories\GrupoRepository;
use App\Support\Constantes;

/**
 * Grupos de alumnos (Guía 9.2):
 *   - El Docente crea y administra SUS grupos: nombre, grado, código de acceso y baja lógica.
 *   - El Administrativo los consulta todos (para el avance), pero no los modifica.
 *   - El alumno entra a un grupo con su código (al registrarse o con POST /grupos/unirse).
 */
final class GrupoService
{
    /** Sin letras ni números que se confunden al dictarlos (O/0, I/1). */
    private const ALFABETO_CODIGO = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    private const LARGO_CODIGO = 6;

    public function __construct(
        private readonly GrupoRepository $grupos,
        private readonly CatalogoAccesoRepository $catalogo
    ) {
    }

    /** GET /grupos: el Docente ve los suyos; el Administrativo, todos. */
    public function listar(Usuario $usuario): array
    {
        $docente = $usuario->tieneRol(Constantes::ROL_DOCENTE) ? $usuario->id : null;
        return array_map([self::class, 'aArreglo'], $this->grupos->listar($usuario->institucionId, $docente));
    }

    /** GET /grupos/{id}: con sus alumnos. */
    public function obtener(Usuario $usuario, int $id): array
    {
        $grupo = $this->visible($usuario, $id);
        return self::aArreglo($grupo) + ['alumnosLista' => array_map(static fn (array $a): array => [
            'id'            => (int) $a['pkUsuario'],
            'nombre'        => trim($a['nombre'] . ' ' . $a['apellido']),
            'correo' => $a['correo'],
            'activo'        => $a['estado'] === Constantes::ESTADO_ACTIVO,
            'desde'         => $a['desde'],
            'puntos'        => (int) $a['puntos'],
            'sesiones'      => (int) $a['sesiones'],
            'retos'         => (int) $a['retos'],
        ], $this->grupos->alumnos($id))];
    }

    public function crear(Usuario $docente, array $entrada): array
    {
        [$nombre, $grado] = $this->validar($docente, $entrada, null);
        $id = $this->grupos->crear($docente->institucionId, $docente->id, $nombre, $grado, $this->codigoNuevo());
        return self::aArreglo($this->grupos->porId($id, $docente->institucionId));
    }

    public function actualizar(Usuario $docente, int $id, array $entrada): array
    {
        $this->propio($docente, $id);
        [$nombre, $grado] = $this->validar($docente, $entrada, $id);
        $this->grupos->actualizar($id, $nombre, $grado);
        return self::aArreglo($this->grupos->porId($id, $docente->institucionId));
    }

    /** Baja lógica: un grupo inactivo no acepta alumnos nuevos ni aparece en el móvil. */
    public function cambiarActivo(Usuario $docente, int $id, mixed $activo): array
    {
        if (!is_bool($activo)) {
            throw ApiException::validacion(['activo' => 'Indica si el grupo queda activo (true) o inactivo (false).']);
        }
        $grupo = $this->propio($docente, $id);
        if ($activo && $this->grupos->existeNombre($docente->institucionId, $grupo['nombre'], $id)) {
            throw ApiException::conflicto('GRUPO_DUPLICADO', "Ya hay otro grupo activo llamado {$grupo['nombre']}. Cámbiale el nombre antes de activarlo.");
        }
        $this->grupos->cambiarActivo($id, $activo);
        return self::aArreglo($this->grupos->porId($id, $docente->institucionId));
    }

    /** Código nuevo: el anterior deja de servir (p. ej. si se compartió por error). */
    public function regenerarCodigo(Usuario $docente, int $id): array
    {
        $this->propio($docente, $id);
        $this->grupos->cambiarCodigo($id, $this->codigoNuevo());
        return self::aArreglo($this->grupos->porId($id, $docente->institucionId));
    }

    public function quitarAlumno(Usuario $docente, int $grupoId, int $alumnoId): void
    {
        $this->propio($docente, $grupoId);
        if (!$this->grupos->quitarAlumno($grupoId, $alumnoId)) {
            throw ApiException::noEncontrado('Ese alumno no está en el grupo.');
        }
    }

    /** POST /grupos/unirse: el alumno cambia de grupo con el código que le da su docente. */
    public function unirse(Usuario $alumno, mixed $codigo): array
    {
        $codigo = strtoupper(trim((string) $codigo));
        $grupo = $codigo === '' ? null : $this->catalogo->grupoActivoPorCodigo($codigo);
        if ($grupo === null || (int) $grupo['fkInstitucion'] !== $alumno->institucionId) {
            throw ApiException::validacion(['codigoGrupo' => 'El código del grupo no existe. Pídelo a tu docente.']);
        }
        $this->catalogo->inscribirAlumno($alumno->id, (int) $grupo['pkGrupo']);
        return ['id' => (int) $grupo['pkGrupo'], 'nombre' => $grupo['nombre'], 'grado' => $grupo['grado']];
    }

    public static function aArreglo(array $g): array
    {
        return [
            'id'      => (int) $g['pkGrupo'],
            'nombre'  => $g['nombre'],
            'grado'   => $g['grado'],
            'codigo'  => $g['codigo_acceso'],
            'activo'  => (bool) $g['activo'],
            'alumnos' => (int) ($g['alumnos'] ?? 0),
            'docente' => ['id' => (int) $g['fkDocente'], 'nombre' => trim(($g['docente_nombre'] ?? '') . ' ' . ($g['docente_apellido'] ?? ''))],
        ];
    }

    // ---------------------------------------------------------------- privado

    /** El Docente solo ve sus grupos; el Administrativo, todos los de la institución. */
    private function visible(Usuario $usuario, int $id): array
    {
        $grupo = $this->grupos->porId($id, $usuario->institucionId);
        if ($grupo === null || ($usuario->tieneRol(Constantes::ROL_DOCENTE) && (int) $grupo['fkDocente'] !== $usuario->id)) {
            throw ApiException::noEncontrado('No encontramos ese grupo.');
        }
        return $grupo;
    }

    /** Solo el docente a cargo modifica el grupo. */
    private function propio(Usuario $docente, int $id): array
    {
        $grupo = $this->grupos->porId($id, $docente->institucionId);
        if ($grupo === null || (int) $grupo['fkDocente'] !== $docente->id) {
            throw ApiException::noEncontrado('No encontramos ese grupo entre los tuyos.');
        }
        return $grupo;
    }

    /** @return array{0: string, 1: string} */
    private function validar(Usuario $docente, array $e, ?int $id): array
    {
        $errores = [];
        $nombre = is_string($e['nombre'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $e['nombre'])) : '';
        $grado = is_string($e['grado'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $e['grado'])) : '';
        if ($nombre === '' || mb_strlen($nombre) > 40) {
            $errores['nombre'] = 'Escribe el nombre del grupo (máximo 40 caracteres), por ejemplo "4° B".';
        } elseif ($this->grupos->existeNombre($docente->institucionId, $nombre, $id)) {
            $errores['nombre'] = 'Ya hay un grupo activo con ese nombre en la escuela.';
        }
        if ($grado === '' || mb_strlen($grado) > 20) {
            $errores['grado'] = 'Escribe el grado (máximo 20 caracteres), por ejemplo "4°".';
        }
        if ($errores !== []) {
            throw ApiException::validacion($errores);
        }
        return [$nombre, $grado];
    }

    private function codigoNuevo(): string
    {
        do {
            $codigo = '';
            for ($i = 0; $i < self::LARGO_CODIGO; $i++) {
                $codigo .= self::ALFABETO_CODIGO[random_int(0, strlen(self::ALFABETO_CODIGO) - 1)];
            }
        } while ($this->grupos->existeCodigo($codigo));
        return $codigo;
    }
}
