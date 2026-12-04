<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\AlcanceRespaldo;
use App\Support\BaseDatos;
use App\Support\Fecha;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class PdoRespaldoRepository implements RespaldoRepository
{
    /** Filas por INSERT al restaurar (lejos del límite de parámetros de MariaDB). */
    private const VALORES_POR_INSERT = 4000;

    private readonly PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? BaseDatos::conexion();
    }

    public function exportar(int $institucionId): array
    {
        $existentes = array_flip($this->tablas());
        $datos = [];
        // Una sola transacción de lectura: todas las tablas se leen como estaban en el mismo instante
        $this->pdo->beginTransaction();
        try {
            foreach (array_keys(AlcanceRespaldo::TABLAS) as $tabla) {
                if (!isset($existentes[$tabla])) {
                    continue;
                }
                $consulta = $this->pdo->query("SELECT * FROM `{$tabla}` WHERE " . AlcanceRespaldo::condicion($tabla, $institucionId));
                $columnas = [];
                for ($i = 0; $i < $consulta->columnCount(); $i++) {
                    $columnas[] = (string) $consulta->getColumnMeta($i)['name'];
                }
                $datos[$tabla] = ['columnas' => $columnas, 'filas' => $consulta->fetchAll(PDO::FETCH_NUM)];
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return $datos;
    }

    public function reemplazar(int $institucionId, array $tablas): int
    {
        $existentes = array_flip($this->tablas());
        $total = 0;
        $this->pdo->beginTransaction();
        // Sin revisar llaves foráneas mientras se borra y se inserta (el orden de las cuentas que se
        // revisan entre sí no importa); al final se revisan todas antes de guardar.
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach (array_keys(AlcanceRespaldo::LIMPIAR) as $tabla) {
                if (isset($existentes[$tabla])) {
                    $this->pdo->exec("DELETE FROM `{$tabla}` WHERE " . AlcanceRespaldo::condicion($tabla, $institucionId));
                }
            }
            foreach (array_reverse(array_keys(AlcanceRespaldo::TABLAS)) as $tabla) {
                if (isset($existentes[$tabla])) {
                    $this->pdo->exec("DELETE FROM `{$tabla}` WHERE " . AlcanceRespaldo::condicion($tabla, $institucionId));
                }
            }
            foreach (array_keys(AlcanceRespaldo::TABLAS) as $tabla) {
                if (!isset($tablas[$tabla]) || $tablas[$tabla]['filas'] === []) {
                    continue;
                }
                if (!isset($existentes[$tabla])) {
                    throw new RuntimeException("El respaldo trae la tabla «{$tabla}», que ya no existe en la base.");
                }
                $total += $this->insertar($tabla, $tablas[$tabla]['columnas'], $tablas[$tabla]['filas']);
            }
            $this->revisarReferencias();
            $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            if ($e instanceof PDOException) {
                error_log('EcoVolt respaldo: ' . $e->getMessage());
                throw new RuntimeException($e->getCode() === '23000'
                    ? 'Un dato del respaldo choca con uno que existe en otra institución (por ejemplo, un correo que ahora usa otra cuenta).'
                    : 'La base de datos rechazó los datos del respaldo.', 0, $e);
            }
            throw $e;
        }
        return $total;
    }

    public function version(): array
    {
        return $this->pdo->query("SELECT archivo FROM migraciones WHERE archivo LIKE 'migrations/%' ORDER BY archivo")->fetchAll(PDO::FETCH_COLUMN);
    }

    public function tablas(): array
    {
        return $this->pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'")
            ->fetchAll(PDO::FETCH_COLUMN);
    }

    public function nombreInstitucion(int $institucionId): ?string
    {
        $consulta = $this->pdo->prepare('SELECT nombre FROM instituciones WHERE pkInstitucion = ?');
        $consulta->execute([$institucionId]);
        $nombre = $consulta->fetchColumn();
        return $nombre === false ? null : (string) $nombre;
    }

    public function registrar(int $institucionId, string $evento, ?string $respaldo, ?string $detalle, ?string $usuario): void
    {
        $this->pdo->prepare(
            'INSERT INTO bitacora_respaldos (fkInstitucion, evento, respaldo, detalle, usuario, fecha) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $institucionId, $evento, $respaldo,
            $detalle === null ? null : mb_substr($detalle, 0, 500),
            $usuario === null ? null : mb_substr($usuario, 0, 160),
            Fecha::ahoraBd(),
        ]);
    }

    public function eventos(int $institucionId, int $limite): array
    {
        $consulta = $this->pdo->prepare(
            'SELECT evento, respaldo, detalle, usuario, fecha FROM bitacora_respaldos
              WHERE fkInstitucion = ? ORDER BY fecha DESC, pkBitacoraRespaldo DESC LIMIT ' . max(1, $limite)
        );
        $consulta->execute([$institucionId]);
        return $consulta->fetchAll();
    }

    // ------------------------------------------------------------------ privado

    /** @param list<string> $columnas  @param list<list<mixed>> $filas */
    private function insertar(string $tabla, array $columnas, array $filas): int
    {
        $actuales = $this->pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = " . $this->pdo->quote($tabla))
            ->fetchAll(PDO::FETCH_COLUMN);
        $sobrantes = array_diff($columnas, $actuales);
        if ($sobrantes !== []) {
            throw new RuntimeException("El respaldo trae columnas que ya no existen en «{$tabla}»: " . implode(', ', $sobrantes) . '.');
        }
        $lista = implode(', ', array_map(static fn (string $c): string => "`{$c}`", $columnas));
        $fila = '(' . implode(', ', array_fill(0, count($columnas), '?')) . ')';
        $porInsert = max(1, intdiv(self::VALORES_POR_INSERT, max(1, count($columnas))));
        foreach (array_chunk($filas, $porInsert) as $bloque) {
            $valores = [];
            foreach ($bloque as $f) {
                if (count($f) !== count($columnas)) {
                    throw new RuntimeException("Una fila de «{$tabla}» en el respaldo está incompleta.");
                }
                array_push($valores, ...$f);
            }
            $this->pdo->prepare("INSERT INTO `{$tabla}` ({$lista}) VALUES " . implode(', ', array_fill(0, count($bloque), $fila)))->execute($valores);
        }
        return count($filas);
    }

    /**
     * Ninguna llave foránea que toque las tablas de una institución puede quedar apuntando a nada
     * (p. ej. un activo de un tipo que se borró después del respaldo). Si pasa, no se guarda nada.
     */
    private function revisarReferencias(): void
    {
        $alcance = array_merge(array_keys(AlcanceRespaldo::TABLAS), array_keys(AlcanceRespaldo::LIMPIAR));
        $marcas = implode(', ', array_fill(0, count($alcance), '?'));
        $llaves = $this->pdo->prepare(
            "SELECT TABLE_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
               FROM information_schema.KEY_COLUMN_USAGE
              WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL
                AND (TABLE_NAME IN ({$marcas}) OR REFERENCED_TABLE_NAME IN ({$marcas}))"
        );
        $llaves->execute([...$alcance, ...$alcance]);
        foreach ($llaves->fetchAll() as $k) {
            $huerfanas = (int) $this->pdo->query(
                "SELECT COUNT(*) FROM `{$k['TABLE_NAME']}` h
                  LEFT JOIN `{$k['REFERENCED_TABLE_NAME']}` p ON p.`{$k['REFERENCED_COLUMN_NAME']}` = h.`{$k['COLUMN_NAME']}`
                  WHERE h.`{$k['COLUMN_NAME']}` IS NOT NULL AND p.`{$k['REFERENCED_COLUMN_NAME']}` IS NULL"
            )->fetchColumn();
            if ($huerfanas > 0) {
                throw new RuntimeException("Los datos del respaldo apuntan a registros que ya no existen ({$k['TABLE_NAME']} → {$k['REFERENCED_TABLE_NAME']}). Por ejemplo, un tipo de activo que se borró después.");
            }
        }
    }
}
