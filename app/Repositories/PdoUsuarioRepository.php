<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Usuario;
use App\Support\BaseDatos;
use App\Support\Constantes;
use App\Support\Fecha;
use PDO;

final class PdoUsuarioRepository implements UsuarioRepository
{
    private const SELECT = 'SELECT u.pkUsuario, u.nombre, u.apellido, u.correo, u.contrasena, u.google_sub, u.google_correo, u.nombre_google, u.rol, u.telefono,
                                   u.fkInstitucion, u.estado, u.creado_en,
                                   u.revisado_en, i.nombre AS institucion_nombre, i.activa AS institucion_activa
                              FROM usuarios u
                              JOIN instituciones i ON i.pkInstitucion = u.fkInstitucion';

    private readonly PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? BaseDatos::conexion();
    }

    public function buscarPorId(int $id): ?Usuario
    {
        return $this->uno(self::SELECT . ' WHERE u.pkUsuario = ?', [$id]);
    }

    public function buscarEnInstitucion(int $id, int $institucionId): ?Usuario
    {
        return $this->uno(self::SELECT . ' WHERE u.pkUsuario = ? AND u.fkInstitucion = ?', [$id, $institucionId]);
    }

    public function buscarPorCorreo(string $correo): ?Usuario
    {
        return $this->uno(self::SELECT . ' WHERE u.correo = ?', [$correo]);
    }

    public function buscarPorGoogle(string $sub): ?Usuario
    {
        return $this->uno(self::SELECT . ' WHERE u.google_sub = ?', [$sub]);
    }

    public function vincularGoogle(int $id, ?string $sub, ?string $correo): void
    {
        // Al desvincular, el nombre deja de ser el de Google y se puede volver a editar
        $this->pdo->prepare('UPDATE usuarios SET google_sub = ?, google_correo = ?,
                                    nombre_google = IF(? IS NULL, 0, nombre_google) WHERE pkUsuario = ?')
            ->execute([$sub, $correo !== null ? mb_substr($correo, 0, 100) : null, $sub, $id]);
    }

    public function existeCorreo(string $correo, ?int $excluirId = null): bool
    {
        $sql = 'SELECT 1 FROM usuarios WHERE correo = ?';
        $parametros = [$correo];
        if ($excluirId !== null) {
            $sql .= ' AND pkUsuario <> ?';
            $parametros[] = $excluirId;
        }
        $consulta = $this->pdo->prepare($sql);
        $consulta->execute($parametros);
        return $consulta->fetchColumn() !== false;
    }

    public function crear(array $datos): int
    {
        $consulta = $this->pdo->prepare(
            'INSERT INTO usuarios (nombre, apellido, correo, contrasena, google_sub, google_correo, nombre_google, rol, telefono,
                                   fkInstitucion, estado, creado_en)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $consulta->execute([
            $datos['nombre'], $datos['apellido'], $datos['correo'], $datos['contrasena'],
            $datos['google_sub'] ?? null, $datos['google_correo'] ?? null, (int) ($datos['nombre_google'] ?? false), $datos['rol'],
            $datos['telefono'], $datos['fkInstitucion'], $datos['estado'], Fecha::ahoraBd(),
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    public function actualizarDatos(int $id, array $datos): void
    {
        $permitidas = ['nombre', 'apellido', 'correo', 'telefono', 'rol'];
        $asignaciones = [];
        $parametros = [];
        foreach ($permitidas as $columna) {
            if (array_key_exists($columna, $datos)) {
                $asignaciones[] = "{$columna} = ?";
                $parametros[] = $datos[$columna];
            }
        }
        if ($asignaciones === []) {
            return;
        }
        $parametros[] = $id;
        $this->pdo->prepare('UPDATE usuarios SET ' . implode(', ', $asignaciones) . ' WHERE pkUsuario = ?')
            ->execute($parametros);
    }

    public function actualizarContrasena(int $id, string $hash): void
    {
        $this->pdo->prepare('UPDATE usuarios SET contrasena = ? WHERE pkUsuario = ?')->execute([$hash, $id]);
    }

    public function cambiarEstado(int $id, string $estado, ?int $revisorId = null): void
    {
        if ($revisorId === null) {
            $this->pdo->prepare('UPDATE usuarios SET estado = ? WHERE pkUsuario = ?')->execute([$estado, $id]);
            return;
        }
        $this->pdo->prepare('UPDATE usuarios SET estado = ?, fkRevisor = ?, revisado_en = ? WHERE pkUsuario = ?')
            ->execute([$estado, $revisorId, Fecha::ahoraBd(), $id]);
    }

    public function listar(int $institucionId, array $filtros, int $desplazamiento, int $limite): array
    {
        $condiciones = ['u.fkInstitucion = ?'];
        $parametros = [$institucionId];

        if (!empty($filtros['estado'])) {
            $condiciones[] = 'u.estado = ?';
            $parametros[] = $filtros['estado'];
        }
        if (!empty($filtros['rol'])) {
            $condiciones[] = 'u.rol = ?';
            $parametros[] = $filtros['rol'];
        }
        if (!empty($filtros['buscar'])) {
            $condiciones[] = "(CONCAT(u.nombre, ' ', u.apellido) LIKE ? OR u.correo LIKE ?)";
            $patron = '%' . addcslashes((string) $filtros['buscar'], '%_\\') . '%';
            $parametros[] = $patron;
            $parametros[] = $patron;
        }
        $where = ' WHERE ' . implode(' AND ', $condiciones);

        $total = $this->pdo->prepare('SELECT COUNT(*) FROM usuarios u' . $where);
        $total->execute($parametros);

        $consulta = $this->pdo->prepare(
            self::SELECT . $where . ' ORDER BY u.apellido, u.nombre LIMIT ' . (int) $limite . ' OFFSET ' . (int) $desplazamiento
        );
        $consulta->execute($parametros);

        $usuarios = array_map([Usuario::class, 'desdeFila'], $consulta->fetchAll());
        return [$usuarios, (int) $total->fetchColumn()];
    }

    public function idsAdministrativosActivos(int $institucionId): array
    {
        $consulta = $this->pdo->prepare('SELECT pkUsuario FROM usuarios WHERE fkInstitucion = ? AND rol = ? AND estado = ?');
        $consulta->execute([$institucionId, Constantes::ROL_ADMINISTRATIVO, Constantes::ESTADO_ACTIVO]);
        return array_map('intval', $consulta->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @param list<mixed> $parametros */
    private function uno(string $sql, array $parametros): ?Usuario
    {
        $consulta = $this->pdo->prepare($sql);
        $consulta->execute($parametros);
        $fila = $consulta->fetch();
        return $fila === false ? null : Usuario::desdeFila($fila);
    }
}
