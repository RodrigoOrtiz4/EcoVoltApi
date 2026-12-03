<?php

declare(strict_types=1);

namespace App\Http;

use App\Support\Contrasena;
use App\Support\Fecha;
use App\Support\Texto;

/**
 * Validación de entradas (RNF-S-003). Acumula un error por campo y, al
 * final, lanza ApiException 422 con todos los campos inválidos.
 *
 * Las reglas de longitud reflejan las columnas de la base (Guía 2.6 d):
 * nombre y apellido 30, correo 50, teléfono 10.
 *
 *   $v = new Validador($request->cuerpo());
 *   $v->texto('nombre', 'tu nombre', 1, 30)->correo('correo');
 *   $v->validar();
 *   $nombre = $v->valor('nombre');
 */
final class Validador
{
    /** @var array<string, string> */
    private array $errores = [];
    /** @var array<string, mixed> */
    private array $limpios = [];

    /** @param array<string, mixed> $datos */
    public function __construct(private readonly array $datos)
    {
    }

    /** Texto obligatorio (u opcional) con longitud mínima y máxima en caracteres. */
    public function texto(string $campo, string $nombreLegible, int $min, int $max, bool $obligatorio = true): self
    {
        $valor = $this->cadena($campo);
        if ($valor === null || $valor === '') {
            if ($obligatorio) {
                $this->error($campo, "Ingresa {$nombreLegible}.");
            } else {
                $this->limpios[$campo] = null;
            }
            return $this;
        }
        $longitud = mb_strlen($valor);
        if ($longitud < $min) {
            $this->error($campo, "Debe tener al menos {$min} caracteres.");
        } elseif ($longitud > $max) {
            $this->error($campo, "Debe tener como máximo {$max} caracteres.");
        } else {
            $this->limpios[$campo] = $valor;
        }
        return $this;
    }

    /** Correo electrónico con el que se entra (todas las cuentas). Se guarda en minúsculas. */
    public function correo(string $campo = 'correo'): self
    {
        $valor = $this->cadena($campo);
        if ($valor === null || $valor === '') {
            $this->error($campo, 'Ingresa tu correo.');
            return $this;
        }
        $error = Texto::errorCorreo($valor);
        if ($error !== null) {
            $this->error($campo, $error);
        } else {
            $this->limpios[$campo] = Texto::normalizarCorreo($valor);
        }
        return $this;
    }

    /** Contraseña que cumple los 4 requisitos del escritorio. NO se recorta. */
    public function contrasenaNueva(string $campo): self
    {
        $valor = $this->datos[$campo] ?? null;
        if (!is_string($valor) || $valor === '') {
            $this->error($campo, 'Ingresa una contraseña.');
            return $this;
        }
        $error = Contrasena::errorFortaleza($valor);
        if ($error !== null) {
            $this->error($campo, $error);
        } else {
            $this->limpios[$campo] = $valor;
        }
        return $this;
    }

    /** Contraseña existente (solo se exige que venga). */
    public function contrasena(string $campo, string $mensaje = 'Ingresa tu contraseña.'): self
    {
        $valor = $this->datos[$campo] ?? null;
        if (!is_string($valor) || $valor === '' || strlen($valor) > 200) {
            $this->error($campo, $mensaje);
        } else {
            $this->limpios[$campo] = $valor;
        }
        return $this;
    }

    /** Teléfono opcional de 10 dígitos. */
    /** Teléfono de 10 dígitos (se aceptan espacios y guiones). Es obligatorio para todos los usuarios. */
    public function telefono(string $campo = 'telefono'): self
    {
        $valor = $this->cadena($campo);
        if ($valor === null || $valor === '') {
            $this->error($campo, 'Ingresa el teléfono (10 dígitos).');
            return $this;
        }
        $digitos = preg_replace('/[\s-]/', '', $valor) ?? '';
        if (!preg_match('/^\d{10}$/', $digitos)) {
            $this->error($campo, 'El teléfono debe tener 10 dígitos.');
        } else {
            $this->limpios[$campo] = $digitos;
        }
        return $this;
    }

    public function entero(string $campo, string $nombreLegible, int $min = 1, ?int $max = null, bool $obligatorio = true): self
    {
        $valor = $this->datos[$campo] ?? null;
        if ($valor === null || $valor === '') {
            if ($obligatorio) {
                $this->error($campo, "Selecciona {$nombreLegible}.");
            } else {
                $this->limpios[$campo] = null;
            }
            return $this;
        }
        $opciones = ['min_range' => $min] + ($max !== null ? ['max_range' => $max] : []);
        $entero = filter_var($valor, FILTER_VALIDATE_INT, ['options' => $opciones]);
        if ($entero === false) {
            $this->error($campo, "Selecciona {$nombreLegible} válido.");
        } else {
            $this->limpios[$campo] = $entero;
        }
        return $this;
    }

