<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\BaseDatos;
use App\Support\Fecha;
use PDO;

final class PdoNotificacionRepository implements NotificacionRepository
{
    private readonly PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? BaseDatos::conexion();
    }

    public function crear(
        int $institucionId,
        int $usuarioId,
        string $tipo,
        string $titulo,
        string $mensaje,
        ?string $enlace,
        ?string $claveUnica
    ): bool {
        $consulta = $this->pdo->prepare(
            'INSERT IGNORE INTO notificaciones (fkInstitucion, fkUsuario, tipo, titulo, mensaje, enlace, clave_unica, creada_en)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $consulta->execute([$institucionId, $usuarioId, $tipo, $titulo, $mensaje, $enlace, $claveUnica, Fecha::ahoraBd()]);
        return $consulta->rowCount() > 0;
    }

    public function ultimoId(): ?int
    {
        $id = (int) $this->pdo->lastInsertId();
        return $id > 0 ? $id : null;
    }

    public function listar(int $usuarioId, int $limite): array
    {
        $consulta = $this->pdo->prepare(
            'SELECT pkNotificacion, tipo, titulo, mensaje, enlace, leida, creada_en
               FROM notificaciones WHERE fkUsuario = ? ORDER BY creada_en DESC, pkNotificacion DESC LIMIT ' . max(1, $limite)
        );
        $consulta->execute([$usuarioId]);
        return $consulta->fetchAll();
    }

    public function noLeidas(int $usuarioId): int
    {
        $consulta = $this->pdo->prepare('SELECT COUNT(*) FROM notificaciones WHERE fkUsuario = ? AND leida = FALSE');
        $consulta->execute([$usuarioId]);
        return (int) $consulta->fetchColumn();
    }

    public function marcarLeida(int $id, int $usuarioId): bool
    {
        $consulta = $this->pdo->prepare('SELECT 1 FROM notificaciones WHERE pkNotificacion = ? AND fkUsuario = ?');
        $consulta->execute([$id, $usuarioId]);
        if ($consulta->fetchColumn() === false) {
            return false;
        }
        $this->pdo->prepare('UPDATE notificaciones SET leida = TRUE WHERE pkNotificacion = ?')->execute([$id]);
        return true;
    }

    public function marcarTodasLeidas(int $usuarioId): void
    {
        $this->pdo->prepare('UPDATE notificaciones SET leida = TRUE WHERE fkUsuario = ? AND leida = FALSE')->execute([$usuarioId]);
    }

    public function eliminarPorClave(string $prefijo): void
    {
        $this->pdo->prepare('DELETE FROM notificaciones WHERE clave_unica LIKE ?')->execute([self::comoPrefijo($prefijo)]);
    }

    public function marcarLeidasPorClave(string $prefijo): void
    {
        $this->pdo->prepare('UPDATE notificaciones SET leida = TRUE WHERE leida = FALSE AND clave_unica LIKE ?')->execute([self::comoPrefijo($prefijo)]);
    }

    private static function comoPrefijo(string $prefijo): string
    {
        return addcslashes($prefijo, '%_\\') . '%';
    }
}
