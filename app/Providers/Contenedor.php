<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\AnalisisController;
use App\Http\Controllers\AprendizajeController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CuentaController;
use App\Http\Controllers\DispositivoController;
use App\Http\Controllers\GoogleController;
use App\Http\Controllers\InventarioController;
use App\Http\Controllers\LecturaCfeController;
use App\Http\Controllers\MedidorController;
use App\Http\Controllers\NotificacionController;
use App\Http\Controllers\RespaldoController;
use App\Http\Controllers\RecuperacionController;
use App\Http\Controllers\ReporteController;
use App\Http\Controllers\RetoController;
use App\Http\Controllers\SaludController;
use App\Http\Controllers\UsuarioController;
use App\Repositories\CatalogoAccesoRepository;
use App\Repositories\MedidorRepository;
use App\Repositories\PdoMedidorRepository;
use App\Repositories\PdoReporteRepository;
use App\Repositories\PdoAnalisisRepository;
use App\Repositories\PdoInventarioRepository;
use App\Repositories\PdoLecturaCfeRepository;
use App\Repositories\PdoTarifaRepository;
use App\Repositories\PdoCursoRepository;
use App\Repositories\PdoGrupoRepository;
use App\Repositories\PdoProgresoRepository;
use App\Repositories\PdoRetoRepository;
use App\Repositories\DispositivoRepository;
use App\Repositories\NotificacionConPush;
use App\Repositories\NotificacionRepository;
use App\Repositories\PdoDispositivoRepository;
use App\Repositories\PdoCatalogoAccesoRepository;
use App\Repositories\PdoIntentoAccesoRepository;
use App\Repositories\PdoNotificacionRepository;
use App\Repositories\PdoRespaldoRepository;
use App\Repositories\PdoRecuperacionRepository;
use App\Repositories\PdoTokenRepository;
use App\Repositories\PdoUsuarioRepository;
use App\Repositories\TokenRepository;
use App\Repositories\UsuarioRepository;
use App\Services\AccesoGoogleService;
use App\Services\AnalisisService;
use App\Services\AprendizajeService;
use App\Services\AvanceService;
use App\Services\CursoService;
use App\Services\GrupoService;
use App\Services\AlertaService;
use App\Services\ConsumoSemanalService;
use App\Services\LecturaMedidorService;
use App\Services\AuthService;
use App\Services\CuentaService;
use App\Services\InventarioService;
use App\Services\LecturaCfeService;
use App\Services\TarifaService;
use App\Services\LimiteAccesoService;
use App\Services\RecuperacionService;
use App\Services\ReporteEstadisticasService;
use App\Services\ReporteService;
use App\Services\RespaldoService;
use App\Services\RetoService;
use App\Services\UsuarioService;
use App\Support\ArchivosRespaldo;
use App\Support\Config;
use App\Support\EnvioPush;
use App\Support\TokenGoogle;
use App\Support\Fotos;
use LogicException;

/**
 * Inyección de dependencias manual (como en el escritorio): aquí, y solo aquí,
 * se decide qué implementación concreta usa cada servicio. Todo se crea
 * bajo demanda y una sola vez por solicitud.
 */
final class Contenedor
{
    /** @var array<string, object> */
    private array $instancias = [];

    // ------------------------------------------------------------ controladores

    public function controlador(string $clase): object
    {
        return $this->unico($clase, fn (): object => match ($clase) {
            SaludController::class        => new SaludController(),
            AuthController::class         => new AuthController($this->authService(), $this->usuarioService()),
            CuentaController::class       => new CuentaController($this->cuentaService()),
            GoogleController::class       => new GoogleController($this->accesoGoogleService()),
            RecuperacionController::class => new RecuperacionController($this->recuperacionService()),
            UsuarioController::class      => new UsuarioController($this->usuarioService()),
            AnalisisController::class     => new AnalisisController(new AnalisisService(new PdoAnalisisRepository())),
            MedidorController::class      => new MedidorController($this->lecturaMedidorService(), $this->alertaService()),
            NotificacionController::class => new NotificacionController($this->notificacionRepository()),
            DispositivoController::class  => new DispositivoController($this->dispositivoRepository()),
            ReporteController::class      => new ReporteController($this->reporteService(), new ReporteEstadisticasService(new PdoReporteRepository())),
            AprendizajeController::class  => $this->aprendizajeController(),
            RetoController::class         => new RetoController($this->retoService()),
            RespaldoController::class     => new RespaldoController($this->respaldoService()),
            InventarioController::class   => new InventarioController(new InventarioService(new PdoInventarioRepository())),
            LecturaCfeController::class   => new LecturaCfeController(
                new LecturaCfeService(new PdoLecturaCfeRepository()),
                new TarifaService(new PdoTarifaRepository())
            ),
            default                       => throw new LogicException("Controlador no registrado: {$clase}"),
        });
    }

    // ---------------------------------------------------------------- servicios

    public function authService(): AuthService
    {
        return $this->unico(AuthService::class, fn () => new AuthService(
            $this->usuarioRepository(),
            $this->tokenRepository(),
            $this->limiteAccesoService()
        ));
    }

    public function cuentaService(): CuentaService
    {
        return $this->unico(CuentaService::class, fn () => new CuentaService(
            $this->usuarioRepository(),
            $this->catalogoAccesoRepository(),
            $this->notificacionRepository()
        ));
    }

    public function recuperacionService(): RecuperacionService
    {
        return $this->unico(RecuperacionService::class, fn () => new RecuperacionService(
            $this->usuarioRepository(),
            new PdoRecuperacionRepository(),
            $this->tokenRepository(),
            $this->limiteAccesoService()
        ));
    }

