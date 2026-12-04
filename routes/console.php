<?php

declare(strict_types=1);

/**
 * Comandos de línea de comandos (como routes/console.php de Laravel). Se ejecutan con artisan:
 *
 *   C:\xampp\php\php.exe api\artisan lecturas:recordar
 */

use App\Providers\Contenedor;
use App\Support\Constantes;
use App\Support\Fecha;

return [
    /**
     * Avisa de lecturas del medidor faltantes (RF-013).
     *
     * Si ya pasó la hora límite (inicio: martes 12:00; cierre: viernes 20:00, hora local; el margen cubre
     * feriados) y no hay lectura de ese tipo en la semana, crea un aviso para cada Responsable de lectura y
     * cada Administrativo activo. No repite el mismo aviso (clave única).
     *
     * Cada hora: en Docker (Railway) la corre el comando «programador»; en Windows, el Programador de tareas:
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

        echo (new DateTimeImmutable('now', Fecha::zonaLocal()))->format('Y-m-d H:i') . " Revisión de lecturas terminada ({$avisos} avisos procesados).\n";
    },

    /**
     * Respaldo nocturno de cada institución activa (se conservan los últimos 7 de cada una).
     * Si alguna falla, sus Administrativos reciben un aviso y el comando termina con código 1.
     * Con un número, solo esa institución:  artisan respaldos:generar 3
     *
     * Diario a las 12:00 a. m.: en Docker (Railway) lo corre el comando «programador»; en Windows,
     * el Programador de tareas con  C:\xampp\php\php.exe "C:\xampp\htdocs\EcoVolt\api\artisan" respaldos:generar
     */
    'respaldos:generar' => static function (): void {
        global $argv;
        $solo = isset($argv[2]) && ctype_digit($argv[2]) ? (int) $argv[2] : null;
        $resultado = (new Contenedor())->respaldoService()->generarTodos($solo);
        echo (new DateTimeImmutable('now', Fecha::zonaLocal()))->format('Y-m-d H:i') . " Respaldos generados: {$resultado['generados']}.\n";
        foreach ($resultado['fallidos'] as $f) {
            fwrite(STDERR, "  Falló la institución {$f['institucion']}: {$f['motivo']}\n");
        }
        exit($resultado['fallidos'] === [] ? 0 : 1);
    },

    /**
     * Tareas programadas dentro del contenedor de la API: docker/iniciar.sh lo arranca en segundo plano.
     * (En Railway un servicio cron aparte no serviría: no puede usar el volumen donde van los respaldos.)
     *
     *   - Cada hora (y al arrancar) corre lecturas:recordar: avisa de lecturas del medidor faltantes.
     *     No repite avisos (clave única), así que correrla de más no molesta a nadie.
     *   - Una vez al día, en cuanto pasan las 12:00 a. m. (hora local), corre respaldos:generar. El día de
     *     la última corrida queda en el volumen: un reinicio o un despliegue no repite el respaldo, y si el
     *     contenedor estaba apagado a medianoche, el respaldo se hace en cuanto arranca.
     * Cada tarea corre en su propio proceso: si una falla, el programador sigue.
     */
    'programador' => static function (): void {
        $carpeta = API_RAIZ . '/storage/app/respaldos';
        $marca = $carpeta . '/.ultimo-dia';
        $reintento = 0;
        $ultimaHora = '';
        $artisan = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(API_RAIZ . '/artisan');
        echo 'EcoVolt programador: lecturas faltantes cada hora y respaldos a las 00:00 (' . Fecha::zonaLocal()->getName() . ").\n";
        while (true) {
            $ahora = new DateTimeImmutable('now', Fecha::zonaLocal());
            $hoy = $ahora->format('Y-m-d');
            if ($ahora->format('Y-m-d H') !== $ultimaHora) {
                $ultimaHora = $ahora->format('Y-m-d H');
                passthru($artisan . ' lecturas:recordar');
            }
            $ultimo = is_file($marca) ? trim((string) file_get_contents($marca)) : '';
            if ($ultimo !== $hoy && time() >= $reintento) {
                passthru($artisan . ' respaldos:generar', $codigo);
                // 0: todo bien; 1: alguna institución falló y ya se avisó a sus Administrativos. Otro código:
                // ni siquiera pudo empezar (p. ej. la base no respondía): se reintenta en 15 minutos.
                if ($codigo === 0 || $codigo === 1) {
                    is_dir($carpeta) || @mkdir($carpeta, 0770, true);
                    @file_put_contents($marca, $hoy);
                } else {
                    $reintento = time() + 900;
                }
                // Si corre como root, los archivos deben quedar de Apache, que los lista y guarda la copia previa
                if (function_exists('posix_getuid') && posix_getuid() === 0 && is_dir($carpeta)) {
                    exec('chown -R www-data:www-data ' . escapeshellarg($carpeta));
                }
            }
            sleep(30);
        }
    },
];
