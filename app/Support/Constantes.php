<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Constantes de cálculo compartidas con la app de escritorio (Guía, sección 2.4).
 * Si cambian aquí, deben cambiar también en el escritorio (RNF-U-004).
 */
final class Constantes
{
    /** kg de CO2 emitidos por kWh en la red eléctrica. */
    public const FACTOR_EMISION_CO2 = 0.444;

    /** kWh que equivalen a un árbol. */
    public const KWH_POR_ARBOL = 50;

    /** Semanas que tiene un bimestre para el consumo esperado de los activos. */
    public const SEMANAS_POR_BIMESTRE = 8.7;

    /** Porcentaje de vida útil restante a partir del cual un activo se marca "Reemplazar". */
    public const PORCENTAJE_VIDA_REEMPLAZO = 15;

    /** Los 14 códigos de tarifa CFE del escritorio (Guía 2.4). */
    public const TARIFAS = ['1', '1A', '1B', '1C', '1D', '1E', '1F', 'DAC', 'PDBT', 'GDBT', 'GDMTO', 'GDMTH', 'DIST', 'DIT'];

    /** Roles del sistema (columna usuarios.rol). */
    public const ROL_ADMINISTRATIVO = 'ADMINISTRATIVO';
    public const ROL_OPERATIVO = 'OPERATIVO';
    public const ROL_DOCENTE = 'DOCENTE';
    public const ROL_RESPONSABLE_LECTURA = 'RESPONSABLE_LECTURA';
    public const ROL_ALUMNO = 'ALUMNO';

    /** Nombre que ve el usuario para cada rol (misma terminología en web y móvil, RNF-U-004). */
    public const ETIQUETAS_ROL = [
        self::ROL_ADMINISTRATIVO      => 'Administrativo',
        self::ROL_OPERATIVO           => 'Operativo',
        self::ROL_DOCENTE             => 'Docente',
        self::ROL_RESPONSABLE_LECTURA => 'Responsable de lectura',
        self::ROL_ALUMNO              => 'Alumno',
    ];

    /** Roles que el administrador puede dar de alta directamente (el alumno entra con código de grupo). */
    public const ROLES_ALTA_ADMINISTRADOR = [
        self::ROL_ADMINISTRATIVO,
        self::ROL_OPERATIVO,
        self::ROL_DOCENTE,
        self::ROL_RESPONSABLE_LECTURA,
    ];

    /** Estados de una cuenta (columna usuarios.estado). */
    public const ESTADO_ACTIVO = 'ACTIVO';
    public const ESTADO_INACTIVO = 'INACTIVO';
    public const ESTADO_PENDIENTE = 'PENDIENTE';
    public const ESTADO_RECHAZADO = 'RECHAZADO';

    /** Minutos de validez del código de recuperación de contraseña que se manda por correo. */
    public const MINUTOS_TOKEN_RECUPERACION = 15;

    /** Roles que pueden enviar una solicitud de cuenta (el administrador la acepta). */
    public const ROLES_SOLICITABLES = [
        self::ROL_DOCENTE,
        self::ROL_OPERATIVO,
        self::ROL_RESPONSABLE_LECTURA,
    ];

    private function __construct()
    {
    }
}
