<?php

declare(strict_types=1);

/**
 * Rutas de la API (prefijo /api/v1).
 *
 * Middleware: 'auth' exige token; 'rol:A,B' exige alguno de esos roles.
 */

use App\Http\Controllers\GoogleController;
use App\Http\Controllers\AnalisisController;
use App\Http\Controllers\AprendizajeController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CuentaController;
use App\Http\Controllers\DispositivoController;
use App\Http\Controllers\InventarioController;
use App\Http\Controllers\LecturaCfeController;
use App\Http\Controllers\MedidorController;
use App\Http\Controllers\NotificacionController;
use App\Http\Controllers\RecuperacionController;
use App\Http\Controllers\ReporteController;
use App\Http\Controllers\RespaldoController;
use App\Http\Controllers\RetoController;
use App\Http\Controllers\SaludController;
use App\Http\Controllers\UsuarioController;
use App\Http\Router;

return static function (Router $r): void {
    $admin = ['auth', 'rol:ADMINISTRATIVO'];

    $r->get('/salud', [SaludController::class, 'ver']);

    // ---------------------------------------------------- Usuarios y acceso
    $r->post('/auth/login', [AuthController::class, 'login']);
    $r->post('/auth/logout', [AuthController::class, 'logout'], ['auth']);
    $r->get('/auth/yo', [AuthController::class, 'yo'], ['auth']);
    $r->put('/perfil', [AuthController::class, 'actualizarPerfil'], ['auth']);
    $r->get('/auth/google/configuracion', [GoogleController::class, 'configuracion']);
    $r->post('/auth/google', [GoogleController::class, 'entrar']);
    $r->post('/auth/google/vincular', [GoogleController::class, 'vincular'], ['auth']);
    $r->delete('/auth/google/vincular', [GoogleController::class, 'desvincular'], ['auth']);
    $r->post('/auth/cambiar-contrasena', [AuthController::class, 'cambiarContrasena'], ['auth']);

    // Recuperación de contraseña con un código por correo
    $r->post('/auth/codigo-recuperacion', [RecuperacionController::class, 'enviarCodigo']);
    $r->post('/auth/codigo-recuperacion/validar', [RecuperacionController::class, 'validarCodigo']);
    $r->post('/auth/codigo-recuperacion/restablecer', [RecuperacionController::class, 'restablecerConCodigo']);

    // Creación de cuentas
    $r->post('/cuentas/solicitudes', [CuentaController::class, 'solicitar']);
    $r->post('/cuentas/alumnos', [CuentaController::class, 'registrarAlumno']);
    $r->post('/cuentas/instituciones', [CuentaController::class, 'registrarInstitucion']);   // solo escritorio
    $r->post('/cuentas/google/solicitudes', [GoogleController::class, 'solicitar']);            // personal, web
    $r->post('/cuentas/google/alumnos', [GoogleController::class, 'registrarAlumno']);          // alumnos, app
    $r->get('/instituciones', [CuentaController::class, 'instituciones']);

    // Administración de usuarios
    $r->get('/usuarios', [UsuarioController::class, 'listar'], $admin);
    $r->get('/usuarios/{id}', [UsuarioController::class, 'ver'], $admin);
    $r->put('/usuarios/{id}/estado', [UsuarioController::class, 'cambiarEstado'], $admin);
    $r->post('/usuarios/{id}/aceptar', [UsuarioController::class, 'aceptar'], $admin);
    $r->post('/usuarios/{id}/rechazar', [UsuarioController::class, 'rechazar'], $admin);
    // El administrador no edita los datos de otras personas ni restablece contraseñas: cada quien
    // edita su perfil y recupera su contraseña con el código por correo o su pregunta de seguridad.

    // Respaldos de la institución: se generan solos cada noche; el admin solo los restaura
    $r->get('/respaldos', [RespaldoController::class, 'listar'], $admin);
    $r->post('/respaldos/{id}/restaurar', [RespaldoController::class, 'restaurar'], $admin);

    // ------------------------------------------- Análisis (solo lectura, Guía 2.4)
    $r->get('/panel', [AnalisisController::class, 'panel'], ['auth', 'rol:ADMINISTRATIVO,OPERATIVO']);
    $r->get('/desglose-carga', [AnalisisController::class, 'desgloseCarga'], $admin);
    // El escritorio también muestra al Operativo el panel y la cultura energética (leen los recibos).
    $r->get('/lecturas-cfe', [AnalisisController::class, 'lecturasCfe'], ['auth', 'rol:ADMINISTRATIVO,OPERATIVO']);

    // ------------------- Escritura para la app de escritorio (Guía 5.3 y 6.1; la web no edita esto)
    $personal = ['auth', 'rol:ADMINISTRATIVO,OPERATIVO'];
    $r->get('/tipos', [InventarioController::class, 'tipos'], $personal);
    $r->post('/tipos', [InventarioController::class, 'crearTipo'], $admin);
    $r->put('/tipos/{id}', [InventarioController::class, 'actualizarTipo'], $admin);
    $r->delete('/tipos/{id}', [InventarioController::class, 'eliminarTipo'], $admin);
    $r->get('/areas/detalle', [InventarioController::class, 'areas'], $personal);
    $r->post('/areas', [InventarioController::class, 'crearArea'], $admin);
    $r->put('/areas/{id}', [InventarioController::class, 'actualizarArea'], $admin);
    $r->delete('/areas/{id}', [InventarioController::class, 'eliminarArea'], $admin);
    $r->get('/activos', [InventarioController::class, 'activos'], $personal);
    $r->post('/activos', [InventarioController::class, 'crearActivo'], $personal);
    $r->get('/activos/{id}', [InventarioController::class, 'verActivo'], $personal);
    $r->put('/activos/{id}', [InventarioController::class, 'actualizarActivo'], $personal);
    $r->delete('/activos/{id}', [InventarioController::class, 'eliminarActivo'], $personal);
    $r->post('/lecturas-cfe', [LecturaCfeController::class, 'crear'], $admin);
    $r->get('/lecturas-cfe/{id}', [LecturaCfeController::class, 'ver'], $personal);
    $r->put('/lecturas-cfe/{id}', [LecturaCfeController::class, 'actualizar'], $admin);
    $r->delete('/lecturas-cfe/{id}', [LecturaCfeController::class, 'eliminar'], $admin);
    $r->get('/tarifas', [LecturaCfeController::class, 'tarifas'], $personal);   // precios para las calculadoras del escritorio
    $r->get('/tarifas/bitacora', [LecturaCfeController::class, 'bitacora'], $admin);   // antes de /tarifas/{codigo}
    $r->get('/tarifas/{codigo}', [LecturaCfeController::class, 'tarifa'], $admin);
    $r->put('/tarifas/{codigo}', [LecturaCfeController::class, 'actualizarTarifa'], $admin);

    // ------------------------------- Lecturas semanales del medidor y alertas (Guía 9.6)
    $lectores = ['auth', 'rol:RESPONSABLE_LECTURA,ADMINISTRATIVO'];
    $r->post('/lecturas-medidor', [MedidorController::class, 'registrar'], $lectores);
    $r->post('/lecturas-medidor/sincronizar', [MedidorController::class, 'sincronizar'], $lectores);
    $r->get('/lecturas-medidor', [MedidorController::class, 'listar'], $lectores);
    $r->get('/lecturas-medidor/ultima', [MedidorController::class, 'ultima'], $lectores);
    $r->get('/lecturas-medidor/faltantes', [MedidorController::class, 'faltantes'], $admin);
    $r->get('/lecturas-medidor/{id}/foto', [MedidorController::class, 'foto'], $lectores);
    $r->get('/recordatorios/pendientes', [MedidorController::class, 'recordatorios'], $lectores);
    $r->get('/consumos-semanales', [MedidorController::class, 'consumosSemanales'], $admin);
    $r->get('/alertas', [MedidorController::class, 'alertas'], $admin);
    $r->get('/alertas/resumen', [MedidorController::class, 'resumenAlertas'], $admin);
    $r->put('/alertas/{id}', [MedidorController::class, 'marcarVista'], $admin);
    $r->post('/alertas/marcar-vistas', [MedidorController::class, 'marcarTodasVistas'], $admin);
    $r->get('/umbrales', [MedidorController::class, 'umbrales'], $admin);
    $r->put('/umbrales', [MedidorController::class, 'guardarUmbrales'], $admin);

    // ------------------------------------- Reportes de desperdicio y fallas (RF-021 a RF-023)
    $gestion = ['auth', 'rol:ADMINISTRATIVO,OPERATIVO'];
    $r->get('/areas', [ReporteController::class, 'areas'], ['auth']);
    $r->post('/reportes', [ReporteController::class, 'crear'], ['auth']);
    $r->post('/reportes/sincronizar', [ReporteController::class, 'sincronizar'], ['auth']);
    $r->get('/reportes', [ReporteController::class, 'listar'], ['auth']);
    $r->get('/reportes/resumen', [ReporteController::class, 'resumen'], $gestion);
    $r->get('/reportes/estadisticas', [ReporteController::class, 'estadisticas'], $gestion);
    $r->get('/reportes/{id}', [ReporteController::class, 'ver'], ['auth']);
    $r->get('/reportes/{id}/foto', [ReporteController::class, 'foto'], ['auth']);
    $r->put('/reportes/{id}/estatus', [ReporteController::class, 'cambiarEstatus'], $gestion);

    // ------------------------------------------------- Recurso pedagógico (fase 6)
    $A = AprendizajeController::class;
    $docente = ['auth', 'rol:DOCENTE'];
    $docenteOAdmin = ['auth', 'rol:DOCENTE,ADMINISTRATIVO'];
    $alumno = ['auth', 'rol:ALUMNO'];

    // Grupos: el Docente administra los suyos; el Administrativo los consulta.
    $r->get('/grupos', [$A, 'grupos'], $docenteOAdmin);
    $r->post('/grupos', [$A, 'crearGrupo'], $docente);
    $r->post('/grupos/unirse', [$A, 'unirse'], $alumno);
    $r->get('/grupos/{id}', [$A, 'grupo'], $docenteOAdmin);
    $r->put('/grupos/{id}', [$A, 'actualizarGrupo'], $docente);
    $r->put('/grupos/{id}/activo', [$A, 'activoGrupo'], $docente);
    $r->post('/grupos/{id}/codigo', [$A, 'codigoGrupo'], $docente);
    $r->delete('/grupos/{id}/alumnos/{alumnoId}', [$A, 'quitarAlumno'], $docente);

    // Cursos y cuestionarios del Docente (RF-033).
    $r->get('/cursos', [$A, 'cursos'], $docente);
    $r->post('/cursos', [$A, 'crearCurso'], $docente);
    $r->get('/cursos/{id}', [$A, 'curso'], $docente);
    $r->put('/cursos/{id}', [$A, 'actualizarCurso'], $docente);
    $r->delete('/cursos/{id}', [$A, 'eliminarCurso'], $docente);
    $r->post('/cursos/{id}/publicar', [$A, 'publicarCurso'], $docente);
    $r->post('/cursos/{id}/borrador', [$A, 'borradorCurso'], $docente);
    $r->get('/cursos/{id}/avance', [$A, 'avanceCurso'], $docente);
    $r->get('/cursos/{id}/evaluacion', [$A, 'evaluacionCurso'], $docente);
    $r->post('/cursos/{id}/evaluacion/preguntas', [$A, 'crearPreguntaEvaluacion'], $docente);
    // Lecciones (en la base, "sesiones"): bloques de contenido y pregunta rápida opcional.
    $r->post('/cursos/{id}/sesiones', [$A, 'crearSesion'], $docente);
    $r->get('/sesiones/{id}', [$A, 'sesion'], $docente);
    $r->put('/sesiones/{id}', [$A, 'actualizarSesion'], $docente);
    $r->delete('/sesiones/{id}', [$A, 'eliminarSesion'], $docente);
    $r->post('/sesiones/{id}/mover', [$A, 'moverSesion'], $docente);
    $r->put('/sesiones/{id}/repaso', [$A, 'guardarRepaso'], $docente);
    $r->delete('/sesiones/{id}/repaso', [$A, 'eliminarRepaso'], $docente);
    $r->post('/sesiones/{id}/imagenes', [$A, 'subirImagen'], $docente);
    $r->put('/preguntas/{id}', [$A, 'actualizarPregunta'], $docente);
    $r->delete('/preguntas/{id}', [$A, 'eliminarPregunta'], $docente);

    // Lo que usa el alumno en la app móvil (RF-024 a RF-032, RF-035).
    $r->get('/mis-cursos', [$A, 'misCursos'], $alumno);
    $r->get('/mis-cursos/{id}', [$A, 'miCurso'], $alumno);
    $r->get('/mis-cursos/{id}/evaluacion', [$A, 'miEvaluacion'], $alumno);
    $r->post('/mis-cursos/{id}/evaluacion/{momento}', [$A, 'responderEvaluacion'], $alumno);
    $r->get('/mis-sesiones/{id}', [$A, 'miSesion'], $alumno);
    $r->post('/mis-sesiones/{id}/terminar', [$A, 'terminarSesion'], $alumno);
    // Imágenes de los bloques de las lecciones (docente que la edita y alumnos que la leen).
    $r->get('/lecciones/imagenes/{nombre}', [$A, 'imagenLeccion'], ['auth', 'rol:DOCENTE,ALUMNO']);
    $r->get('/mis-retos', [RetoController::class, 'misRetos'], $alumno);
    $r->post('/mis-retos/{id}/envios', [RetoController::class, 'enviar'], $alumno);
    // Consumo de la escuela con su CO₂ para las equivalencias del inicio del alumno (RNF-U-002).
    $r->get('/mi-escuela/consumo', [MedidorController::class, 'consumoEscuela'], $alumno);
    $r->get('/posiciones', [$A, 'posiciones'], ['auth', 'rol:ALUMNO,DOCENTE,ADMINISTRATIVO']);
    $r->get('/recomendaciones', [$A, 'recomendaciones'], ['auth']);

    // Retos del Docente y su validación (migración 009).
    $R = RetoController::class;
    $r->get('/retos', [$R, 'listar'], $docente);
    $r->post('/retos', [$R, 'crear'], $docente);
    $r->get('/retos/{id}', [$R, 'ver'], $docente);
    $r->put('/retos/{id}', [$R, 'actualizar'], $docente);
    $r->delete('/retos/{id}', [$R, 'eliminar'], $docente);
    $r->put('/retos/{id}/fecha-limite', [$R, 'fechaLimite'], $docente);
    $r->post('/retos/{id}/publicar', [$R, 'publicar'], $docente);
    $r->post('/retos/{id}/borrador', [$R, 'borrador'], $docente);
    $r->get('/envios-reto', [$R, 'envios'], $docente);
    $r->post('/envios-reto/validar', [$R, 'validarVarios'], $docente);
    $r->get('/envios-reto/{id}/foto', [$R, 'foto'], $docente);
    $r->post('/envios-reto/{id}/validar', [$R, 'validar'], $docente);
    $r->post('/envios-reto/{id}/rechazar', [$R, 'rechazar'], $docente);

    // Avance para la web (RF-029, RF-036).
    $r->get('/avance', [$A, 'avance'], $docenteOAdmin);
    $r->get('/avance/grupos/{id}', [$A, 'avanceGrupo'], $docenteOAdmin);

    // ------------------------------------------------------------ Notificaciones
    $r->get('/notificaciones', [NotificacionController::class, 'listar'], ['auth']);
    $r->put('/notificaciones/{id}/leida', [NotificacionController::class, 'marcarLeida'], ['auth']);
    $r->post('/notificaciones/leer-todas', [NotificacionController::class, 'leerTodas'], ['auth']);

    // Teléfonos que reciben notificaciones push (app móvil, guía 7.9)
    $r->post('/dispositivos', [DispositivoController::class, 'registrar'], ['auth']);
    $r->delete('/dispositivos/{fid}', [DispositivoController::class, 'eliminar'], ['auth']);
};
