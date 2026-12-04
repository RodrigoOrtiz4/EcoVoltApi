<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Qué filas de la base son de cada institución: es lo que entra en su respaldo y lo que se
 * reemplaza al restaurarlo. Una sola fuente de verdad para respaldar, restaurar y la prueba.
 *
 * - TABLAS: en orden de padres a hijos (así se insertan; se borran al revés). Cada condición
 *   recibe el id de la institución en {i}; las tablas sin fkInstitucion llegan por su padre.
 * - LIMPIAR: se borran al restaurar pero no se respaldan. Sesiones y teléfonos para push de
 *   las cuentas de la escuela: después de restaurar, todos vuelven a iniciar sesión.
 * - COMPARTIDAS: catálogos y registros de todo el sistema; un respaldo no las toca.
 *
 * Toda tabla de la base debe estar en una de las tres listas: la prueba de respaldos falla
 * si una migración agrega una tabla sin clasificarla aquí.
 */
final class AlcanceRespaldo
{
    private const USUARIOS = 'SELECT pkUsuario FROM usuarios WHERE fkInstitucion = {i}';
    private const REPORTES = 'SELECT pkReporte FROM reportes WHERE fkInstitucion = {i}';
    private const GRUPOS = 'SELECT pkGrupo FROM grupos WHERE fkInstitucion = {i}';
    private const CURSOS = 'SELECT pkCurso FROM cursos WHERE fkInstitucion = {i}';
    private const RETOS = 'SELECT pkRetoAhorro FROM retos_ahorro WHERE fkInstitucion = {i}';
    private const CUESTIONARIOS = 'SELECT pkCuestionario FROM cuestionarios WHERE fkCurso IN (' . self::CURSOS . ')'
        . ' OR fkSesion IN (SELECT pkSesion FROM sesiones WHERE fkCurso IN (' . self::CURSOS . '))';

    /** @var array<string, string> tabla => condición (WHERE) */
    public const TABLAS = [
        'usuarios'                  => 'fkInstitucion = {i}',
        'areas'                     => 'fkInstitucion = {i}',
        'activos'                   => 'fkInstitucion = {i}',
        'lecturas'                  => 'fkInstitucion = {i}',
        'diagnosticos'              => 'fkInstitucion = {i}',
        'lecturas_medidor'          => 'fkInstitucion = {i}',
        'consumos_fin_semana'       => 'fkInstitucion = {i}',
        'consumos_semana'           => 'fkInstitucion = {i}',
        'alertas'                   => 'fkInstitucion = {i}',
        'umbrales_alerta'           => 'fkInstitucion = {i}',
        'reportes'                  => 'fkInstitucion = {i}',
        'historial_estatus_reporte' => 'fkReporte IN (' . self::REPORTES . ')',
        'grupos'                    => 'fkInstitucion = {i}',
        'alumno_grupo'              => 'fkGrupo IN (' . self::GRUPOS . ')',
        'cursos'                    => 'fkInstitucion = {i}',
        'curso_grupo'               => 'fkCurso IN (' . self::CURSOS . ')',
        'sesiones'                  => 'fkCurso IN (' . self::CURSOS . ')',
        'cuestionarios'             => 'pkCuestionario IN (SELECT pkCuestionario FROM (' . self::CUESTIONARIOS . ') AS c)',
        'preguntas'                 => 'fkCuestionario IN (' . self::CUESTIONARIOS . ')',
        'opciones_pregunta'         => 'fkPregunta IN (SELECT pkPregunta FROM preguntas WHERE fkCuestionario IN (' . self::CUESTIONARIOS . '))',
        'intentos_cuestionario'     => 'fkAlumno IN (' . self::USUARIOS . ')',
        'avance_sesion'             => 'fkAlumno IN (' . self::USUARIOS . ')',
        'retos_ahorro'              => 'fkInstitucion = {i}',
        'reto_grupo'                => 'fkReto IN (' . self::RETOS . ')',
        'envios_reto'               => 'fkReto IN (' . self::RETOS . ')',
        'reto_completado'           => 'fkRetoAhorro IN (' . self::RETOS . ')',
        'puntos_impacto'            => 'fkAlumno IN (' . self::USUARIOS . ')',
        'notificaciones'            => 'fkInstitucion = {i}',
    ];

    /** @var array<string, string> */
    public const LIMPIAR = [
        'tokens_api'   => 'fkUsuario IN (' . self::USUARIOS . ')',
        'dispositivos' => 'fkUsuario IN (' . self::USUARIOS . ')',
    ];

    /** @var list<string> */
    public const COMPARTIDAS = [
        'instituciones', 'tipos', 'tarifas_precios', 'bitacora_precios_tarifa', 'migraciones',
        'intentos_acceso', 'recuperaciones_contrasena', 'bitacora_respaldos',
    ];

    /** Columnas con la ruta de una foto guardada en storage/app/fotos (para quitar las que quedan huérfanas). */
    public const FOTOS = [
        'reportes'         => 'foto_url',
        'lecturas_medidor' => 'foto_url',
        'envios_reto'      => 'foto_url',
    ];

    private function __construct()
    {
    }

    /** Condición de una tabla para una institución. */
    public static function condicion(string $tabla, int $institucionId): string
    {
        $plantilla = self::TABLAS[$tabla] ?? self::LIMPIAR[$tabla] ?? null;
        if ($plantilla === null) {
            throw new \LogicException("La tabla {$tabla} no es de una institución.");
        }
        return str_replace('{i}', (string) $institucionId, $plantilla);
    }
}
