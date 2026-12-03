<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\ApiException;
use App\Models\Usuario;
use App\Repositories\CatalogoAccesoRepository;
use App\Repositories\NotificacionRepository;
use App\Repositories\TokenRepository;
use App\Repositories\UsuarioRepository;
use App\Support\Constantes;
use App\Support\Transaccion;

/**
 * Administración de usuarios de una institución (rol ADMINISTRATIVO) y perfil propio.
 * Todas las operaciones se limitan a la institución de quien las hace (Guía 3.5).
 */
final class UsuarioService
{
    public function __construct(
        private readonly UsuarioRepository $usuarios,
        private readonly TokenRepository $tokens,
        private readonly CatalogoAccesoRepository $catalogo,
        private readonly NotificacionRepository $notificaciones
    ) {
    }

    /**
     * @param array{estado?: ?string, rol?: ?string, buscar?: ?string} $filtros
     * @return array{0: list<array>, 1: int}
     */
    public function listar(Usuario $admin, array $filtros, int $desplazamiento, int $limite): array
    {
        [$usuarios, $total] = $this->usuarios->listar($admin->institucionId, $filtros, $desplazamiento, $limite);
        return [array_map(static fn (Usuario $u): array => $u->aArreglo(), $usuarios), $total];
    }

    public function obtener(Usuario $admin, int $id): Usuario
    {
        return $this->usuarios->buscarEnInstitucion($id, $admin->institucionId) ?? throw ApiException::noEncontrado(
            'No encontramos ese usuario en tu institución.'
        );
    }

    /** Activa o desactiva una cuenta (no aplica a solicitudes pendientes o rechazadas). */
    public function cambiarEstado(Usuario $admin, int $id, string $estado): Usuario
    {
        $usuario = $this->obtener($admin, $id);
        if ($usuario->id === $admin->id) {
            throw ApiException::validacion(['estado' => 'No puedes desactivar tu propia cuenta.']);
        }
        if (!in_array($usuario->estado, [Constantes::ESTADO_ACTIVO, Constantes::ESTADO_INACTIVO], true)) {
            throw ApiException::conflicto(
                'ESTADO_NO_PERMITIDO',
                'Esta cuenta es una solicitud. Acéptala o recházala desde Solicitudes.'
            );
        }

        Transaccion::ejecutar(function () use ($usuario, $estado): void {
            $this->usuarios->cambiarEstado($usuario->id, $estado);
            if ($estado === Constantes::ESTADO_INACTIVO) {
                $this->tokens->revocarTodos($usuario->id);
            }
        });
        return $this->usuarios->buscarPorId($usuario->id);
    }

    /** Acepta una solicitud pendiente; el administrador puede ajustar el rol solicitado. */
    public function aceptarSolicitud(Usuario $admin, int $id, ?string $rol): Usuario
    {
        $usuario = $this->obtenerSolicitudPendiente($admin, $id);
        if ($rol !== null && $rol !== $usuario->rol) {
            $this->validarRolAsignable($rol);
            $this->usuarios->actualizarDatos($usuario->id, ['rol' => $rol]);
        }
        $this->usuarios->cambiarEstado($usuario->id, Constantes::ESTADO_ACTIVO, $admin->id);
        $this->notificaciones->eliminarPorClave("solicitud:{$usuario->id}:"); // ya se respondió
        return $this->usuarios->buscarPorId($usuario->id);
    }

    public function rechazarSolicitud(Usuario $admin, int $id): Usuario
    {
        $usuario = $this->obtenerSolicitudPendiente($admin, $id);
        $this->usuarios->cambiarEstado($usuario->id, Constantes::ESTADO_RECHAZADO, $admin->id);
        $this->notificaciones->eliminarPorClave("solicitud:{$usuario->id}:"); // ya se respondió
        return $this->usuarios->buscarPorId($usuario->id);
    }

    /** @param array{nombre: string, apellido: string, telefono: ?string} $datos */
    public function actualizarPerfil(Usuario $usuario, array $datos): Usuario
    {
        // El nombre tomado de Google no se edita (como el correo)
        $this->usuarios->actualizarDatos($usuario->id, $usuario->nombreDeGoogle
            ? ['telefono' => $datos['telefono']]
            : ['nombre' => $datos['nombre'], 'apellido' => $datos['apellido'] ?? '', 'telefono' => $datos['telefono']]);
        return $this->usuarios->buscarPorId($usuario->id);
    }

    private function obtenerSolicitudPendiente(Usuario $admin, int $id): Usuario
    {
        $usuario = $this->obtener($admin, $id);
        if ($usuario->estado !== Constantes::ESTADO_PENDIENTE) {
            throw ApiException::conflicto('SOLICITUD_YA_REVISADA', 'Esta solicitud ya fue revisada.');
        }
        return $usuario;
    }

    private function validarRolAsignable(string $rol): void
    {
        if (!in_array($rol, Constantes::ROLES_ALTA_ADMINISTRADOR, true)) {
            throw ApiException::validacion(['rol' => 'Selecciona un rol de la lista.']);
        }
    }
}
