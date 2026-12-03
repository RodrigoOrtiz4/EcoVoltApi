<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\BaseDatos;
use App\Support\Fecha;
use PDO;

final class PdoRetoRepository implements RetoRepository
{
    private const SELECT =
        "SELECT r.*,
                (SELECT GROUP_CONCAT(g.nombre ORDER BY g.grado, g.nombre SEPARATOR ', ')
                   FROM reto_grupo rg JOIN grupos g ON g.pkGrupo = rg.fkGrupo WHERE rg.fkReto = r.pkRetoAhorro) AS grupos_nombres,
                (SELECT COUNT(*) FROM envios_reto e WHERE e.fkReto = r.pkRetoAhorro AND e.estado = 'por_validar') AS por_validar,
                (SELECT COUNT(*) FROM envios_reto e WHERE e.fkReto = r.pkRetoAhorro AND e.estado = 'validado') AS validados,
                (SELECT COUNT(*) FROM envios_reto e WHERE e.fkReto = r.pkRetoAhorro AND e.estado = 'rechazado') AS rechazados
           FROM retos_ahorro r";

    /** Envío con su reto, alumno y grupo. */
    private const SELECT_ENVIO =
        "SELECT e.*, r.titulo AS reto_titulo, r.tipo AS reto_tipo, r.puntos AS reto_puntos, r.fkDocente, r.fkInstitucion,
                u.nombre AS alumno_nombre, u.apellido AS alumno_apellido, u.correo AS alumno_correo, g.nombre AS grupo_nombre
           FROM envios_reto e
           JOIN retos_ahorro r ON r.pkRetoAhorro = e.fkReto
           JOIN usuarios u ON u.pkUsuario = e.fkAlumno
      LEFT JOIN grupos g ON g.pkGrupo = e.fkGrupo";

    /** Reto publicado en el grupo vigente del alumno, con su envío (si existe). */
    private const SELECT_ALUMNO =
        "SELECT r.*, ag.fkGrupo, e.pkEnvioReto, e.estado AS envio_estado, e.foto_url AS envio_foto, e.motivo, e.comentario, e.enviado_en, e.revisado_en,
                d.nombre AS docente_nombre, d.apellido AS docente_apellido
           FROM alumno_grupo ag
           JOIN reto_grupo rg ON rg.fkGrupo = ag.fkGrupo
           JOIN retos_ahorro r ON r.pkRetoAhorro = rg.fkReto AND r.estado = 'publicado' AND r.activo = TRUE
      LEFT JOIN usuarios d ON d.pkUsuario = r.fkDocente
      LEFT JOIN envios_reto e ON e.fkReto = r.pkRetoAhorro AND e.fkAlumno = ag.fkAlumno
          WHERE ag.fkAlumno = ? AND ag.hasta IS NULL";

