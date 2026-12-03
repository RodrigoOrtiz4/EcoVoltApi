<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\BaseDatos;
use App\Support\Fecha;
use PDO;

final class PdoDispositivoRepository implements DispositivoRepository
{
    private readonly PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? BaseDatos::conexion();
    }

    public function registrar(int $usuarioId, string $fid, string $plataforma): void
    {
        $ahora = Fecha::ahoraBd();
        $this->pdo->prepare(
            'INSERT INTO dispositivos (fkUsuario, fid, plataforma, creado_en, ultimo_uso) VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE fkUsuario = VALUES(fkUsuario), plataforma = VALUES(plataforma), ultimo_uso = VALUES(ultimo_uso)'
        )->execute([$usuarioId, $fid, $plataforma, $ahora, $ahora]);
    }

    public function eliminar(int $usuarioId, string $fid): bool
    {
        $consulta = $this->pdo->prepare('DELETE FROM dispositivos WHERE fid = ? AND fkUsuario = ?');
        $consulta->execute([$fid, $usuarioId]);
        return $consulta->rowCount() > 0;
    }

    public function fidsDe(int $usuarioId): array
    {
        $consulta = $this->pdo->prepare('SELECT fid FROM dispositivos WHERE fkUsuario = ? ORDER BY ultimo_uso DESC LIMIT 20');
        $consulta->execute([$usuarioId]);
        return array_map('strval', $consulta->fetchAll(PDO::FETCH_COLUMN));
    }

    public function eliminarFids(array $fids): void
    {
        if ($fids === []) {
            return;
        }
        $marcas = implode(',', array_fill(0, count($fids), '?'));
        $this->pdo->prepare("DELETE FROM dispositivos WHERE fid IN ({$marcas})")->execute(array_values($fids));
    }
}
