<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\BaseDatos;
use PDO;

final class PdoInventarioRepository implements InventarioRepository
{
    private const SELECT_ACTIVO =
        'SELECT a.pkActivo, a.nombre, a.potencia, a.cantidad, a.horas, a.dias, a.vida, a.fecha,
                ar.pkArea, ar.nombre AS area, t.pkTipo, t.nombre AS tipo
           FROM activos a
           JOIN areas ar ON ar.pkArea = a.fkArea
           JOIN tipos t ON t.pkTipo = a.fkTipo';

    private const SELECT_AREA =
        'SELECT ar.pkArea, ar.nombre,
                (SELECT COUNT(*) FROM activos a WHERE a.fkArea = ar.pkArea) AS activos,
                (SELECT COUNT(*) FROM reportes r WHERE r.fkArea = ar.pkArea) AS reportes
           FROM areas ar';

    private readonly PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? BaseDatos::conexion();
    }

    // ------------------------------------------------------------------ tipos

    public function tipos(int $institucionId): array
    {
        return $this->todos(
            'SELECT t.pkTipo, t.nombre,
                    (SELECT COUNT(*) FROM activos a WHERE a.fkTipo = t.pkTipo AND a.fkInstitucion = ?) AS activos
               FROM tipos t ORDER BY t.nombre',
            [$institucionId]
        );
    }

    public function tipo(int $tipoId): ?array
    {
        return $this->uno('SELECT pkTipo, nombre FROM tipos WHERE pkTipo = ?', [$tipoId]);
    }

    public function tipoPorNombre(string $nombre, int $excluirId = 0): ?array
    {
        return $this->uno('SELECT pkTipo, nombre FROM tipos WHERE nombre = ? AND pkTipo <> ?', [$nombre, $excluirId]);
    }

    public function crearTipo(string $nombre): int
    {
        $this->pdo->prepare('INSERT INTO tipos (nombre) VALUES (?)')->execute([$nombre]);
        return (int) $this->pdo->lastInsertId();
    }

    public function renombrarTipo(int $tipoId, string $nombre): void
    {
        $this->pdo->prepare('UPDATE tipos SET nombre = ? WHERE pkTipo = ?')->execute([$nombre, $tipoId]);
    }

    public function eliminarTipo(int $tipoId): void
    {
        $this->pdo->prepare('DELETE FROM tipos WHERE pkTipo = ?')->execute([$tipoId]);
    }

    public function activosConTipo(int $tipoId): int
    {
        return (int) $this->valor('SELECT COUNT(*) FROM activos WHERE fkTipo = ?', [$tipoId]);
    }

    // ------------------------------------------------------------------ áreas

    public function areas(int $institucionId): array
    {
        return $this->todos(self::SELECT_AREA . ' WHERE ar.fkInstitucion = ? ORDER BY ar.nombre', [$institucionId]);
    }

    public function area(int $areaId, int $institucionId): ?array
    {
        return $this->uno(self::SELECT_AREA . ' WHERE ar.pkArea = ? AND ar.fkInstitucion = ?', [$areaId, $institucionId]);
    }

    public function areaPorNombre(string $nombre, int $institucionId, int $excluirId = 0): ?array
    {
        return $this->uno('SELECT pkArea, nombre FROM areas WHERE nombre = ? AND fkInstitucion = ? AND pkArea <> ?', [$nombre, $institucionId, $excluirId]);
    }

    public function crearArea(string $nombre, int $institucionId): int
    {
        $this->pdo->prepare('INSERT INTO areas (nombre, fkInstitucion) VALUES (?, ?)')->execute([$nombre, $institucionId]);
        return (int) $this->pdo->lastInsertId();
    }

    public function renombrarArea(int $areaId, string $nombre): void
    {
        $this->pdo->prepare('UPDATE areas SET nombre = ? WHERE pkArea = ?')->execute([$nombre, $areaId]);
    }

    public function eliminarArea(int $areaId): void
    {
        $this->pdo->prepare('DELETE FROM areas WHERE pkArea = ?')->execute([$areaId]);
    }

    // ---------------------------------------------------------------- activos

    public function activos(int $institucionId, array $filtros = []): array
    {
        $sql = self::SELECT_ACTIVO . ' WHERE a.fkInstitucion = ?';
        $parametros = [$institucionId];
        if (!empty($filtros['areaId'])) {
            $sql .= ' AND a.fkArea = ?';
            $parametros[] = $filtros['areaId'];
        }
        if (!empty($filtros['tipoId'])) {
            $sql .= ' AND a.fkTipo = ?';
            $parametros[] = $filtros['tipoId'];
        }
        return $this->todos($sql . ' ORDER BY a.pkActivo', $parametros);
    }

    public function activo(int $activoId, int $institucionId): ?array
    {
        return $this->uno(self::SELECT_ACTIVO . ' WHERE a.pkActivo = ? AND a.fkInstitucion = ?', [$activoId, $institucionId]);
    }

    public function crearActivo(array $datos, int $institucionId): int
    {
        $this->pdo->prepare(
            'INSERT INTO activos (fkTipo, nombre, fkArea, potencia, cantidad, horas, dias, vida, fecha, fkInstitucion)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([...$this->columnasActivo($datos), $institucionId]);
        return (int) $this->pdo->lastInsertId();
    }

    public function actualizarActivo(int $activoId, array $datos): void
    {
        $this->pdo->prepare(
            'UPDATE activos SET fkTipo = ?, nombre = ?, fkArea = ?, potencia = ?, cantidad = ?, horas = ?, dias = ?, vida = ?, fecha = ?
              WHERE pkActivo = ?'
        )->execute([...$this->columnasActivo($datos), $activoId]);
    }

    public function eliminarActivo(int $activoId): void
    {
        $this->pdo->prepare('DELETE FROM activos WHERE pkActivo = ?')->execute([$activoId]);
    }

    // ---------------------------------------------------------------- privado

    /** @return list<mixed> en el orden de las columnas de INSERT y UPDATE */
    private function columnasActivo(array $d): array
    {
        return [$d['tipoId'], $d['nombre'], $d['areaId'], $d['potencia'], $d['cantidad'], $d['horas'], $d['dias'], $d['vida'], $d['fecha']];
    }

    private function todos(string $sql, array $parametros): array
    {
        $consulta = $this->pdo->prepare($sql);
        $consulta->execute($parametros);
        return $consulta->fetchAll();
    }

    private function uno(string $sql, array $parametros): ?array
    {
        $consulta = $this->pdo->prepare($sql);
        $consulta->execute($parametros);
        $fila = $consulta->fetch();
        return $fila === false ? null : $fila;
    }

    private function valor(string $sql, array $parametros): mixed
    {
        $consulta = $this->pdo->prepare($sql);
        $consulta->execute($parametros);
        return $consulta->fetchColumn();
    }
}
