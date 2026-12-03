<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Constantes;
use App\Support\Fecha;

/**
 * Usuario del sistema. Nunca expone la contraseña.
 */
final class Usuario
{
    public function __construct(
        public readonly int $id,
        public readonly string $nombre,
        public readonly string $apellido,
        public readonly string $correo,
        public readonly ?string $contrasenaHash,   // null = cuenta creada con Google
        public readonly string $rol,
        public readonly ?string $telefono,
        public readonly int $institucionId,
        public readonly string $institucionNombre,
        public readonly bool $institucionActiva,
        public readonly string $estado,
        public readonly ?string $creadoEn,
        public readonly ?string $revisadoEn,
        public readonly ?string $googleSub = null,
        public readonly ?string $googleCorreo = null,
        public readonly bool $nombreDeGoogle = false   // nombre y apellido tomados de Google (no se editan)
    ) {
    }

    /** @param array<string, mixed> $fila fila de PdoUsuarioRepository */
    public static function desdeFila(array $fila): self
    {
        return new self(
            (int) $fila['pkUsuario'],
            (string) $fila['nombre'],
            (string) $fila['apellido'],
            (string) $fila['correo'],
            $fila['contrasena'] !== null ? (string) $fila['contrasena'] : null,
            (string) $fila['rol'],
            $fila['telefono'] !== null ? (string) $fila['telefono'] : null,
            (int) $fila['fkInstitucion'],
            (string) ($fila['institucion_nombre'] ?? ''),
            (bool) ($fila['institucion_activa'] ?? true),
            (string) $fila['estado'],
            $fila['creado_en'] !== null ? (string) $fila['creado_en'] : null,
            $fila['revisado_en'] !== null ? (string) $fila['revisado_en'] : null,
            isset($fila['google_sub']) ? (string) $fila['google_sub'] : null,
            isset($fila['google_correo']) ? (string) $fila['google_correo'] : null,
            (bool) ($fila['nombre_google'] ?? false)
        );
    }

    public function esActivo(): bool
    {
        return $this->estado === Constantes::ESTADO_ACTIVO;
    }

    public function tieneRol(string ...$roles): bool
    {
        return in_array($this->rol, $roles, true);
    }

    /** Las cuentas creadas con Google no tienen contraseña hasta que la crean con un código. */
    public function tieneContrasena(): bool
    {
        return $this->contrasenaHash !== null && $this->contrasenaHash !== '';
    }

    /** Representación pública para la API (camelCase). */
    public function aArreglo(): array
    {
        return [
            'id'                     => $this->id,
            'nombre'                 => $this->nombre,
            'apellido'               => $this->apellido,
            'correo'          => $this->correo,
            'rol'                    => $this->rol,
            'rolEtiqueta'            => Constantes::ETIQUETAS_ROL[$this->rol] ?? $this->rol,
            'telefono'               => $this->telefono,
            'estado'                 => $this->estado,
            'institucion'            => ['id' => $this->institucionId, 'nombre' => $this->institucionNombre],
            'googleCorreo'           => $this->googleCorreo,   // null = sin cuenta de Google vinculada
            'tieneContrasena'        => $this->tieneContrasena(),
            'nombreDeGoogle'         => $this->nombreDeGoogle,   // true = nombre y apellido no se pueden editar
            'creadoEn'               => Fecha::aIso($this->creadoEn),
            'revisadoEn'             => Fecha::aIso($this->revisadoEn),
        ];
    }
}