    /**
     * Número con como máximo $decimales decimales, dentro de [$min, $max] (columnas DECIMAL).
     * $minExclusivo = true exige que sea mayor que $min (p. ej. potencia > 0).
     */
    public function decimal(string $campo, string $nombreLegible, float $min, float $max, int $decimales = 2, bool $obligatorio = true, bool $minExclusivo = false): self
    {
        $valor = $this->datos[$campo] ?? null;
        if ($valor === null || $valor === '') {
            if ($obligatorio) {
                $this->error($campo, "Ingresa {$nombreLegible}.");
            } else {
                $this->limpios[$campo] = null;
            }
            return $this;
        }
        if ((!is_int($valor) && !is_float($valor) && !is_string($valor)) || !is_numeric($valor)) {
            $this->error($campo, "Ingresa {$nombreLegible} con números.");
            return $this;
        }
        $numero = (float) $valor;
        $fuera = $minExclusivo ? $numero <= $min : $numero < $min;
        if ($fuera || $numero > $max) {
            $limite = $minExclusivo ? 'mayor que ' . self::numero($min) : 'de ' . self::numero($min);
            $this->error($campo, ucfirst($nombreLegible) . " debe ser {$limite} a " . self::numero($max) . '.');
        } elseif (abs(round($numero, $decimales) - $numero) > 0.000001) {
            // Tolerancia: 0.1 + 0.2 no es exactamente 0.3 en coma flotante.
            $this->error($campo, ucfirst($nombreLegible) . ($decimales === 0 ? ' debe ser un número entero.'
                : " debe tener como máximo {$decimales} " . ($decimales === 1 ? 'decimal' : 'decimales') . '.'));
        } else {
            $this->limpios[$campo] = $decimales === 0 ? (int) round($numero) : round($numero, $decimales);
        }
        return $this;
    }

    /** Fecha AAAA-MM-DD válida; con $noFutura no acepta fechas después de hoy (zona local). */
    public function fecha(string $campo, string $nombreLegible, bool $noFutura = true): self
    {
        $valor = $this->cadena($campo);
        if ($valor === null || $valor === '') {
            $this->error($campo, "Ingresa {$nombreLegible}.");
            return $this;
        }
        $fecha = \DateTimeImmutable::createFromFormat('!Y-m-d', $valor, Fecha::zonaLocal());
        if ($fecha === false || $fecha->format('Y-m-d') !== $valor) {
            $this->error($campo, ucfirst($nombreLegible) . ' debe tener el formato AAAA-MM-DD.');
        } elseif ($noFutura && $valor > Fecha::ahora()->setTimezone(Fecha::zonaLocal())->format('Y-m-d')) {
            $this->error($campo, ucfirst($nombreLegible) . ' no puede ser posterior a hoy.');
        } else {
            $this->limpios[$campo] = $valor;
        }
        return $this;
    }

    /** Marca un error en un campo desde fuera (reglas que dependen de otros datos). */
    public function errorEn(string $campo, string $mensaje): self
    {
        $this->error($campo, $mensaje);
        return $this;
    }

    public function tieneError(string $campo): bool
    {
        return isset($this->errores[$campo]);
    }

    private static function numero(float $n): string
    {
        return rtrim(rtrim(number_format($n, 4, '.', ','), '0'), '.');
    }

    /** @param list<string> $permitidos */
    public function enLista(string $campo, array $permitidos, string $mensaje, bool $obligatorio = true): self
    {
        $valor = $this->cadena($campo);
        if ($valor === null || $valor === '') {
            if ($obligatorio) {
                $this->error($campo, $mensaje);
            } else {
                $this->limpios[$campo] = null;
            }
            return $this;
        }
        if (!in_array($valor, $permitidos, true)) {
            $this->error($campo, $mensaje);
        } else {
            $this->limpios[$campo] = $valor;
        }
        return $this;
    }

    /** Comprueba que dos campos sean iguales (p. ej. confirmar contraseña). */
    public function coincide(string $campo, string $campoOriginal, string $mensaje): self
    {
        if (isset($this->errores[$campoOriginal])) {
            return $this;
        }
        if (($this->datos[$campo] ?? null) !== ($this->datos[$campoOriginal] ?? null)) {
            $this->error($campo, $mensaje);
        }
        return $this;
    }

    /** @throws ApiException si hay errores */
    public function validar(): void
    {
        if ($this->errores !== []) {
            throw ApiException::validacion($this->errores);
        }
    }

    public function valor(string $campo): mixed
    {
        return $this->limpios[$campo] ?? null;
    }

    /** @return array<string, mixed> */
    public function valores(): array
    {
        return $this->limpios;
    }

    private function cadena(string $campo): ?string
    {
        $valor = $this->datos[$campo] ?? null;
        if ($valor === null) {
            return null;
        }
        if (!is_string($valor) && !is_int($valor) && !is_float($valor)) {
            return '';
        }
        return Texto::limpiar((string) $valor);
    }

    private function error(string $campo, string $mensaje): void
    {
        $this->errores[$campo] ??= $mensaje;
    }
}
