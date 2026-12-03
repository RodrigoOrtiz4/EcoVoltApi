<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\ApiException;
use App\Models\Usuario;
use App\Repositories\CatalogoAccesoRepository;
use App\Repositories\NotificacionRepository;
use App\Repositories\UsuarioRepository;
use App\Support\Constantes;
use App\Support\Contrasena;
use App\Support\Transaccion;

/**
 * Creación de cuentas desde la web y el móvil.
 *
 *  - Personal (Docente, Operativo, Responsable de lectura): envía una SOLICITUD con la
 *    clave de su institución; queda PENDIENTE hasta que un administrador la acepte.
 *  - Alumno: se registra con el CÓDIGO DE SU GRUPO (RF-005); queda activo al instante.
 *
 * Las dos se pueden crear con Google (AccesoGoogleService): entonces llegan sin contraseña
 * y con `google` = [sub, correo], y el correo de la cuenta es el de Google.
 */
final class CuentaService
{
    public function __construct(
        private readonly UsuarioRepository $usuarios,
        private readonly CatalogoAccesoRepository $catalogo,
        private readonly NotificacionRepository $notificaciones
    ) {
    }

    /**
     * @param array{nombre: string, apellido: string, correo: string, contrasena: ?string, rol: string,
     *              telefono: ?string, claveInstitucion: ?string, institucionId: ?int, google?: array{0: string, 1: string}, nombreDeGoogle?: bool} $datos
     */
    public function solicitarCuenta(array $datos): Usuario
    {
        // La web y el móvil identifican la institución con su clave; el escritorio la
        // elige de la lista (GET /instituciones) y manda su id.
        if (($datos['institucionId'] ?? null) !== null) {
            $institucion = $this->catalogo->institucionActivaPorId((int) $datos['institucionId']);
            if ($institucion === null) {
                throw ApiException::validacion(['institucionId' => 'Selecciona tu institución de la lista.']);
            }
        } else {
            $institucion = $this->catalogo->institucionPorClave(strtoupper((string) $datos['claveInstitucion']));
            if ($institucion === null) {
                throw ApiException::validacion([
                    'claveInstitucion' => 'No encontramos una institución con esa clave. Pídela al administrador de tu escuela.',
                ]);
            }
        }
        if (!in_array($datos['rol'], Constantes::ROLES_SOLICITABLES, true)) {
            throw ApiException::validacion(['rol' => 'Selecciona un rol de la lista.']);
        }
        $this->verificarCorreoLibre($datos['correo']);
        $institucionId = (int) $institucion['pkInstitucion'];

        $id = Transaccion::ejecutar(function () use ($datos, $institucionId): int {
            $id = $this->usuarios->crear([
                'nombre'              => $datos['nombre'],
                'apellido'            => $datos['apellido'],
                'correo'       => $datos['correo'],
                'contrasena'          => self::hashOpcional($datos['contrasena']),
                'google_sub'          => $datos['google'][0] ?? null,
                'google_correo'       => $datos['google'][1] ?? null,
                'nombre_google'       => $datos['nombreDeGoogle'] ?? false,
                'rol'                 => $datos['rol'],
                'telefono'            => $datos['telefono'],
                'fkInstitucion'       => $institucionId,
                'estado'              => Constantes::ESTADO_PENDIENTE,
            ]);
            $this->avisarAdministradores($institucionId, $id, $datos['nombre'] . ' ' . $datos['apellido'], $datos['rol']);
            return $id;
        });

        return $this->usuarios->buscarPorId($id);
    }

