<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\BaseDatos;
use App\Support\Constantes;
use App\Support\Fecha;
use PDO;

final class PdoMedidorRepository implements MedidorRepository
{
    private const SELECT_LECTURA =
        'SELECT lm.*, u.nombre AS responsable_nombre, u.apellido AS responsable_apellido
           FROM lecturas_medidor lm
           JOIN usuarios u ON u.pkUsuario = lm.fkResponsable';

    private readonly PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? BaseDatos::conexion();
    }

    // ------------------------------------------------------------- lecturas

    public function lecturaPorUuid(string $uuid): ?array
    {
        return $this->uno(self::SELECT_LECTURA . ' WHERE lm.uuid_cliente = ?', [$uuid]);
    }

    public function lecturaPorId(int $id, int $institucionId): ?array
    {
        return $this->uno(self::SELECT_LECTURA . ' WHERE lm.pkLecturaMedidor = ? AND lm.fkInstitucion = ?', [$id, $institucionId]);
    }

    public function insertarLectura(array $datos): int
    {
        $this->pdo->prepare(
            'INSERT INTO lecturas_medidor
                (uuid_cliente, fkInstitucion, fkResponsable, tipo, valor_kwh, capturada_en, recibida_en, foto_url, metodo, estado, es_atipica)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $datos['uuid'], $datos['institucionId'], $datos['responsableId'], $datos['tipo'], $datos['valorKwh'],
            $datos['capturadaEn'], Fecha::ahoraBd(), $datos['foto'], $datos['metodo'], 'registrada', $datos['atipica'] ? 1 : 0,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    public function lecturaVecina(int $institucionId, string $capturadaEn, int $excluirId, bool $anterior): ?array
    {
        $comparacion = $anterior ? '<' : '>';
        $orden = $anterior ? 'DESC' : 'ASC';
        return $this->uno(
            self::SELECT_LECTURA . "
              WHERE lm.fkInstitucion = ? AND lm.estado <> 'omitida' AND lm.pkLecturaMedidor <> ?
                AND (lm.capturada_en {$comparacion} ? OR (lm.capturada_en = ? AND lm.pkLecturaMedidor {$comparacion} ?))
           ORDER BY lm.capturada_en {$orden}, lm.pkLecturaMedidor {$orden}
              LIMIT 1",
            [$institucionId, $excluirId, $capturadaEn, $capturadaEn, $excluirId]
        );
    }

    public function diferenciasRecientes(int $institucionId, string $tipoAnterior, string $tipo, int $limite): array
    {
        $consulta = $this->pdo->prepare(
            "SELECT valor_kwh - valor_anterior AS diferencia FROM (
                SELECT tipo, valor_kwh, capturada_en,
                       LAG(tipo) OVER (ORDER BY capturada_en, pkLecturaMedidor) AS tipo_anterior,
                       LAG(valor_kwh) OVER (ORDER BY capturada_en, pkLecturaMedidor) AS valor_anterior
                  FROM lecturas_medidor
                 WHERE fkInstitucion = ? AND estado <> 'omitida' AND es_atipica = FALSE
             ) t
             WHERE tipo_anterior = ? AND tipo = ? AND valor_kwh >= valor_anterior
             ORDER BY capturada_en DESC
             LIMIT " . max(1, $limite)
        );
        $consulta->execute([$institucionId, $tipoAnterior, $tipo]);
        return array_map('floatval', $consulta->fetchAll(PDO::FETCH_COLUMN));
    }

    public function marcarUsadas(array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $marcas = implode(',', array_fill(0, count($ids), '?'));
        $this->pdo->prepare("UPDATE lecturas_medidor SET estado = 'usada_en_calculo' WHERE estado = 'registrada' AND pkLecturaMedidor IN ({$marcas})")
            ->execute(array_values($ids));
    }

    public function listarLecturas(int $institucionId, array $filtros, int $desplazamiento, int $limite): array
    {
        $donde = ['lm.fkInstitucion = ?'];
        $parametros = [$institucionId];
        if (!empty($filtros['tipo'])) {
            $donde[] = 'lm.tipo = ?';
            $parametros[] = $filtros['tipo'];
        }
        if (!empty($filtros['estado'])) {
            $donde[] = 'lm.estado = ?';
            $parametros[] = $filtros['estado'];
        }
        if (!empty($filtros['atipica'])) {
            $donde[] = 'lm.es_atipica = TRUE';
        }
        // Periodo en días locales: ya vienen convertidos a UTC ("desdeBd" incluido, "hastaBd" excluido)
        if (!empty($filtros['desdeBd']) && !empty($filtros['hastaBd'])) {
            $donde[] = 'lm.capturada_en >= ? AND lm.capturada_en < ?';
            array_push($parametros, $filtros['desdeBd'], $filtros['hastaBd']);
        }
        $sqlDonde = ' WHERE ' . implode(' AND ', $donde);

        $total = $this->pdo->prepare('SELECT COUNT(*) FROM lecturas_medidor lm' . $sqlDonde);
        $total->execute($parametros);

        $consulta = $this->pdo->prepare(
            self::SELECT_LECTURA . $sqlDonde . ' ORDER BY lm.capturada_en DESC, lm.pkLecturaMedidor DESC LIMIT ' . $limite . ' OFFSET ' . $desplazamiento
        );
        $consulta->execute($parametros);
        return [$consulta->fetchAll(), (int) $total->fetchColumn()];
    }

    public function ultimaLectura(int $institucionId, ?string $tipo = null): ?array
    {
        $sql = self::SELECT_LECTURA . " WHERE lm.fkInstitucion = ? AND lm.estado <> 'omitida'";
        $parametros = [$institucionId];
        if ($tipo !== null) {
            $sql .= ' AND lm.tipo = ?';
            $parametros[] = $tipo;
        }
        return $this->uno($sql . ' ORDER BY lm.capturada_en DESC, lm.pkLecturaMedidor DESC LIMIT 1', $parametros);
    }

    public function lecturasDesde(int $institucionId, string $desde): array
    {
        $consulta = $this->pdo->prepare(
            "SELECT capturada_en, tipo FROM lecturas_medidor
              WHERE fkInstitucion = ? AND estado <> 'omitida' AND capturada_en >= ? ORDER BY capturada_en"
        );
        $consulta->execute([$institucionId, $desde]);
        return $consulta->fetchAll();
    }

    public function multiplicadorVigente(int $institucionId): float
    {
        $consulta = $this->pdo->prepare('SELECT multiplicador FROM lecturas WHERE fkInstitucion = ? ORDER BY fecha DESC, pkLectura DESC LIMIT 1');
        $consulta->execute([$institucionId]);
        $valor = $consulta->fetchColumn();
        return $valor === false || (float) $valor <= 0 ? 1.0 : (float) $valor;
    }

    // ------------------------------------------------------------- consumos

    public function crearConsumoFinSemana(int $institucionId, int $cierreId, int $inicioId, float $kwh, float $multiplicador, string $desde, string $hasta): int
    {
        $consulta = $this->pdo->prepare(
            'INSERT IGNORE INTO consumos_fin_semana
                (fkInstitucion, fkLecturaCierre, fkLecturaInicio, consumo_kwh, multiplicador, periodo_inicio, periodo_fin, calculado_en)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $consulta->execute([$institucionId, $cierreId, $inicioId, $kwh, $multiplicador, $desde, $hasta, Fecha::ahoraBd()]);
        return $consulta->rowCount() > 0 ? (int) $this->pdo->lastInsertId() : 0;
    }

    public function crearConsumoSemana(int $institucionId, int $inicioId, int $cierreId, float $kwh, float $multiplicador, string $desde, string $hasta): int
    {
        $consulta = $this->pdo->prepare(
            'INSERT IGNORE INTO consumos_semana
                (fkInstitucion, fkLecturaInicio, fkLecturaCierre, consumo_kwh, multiplicador, periodo_inicio, periodo_fin, calculado_en)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $consulta->execute([$institucionId, $inicioId, $cierreId, $kwh, $multiplicador, $desde, $hasta, Fecha::ahoraBd()]);
        return $consulta->rowCount() > 0 ? (int) $this->pdo->lastInsertId() : 0;
    }

    public function promedioSemanal(int $institucionId, string $antesDe, int $semanas, int $excluirId): array
    {
        $limite = $semanas > 0 ? ' LIMIT ' . $semanas : '';
        $consulta = $this->pdo->prepare(
            "SELECT AVG(consumo_kwh) AS promedio, COUNT(*) AS semanas FROM (
                SELECT consumo_kwh FROM consumos_semana
                 WHERE fkInstitucion = ? AND periodo_inicio < ? AND pkConsumoSemana <> ?
              ORDER BY periodo_inicio DESC{$limite}
             ) t"
        );
        $consulta->execute([$institucionId, $antesDe, $excluirId]);
        $fila = $consulta->fetch();
        return [
            'promedio' => $fila['promedio'] === null ? null : (float) $fila['promedio'],
            'semanas'  => (int) $fila['semanas'],
        ];
    }

    public function consumosSemana(int $institucionId, int $limite, ?string $desde = null, ?string $hasta = null): array
    {
        return $this->consumosDe('consumos_semana', $institucionId, $limite, $desde, $hasta);
    }

    public function consumosFinSemana(int $institucionId, int $limite, ?string $desde = null, ?string $hasta = null): array
    {
        return $this->consumosDe('consumos_fin_semana', $institucionId, $limite, $desde, $hasta);
    }

    private function consumosDe(string $tabla, int $institucionId, int $limite, ?string $desde, ?string $hasta): array
    {
        $sql = "SELECT * FROM {$tabla} WHERE fkInstitucion = ?";
        $parametros = [$institucionId];
        if ($desde !== null && $hasta !== null) {
            $sql .= ' AND periodo_inicio BETWEEN ? AND ?';
            array_push($parametros, $desde, $hasta);
        }
        $consulta = $this->pdo->prepare($sql . ' ORDER BY periodo_inicio DESC LIMIT ' . max(1, $limite));
        $consulta->execute($parametros);
        return $consulta->fetchAll();
    }

    // ------------------------------------------------------------- umbrales

    public function umbrales(int $institucionId): ?array
    {
        return $this->uno(
            'SELECT ua.*, u.nombre AS actualizo_nombre, u.apellido AS actualizo_apellido
               FROM umbrales_alerta ua LEFT JOIN usuarios u ON u.pkUsuario = ua.fkActualizo
              WHERE ua.fkInstitucion = ?',
            [$institucionId]
        );
    }

    public function guardarUmbrales(int $institucionId, array $datos, int $usuarioId): void
    {
        $this->pdo->prepare(
            'INSERT INTO umbrales_alerta (fkInstitucion, fantasma_kwh, excesivo_pct, semanas_comparacion, semanas_minimas, fkActualizo, actualizado_en)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE fantasma_kwh = VALUES(fantasma_kwh), excesivo_pct = VALUES(excesivo_pct),
                 semanas_comparacion = VALUES(semanas_comparacion), semanas_minimas = VALUES(semanas_minimas),
                 fkActualizo = VALUES(fkActualizo), actualizado_en = VALUES(actualizado_en)'
        )->execute([
            $institucionId, $datos['fantasma_kwh'], $datos['excesivo_pct'], $datos['semanas_comparacion'],
            $datos['semanas_minimas'], $usuarioId, Fecha::ahoraBd(),
        ]);
    }

    // -------------------------------------------------------------- alertas

    public function crearAlerta(array $datos): int
    {
        $consulta = $this->pdo->prepare(
            'INSERT IGNORE INTO alertas
                (fkInstitucion, fkConsumoFinSemana, fkConsumoSemana, tipo, consumo_kwh, referencia_kwh, mensaje, creada_en)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $consulta->execute([
            $datos['institucionId'], $datos['finSemanaId'], $datos['semanaId'], $datos['tipo'],
            $datos['consumoKwh'], $datos['referenciaKwh'], $datos['mensaje'], Fecha::ahoraBd(),
        ]);
        return $consulta->rowCount() > 0 ? (int) $this->pdo->lastInsertId() : 0;
    }

    public function listarAlertas(int $institucionId, array $filtros, int $desplazamiento, int $limite): array
    {
        $donde = ['a.fkInstitucion = ?'];
        $parametros = [$institucionId];
        foreach (['tipo', 'estado'] as $campo) {
            if (!empty($filtros[$campo])) {
                $donde[] = "a.{$campo} = ?";
                $parametros[] = $filtros[$campo];
            }
        }
        $sqlDonde = ' WHERE ' . implode(' AND ', $donde);

        $total = $this->pdo->prepare('SELECT COUNT(*) FROM alertas a' . $sqlDonde);
        $total->execute($parametros);

        $consulta = $this->pdo->prepare($this->selectAlerta() . $sqlDonde
            . " ORDER BY a.estado = 'nueva' DESC, a.creada_en DESC, a.pkAlerta DESC LIMIT {$limite} OFFSET {$desplazamiento}");
        $consulta->execute($parametros);
        return [$consulta->fetchAll(), (int) $total->fetchColumn()];
    }

    public function alertaPorId(int $id, int $institucionId): ?array
    {
        return $this->uno($this->selectAlerta() . ' WHERE a.pkAlerta = ? AND a.fkInstitucion = ?', [$id, $institucionId]);
    }

    public function marcarVista(int $id, int $usuarioId): void
    {
        $this->pdo->prepare("UPDATE alertas SET estado = 'vista', fkVio = ?, vista_en = ? WHERE pkAlerta = ? AND estado = 'nueva'")
            ->execute([$usuarioId, Fecha::ahoraBd(), $id]);
    }

    public function marcarTodasVistas(int $institucionId, int $usuarioId): array
    {
        $consulta = $this->pdo->prepare("SELECT pkAlerta FROM alertas WHERE fkInstitucion = ? AND estado = 'nueva'");
        $consulta->execute([$institucionId]);
        $ids = array_map('intval', $consulta->fetchAll(PDO::FETCH_COLUMN));
        if ($ids !== []) {
            $this->pdo->prepare("UPDATE alertas SET estado = 'vista', fkVio = ?, vista_en = ? WHERE fkInstitucion = ? AND estado = 'nueva'")
                ->execute([$usuarioId, Fecha::ahoraBd(), $institucionId]);
        }
        return $ids;
    }

    public function resumenAlertas(int $institucionId): array
    {
        $consulta = $this->pdo->prepare(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM(estado = 'nueva'), 0) AS nuevas,
                    COALESCE(SUM(estado = 'nueva' AND tipo = 'fantasma'), 0) AS fantasma,
                    COALESCE(SUM(estado = 'nueva' AND tipo = 'excesivo'), 0) AS excesivo
               FROM alertas WHERE fkInstitucion = ?"
        );
        $consulta->execute([$institucionId]);
        return array_map('intval', $consulta->fetch());
    }

    // ------------------------------------------------------------- personas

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

    public function institucionesActivas(): array
    {
        return array_map('intval', $this->pdo->query('SELECT pkInstitucion FROM instituciones WHERE activa = TRUE')->fetchAll(PDO::FETCH_COLUMN));
    }

    // ------------------------------------------------------------ utilidades

    private function selectAlerta(): string
    {
        // El periodo sale del consumo que disparó la alerta (fin de semana o semana de clases).
        return 'SELECT a.*,
                       COALESCE(cf.periodo_inicio, cs.periodo_inicio) AS periodo_inicio,
                       COALESCE(cf.periodo_fin, cs.periodo_fin) AS periodo_fin,
                       u.nombre AS vio_nombre, u.apellido AS vio_apellido
                  FROM alertas a
             LEFT JOIN consumos_fin_semana cf ON cf.pkConsumoFinSemana = a.fkConsumoFinSemana
             LEFT JOIN consumos_semana cs ON cs.pkConsumoSemana = a.fkConsumoSemana
             LEFT JOIN usuarios u ON u.pkUsuario = a.fkVio';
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
