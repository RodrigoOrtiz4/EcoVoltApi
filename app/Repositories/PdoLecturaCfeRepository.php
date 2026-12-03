<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\BaseDatos;
use PDO;

final class PdoLecturaCfeRepository implements LecturaCfeRepository
{
    private readonly PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? BaseDatos::conexion();
    }

    public function lectura(int $lecturaId, int $institucionId): ?array
    {
        return $this->uno(
            'SELECT l.pkLectura, l.tarifa, l.fecha, l.lecAnterior, l.lecActual, l.consumo, l.reactiva, l.factor,
                    l.multiplicador, l.dap, l.monto,
                    d.pkDiagnostico, d.consumoEsperado, d.consumoReal, d.monto_esperado, d.kwh_ahorrados
               FROM lecturas l
          LEFT JOIN diagnosticos d ON d.fkLectura = l.pkLectura
              WHERE l.pkLectura = ? AND l.fkInstitucion = ?',
            [$lecturaId, $institucionId]
        );
    }

    public function porFecha(string $fecha, int $institucionId, int $excluirId = 0): ?array
    {
        return $this->uno('SELECT pkLectura FROM lecturas WHERE fecha = ? AND fkInstitucion = ? AND pkLectura <> ?', [$fecha, $institucionId, $excluirId]);
    }

    public function crear(array $datos, int $institucionId): int
    {
        $this->pdo->prepare(
            'INSERT INTO lecturas (tarifa, fecha, lecAnterior, lecActual, consumo, reactiva, factor, multiplicador, dap, monto, fkInstitucion)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([...$this->columnas($datos), $institucionId]);
        return (int) $this->pdo->lastInsertId();
    }

    public function actualizar(int $lecturaId, array $datos): void
    {
        $this->pdo->prepare(
            'UPDATE lecturas SET tarifa = ?, fecha = ?, lecAnterior = ?, lecActual = ?, consumo = ?, reactiva = ?, factor = ?,
                    multiplicador = ?, dap = ?, monto = ?
              WHERE pkLectura = ?'
        )->execute([...$this->columnas($datos), $lecturaId]);
    }

    public function eliminar(int $lecturaId): void
    {
        // El diagnóstico se borra en cascada (fk_diagnosticos_lectura).
        $this->pdo->prepare('DELETE FROM lecturas WHERE pkLectura = ?')->execute([$lecturaId]);
    }

    public function guardarDiagnostico(int $lecturaId, int $institucionId, string $fecha, array $diagnostico): void
    {
        $this->pdo->prepare(
            'INSERT INTO diagnosticos (fecha, consumoEsperado, consumoReal, monto_esperado, kwh_ahorrados, fkInstitucion, fkLectura)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE fecha = VALUES(fecha), consumoEsperado = VALUES(consumoEsperado), consumoReal = VALUES(consumoReal),
                                     monto_esperado = VALUES(monto_esperado), kwh_ahorrados = VALUES(kwh_ahorrados)'
        )->execute([
            $fecha, $diagnostico['esperadoKwh'], $diagnostico['realKwh'], $diagnostico['montoEsperado'], $diagnostico['ahorroKwh'],
            $institucionId, $lecturaId,
        ]);
    }

    public function eliminarDiagnostico(int $lecturaId): void
    {
        $this->pdo->prepare('DELETE FROM diagnosticos WHERE fkLectura = ?')->execute([$lecturaId]);
    }

    public function sincronizarFechaDiagnostico(int $lecturaId, string $fecha): void
    {
        $this->pdo->prepare('UPDATE diagnosticos SET fecha = ? WHERE fkLectura = ?')->execute([$fecha, $lecturaId]);
    }

    /** @return list<mixed> en el orden de las columnas de INSERT y UPDATE */
    private function columnas(array $d): array
    {
        return [
            $d['tarifa'], $d['fecha'], $d['lecturaAnterior'], $d['lecturaActual'], $d['consumoKwh'],
            $d['reactivaKvarh'], $d['factorPotencia'], $d['multiplicador'], $d['dap'], $d['monto'],
        ];
    }

    private function uno(string $sql, array $parametros): ?array
    {
        $consulta = $this->pdo->prepare($sql);
        $consulta->execute($parametros);
        $fila = $consulta->fetch();
        return $fila === false ? null : $fila;
    }
}
