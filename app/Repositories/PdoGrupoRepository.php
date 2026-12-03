<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\BaseDatos;
use App\Support\Fecha;
use PDO;

final class PdoGrupoRepository implements GrupoRepository
{
    private const SELECT =
        "SELECT g.*, d.nombre AS docente_nombre, d.apellido AS docente_apellido,
                (SELECT COUNT(*) FROM alumno_grupo ag JOIN usuarios u ON u.pkUsuario = ag.fkAlumno
                  WHERE ag.fkGrupo = g.pkGrupo AND ag.hasta IS NULL AND u.estado = 'ACTIVO') AS alumnos
           FROM grupos g JOIN usuarios d ON d.pkUsuario = g.fkDocente";

    private readonly PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? BaseDatos::conexion();
    }

    public function listar(int $institucionId, ?int $docenteId): array
    {
        $sql = self::SELECT . ' WHERE g.fkInstitucion = ?';
        $parametros = [$institucionId];
        if ($docenteId !== null) {
            $sql .= ' AND g.fkDocente = ?';
            $parametros[] = $docenteId;
        }
        // Activos primero, luego por grado y nombre ("1° A", "1° B", "2° A"...).
        $consulta = $this->pdo->prepare($sql . ' ORDER BY g.activo DESC, g.grado, g.nombre');
        $consulta->execute($parametros);
        return $consulta->fetchAll();
    }

    public function porId(int $id, int $institucionId): ?array
    {
        $consulta = $this->pdo->prepare(self::SELECT . ' WHERE g.pkGrupo = ? AND g.fkInstitucion = ?');
        $consulta->execute([$id, $institucionId]);
        $fila = $consulta->fetch();
        return $fila === false ? null : $fila;
    }

    public function crear(int $institucionId, int $docenteId, string $nombre, string $grado, string $codigo): int
    {
        $this->pdo->prepare('INSERT INTO grupos (fkInstitucion, fkDocente, nombre, grado, codigo_acceso, activo) VALUES (?, ?, ?, ?, ?, TRUE)')
            ->execute([$institucionId, $docenteId, $nombre, $grado, $codigo]);
        return (int) $this->pdo->lastInsertId();
    }

    public function actualizar(int $id, string $nombre, string $grado): void
    {
        $this->pdo->prepare('UPDATE grupos SET nombre = ?, grado = ? WHERE pkGrupo = ?')->execute([$nombre, $grado, $id]);
    }

    public function cambiarActivo(int $id, bool $activo): void
    {
        $this->pdo->prepare('UPDATE grupos SET activo = ? WHERE pkGrupo = ?')->execute([$activo ? 1 : 0, $id]);
    }

    public function cambiarCodigo(int $id, string $codigo): void
    {
        $this->pdo->prepare('UPDATE grupos SET codigo_acceso = ? WHERE pkGrupo = ?')->execute([$codigo, $id]);
    }

    public function existeCodigo(string $codigo): bool
    {
        $consulta = $this->pdo->prepare('SELECT 1 FROM grupos WHERE codigo_acceso = ?');
        $consulta->execute([$codigo]);
        return $consulta->fetchColumn() !== false;
    }

    public function existeNombre(int $institucionId, string $nombre, ?int $excluirId): bool
    {
        $consulta = $this->pdo->prepare('SELECT 1 FROM grupos WHERE fkInstitucion = ? AND nombre = ? AND activo = TRUE AND pkGrupo <> ?');
        $consulta->execute([$institucionId, $nombre, $excluirId ?? 0]);
        return $consulta->fetchColumn() !== false;
    }

    public function alumnos(int $grupoId): array
    {
        $consulta = $this->pdo->prepare(
            "SELECT u.pkUsuario, u.nombre, u.apellido, u.correo, u.estado, ag.desde,
                    COALESCE((SELECT SUM(p.puntos) FROM puntos_impacto p WHERE p.fkAlumno = u.pkUsuario), 0) AS puntos,
                    (SELECT COUNT(*) FROM avance_sesion a WHERE a.fkAlumno = u.pkUsuario AND a.estado = 'completada') AS sesiones,
                    (SELECT COUNT(*) FROM envios_reto r WHERE r.fkAlumno = u.pkUsuario AND r.estado = 'validado') AS retos
               FROM alumno_grupo ag JOIN usuarios u ON u.pkUsuario = ag.fkAlumno
              WHERE ag.fkGrupo = ? AND ag.hasta IS NULL
           ORDER BY u.nombre, u.apellido"
        );
        $consulta->execute([$grupoId]);
        return $consulta->fetchAll();
    }

    public function quitarAlumno(int $grupoId, int $alumnoId): bool
    {
        $consulta = $this->pdo->prepare('UPDATE alumno_grupo SET hasta = ? WHERE fkGrupo = ? AND fkAlumno = ? AND hasta IS NULL');
        $consulta->execute([substr(Fecha::ahoraBd(), 0, 10), $grupoId, $alumnoId]);
        return $consulta->rowCount() > 0;
    }

    public function grupoDeAlumno(int $alumnoId): ?array
    {
        $consulta = $this->pdo->prepare(
            'SELECT g.* FROM alumno_grupo ag JOIN grupos g ON g.pkGrupo = ag.fkGrupo
              WHERE ag.fkAlumno = ? AND ag.hasta IS NULL ORDER BY ag.desde DESC LIMIT 1'
        );
        $consulta->execute([$alumnoId]);
        $fila = $consulta->fetch();
        return $fila === false ? null : $fila;
    }
}
