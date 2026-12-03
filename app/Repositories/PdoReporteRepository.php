<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\BaseDatos;
use App\Support\Constantes;
use App\Support\Fecha;
use PDO;

final class PdoReporteRepository implements ReporteRepository
{
    private const SELECT =
        'SELECT r.*, a.nombre AS area_nombre,
                u.nombre AS reporta_nombre, u.apellido AS reporta_apellido, u.rol AS reporta_rol,
                t.nombre AS atiende_nombre, t.apellido AS atiende_apellido
           FROM reportes r
           JOIN areas a ON a.pkArea = r.fkArea
           JOIN usuarios u ON u.pkUsuario = r.fkUsuario
      LEFT JOIN usuarios t ON t.pkUsuario = r.fkAtiende';

    private readonly PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? BaseDatos::conexion();
    }

    public function areas(int $institucionId): array
    {
        $consulta = $this->pdo->prepare('SELECT pkArea, nombre FROM areas WHERE fkInstitucion = ? ORDER BY nombre');
        $consulta->execute([$institucionId]);
        return $consulta->fetchAll();
    }

    public function area(int $areaId, int $institucionId): ?array
    {
        return $this->uno('SELECT pkArea, nombre FROM areas WHERE pkArea = ? AND fkInstitucion = ?', [$areaId, $institucionId]);
    }

    public function porUuid(string $uuid): ?array
    {
        return $this->uno(self::SELECT . ' WHERE r.uuid_cliente = ?', [$uuid]);
    }

    public function porId(int $id, int $institucionId): ?array
    {
        return $this->uno(self::SELECT . ' WHERE r.pkReporte = ? AND r.fkInstitucion = ?', [$id, $institucionId]);
    }

    public function insertar(array $datos): int
    {
        $this->pdo->prepare(
            "INSERT INTO reportes (uuid_cliente, fkInstitucion, fkUsuario, fkArea, tipo, descripcion, foto_url, capturado_en, recibido_en, estatus)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'recibido')"
        )->execute([
            $datos['uuid'], $datos['institucionId'], $datos['usuarioId'], $datos['areaId'], $datos['tipo'],
            $datos['descripcion'], $datos['foto'], $datos['capturadoEn'], Fecha::ahoraBd(),
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    public function listar(int $institucionId, array $filtros, int $desplazamiento, int $limite): array
    {
        $donde = ['r.fkInstitucion = ?'];
        $parametros = [$institucionId];
        if (!empty($filtros['estatus'])) {
            $donde[] = 'r.estatus = ?';
            $parametros[] = $filtros['estatus'];
        }
        if (!empty($filtros['areaId'])) {
            $donde[] = 'r.fkArea = ?';
            $parametros[] = (int) $filtros['areaId'];
        }
        if (!empty($filtros['tipo'])) {
            $donde[] = 'r.tipo = ?';
            $parametros[] = $filtros['tipo'];
        }
        if (!empty($filtros['usuarioId'])) {
            $donde[] = 'r.fkUsuario = ?';
            $parametros[] = (int) $filtros['usuarioId'];
        }
        $sqlDonde = ' WHERE ' . implode(' AND ', $donde);

        $total = $this->pdo->prepare('SELECT COUNT(*) FROM reportes r' . $sqlDonde);
        $total->execute($parametros);

        // Primero lo que falta atender (recibidos y en atención), luego lo más reciente.
        $consulta = $this->pdo->prepare(self::SELECT . $sqlDonde
            . " ORDER BY FIELD(r.estatus, 'recibido', 'en_atencion', 'resuelto', 'descartado'), r.capturado_en DESC, r.pkReporte DESC"
            . " LIMIT {$limite} OFFSET {$desplazamiento}");
        $consulta->execute($parametros);
        return [$consulta->fetchAll(), (int) $total->fetchColumn()];
    }

    public function resumen(int $institucionId): array
    {
        $consulta = $this->pdo->prepare('SELECT estatus, COUNT(*) AS n FROM reportes WHERE fkInstitucion = ? GROUP BY estatus');
        $consulta->execute([$institucionId]);
        $conteo = ['recibido' => 0, 'en_atencion' => 0, 'resuelto' => 0, 'descartado' => 0];
        foreach ($consulta->fetchAll() as $fila) {
            $conteo[$fila['estatus']] = (int) $fila['n'];
        }
        return $conteo;
    }

    public function paraEstadisticas(int $institucionId, ?string $desdeBd, ?string $hastaBd): array
    {
        $donde = 'r.fkInstitucion = ?';
        $parametros = [$institucionId];
        if ($desdeBd !== null && $hastaBd !== null) {
            $donde .= ' AND r.capturado_en >= ? AND r.capturado_en < ?';
            array_push($parametros, $desdeBd, $hastaBd);
        }
        // Primera respuesta: el primer cambio de estatus. Resolución: el paso a "resuelto" y quién lo hizo.
        $consulta = $this->pdo->prepare(
            "SELECT r.pkReporte, r.tipo, r.estatus, r.descripcion, r.capturado_en, r.recibido_en, r.fkArea, a.nombre AS area_nombre,
                    u.rol AS reporta_rol, r.fkAtiende, t.nombre AS atiende_nombre, t.apellido AS atiende_apellido,
                    (SELECT MIN(h.fecha) FROM historial_estatus_reporte h
                      WHERE h.fkReporte = r.pkReporte AND h.estatus_anterior IS NOT NULL) AS primera_respuesta,
                    res.fecha AS resuelto_en, res.fkUsuario AS resuelto_por,
                    x.nombre AS resuelve_nombre, x.apellido AS resuelve_apellido
               FROM reportes r
               JOIN areas a ON a.pkArea = r.fkArea
               JOIN usuarios u ON u.pkUsuario = r.fkUsuario
          LEFT JOIN usuarios t ON t.pkUsuario = r.fkAtiende
          LEFT JOIN historial_estatus_reporte res ON res.pkHistorialEstatusReporte = (
                    SELECT h.pkHistorialEstatusReporte FROM historial_estatus_reporte h
                     WHERE h.fkReporte = r.pkReporte AND h.estatus_nuevo = 'resuelto'
                     ORDER BY h.fecha, h.pkHistorialEstatusReporte LIMIT 1)
          LEFT JOIN usuarios x ON x.pkUsuario = res.fkUsuario
              WHERE {$donde}
           ORDER BY r.capturado_en"
        );
        $consulta->execute($parametros);
        return $consulta->fetchAll();
    }

    public function cambiarEstatus(int $id, string $estatus, ?int $atiendeId): void
    {
        if ($atiendeId !== null) {
            $this->pdo->prepare('UPDATE reportes SET estatus = ?, fkAtiende = ? WHERE pkReporte = ?')->execute([$estatus, $atiendeId, $id]);
            return;
        }
        $this->pdo->prepare('UPDATE reportes SET estatus = ? WHERE pkReporte = ?')->execute([$estatus, $id]);
    }

    public function registrarHistorial(int $reporteId, ?string $anterior, string $nuevo, int $usuarioId, ?string $comentario): void
    {
        $this->pdo->prepare(
            'INSERT INTO historial_estatus_reporte (fkReporte, estatus_anterior, estatus_nuevo, comentario, fkUsuario, fecha) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$reporteId, $anterior, $nuevo, $comentario, $usuarioId, Fecha::ahoraBd()]);
    }

    public function historial(int $reporteId): array
    {
        $consulta = $this->pdo->prepare(
            'SELECT h.*, u.nombre, u.apellido, u.rol
               FROM historial_estatus_reporte h JOIN usuarios u ON u.pkUsuario = h.fkUsuario
              WHERE h.fkReporte = ? ORDER BY h.fecha, h.pkHistorialEstatusReporte'
        );
        $consulta->execute([$reporteId]);
        return $consulta->fetchAll();
    }

    public function usuariosActivos(int $institucionId, array $roles): array
    {
        if ($roles === []) {
            return [];
        }
        $marcas = implode(',', array_fill(0, count($roles), '?'));
        $consulta = $this->pdo->prepare("SELECT pkUsuario FROM usuarios WHERE fkInstitucion = ? AND estado = ? AND rol IN ({$marcas})");
        $consulta->execute([$institucionId, Constantes::ESTADO_ACTIVO, ...$roles]);
        return array_map('intval', $consulta->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @param list<mixed> $parametros */
    private function uno(string $sql, array $parametros): ?array
    {
        $consulta = $this->pdo->prepare($sql);
        $consulta->execute($parametros);
        $fila = $consulta->fetch();
        return $fila === false ? null : $fila;
    }
}