    private readonly PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? BaseDatos::conexion();
    }

    // ------------------------------------------------------------------ retos

    public function delDocente(int $institucionId, int $docenteId): array
    {
        return $this->todos(
            self::SELECT . " WHERE r.fkInstitucion = ? AND r.fkDocente = ? ORDER BY r.estado = 'guardado' DESC, r.pkRetoAhorro DESC",
            [$institucionId, $docenteId]
        );
    }

    public function porId(int $id, int $institucionId): ?array
    {
        return $this->uno(self::SELECT . ' WHERE r.pkRetoAhorro = ? AND r.fkInstitucion = ?', [$id, $institucionId]);
    }

    public function crear(int $institucionId, int $docenteId, array $datos): int
    {
        $this->pdo->prepare(
            "INSERT INTO retos_ahorro (fkInstitucion, fkDocente, titulo, descripcion, tipo, puntos, estado, fecha_limite, activo, creado_en)
             VALUES (?, ?, ?, ?, ?, ?, 'guardado', ?, TRUE, ?)"
        )->execute([$institucionId, $docenteId, $datos['titulo'], $datos['descripcion'], $datos['tipo'], $datos['puntos'], $datos['fechaLimite'], Fecha::ahoraBd()]);
        return (int) $this->pdo->lastInsertId();
    }

    public function actualizar(int $id, array $datos): void
    {
        $this->pdo->prepare('UPDATE retos_ahorro SET titulo = ?, descripcion = ?, tipo = ?, puntos = ?, fecha_limite = ? WHERE pkRetoAhorro = ?')
            ->execute([$datos['titulo'], $datos['descripcion'], $datos['tipo'], $datos['puntos'], $datos['fechaLimite'], $id]);
    }

    public function cambiarFechaLimite(int $id, ?string $fecha): void
    {
        $this->pdo->prepare('UPDATE retos_ahorro SET fecha_limite = ? WHERE pkRetoAhorro = ?')->execute([$fecha, $id]);
    }

    public function eliminar(int $id): void
    {
        $this->pdo->prepare('DELETE FROM retos_ahorro WHERE pkRetoAhorro = ?')->execute([$id]);
    }

    public function cambiarEstado(int $id, string $estado): void
    {
        $this->pdo->prepare('UPDATE retos_ahorro SET estado = ? WHERE pkRetoAhorro = ?')->execute([$estado, $id]);
    }

    public function grupos(int $retoId): array
    {
        return $this->todos(
            'SELECT g.pkGrupo, g.nombre FROM reto_grupo rg JOIN grupos g ON g.pkGrupo = rg.fkGrupo WHERE rg.fkReto = ? ORDER BY g.grado, g.nombre',
            [$retoId]
        );
    }

    public function asignarGrupos(int $retoId, array $grupoIds): void
    {
        $actuales = array_map('intval', array_column($this->grupos($retoId), 'pkGrupo'));
        $borrar = $this->pdo->prepare('DELETE FROM reto_grupo WHERE fkReto = ? AND fkGrupo = ?');
        foreach (array_diff($actuales, $grupoIds) as $g) {
            $borrar->execute([$retoId, $g]);
        }
        $insertar = $this->pdo->prepare('INSERT INTO reto_grupo (fkReto, fkGrupo, publicado_en) VALUES (?, ?, ?)');
        foreach (array_diff($grupoIds, $actuales) as $g) {
            $insertar->execute([$retoId, $g, Fecha::ahoraBd()]);
        }
    }

    public function tieneEnvios(int $retoId): bool
    {
        return $this->valor('SELECT 1 FROM envios_reto WHERE fkReto = ? LIMIT 1', [$retoId]) !== false;
    }

    // ------------------------------------------------------------------ envíos

    public function envios(int $docenteId, array $filtros): array
    {
        $sql = self::SELECT_ENVIO . ' WHERE r.fkDocente = ?';
        $parametros = [$docenteId];
        if (!empty($filtros['estado'])) {
            $sql .= ' AND e.estado = ?';
            $parametros[] = $filtros['estado'];
        }
        if (!empty($filtros['grupo'])) {
            $sql .= ' AND e.fkGrupo = ?';
            $parametros[] = (int) $filtros['grupo'];
        }
        if (!empty($filtros['reto'])) {
            $sql .= ' AND e.fkReto = ?';
            $parametros[] = (int) $filtros['reto'];
        }
        // Por validar: los más antiguos primero (se atienden en orden); revisados: los más recientes.
        $orden = ($filtros['estado'] ?? '') === 'por_validar' ? 'e.enviado_en, e.pkEnvioReto' : 'COALESCE(e.revisado_en, e.enviado_en) DESC, e.pkEnvioReto DESC';
        return $this->todos($sql . " ORDER BY {$orden} LIMIT 300", $parametros);
    }

    public function envio(int $id): ?array
    {
        return $this->uno(self::SELECT_ENVIO . ' WHERE e.pkEnvioReto = ?', [$id]);
    }

    public function revisar(int $id, string $estado, ?string $motivo, int $revisorId): bool
    {
        $consulta = $this->pdo->prepare(
            "UPDATE envios_reto SET estado = ?, motivo = ?, foto_url = IF(? = 'validado', NULL, foto_url), revisado_en = ?, fkRevisor = ?
              WHERE pkEnvioReto = ? AND estado = 'por_validar'"
        );
        $consulta->execute([$estado, $motivo, $estado, Fecha::ahoraBd(), $revisorId, $id]);
        return $consulta->rowCount() > 0;
    }

    public function porValidarEnGrupo(int $docenteId, int $grupoId): int
    {
        return (int) $this->valor(
            "SELECT COUNT(*) FROM envios_reto e JOIN retos_ahorro r ON r.pkRetoAhorro = e.fkReto
              WHERE r.fkDocente = ? AND e.fkGrupo = ? AND e.estado = 'por_validar'",
            [$docenteId, $grupoId]
        );
    }

    // ------------------------------------------------------------------ alumno

    public function delAlumno(int $alumnoId): array
    {
        return $this->todos(self::SELECT_ALUMNO . ' ORDER BY rg.publicado_en DESC, r.pkRetoAhorro DESC', [$alumnoId]);
    }

    public function paraAlumno(int $retoId, int $alumnoId): ?array
    {
        return $this->uno(self::SELECT_ALUMNO . ' AND r.pkRetoAhorro = ? LIMIT 1', [$alumnoId, $retoId]);
    }

    public function enviar(int $retoId, int $alumnoId, int $grupoId, ?string $comentario, ?string $foto): int
    {
        $ahora = Fecha::ahoraBd();
        $this->pdo->prepare(
            "INSERT INTO envios_reto (fkReto, fkAlumno, fkGrupo, estado, comentario, foto_url, enviado_en)
             VALUES (?, ?, ?, 'por_validar', ?, ?, ?)
             ON DUPLICATE KEY UPDATE estado = 'por_validar', fkGrupo = VALUES(fkGrupo), comentario = VALUES(comentario),
                 foto_url = VALUES(foto_url), motivo = NULL, veces = veces + 1, enviado_en = VALUES(enviado_en),
                 revisado_en = NULL, fkRevisor = NULL"
        )->execute([$retoId, $alumnoId, $grupoId, $comentario, $foto, $ahora]);
        return (int) $this->valor('SELECT pkEnvioReto FROM envios_reto WHERE fkReto = ? AND fkAlumno = ?', [$retoId, $alumnoId]);
    }

    // ------------------------------------------------------------ utilidades

    /** @param list<mixed> $parametros */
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
