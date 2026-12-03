<?php

declare(strict_types=1);

/**
 * Comandos de línea de comandos (como routes/console.php de Laravel). Se ejecutan con artisan:
 *
 *   C:\xampp\php\php.exe api\artisan lecturas:recordar
 */

use App\Providers\Contenedor;
use App\Support\Constantes;

return [
    /**
     * Avisa de lecturas del medidor faltantes (RF-013).
     *
     * Si ya pasó la hora límite (inicio: martes 12:00; cierre: viernes 20:00, hora local; el margen cubre
     * feriados) y no hay lectura de ese tipo en la semana, crea un aviso para cada Responsable de lectura y
     * cada Administrativo activo. No repite el mismo aviso (clave única).
     *
     * Programarla cada hora en el Programador de tareas de Windows:
     *   Programa:   C:\xampp\php\php.exe
     *   Argumentos: "C:\xampp\htdocs\EcoVolt\api\artisan" lecturas:recordar
     */
    'lecturas:recordar' => static function (): void {
        $contenedor = new Contenedor();
        $medidor = $contenedor->medidorRepository();
        $lecturas = $contenedor->lecturaMedidorService();
        $notificaciones = $contenedor->notificacionRepository();
        $destinatarios = [Constantes::ROL_RESPONSABLE_LECTURA, Constantes::ROL_ADMINISTRATIVO];
        $nombres = ['inicio' => 'inicio', 'cierre' => 'cierre'];

        $avisos = 0;
        foreach ($medidor->institucionesActivas() as $institucionId) {
            // Solo la semana actual: los avisos de semanas pasadas ya se enviaron en su momento.
            foreach ($lecturas->estadoSemanas($institucionId, 1)['semanaActual'] as $tipo => $item) {
                if ($item['estado'] !== 'vencida') {
                    continue;
                }
                $titulo = 'Falta la lectura de ' . $nombres[$tipo];
                $mensaje = "No se ha registrado la lectura de {$nombres[$tipo]} de la semana del {$item['etiqueta']}. Tómala lo antes posible.";
                foreach ($medidor->usuariosActivos($institucionId, $destinatarios) as $usuarioId) {
                    $notificaciones->crear($institucionId, $usuarioId, 'lectura_faltante', $titulo, $mensaje, '/lecturas-medidor',
                        "lectura_faltante:{$item['semana']}:{$tipo}:{$usuarioId}");
                    $avisos++;
                }
            }
        }

        echo date('Y-m-d H:i') . " Revisión de lecturas terminada ({$avisos} avisos procesados).\n";
    },
];
