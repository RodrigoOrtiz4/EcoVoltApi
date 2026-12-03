<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\BaseDatos;
use App\Support\Fecha;
use PDO;

final class PdoCursoRepository implements CursoRepository
{
    private const SELECT =
        "SELECT c.*, d.nombre AS docente_nombre, d.apellido AS docente_apellido,
                (SELECT COUNT(*) FROM sesiones s WHERE s.fkCurso = c.pkCurso) AS total_sesiones,
                (SELECT GROUP_CONCAT(g.nombre ORDER BY g.grado, g.nombre SEPARATOR ', ')
                   FROM curso_grupo cg JOIN grupos g ON g.pkGrupo = cg.fkGrupo WHERE cg.fkCurso = c.pkCurso) AS grupos_nombres
           FROM cursos c JOIN usuarios d ON d.pkUsuario = c.fkDocente";

    private readonly PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? BaseDatos::conexion();
    }

    public function listar(int $institucionId, ?int $docenteId): array
    {
        $sql = self::SELECT . ' WHERE c.fkInstitucion = ?';
        $parametros = [$institucionId];
        if ($docenteId !== null) {
            $sql .= ' AND c.fkDocente = ?';
            $parametros[] = $docenteId;
        }
        $consulta = $this->pdo->prepare($sql . " ORDER BY c.estado = 'guardado' DESC, c.pkCurso DESC");
        $consulta->execute($parametros);
        return $consulta->fetchAll();
    }

    public function porId(int $id, int $institucionId): ?array
    {
        return $this->uno(self::SELECT . ' WHERE c.pkCurso = ? AND c.fkInstitucion = ?', [$id, $institucionId]);
    }

    public function crear(int $institucionId, int $docenteId, string $titulo, ?string $descripcion): int
    {
        $this->pdo->prepare("INSERT INTO cursos (fkInstitucion, fkDocente, titulo, descripcion, estado) VALUES (?, ?, ?, ?, 'guardado')")
            ->execute([$institucionId, $docenteId, $titulo, $descripcion]);
        $id = (int) $this->pdo->lastInsertId();
        $this->evaluacionId($id);
        return $id;
    }

    public function actualizar(int $id, string $titulo, ?string $descripcion): void
    {
        $this->pdo->prepare('UPDATE cursos SET titulo = ?, descripcion = ? WHERE pkCurso = ?')->execute([$titulo, $descripcion, $id]);
    }

    public function eliminar(int $id): void
    {
        // Lecciones, evaluación, preguntas de repaso, opciones y asignaciones se borran en cascada.
        $this->pdo->prepare('DELETE FROM cursos WHERE pkCurso = ?')->execute([$id]);
    }

    public function cambiarEstado(int $id, string $estado): void
    {
        $this->pdo->prepare('UPDATE cursos SET estado = ? WHERE pkCurso = ?')->execute([$estado, $id]);
    }

    public function evaluacionId(int $cursoId): int
    {
        $id = $this->valor("SELECT pkCuestionario FROM cuestionarios WHERE fkCurso = ? AND tipo = 'evaluacion'", [$cursoId]);
        if ($id !== false) {
            return (int) $id;
        }
        $this->pdo->prepare("INSERT INTO cuestionarios (fkCurso, fkSesion, tipo) VALUES (?, NULL, 'evaluacion')")->execute([$cursoId]);
        return (int) $this->pdo->lastInsertId();
    }

    public function sesiones(int $cursoId): array
    {
        $consulta = $this->pdo->prepare(
            "SELECT s.*,
                    EXISTS (SELECT 1 FROM preguntas p JOIN cuestionarios q ON q.pkCuestionario = p.fkCuestionario
                             WHERE q.fkSesion = s.pkSesion AND q.tipo = 'repaso') AS tiene_repaso
               FROM sesiones s WHERE s.fkCurso = ? ORDER BY s.numero"
        );
        $consulta->execute([$cursoId]);
        return $consulta->fetchAll();
    }

    public function sesion(int $id): ?array
    {
        return $this->uno('SELECT * FROM sesiones WHERE pkSesion = ?', [$id]);
    }

    public function crearSesion(int $cursoId, array $datos): int
    {
        $numero = (int) $this->valor('SELECT COALESCE(MAX(numero), 0) + 1 FROM sesiones WHERE fkCurso = ?', [$cursoId]);
        $this->pdo->prepare('INSERT INTO sesiones (fkCurso, numero, titulo, resumen, bloques) VALUES (?, ?, ?, ?, ?)')
            ->execute([$cursoId, $numero, $datos['titulo'], $datos['resumen'], self::json($datos['bloques'] ?? [])]);
        return (int) $this->pdo->lastInsertId();
    }

    public function actualizarSesion(int $id, array $datos): void
    {
        $this->pdo->prepare('UPDATE sesiones SET titulo = ?, resumen = ?, bloques = ? WHERE pkSesion = ?')
            ->execute([$datos['titulo'], $datos['resumen'], self::json($datos['bloques']), $id]);
    }

    public function eliminarSesion(int $id, int $cursoId): void
    {
        $this->pdo->prepare('DELETE FROM sesiones WHERE pkSesion = ?')->execute([$id]);
        // Vuelve a numerar 1, 2, 3... (en dos pasos para no chocar con la llave única curso+número).
        $this->pdo->prepare('UPDATE sesiones SET numero = numero + 1000 WHERE fkCurso = ?')->execute([$cursoId]);
        $this->pdo->exec('SET @n := 0');
        $this->pdo->prepare('UPDATE sesiones SET numero = (@n := @n + 1) WHERE fkCurso = ? ORDER BY numero')->execute([$cursoId]);
    }

    public function moverSesion(int $id, int $cursoId, int $direccion): void
    {
        $actual = (int) $this->valor('SELECT numero FROM sesiones WHERE pkSesion = ?', [$id]);
        $vecina = $this->valor('SELECT pkSesion FROM sesiones WHERE fkCurso = ? AND numero = ?', [$cursoId, $actual + $direccion]);
        if ($vecina === false) {
            return;
        }
        $this->pdo->prepare('UPDATE sesiones SET numero = 0 WHERE pkSesion = ?')->execute([$id]);
        $this->pdo->prepare('UPDATE sesiones SET numero = ? WHERE pkSesion = ?')->execute([$actual, (int) $vecina]);
        $this->pdo->prepare('UPDATE sesiones SET numero = ? WHERE pkSesion = ?')->execute([$actual + $direccion, $id]);
    }

    public function repasoId(int $sesionId, bool $crear = false): ?int
    {
        $id = $this->valor("SELECT pkCuestionario FROM cuestionarios WHERE fkSesion = ? AND tipo = 'repaso'", [$sesionId]);
        if ($id !== false) {
            return (int) $id;
        }
        if (!$crear) {
            return null;
        }
        $this->pdo->prepare("INSERT INTO cuestionarios (fkCurso, fkSesion, tipo) VALUES (NULL, ?, 'repaso')")->execute([$sesionId]);
        return (int) $this->pdo->lastInsertId();
    }

    public function eliminarRepaso(int $sesionId): void
    {
        // Sus preguntas y opciones se borran en cascada.
        $this->pdo->prepare("DELETE FROM cuestionarios WHERE fkSesion = ? AND tipo = 'repaso'")->execute([$sesionId]);
    }

    public function preguntas(int $cuestionarioId): array
    {
        $consulta = $this->pdo->prepare('SELECT * FROM preguntas WHERE fkCuestionario = ? ORDER BY orden, pkPregunta');
        $consulta->execute([$cuestionarioId]);
        $preguntas = $consulta->fetchAll();
        if ($preguntas === []) {
            return [];
        }
        $ids = array_column($preguntas, 'pkPregunta');
        $marcas = implode(',', array_fill(0, count($ids), '?'));
        $opciones = $this->pdo->prepare("SELECT * FROM opciones_pregunta WHERE fkPregunta IN ({$marcas}) ORDER BY pkOpcionPregunta");
        $opciones->execute($ids);
        $porPregunta = [];
        foreach ($opciones->fetchAll() as $o) {
            $porPregunta[(int) $o['fkPregunta']][] = $o;
        }
        foreach ($preguntas as &$p) {
            $p['opciones'] = $porPregunta[(int) $p['pkPregunta']] ?? [];
        }
        return $preguntas;
    }

    public function pregunta(int $id): ?array
    {
        return $this->uno(
            'SELECT p.*, q.tipo AS cuestionario_tipo, q.fkSesion, COALESCE(q.fkCurso, s.fkCurso) AS fkCurso
               FROM preguntas p JOIN cuestionarios q ON q.pkCuestionario = p.fkCuestionario LEFT JOIN sesiones s ON s.pkSesion = q.fkSesion
              WHERE p.pkPregunta = ?',
            [$id]
        );
    }

    public function crearPregunta(int $cuestionarioId, string $enunciado, string $tipo, array $opciones): int
    {
        $orden = (int) $this->valor('SELECT COALESCE(MAX(orden), 0) + 1 FROM preguntas WHERE fkCuestionario = ?', [$cuestionarioId]);
        $this->pdo->prepare('INSERT INTO preguntas (fkCuestionario, enunciado, tipo, orden) VALUES (?, ?, ?, ?)')
            ->execute([$cuestionarioId, $enunciado, $tipo, $orden]);
        $id = (int) $this->pdo->lastInsertId();
        $this->guardarOpciones($id, $opciones);
        return $id;
    }

    public function actualizarPregunta(int $id, string $enunciado, string $tipo, array $opciones): void
    {
        $this->pdo->prepare('UPDATE preguntas SET enunciado = ?, tipo = ? WHERE pkPregunta = ?')->execute([$enunciado, $tipo, $id]);
        $this->pdo->prepare('DELETE FROM opciones_pregunta WHERE fkPregunta = ?')->execute([$id]);
        $this->guardarOpciones($id, $opciones);
    }

    public function eliminarPregunta(int $id): void
    {
        $cuestionario = $this->valor('SELECT fkCuestionario FROM preguntas WHERE pkPregunta = ?', [$id]);
        $this->pdo->prepare('DELETE FROM preguntas WHERE pkPregunta = ?')->execute([$id]);
        if ($cuestionario !== false) {
            $this->pdo->exec('SET @n := 0');
            $this->pdo->prepare('UPDATE preguntas SET orden = (@n := @n + 1) WHERE fkCuestionario = ? ORDER BY orden, pkPregunta')
                ->execute([(int) $cuestionario]);
        }
    }

    public function grupos(int $cursoId): array
    {
        $consulta = $this->pdo->prepare(
            'SELECT g.pkGrupo, g.nombre FROM curso_grupo cg JOIN grupos g ON g.pkGrupo = cg.fkGrupo WHERE cg.fkCurso = ? ORDER BY g.grado, g.nombre'
        );
        $consulta->execute([$cursoId]);
        return $consulta->fetchAll();
    }

    public function asignarGrupos(int $cursoId, array $grupoIds): void
    {
        $actuales = array_map('intval', array_column($this->grupos($cursoId), 'pkGrupo'));
        $quitar = array_diff($actuales, $grupoIds);
        $agregar = array_diff($grupoIds, $actuales);
        $borrar = $this->pdo->prepare('DELETE FROM curso_grupo WHERE fkCurso = ? AND fkGrupo = ?');
        foreach ($quitar as $g) {
            $borrar->execute([$cursoId, $g]);
        }
        $insertar = $this->pdo->prepare('INSERT INTO curso_grupo (fkCurso, fkGrupo, publicado_en) VALUES (?, ?, ?)');
        foreach ($agregar as $g) {
            $insertar->execute([$cursoId, $g, Fecha::ahoraBd()]);
        }
    }

    public function tieneProgreso(int $cursoId): bool
    {
        return $this->valor(
            "SELECT 1 FROM cuestionarios q JOIN intentos_cuestionario i ON i.fkCuestionario = q.pkCuestionario
              WHERE q.fkCurso = :curso AND q.tipo = 'evaluacion'
             UNION ALL
             SELECT 1 FROM sesiones s JOIN avance_sesion a ON a.fkSesion = s.pkSesion WHERE s.fkCurso = :curso2
              LIMIT 1",
            ['curso' => $cursoId, 'curso2' => $cursoId]
        ) !== false;
    }

    public function avanceAlumnos(int $cursoId, int $grupoId): array
    {
        $consulta = $this->pdo->prepare(
            "SELECT u.pkUsuario, u.nombre, u.apellido, u.correo,
                    (SELECT COUNT(*) FROM avance_sesion a JOIN sesiones s ON s.pkSesion = a.fkSesion
                      WHERE s.fkCurso = :curso AND a.fkAlumno = u.pkUsuario AND a.estado = 'completada') AS lecciones,
                    ini.calificacion AS calificacion_inicial, ini.terminado_en AS inicial_en,
                    fin.calificacion AS calificacion_final, fin.terminado_en AS final_en
               FROM alumno_grupo ag JOIN usuarios u ON u.pkUsuario = ag.fkAlumno
          LEFT JOIN intentos_cuestionario ini ON ini.fkAlumno = u.pkUsuario AND ini.fkCuestionario = :evaluacion AND ini.momento = 'inicial'
          LEFT JOIN intentos_cuestionario fin ON fin.fkAlumno = u.pkUsuario AND fin.fkCuestionario = :evaluacion2 AND fin.momento = 'final'
              WHERE ag.fkGrupo = :grupo AND ag.hasta IS NULL AND u.estado = 'ACTIVO'
           ORDER BY u.nombre, u.apellido"
        );
        $evaluacion = $this->evaluacionId($cursoId);
        $consulta->execute(['curso' => $cursoId, 'evaluacion' => $evaluacion, 'evaluacion2' => $evaluacion, 'grupo' => $grupoId]);
        return $consulta->fetchAll();
    }

    // ------------------------------------------------------------ utilidades

    private static function json(array $valor): string
    {
        return json_encode($valor, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** @param list<array{texto: string, correcta: bool}> $opciones */
    private function guardarOpciones(int $preguntaId, array $opciones): void
    {
        $insertar = $this->pdo->prepare('INSERT INTO opciones_pregunta (fkPregunta, texto, es_correcta) VALUES (?, ?, ?)');
        foreach ($opciones as $o) {
            $insertar->execute([$preguntaId, $o['texto'], $o['correcta'] ? 1 : 0]);
        }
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