    /**
     * Alta de una institución nueva con su primer Administrativo (solo desde el escritorio).
     * La cuenta queda ACTIVA; la clave para solicitudes es opcional.
     *
     * @param array{nombreInstitucion: string, giro: string, claveInstitucion: ?string, nombre: string,
     *              apellido: string, correo: string, contrasena: string, telefono: ?string} $datos
     * @return array{institucion: array{id: int, nombre: string, giro: string, clave: ?string}, usuario: Usuario}
     */
    public function registrarInstitucion(array $datos): array
    {
        $errores = [];
        if ($this->catalogo->existeNombreInstitucion($datos['nombreInstitucion'])) {
            $errores['nombreInstitucion'] = 'Esa institución ya está registrada. Selecciónala de la lista en "¿Tu institución ya está registrada?".';
        }
        $clave = $datos['claveInstitucion'] !== null ? strtoupper($datos['claveInstitucion']) : null;
        if ($clave !== null && $this->catalogo->existeClaveInstitucion($clave)) {
            $errores['claveInstitucion'] = 'Esa clave ya la usa otra institución. Elige otra.';
        }
        if ($this->usuarios->existeCorreo($datos['correo'])) {
            $errores['correo'] = 'Ya existe una cuenta con ese correo. Usa otro o inicia sesión.';
        }
        if ($errores !== []) {
            throw ApiException::validacion($errores);
        }

        [$institucionId, $usuarioId] = Transaccion::ejecutar(function () use ($datos, $clave): array {
            $institucionId = $this->catalogo->crearInstitucion($datos['nombreInstitucion'], $datos['giro'], $clave);
            $usuarioId = $this->usuarios->crear([
                'nombre'              => $datos['nombre'],
                'apellido'            => $datos['apellido'],
                'correo'              => $datos['correo'],
                'contrasena'          => Contrasena::hash($datos['contrasena']),
                'rol'                 => Constantes::ROL_ADMINISTRATIVO,
                'telefono'            => $datos['telefono'],
                'fkInstitucion'       => $institucionId,
                'estado'              => Constantes::ESTADO_ACTIVO,
            ]);
            return [$institucionId, $usuarioId];
        });

        return [
            'institucion' => ['id' => $institucionId, 'nombre' => $datos['nombreInstitucion'], 'giro' => $datos['giro'], 'clave' => $clave],
            'usuario'     => $this->usuarios->buscarPorId($usuarioId),
        ];
    }

    /** @return list<array{id: int, nombre: string, giro: string}> instituciones activas (registro del escritorio) */
    public function instituciones(): array
    {
        return array_map(
            static fn (array $i): array => ['id' => (int) $i['pkInstitucion'], 'nombre' => $i['nombre'], 'giro' => $i['giro']],
            $this->catalogo->institucionesActivas()
        );
    }

    /**
     * @param array{nombre: string, apellido: string, telefono: string, correo: string, contrasena: ?string,
     *              codigoGrupo: string, google?: array{0: string, 1: string}, nombreDeGoogle?: bool} $datos
     * @return array{usuario: array, grupo: array{id: int, nombre: string, grado: string}}
     */
    public function registrarAlumno(array $datos): array
    {
        $grupo = $this->catalogo->grupoActivoPorCodigo(strtoupper($datos['codigoGrupo']));
        if ($grupo === null) {
            throw ApiException::validacion(['codigoGrupo' => 'El código del grupo no existe. Pídelo a tu docente.']);
        }
        $this->verificarCorreoLibre($datos['correo']);

        $id = Transaccion::ejecutar(function () use ($datos, $grupo): int {
            $id = $this->usuarios->crear([
                'nombre'              => $datos['nombre'],
                'apellido'            => $datos['apellido'],
                'correo'       => $datos['correo'],
                'contrasena'          => self::hashOpcional($datos['contrasena']),
                'google_sub'          => $datos['google'][0] ?? null,
                'google_correo'       => $datos['google'][1] ?? null,
                'nombre_google'       => $datos['nombreDeGoogle'] ?? false,
                'rol'                 => Constantes::ROL_ALUMNO,
                'telefono'            => $datos['telefono'],
                'fkInstitucion'       => (int) $grupo['fkInstitucion'],
                'estado'              => Constantes::ESTADO_ACTIVO,
            ]);
            $this->catalogo->inscribirAlumno($id, (int) $grupo['pkGrupo']);
            return $id;
        });

        return [
            'usuario' => $this->usuarios->buscarPorId($id)->aArreglo(),
            'grupo'   => ['id' => (int) $grupo['pkGrupo'], 'nombre' => $grupo['nombre'], 'grado' => $grupo['grado']],
        ];
    }

    private static function hashOpcional(?string $contrasena): ?string
    {
        return $contrasena !== null ? Contrasena::hash($contrasena) : null;
    }

    private function verificarCorreoLibre(string $correo): void
    {
        if ($this->usuarios->existeCorreo($correo)) {
            throw ApiException::conflicto(
                'CORREO_EN_USO',
                'Ya existe una cuenta con ese correo.',
                ['correo' => 'Ya existe una cuenta con ese correo. Usa otro o inicia sesión.']
            );
        }
    }

    private function avisarAdministradores(int $institucionId, int $solicitanteId, string $nombre, string $rol): void
    {
        $etiqueta = Constantes::ETIQUETAS_ROL[$rol] ?? $rol;
        foreach ($this->usuarios->idsAdministrativosActivos($institucionId) as $adminId) {
            $this->notificaciones->crear(
                $institucionId,
                $adminId,
                'solicitud_cuenta',
                'Nueva solicitud de cuenta',
                "{$nombre} solicita acceso como {$etiqueta}.",
                '/usuarios/solicitudes',
                "solicitud:{$solicitanteId}:{$adminId}"
            );
        }
    }
}
