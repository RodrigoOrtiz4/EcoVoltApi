<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\BaseDatos;
use PDO;

final class PdoAnalisisRepository implements AnalisisRepository
{
    private readonly PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? BaseDatos::conexion();
    }

    public function lecturasConDiagnostico(int $institucionId): array
    {
        $consulta = $this->pdo->prepare(
            'SELECT l.pkLectura, l.tarifa, l.fecha, l.lecAnterior, l.lecActual, l.consumo, l.reactiva, l.factor,
                    l.multiplicador, l.dap, l.monto,
                    d.pkDiagnostico, d.consumoEsperado, d.consumoReal, d.monto_esperado, d.kwh_ahorrados
               FROM lecturas l
          LEFT JOIN diagnosticos d ON d.fkLectura = l.pkLectura
              WHERE l.fkInstitucion = ?
           ORDER BY l.fecha DESC, l.pkLectura DESC'
        );
        $consulta->execute([$institucionId]);
        return $consulta->fetchAll();
    }

    public function activos(int $institucionId): array
    {
        $consulta = $this->pdo->prepare(
            'SELECT a.pkActivo, a.nombre, a.potencia, a.cantidad, a.horas, a.dias, a.vida, a.fecha,
                    ar.pkArea, ar.nombre AS area, t.pkTipo, t.nombre AS tipo
               FROM activos a
               JOIN areas ar ON ar.pkArea = a.fkArea
               JOIN tipos t ON t.pkTipo = a.fkTipo
              WHERE a.fkInstitucion = ?
           ORDER BY a.pkActivo'
        );
        $consulta->execute([$institucionId]);
        return $consulta->fetchAll();
    }
}
