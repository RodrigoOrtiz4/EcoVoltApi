<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\ApiException;
use App\Http\Request;
use App\Http\Response;
use App\Repositories\DispositivoRepository;

/**
 * Teléfonos que reciben notificaciones push (guía 7.9). Los usa la app móvil:
 *   POST   /dispositivos        { fid, plataforma }   al iniciar sesión o abrir la app
 *   DELETE /dispositivos/{fid}                         al cerrar sesión
 */
final class DispositivoController
{
    private const PLATAFORMAS = ['android', 'ios'];

    public function __construct(private readonly DispositivoRepository $dispositivos)
    {
    }

    public function registrar(Request $request): Response
    {
        $fid = $request->entrada('fid');
        $plataforma = $request->entrada('plataforma', 'android');
        $campos = [];
        if (!self::fidValido($fid)) {
            $campos['fid'] = 'Envía el identificador del teléfono que entrega Firebase.';
        }
        if (!in_array($plataforma, self::PLATAFORMAS, true)) {
            $campos['plataforma'] = 'La plataforma debe ser android o ios.';
        }
        if ($campos !== []) {
            throw ApiException::validacion($campos);
        }
        $this->dispositivos->registrar($request->usuario()->id, $fid, $plataforma);
        return Response::ok(['mensaje' => 'Este teléfono recibirá tus avisos.']);
    }

    public function eliminar(Request $request): Response
    {
        $fid = (string) $request->parametro('fid');
        if (!self::fidValido($fid) || !$this->dispositivos->eliminar($request->usuario()->id, $fid)) {
            throw ApiException::noEncontrado('Este teléfono no estaba dado de alta.');
        }
        return Response::sinContenido();
    }

    private static function fidValido(mixed $fid): bool
    {
        return is_string($fid) && preg_match('/^[A-Za-z0-9_:\-]{10,255}$/', $fid) === 1;
    }
}
