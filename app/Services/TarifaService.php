<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\ApiException;
use App\Models\Usuario;
use App\Repositories\TarifaRepository;
use App\Support\Constantes;
use App\Support\Fecha;
use App\Support\Transaccion;

/**
 * Precios de tarifa CFE editables desde el escritorio, con bitácora de quién
 * cambió qué (Guía 5.3: GET /tarifas | PUT /tarifas/{codigo}).
 *
 * Cada tarifa tiene sus propios campos (escalones, precio por kWh y cargo fijo,
 * o precios horarios); solo se aceptan los campos que ya tiene. Cada valor que
 * cambia queda en la bitácora con el valor anterior y el nuevo; los que llegan
 * iguales no se registran.
 */
final class TarifaService
{
    private const MAX_VALOR = 999_999.9999;  // DECIMAL(10,4)

    public function __construct(private readonly TarifaRepository $repositorio)
    {
    }

    /** @return list<array{codigo: string, precios: array<string, float>}> en el orden del catálogo */
    public function listar(): array
    {
        $porCodigo = [];
        foreach ($this->repositorio->precios() as $p) {
            $porCodigo[$p['codigo']][$p['campo']] = (float) $p['valor'];
        }
        $orden = array_flip(Constantes::TARIFAS);
        uksort($porCodigo, static fn (string $a, string $b): int => ($orden[$a] ?? 99) <=> ($orden[$b] ?? 99) ?: strcmp($a, $b));
        $lista = [];
        foreach ($porCodigo as $codigo => $precios) {
            $lista[] = ['codigo' => (string) $codigo, 'precios' => $precios];
        }
        return $lista;
    }

    public function ver(string $codigo): array
    {
        return ['codigo' => $codigo, 'precios' => $this->precios($codigo)];
    }

    /**
     * PUT /tarifas/{codigo}  { "precios": { "precioBasico": 1.13, ... } }
     * Se pueden mandar solo los campos que cambian.
     */
    public function actualizar(Usuario $usuario, string $codigo, array $cuerpo): array
    {
        $actuales = $this->precios($codigo);
        $nuevos = $cuerpo['precios'] ?? null;
        if (!is_array($nuevos) || $nuevos === [] || array_is_list($nuevos)) {
            throw ApiException::validacion(['precios' => 'Envía los precios como { "campo": valor }.']);
        }

        $errores = [];
        $cambios = [];
        foreach ($nuevos as $campo => $valor) {
            $clave = 'precios.' . $campo;
            if (!array_key_exists($campo, $actuales)) {
                $errores[$clave] = 'La tarifa ' . $codigo . ' no tiene el campo "' . $campo . '". Usa: ' . implode(', ', array_keys($actuales)) . '.';
            } elseif ((!is_int($valor) && !is_float($valor) && !is_string($valor)) || !is_numeric($valor)) {
                $errores[$clave] = 'Ingresa el precio con números.';
            } elseif ((float) $valor < 0 || (float) $valor > self::MAX_VALOR) {
                $errores[$clave] = 'El precio debe ser de 0 a 999,999.9999.';
            } elseif (abs(round((float) $valor, 4) - (float) $valor) > 0.0000001) {
                $errores[$clave] = 'El precio debe tener como máximo 4 decimales.';
            } elseif (abs(round((float) $valor, 4) - $actuales[$campo]) > 0.00001) {
                $cambios[$campo] = round((float) $valor, 4);
            }
        }
        if ($errores !== []) {
            throw ApiException::validacion($errores);
        }

        if ($cambios !== []) {
            $fecha = Fecha::ahoraBd();
            Transaccion::ejecutar(function () use ($usuario, $codigo, $cambios, $actuales, $fecha): void {
                foreach ($cambios as $campo => $valor) {
                    $this->repositorio->actualizarPrecio($codigo, $campo, $valor);
                    $this->repositorio->registrarCambio($usuario->correo, $fecha, $codigo, $campo, $actuales[$campo], $valor);
                }
            });
        }
        return $this->ver($codigo) + ['cambios' => count($cambios)];
    }

    /** @return array{0: list<array<string, mixed>>, 1: int} */
    public function bitacora(?string $codigo, int $desplazamiento, int $limite): array
    {
        if ($codigo !== null && !in_array($codigo, Constantes::TARIFAS, true)) {
            throw ApiException::validacion(['codigo' => 'Selecciona una tarifa de la lista.']);
        }
        [$filas, $total] = $this->repositorio->bitacora($codigo, $desplazamiento, $limite);
        return [array_map(static fn (array $b): array => [
            'id'            => (int) $b['pkBitacoraPrecioTarifa'],
            'usuario'       => $b['correo_usuario'],
            'fecha'         => Fecha::aIso($b['fecha']),
            'codigo'        => $b['codigo_tarifa'],
            'campo'         => $b['campo'],
            'valorAnterior' => (float) $b['valor_anterior'],
            'valorNuevo'    => (float) $b['valor_nuevo'],
        ], $filas), $total];
    }

    /** @return array<string, float> */
    private function precios(string $codigo): array
    {
        $precios = [];
        foreach ($this->repositorio->precios($codigo) as $p) {
            $precios[$p['campo']] = (float) $p['valor'];
        }
        if ($precios === []) {
            throw ApiException::noEncontrado('No encontramos la tarifa ' . $codigo . '.');
        }
        return $precios;
    }
}