    public function usuarioService(): UsuarioService
    {
        return $this->unico(UsuarioService::class, fn () => new UsuarioService(
            $this->usuarioRepository(),
            $this->tokenRepository(),
            $this->catalogoAccesoRepository(),
            $this->notificacionRepository()
        ));
    }

    public function lecturaMedidorService(): LecturaMedidorService
    {
        return $this->unico(LecturaMedidorService::class, fn () => new LecturaMedidorService(
            $this->medidorRepository(),
            $this->consumoSemanalService(),
            $this->notificacionRepository(),
            $this->fotos()
        ));
    }

    /** Recurso pedagógico: grupos, cursos, alumno y avance comparten repositorios. */
    private function aprendizajeController(): AprendizajeController
    {
        $grupos = new PdoGrupoRepository();
        $cursos = new PdoCursoRepository();
        $progreso = new PdoProgresoRepository();
        return new AprendizajeController(
            new GrupoService($grupos, $this->catalogoAccesoRepository()),
            new CursoService($cursos, $grupos, $this->notificacionRepository(), $this->fotos()),
            $this->aprendizajeService($progreso, $grupos, $cursos),
            new AvanceService($progreso, $grupos)
        );
    }

    public function aprendizajeService(?PdoProgresoRepository $progreso = null, ?PdoGrupoRepository $grupos = null, ?PdoCursoRepository $cursos = null): AprendizajeService
    {
        return $this->unico(AprendizajeService::class, fn () => new AprendizajeService(
            $progreso ?? new PdoProgresoRepository(),
            $grupos ?? new PdoGrupoRepository(),
            $cursos ?? new PdoCursoRepository()
        ));
    }

    public function retoService(): RetoService
    {
        return $this->unico(RetoService::class, fn () => new RetoService(
            new PdoRetoRepository(),
            new PdoGrupoRepository(),
            new PdoProgresoRepository(),
            $this->fotos(),
            $this->notificacionRepository()
        ));
    }

    public function reporteService(): ReporteService
    {
        return $this->unico(ReporteService::class, fn () => new ReporteService(
            new PdoReporteRepository(),
            $this->notificacionRepository(),
            $this->fotos()
        ));
    }

    public function alertaService(): AlertaService
    {
        return $this->unico(AlertaService::class, fn () => new AlertaService($this->medidorRepository(), $this->consumoSemanalService(), $this->notificacionRepository()));
    }

    private function consumoSemanalService(): ConsumoSemanalService
    {
        return $this->unico(ConsumoSemanalService::class, fn () => new ConsumoSemanalService($this->medidorRepository(), $this->notificacionRepository()));
    }

    /**
     * Google acepta los tokens emitidos para el ID de cliente web (la web y la app móvil, que
     * lo usa como serverClientId) y para el de escritorio. Vacíos = Google deshabilitado.
     */
    private function accesoGoogleService(): AccesoGoogleService
    {
        $web = Config::texto('GOOGLE_CLIENTE_WEB', '');
        $clientes = array_values(array_filter([$web, Config::texto('GOOGLE_CLIENTE_ESCRITORIO', '')]));
        return new AccesoGoogleService(
            new TokenGoogle($clientes, null, API_RAIZ . '/storage/app/google_llaves.json'),
            $this->usuarioRepository(),
            $this->authService(),
            $this->cuentaService(),
            $web !== '' ? $web : null
        );
    }

    private function limiteAccesoService(): LimiteAccesoService
    {
        return $this->unico(LimiteAccesoService::class, fn () => new LimiteAccesoService(new PdoIntentoAccesoRepository()));
    }

    // ------------------------------------------------------------ repositorios

    private function usuarioRepository(): UsuarioRepository
    {
        return $this->unico(UsuarioRepository::class, fn () => new PdoUsuarioRepository());
    }

    private function tokenRepository(): TokenRepository
    {
        return $this->unico(TokenRepository::class, fn () => new PdoTokenRepository());
    }

    private function catalogoAccesoRepository(): CatalogoAccesoRepository
    {
        return $this->unico(CatalogoAccesoRepository::class, fn () => new PdoCatalogoAccesoRepository());
    }

    public function fotos(): Fotos
    {
        return $this->unico(Fotos::class, fn () => new Fotos(API_RAIZ . '/storage/app/fotos'));
    }

    public function respaldoService(): RespaldoService
    {
        return $this->unico(RespaldoService::class, fn () => new RespaldoService(
            new PdoRespaldoRepository(),
            new ArchivosRespaldo(API_RAIZ . '/storage/app/respaldos', Config::texto('APP_CLAVE', '')),
            $this->medidorRepository(),
            $this->notificacionRepository(),
            $this->fotos()
        ));
    }

    public function medidorRepository(): MedidorRepository
    {
        return $this->unico(MedidorRepository::class, fn () => new PdoMedidorRepository());
    }

    // Cada aviso nuevo también se manda como notificación push a los teléfonos de esa persona (guía 7.9)
    public function notificacionRepository(): NotificacionRepository
    {
        return $this->unico(NotificacionRepository::class, fn () => new NotificacionConPush(
            new PdoNotificacionRepository(),
            $this->dispositivoRepository(),
            new EnvioPush()
        ));
    }

    public function dispositivoRepository(): DispositivoRepository
    {
        return $this->unico(DispositivoRepository::class, fn () => new PdoDispositivoRepository());
    }

    /**
     * @template T of object
     * @param callable(): T $crear
     * @return T
     */
    private function unico(string $clave, callable $crear): object
    {
        return $this->instancias[$clave] ??= $crear();
    }
}
