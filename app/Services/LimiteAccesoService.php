<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\ApiException;
use App\Repositories\IntentoAccesoRepository;
use App\Support\Config;
use App\Support\Fecha;

/**
 * Bloqueo temporal tras varios intentos fallidos (login y recuperación).
 *
 * Se cuenta por correo (aunque la cuenta no exista, para no revelar
 * nada) y por IP (para frenar a quien prueba muchas cuentas distintas).
 */
final class LimiteAccesoService
{
    /** Una IP puede fallar este múltiplo del máximo por correo antes de bloquearse. */
    private const FACTOR_IP = 4;

    private readonly int $intentosMaximos;
    private readonly int $minutosBloqueo;

    public function __construct(private readonly IntentoAccesoRepository $intentos)
    {
        $this->intentosMaximos = Config::entero('ACCESO_INTENTOS_MAXIMOS', 5);
        $this->minutosBloqueo = Config::entero('ACCESO_MINUTOS_BLOQUEO', 15);
    }

    /**
     * @param ?string $mensaje aviso propio de la acción (con {minutos}); sin él, el de intentos fallidos
     * @throws ApiException 429 si el correo o la IP están bloqueados
     */
    public function verificar(string $tipo, string $correo, string $ip, ?string $mensaje = null): void
    {
        $desde = Fecha::haceMinutosBd($this->minutosBloqueo);
        if (
            $this->intentos->fallidosDeCorreo($tipo, $correo, $desde) >= $this->intentosMaximos
            || $this->intentos->fallidosDeIp($tipo, $ip, $desde) >= $this->intentosMaximos * self::FACTOR_IP
        ) {
            throw ApiException::demasiadosIntentos($this->minutosBloqueo, $mensaje);
        }
    }

    public function registrarFallo(string $tipo, string $correo, string $ip): void
    {
        $this->intentos->registrar($tipo, $correo, $ip, false);
    }

    public function registrarExito(string $tipo, string $correo, string $ip): void
    {
        $this->intentos->registrar($tipo, $correo, $ip, true);
    }
}
