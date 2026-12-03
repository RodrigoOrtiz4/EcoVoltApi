<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\ApiException;
use App\Models\Usuario;
use App\Repositories\GrupoRepository;
use App\Repositories\ProgresoRepository;
use App\Support\Constantes;

/**
 * Avance de aprendizaje para la web (RF-029, RF-036, RF-037).
 *   - El Docente ve sus grupos; el Administrativo, todos los de la escuela.
 *   - Desempeño de un grupo = promedio entre su avance (% de lecciones terminadas) y la
 *     calificación promedio de la evaluación final de sus cursos (migración 010). Se marcan con "necesita apoyo" los grupos que quedan
 *     por debajo del promedio de los grupos mostrados (hasta 3, de menor a mayor).
 */
final class AvanceService
{
    public const GRUPOS_A_SENALAR = 3;

    public function __construct(
        private readonly ProgresoRepository $progreso,
        private readonly GrupoRepository $grupos
    ) {
    }

    /** GET /avance */
    public function resumen(Usuario $usuario): array
    {
        $docente = $usuario->tieneRol(Constantes::ROL_DOCENTE) ? $usuario->id : null;
        $grupos = [];
        foreach ($this->progreso->resumenGrupos($usuario->institucionId, $docente) as $g) {
            $alumnos = (int) $g['alumnos'];
            $posibles = $alumnos * (int) $g['sesiones_publicadas'];
            $avance = $posibles > 0 ? round((int) $g['sesiones_completadas'] / $posibles * 100, 1) : null;
            $inicial = $g['promedio_inicial'] !== null ? round((float) $g['promedio_inicial'], 1) : null;
            $final = $g['promedio_final'] !== null ? round((float) $g['promedio_final'], 1) : null;
            $grupos[] = [
                'id'                 => (int) $g['pkGrupo'],
                'nombre'             => $g['nombre'],
                'grado'              => $g['grado'],
                'docente'            => trim($g['docente_nombre'] . ' ' . $g['docente_apellido']),
                'alumnos'            => $alumnos,
                'puntosPromedio'     => $alumnos > 0 ? round((int) $g['puntos'] / $alumnos, 1) : null,
                'sesionesPublicadas' => (int) $g['sesiones_publicadas'],
                'avance'             => $avance,
                'promedioInicial'    => $inicial,
                'promedioFinal'      => $final,
                'mejora'             => $inicial !== null && $final !== null ? round($final - $inicial, 1) : null,
                'desempeno'          => $avance === null ? null : round(($avance + ($final ?? 0)) / 2, 1),
                'necesitaApoyo'      => false,
            ];
        }

        // Grupos con menor desempeño (RF-036): por debajo del promedio, los más bajos primero.
        $medibles = array_filter($grupos, static fn (array $g): bool => $g['desempeno'] !== null && $g['alumnos'] > 0);
        if (count($medibles) >= 2) {
            $promedio = array_sum(array_column($medibles, 'desempeno')) / count($medibles);
            uasort($medibles, static fn (array $a, array $b): int => $a['desempeno'] <=> $b['desempeno']);
            foreach (array_slice($medibles, 0, self::GRUPOS_A_SENALAR, true) as $i => $g) {
                if ($g['desempeno'] < $promedio) {
                    $grupos[$i]['necesitaApoyo'] = true;
                }
            }
        }

        $conAlumnos = array_filter($grupos, static fn (array $g): bool => $g['alumnos'] > 0);
        $promedioDe = static function (string $campo) use ($conAlumnos): ?float {
            $valores = array_filter(array_column($conAlumnos, $campo), static fn ($v): bool => $v !== null);
            return $valores === [] ? null : round(array_sum($valores) / count($valores), 1);
        };
        return [
            'grupos'  => $grupos,
            'escuela' => [
                'alumnos'         => array_sum(array_column($grupos, 'alumnos')),
                'avance'          => $promedioDe('avance'),
                'promedioInicial' => $promedioDe('promedioInicial'),
                'promedioFinal'   => $promedioDe('promedioFinal'),
            ],
        ];
    }

    /** GET /avance/grupos/{id}: posiciones, avance por alumno y resultados por curso. */
    public function grupo(Usuario $usuario, int $grupoId): array
    {
        $grupo = $this->grupos->porId($grupoId, $usuario->institucionId);
        if ($grupo === null || ($usuario->tieneRol(Constantes::ROL_DOCENTE) && (int) $grupo['fkDocente'] !== $usuario->id)) {
            throw ApiException::noEncontrado('No encontramos ese grupo.');
        }
        $publicadas = $this->progreso->sesionesPublicadas($grupoId);
        $redondear = static fn ($v): ?float => $v === null ? null : round((float) $v, 1);

        // Cursos que terminó cada alumno (contestó su evaluación final).
        $terminados = [];
        foreach ($this->progreso->cursosPorAlumno($grupoId) as $c) {
            if ((bool) $c['terminado']) {
                $terminados[(int) $c['fkAlumno']][] = $c['titulo'];
            }
        }

        $alumnos = array_map(static fn (array $a): array => [
            'id'              => (int) $a['pkUsuario'],
            'nombre'          => trim($a['nombre'] . ' ' . $a['apellido']),
            'correo'   => $a['correo'],
            'puntos'          => (int) $a['puntos'],
            'sesiones'        => (int) $a['sesiones'],
            'avance'          => $publicadas > 0 ? round((int) $a['sesiones'] / $publicadas * 100, 1) : null,
            'cursos'          => count($terminados[(int) $a['pkUsuario']] ?? []),
            'cursosTerminados' => $terminados[(int) $a['pkUsuario']] ?? [],
            'retos'           => (int) $a['retos'],
            'promedioInicial' => $redondear($a['promedio_inicial']),
            'promedioFinal'   => $redondear($a['promedio_final']),
        ], $this->progreso->avanceAlumnos($grupoId));

        $cursos = array_map(static fn (array $c): array => [
            'id'              => (int) $c['pkCurso'],
            'titulo'          => $c['titulo'],
            'lecciones'       => (int) $c['lecciones'],
            'promedioInicial' => $redondear($c['promedio_inicial']),
            'promedioFinal'   => $redondear($c['promedio_final']),
            'terminaron'      => (int) $c['terminaron'],
        ], $this->progreso->resultadosPorCurso($grupoId));

        // Posiciones con lugares compartidos en empate.
        usort($alumnos, static fn (array $a, array $b): int => [$b['puntos'], $a['nombre']] <=> [$a['puntos'], $b['nombre']]);
        $lugar = 0;
        $anterior = null;
        foreach ($alumnos as $i => &$a) {
            if ($a['puntos'] !== $anterior) {
                $lugar = $i + 1;
                $anterior = $a['puntos'];
            }
            $a['lugar'] = $lugar;
        }
        unset($a);

        return [
            'grupo'              => GrupoService::aArreglo($grupo),
            'sesionesPublicadas' => $publicadas,
            'cursosPublicados'   => count($cursos),
            'alumnos'            => $alumnos,
            'cursos'             => $cursos,
        ];
    }
}
