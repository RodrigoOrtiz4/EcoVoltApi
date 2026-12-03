<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\BaseDatos;
use App\Support\Fecha;
use PDO;

final class PdoProgresoRepository implements ProgresoRepository
{
    /** Calificación de un momento de la evaluación del curso c para el alumno de la columna dada. */
    private const CALIFICACION =
        "(SELECT i.calificacion FROM intentos_cuestionario i JOIN cuestionarios q ON q.pkCuestionario = i.fkCuestionario
           WHERE q.fkCurso = c.pkCurso AND q.tipo = 'evaluacion' AND i.fkAlumno = %s AND i.momento = '%s')";

    private readonly PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? BaseDatos::conexion();
    }

    public function cursosDeGrupo(int $grupoId, int $alumnoId): array
    {
        return $this->todos(
            "SELECT c.pkCurso, c.titulo, c.descripcion,
                    (SELECT COUNT(*) FROM sesiones s WHERE s.fkCurso = c.pkCurso) AS total_sesiones,
                    (SELECT COUNT(*) FROM sesiones s JOIN avance_sesion a ON a.fkSesion = s.pkSesion
                      WHERE s.fkCurso = c.pkCurso AND a.fkAlumno = :alumno AND a.estado = 'completada') AS completadas,
                    (SELECT q.pkCuestionario FROM cuestionarios q WHERE q.fkCurso = c.pkCurso AND q.tipo = 'evaluacion') AS evaluacion,
                    (SELECT COUNT(*) FROM preguntas p JOIN cuestionarios q ON q.pkCuestionario = p.fkCuestionario
                      WHERE q.fkCurso = c.pkCurso AND q.tipo = 'evaluacion') AS preguntas,
                    " . sprintf(self::CALIFICACION, ':alumno2', 'inicial') . " AS calificacion_inicial,
                    " . sprintf(self::CALIFICACION, ':alumno3', 'final') . " AS calificacion_final
               FROM curso_grupo cg JOIN cursos c ON c.pkCurso = cg.fkCurso
              WHERE cg.fkGrupo = :grupo AND c.estado = 'publicado'
           ORDER BY cg.publicado_en DESC, c.pkCurso DESC",
            ['alumno' => $alumnoId, 'alumno2' => $alumnoId, 'alumno3' => $alumnoId, 'grupo' => $grupoId]
        );
    }

    public function sesionEnGrupo(int $sesionId, int $grupoId): ?array
    {
        return $this->uno(
            "SELECT s.*, c.titulo AS curso_titulo FROM sesiones s
               JOIN cursos c ON c.pkCurso = s.fkCurso
               JOIN curso_grupo cg ON cg.fkCurso = c.pkCurso
              WHERE s.pkSesion = ? AND cg.fkGrupo = ? AND c.estado = 'publicado'",
            [$sesionId, $grupoId]
        );
    }

    public function sesionesDeCurso(int $cursoId, int $alumnoId): array
    {
        return $this->todos(
            "SELECT s.pkSesion, s.numero, s.titulo, s.resumen, s.bloques,
                    COALESCE(a.estado, 'no_iniciada') AS estado, a.completada_en
               FROM sesiones s LEFT JOIN avance_sesion a ON a.fkSesion = s.pkSesion AND a.fkAlumno = ?
              WHERE s.fkCurso = ? ORDER BY s.numero",
            [$alumnoId, $cursoId]
        );
    }

    public function marcarSesion(int $alumnoId, int $sesionId, string $estado): void
    {
        $completada = $estado === 'completada' ? Fecha::ahoraBd() : null;
        $this->pdo->prepare(
            'INSERT INTO avance_sesion (fkAlumno, fkSesion, estado, completada_en) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE estado = VALUES(estado), completada_en = COALESCE(completada_en, VALUES(completada_en))'
        )->execute([$alumnoId, $sesionId, $estado, $completada]);
    }

    public function guardarIntento(int $alumnoId, int $cuestionarioId, string $momento, array $respuestas, float $calificacion): bool
    {
        $ahora = Fecha::ahoraBd();
        $consulta = $this->pdo->prepare(
            'INSERT IGNORE INTO intentos_cuestionario (fkAlumno, fkCuestionario, momento, respuestas, calificacion, terminado, iniciado_en, terminado_en)
             VALUES (?, ?, ?, ?, ?, TRUE, ?, ?)'
        );
        $consulta->execute([$alumnoId, $cuestionarioId, $momento, json_encode($respuestas), $calificacion, $ahora, $ahora]);
        return $consulta->rowCount() > 0;
    }

    public function otorgarPuntos(int $alumnoId, string $origen, int $idOrigen, int $puntos): bool
    {
        $consulta = $this->pdo->prepare('INSERT IGNORE INTO puntos_impacto (fkAlumno, origen, id_origen, puntos, fecha) VALUES (?, ?, ?, ?, ?)');
        $consulta->execute([$alumnoId, $origen, $idOrigen, $puntos, Fecha::ahoraBd()]);
        return $consulta->rowCount() > 0;
    }

    public function puntosDe(int $alumnoId): int
    {
        return (int) $this->valor('SELECT COALESCE(SUM(puntos), 0) FROM puntos_impacto WHERE fkAlumno = ?', [$alumnoId]);
    }

    public function posiciones(int $grupoId): array
    {
        return $this->todos(
            "SELECT u.pkUsuario, u.nombre, u.apellido,
                    COALESCE((SELECT SUM(p.puntos) FROM puntos_impacto p WHERE p.fkAlumno = u.pkUsuario), 0) AS puntos
               FROM alumno_grupo ag JOIN usuarios u ON u.pkUsuario = ag.fkAlumno
              WHERE ag.fkGrupo = ? AND ag.hasta IS NULL AND u.estado = 'ACTIVO'
           ORDER BY puntos DESC, u.nombre, u.apellido",
            [$grupoId]
        );
    }

    public function resumenGrupos(int $institucionId, ?int $docenteId): array
    {
        // Promedio de un momento de la evaluación entre los alumnos vigentes del grupo, en los cursos publicados en él.
        $promedio = static fn (string $momento): string =>
            "(SELECT AVG(i.calificacion) FROM intentos_cuestionario i JOIN cuestionarios q ON q.pkCuestionario = i.fkCuestionario AND q.tipo = 'evaluacion'
                JOIN curso_grupo cg ON cg.fkCurso = q.fkCurso AND cg.fkGrupo = g.pkGrupo
                JOIN alumno_grupo x ON x.fkAlumno = i.fkAlumno AND x.fkGrupo = g.pkGrupo AND x.hasta IS NULL
               WHERE i.momento = '{$momento}')";
        [$inicial, $final] = [$promedio('inicial'), $promedio('final')];
        $sql = "SELECT g.pkGrupo, g.nombre, g.grado, g.fkDocente, d.nombre AS docente_nombre, d.apellido AS docente_apellido,
                       COUNT(DISTINCT u.pkUsuario) AS alumnos,
                       COALESCE(SUM((SELECT COALESCE(SUM(p.puntos), 0) FROM puntos_impacto p WHERE p.fkAlumno = u.pkUsuario)), 0) AS puntos,
                       COALESCE(SUM((SELECT COUNT(*) FROM avance_sesion a
                                       JOIN sesiones s ON s.pkSesion = a.fkSesion
                                       JOIN curso_grupo cg ON cg.fkCurso = s.fkCurso AND cg.fkGrupo = g.pkGrupo
                                      WHERE a.fkAlumno = u.pkUsuario AND a.estado = 'completada')), 0) AS sesiones_completadas,
                       {$inicial} AS promedio_inicial,
                       {$final} AS promedio_final,
                       (SELECT COUNT(*) FROM curso_grupo cg JOIN cursos c ON c.pkCurso = cg.fkCurso JOIN sesiones s ON s.fkCurso = c.pkCurso
                         WHERE cg.fkGrupo = g.pkGrupo AND c.estado = 'publicado') AS sesiones_publicadas
                  FROM grupos g
                  JOIN usuarios d ON d.pkUsuario = g.fkDocente
             LEFT JOIN alumno_grupo ag ON ag.fkGrupo = g.pkGrupo AND ag.hasta IS NULL
             LEFT JOIN usuarios u ON u.pkUsuario = ag.fkAlumno AND u.estado = 'ACTIVO'
                 WHERE g.fkInstitucion = ? AND g.activo = TRUE";
        $parametros = [$institucionId];
        if ($docenteId !== null) {
            $sql .= ' AND g.fkDocente = ?';
            $parametros[] = $docenteId;
        }
        return $this->todos($sql . ' GROUP BY g.pkGrupo ORDER BY g.grado, g.nombre', $parametros);
    }

    public function avanceAlumnos(int $grupoId): array
    {
        $promedio = static fn (string $momento): string =>
            "(SELECT AVG(i.calificacion) FROM intentos_cuestionario i JOIN cuestionarios q ON q.pkCuestionario = i.fkCuestionario AND q.tipo = 'evaluacion'
                JOIN curso_grupo cg ON cg.fkCurso = q.fkCurso AND cg.fkGrupo = ag.fkGrupo
               WHERE i.fkAlumno = u.pkUsuario AND i.momento = '{$momento}')";
        [$inicial, $final] = [$promedio('inicial'), $promedio('final')];
        return $this->todos(
            "SELECT u.pkUsuario, u.nombre, u.apellido, u.correo,
                    COALESCE((SELECT SUM(p.puntos) FROM puntos_impacto p WHERE p.fkAlumno = u.pkUsuario), 0) AS puntos,
                    (SELECT COUNT(*) FROM avance_sesion a JOIN sesiones s ON s.pkSesion = a.fkSesion
                       JOIN curso_grupo cg ON cg.fkCurso = s.fkCurso AND cg.fkGrupo = ag.fkGrupo
                      WHERE a.fkAlumno = u.pkUsuario AND a.estado = 'completada') AS sesiones,
                    (SELECT COUNT(*) FROM envios_reto r WHERE r.fkAlumno = u.pkUsuario AND r.estado = 'validado') AS retos,
                    {$inicial} AS promedio_inicial,
                    {$final} AS promedio_final
               FROM alumno_grupo ag JOIN usuarios u ON u.pkUsuario = ag.fkAlumno
              WHERE ag.fkGrupo = ? AND ag.hasta IS NULL AND u.estado = 'ACTIVO'
           ORDER BY u.nombre, u.apellido",
            [$grupoId]
        );
    }

    public function resultadosPorCurso(int $grupoId): array
    {
        $promedio = static fn (string $momento): string =>
            "(SELECT AVG(i.calificacion) FROM intentos_cuestionario i JOIN cuestionarios q ON q.pkCuestionario = i.fkCuestionario
                JOIN alumno_grupo x ON x.fkAlumno = i.fkAlumno AND x.fkGrupo = cg.fkGrupo AND x.hasta IS NULL
               WHERE q.fkCurso = c.pkCurso AND q.tipo = 'evaluacion' AND i.momento = '{$momento}')";
        [$inicial, $final] = [$promedio('inicial'), $promedio('final')];
        return $this->todos(
            "SELECT c.pkCurso, c.titulo,
                    (SELECT COUNT(*) FROM sesiones s WHERE s.fkCurso = c.pkCurso) AS lecciones,
                    {$inicial} AS promedio_inicial,
                    {$final} AS promedio_final,
                    (SELECT COUNT(*) FROM intentos_cuestionario i JOIN cuestionarios q ON q.pkCuestionario = i.fkCuestionario
                       JOIN alumno_grupo x ON x.fkAlumno = i.fkAlumno AND x.fkGrupo = cg.fkGrupo AND x.hasta IS NULL
                      WHERE q.fkCurso = c.pkCurso AND q.tipo = 'evaluacion' AND i.momento = 'final') AS terminaron
               FROM curso_grupo cg JOIN cursos c ON c.pkCurso = cg.fkCurso
              WHERE cg.fkGrupo = ? AND c.estado = 'publicado'
           ORDER BY cg.publicado_en, c.pkCurso",
            [$grupoId]
        );
    }

    public function cursosPorAlumno(int $grupoId): array
    {
        return $this->todos(
            "SELECT ag.fkAlumno, c.pkCurso, c.titulo,
                    EXISTS (SELECT 1 FROM intentos_cuestionario i JOIN cuestionarios q ON q.pkCuestionario = i.fkCuestionario
                             WHERE q.fkCurso = c.pkCurso AND q.tipo = 'evaluacion' AND i.fkAlumno = ag.fkAlumno AND i.momento = 'final') AS terminado
               FROM alumno_grupo ag
               JOIN curso_grupo cg ON cg.fkGrupo = ag.fkGrupo
               JOIN cursos c ON c.pkCurso = cg.fkCurso AND c.estado = 'publicado'
              WHERE ag.fkGrupo = ? AND ag.hasta IS NULL
           ORDER BY cg.publicado_en, c.pkCurso",
            [$grupoId]
        );
    }

    public function sesionesPublicadas(int $grupoId): int
    {
        return (int) $this->valor(
            "SELECT COUNT(*) FROM curso_grupo cg JOIN cursos c ON c.pkCurso = cg.fkCurso JOIN sesiones s ON s.fkCurso = c.pkCurso
              WHERE cg.fkGrupo = ? AND c.estado = 'publicado'",
            [$grupoId]
        );
    }

    // ------------------------------------------------------------ utilidades

    /** @param array<int|string, mixed> $parametros */
    private function todos(string $sql, array $parametros): array
    {
        $consulta = $this->pdo->prepare($sql);
        $consulta->execute($parametros);
        return $consulta->fetchAll();
    }

    /** @param list<mixed> $parametros */
    private function uno(string $sql, array $parametros): ?array
    {
        $consulta = $this->pdo->prepare($sql);
        $consulta->execute($parametros);
        $fila = $consulta->fetch();
        return $fila === false ? null : $fila;
    }

    /** @param list<mixed> $parametros */
    private function valor(string $sql, array $parametros): mixed
    {
        $consulta = $this->pdo->prepare($sql);
        $consulta->execute($parametros);
        return $consulta->fetchColumn();
    }
}
