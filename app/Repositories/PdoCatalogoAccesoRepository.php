<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\BaseDatos;
use App\Support\Fecha;
use PDO;

final class PdoCatalogoAccesoRepository implements CatalogoAccesoRepository
{
    private readonly PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? BaseDatos::conexion();
    }

    public function institucionPorClave(string $clave): ?array
    {
        $consulta = $this->pdo->prepare('SELECT pkInstitucion, nombre FROM instituciones WHERE clave = ? AND activa = TRUE');
        $consulta->execute([$clave]);
        $fila = $consulta->fetch();
        return $fila === false ? null : $fila;
    }

    public function institucionesActivas(): array
    {
        return $this->pdo->query(
            'SELECT pkInstitucion, nombre, giro FROM instituciones WHERE activa = TRUE ORDER BY nombre'
        )->fetchAll();
    }

    public function institucionActivaPorId(int $id): ?array
    {
        $consulta = $this->pdo->prepare('SELECT pkInstitucion, nombre FROM instituciones WHERE pkInstitucion = ? AND activa = TRUE');
        $consulta->execute([$id]);
        $fila = $consulta->fetch();
        return $fila === false ? null : $fila;
    }

    public function existeNombreInstitucion(string $nombre): bool
    {
        // utf8mb4_unicode_ci ya compara sin mayúsculas ni acentos.
        $consulta = $this->pdo->prepare('SELECT 1 FROM instituciones WHERE nombre = ?');
        $consulta->execute([$nombre]);
        return $consulta->fetchColumn() !== false;
    }

    public function existeClaveInstitucion(string $clave): bool
    {
        $consulta = $this->pdo->prepare('SELECT 1 FROM instituciones WHERE clave = ?');
        $consulta->execute([$clave]);
        return $consulta->fetchColumn() !== false;
    }

    public function crearInstitucion(string $nombre, string $giro, ?string $clave): int
    {
        $this->pdo->prepare('INSERT INTO instituciones (nombre, giro, clave, activa) VALUES (?, ?, ?, TRUE)')
            ->execute([$nombre, $giro, $clave]);
        return (int) $this->pdo->lastInsertId();
    }

    public function grupoActivoPorCodigo(string $codigo): ?array
    {
        $consulta = $this->pdo->prepare(
            'SELECT g.pkGrupo, g.fkInstitucion, g.nombre, g.grado
               FROM grupos g JOIN instituciones i ON i.pkInstitucion = g.fkInstitucion
              WHERE g.codigo_acceso = ? AND g.activo = TRUE AND i.activa = TRUE'
        );
        $consulta->execute([$codigo]);
        $fila = $consulta->fetch();
        return $fila === false ? null : $fila;
    }

    public function inscribirAlumno(int $alumnoId, int $grupoId): void
    {
        $hoy = substr(Fecha::ahoraBd(), 0, 10);
        // Cierra la inscripción vigente (si cambia de grupo) y abre la nueva.
        $this->pdo->prepare('UPDATE alumno_grupo SET hasta = ? WHERE fkAlumno = ? AND hasta IS NULL AND fkGrupo <> ?')
            ->execute([$hoy, $alumnoId, $grupoId]);
        $this->pdo->prepare('INSERT IGNORE INTO alumno_grupo (fkAlumno, fkGrupo, desde, hasta) VALUES (?, ?, ?, NULL)')
            ->execute([$alumnoId, $grupoId, $hoy]);
    }
}
