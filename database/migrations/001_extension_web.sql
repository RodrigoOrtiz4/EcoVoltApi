-- =====================================================================
-- EcoVolt - Migración 001: extensión para la app web y la API
--
-- Se aplica DESPUÉS de schema.sql. Solo AGREGA tablas, columnas, índices
-- y valores de ENUM; no renombra ni borra nada de lo existente.
-- Es re-ejecutable (IF NOT EXISTS) en MariaDB 10.4+.
-- Convenciones: pk + Entidad para llaves primarias, fk + Entidad para foráneas.
-- =====================================================================

USE ecovolt;

-- ---------------------------------------------------------------------
-- 1. Cuentas: solicitudes de acceso y pregunta de seguridad
-- ---------------------------------------------------------------------

-- Catálogo cerrado de preguntas para recuperar la contraseña.
CREATE TABLE IF NOT EXISTS preguntas_seguridad (
    pkPreguntaSeguridad INT AUTO_INCREMENT PRIMARY KEY,
    texto               VARCHAR(120) NOT NULL UNIQUE,
    activa              BOOLEAN      NOT NULL DEFAULT TRUE
);

-- PENDIENTE: el personal se registró y espera que el administrador acepte.
-- RECHAZADO: el administrador rechazó la solicitud.
ALTER TABLE usuarios
    MODIFY estado ENUM('ACTIVO', 'INACTIVO', 'PENDIENTE', 'RECHAZADO') NOT NULL DEFAULT 'ACTIVO';

ALTER TABLE usuarios
    ADD COLUMN IF NOT EXISTS fkPreguntaSeguridad INT          NULL AFTER estado,
    -- Respuesta normalizada (minúsculas, sin acentos, sin espacios extra) con hash BCrypt.
    ADD COLUMN IF NOT EXISTS respuesta_hash      VARCHAR(100) NULL AFTER fkPreguntaSeguridad,
    ADD COLUMN IF NOT EXISTS creado_en           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- Administrador que aceptó o rechazó la solicitud, y cuándo.
    ADD COLUMN IF NOT EXISTS fkRevisor           INT          NULL,
    ADD COLUMN IF NOT EXISTS revisado_en         DATETIME     NULL;

ALTER TABLE usuarios
    ADD CONSTRAINT fk_usuarios_pregunta
        FOREIGN KEY IF NOT EXISTS (fkPreguntaSeguridad) REFERENCES preguntas_seguridad(pkPreguntaSeguridad),
    ADD CONSTRAINT fk_usuarios_revisor
        FOREIGN KEY IF NOT EXISTS (fkRevisor) REFERENCES usuarios(pkUsuario);

CREATE INDEX IF NOT EXISTS ix_usuarios_institucion_estado ON usuarios (fkInstitucion, estado);

-- Intentos de inicio de sesión y de recuperación. Sirve para bloquear temporalmente
-- un identificador tras varios fallos SIN revelar si la cuenta existe
-- (se registra igual aunque el identificador no exista).
CREATE TABLE IF NOT EXISTS intentos_acceso (
    pkIntentoAcceso INT AUTO_INCREMENT PRIMARY KEY,
    tipo            ENUM('login', 'recuperacion') NOT NULL,
    identificador   VARCHAR(50)  NOT NULL,
    ip              VARCHAR(45)  NOT NULL,
    exitoso         BOOLEAN      NOT NULL DEFAULT FALSE,
    fecha           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX ix_intentos_identificador (tipo, identificador, fecha),
    INDEX ix_intentos_ip (tipo, ip, fecha)
);

-- Nota: la recuperación por pregunta reutiliza "recuperaciones_contrasena"
-- (Guía 4.2): al responder bien se genera un token de un solo uso cuyo hash
-- se guarda en codigo_hash, con caducidad e intentos. La columna "correo"
-- guarda el correo de la cuenta (migración 005).

-- ---------------------------------------------------------------------
-- 2. Sesiones de la API (token en Authorization: Bearer)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS tokens_api (
    pkTokenApi INT AUTO_INCREMENT PRIMARY KEY,
    fkUsuario  INT      NOT NULL,
    -- Solo se guarda el SHA-256 del token; el token en claro lo tiene únicamente el cliente.
    token_hash CHAR(64) NOT NULL UNIQUE,
    cliente    ENUM('web', 'movil', 'escritorio') NOT NULL,
    creado_en  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expira_en  DATETIME NOT NULL,
    ultimo_uso DATETIME NULL,
    revocado   BOOLEAN  NOT NULL DEFAULT FALSE,
    INDEX ix_tokens_usuario (fkUsuario),
    CONSTRAINT fk_tokens_usuario
        FOREIGN KEY (fkUsuario) REFERENCES usuarios(pkUsuario) ON DELETE CASCADE
);

-- ---------------------------------------------------------------------
-- 3. Consumo de fin de semana y alertas
-- ---------------------------------------------------------------------

-- Multiplicador del medidor aplicado al calcular (el de la última Lectura CFE).
ALTER TABLE consumos_fin_semana
    ADD COLUMN IF NOT EXISTS multiplicador DECIMAL(5,2) NOT NULL DEFAULT 1.00 AFTER consumo_kwh;

CREATE INDEX IF NOT EXISTS ix_consumos_institucion_periodo ON consumos_fin_semana (fkInstitucion, periodo_inicio);

-- Consumo real de una semana de clases:
--   (lectura de CIERRE del viernes − lectura de INICIO del lunes de la misma semana) × multiplicador.
-- Junto con consumos_fin_semana cubre la semana completa sin huecos.
CREATE TABLE IF NOT EXISTS consumos_semana (
    pkConsumoSemana INT AUTO_INCREMENT PRIMARY KEY,
    fkInstitucion   INT           NOT NULL,
    fkLecturaInicio INT           NOT NULL,
    fkLecturaCierre INT           NOT NULL,
    consumo_kwh     DECIMAL(10,2) NOT NULL,
    multiplicador   DECIMAL(5,2)  NOT NULL DEFAULT 1.00,
    periodo_inicio  DATE          NOT NULL,   -- día de la lectura de inicio (lunes)
    periodo_fin     DATE          NOT NULL,   -- día de la lectura de cierre (viernes)
    calculado_en    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_consumo_semana_lecturas (fkLecturaInicio, fkLecturaCierre),
    INDEX ix_consumos_semana_periodo (fkInstitucion, periodo_inicio),
    CONSTRAINT fk_consumos_semana_institucion
        FOREIGN KEY (fkInstitucion) REFERENCES instituciones(pkInstitucion),
    CONSTRAINT fk_consumos_semana_lectura_inicio
        FOREIGN KEY (fkLecturaInicio) REFERENCES lecturas_medidor(pkLecturaMedidor),
    CONSTRAINT fk_consumos_semana_lectura_cierre
        FOREIGN KEY (fkLecturaCierre) REFERENCES lecturas_medidor(pkLecturaMedidor)
);

-- Umbrales por institución:
--   fantasma_kwh         -> alerta FANTASMA si el consumo del FIN DE SEMANA supera estos kWh.
--   excesivo_pct         -> alerta EXCESIVA si el consumo real de la SEMANA de clases supera
--                           en este % al promedio histórico del consumo semanal.
--   semanas_comparacion  -> cuántas semanas anteriores forman el promedio (0 = todo el historial).
--   semanas_minimas      -> semanas de historial necesarias antes de evaluar "excesivo".
ALTER TABLE umbrales_alerta
    ADD COLUMN IF NOT EXISTS excesivo_pct        DECIMAL(5,2) NOT NULL DEFAULT 30.00,
    ADD COLUMN IF NOT EXISTS semanas_comparacion INT          NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS semanas_minimas     INT          NOT NULL DEFAULT 3,
    ADD COLUMN IF NOT EXISTS fkActualizo         INT          NULL,
    ADD COLUMN IF NOT EXISTS actualizado_en      DATETIME     NULL;

ALTER TABLE umbrales_alerta
    ADD CONSTRAINT IF NOT EXISTS ck_umbrales_valores CHECK (
        fantasma_kwh >= 0
        AND excesivo_pct > 0
        AND semanas_comparacion BETWEEN 0 AND 52
        AND semanas_minimas BETWEEN 1 AND 52
        AND (semanas_comparacion = 0 OR semanas_minimas <= semanas_comparacion)
    ),
    ADD CONSTRAINT fk_umbrales_actualizo
        FOREIGN KEY IF NOT EXISTS (fkActualizo) REFERENCES usuarios(pkUsuario);

-- Una alerta FANTASMA apunta a un consumo de fin de semana;
-- una alerta EXCESIVA apunta a un consumo semanal. Por eso fkConsumoFinSemana pasa a NULL.
ALTER TABLE alertas
    MODIFY fkConsumoFinSemana INT NULL;

ALTER TABLE alertas
    ADD COLUMN IF NOT EXISTS fkConsumoSemana INT           NULL AFTER fkConsumoFinSemana,
    ADD COLUMN IF NOT EXISTS tipo            ENUM('fantasma', 'excesivo') NOT NULL AFTER fkConsumoSemana,
    -- Consumo que disparó la alerta (del fin de semana o de la semana, según el tipo).
    ADD COLUMN IF NOT EXISTS consumo_kwh     DECIMAL(10,2) NOT NULL AFTER tipo,
    -- Con qué se comparó: el umbral fijo (fantasma) o el promedio histórico semanal (excesivo).
    ADD COLUMN IF NOT EXISTS referencia_kwh  DECIMAL(10,2) NULL AFTER consumo_kwh,
    ADD COLUMN IF NOT EXISTS estado          ENUM('nueva', 'atendida') NOT NULL DEFAULT 'nueva',
    ADD COLUMN IF NOT EXISTS fkAtendio       INT          NULL,
    ADD COLUMN IF NOT EXISTS atendida_en     DATETIME     NULL,
    ADD COLUMN IF NOT EXISTS nota            VARCHAR(255) NULL;

ALTER TABLE alertas
    ADD UNIQUE KEY IF NOT EXISTS uq_alerta_fin_semana_tipo (fkConsumoFinSemana, tipo),
    ADD UNIQUE KEY IF NOT EXISTS uq_alerta_semana_tipo (fkConsumoSemana, tipo),
    ADD CONSTRAINT IF NOT EXISTS ck_alertas_origen CHECK (
        (tipo = 'fantasma' AND fkConsumoFinSemana IS NOT NULL AND fkConsumoSemana IS NULL)
        OR (tipo = 'excesivo' AND fkConsumoSemana IS NOT NULL AND fkConsumoFinSemana IS NULL)
    ),
    ADD CONSTRAINT fk_alertas_consumo_semana
        FOREIGN KEY IF NOT EXISTS (fkConsumoSemana) REFERENCES consumos_semana(pkConsumoSemana) ON DELETE CASCADE,
    ADD CONSTRAINT fk_alertas_atendio
        FOREIGN KEY IF NOT EXISTS (fkAtendio) REFERENCES usuarios(pkUsuario);

CREATE INDEX IF NOT EXISTS ix_alertas_institucion_estado ON alertas (fkInstitucion, estado);

-- ---------------------------------------------------------------------
-- 4. Notificaciones dentro de la web (lecturas faltantes RF-013, solicitudes, alertas)
--    Se crea una fila por destinatario para llevar su propio "leída".
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS notificaciones (
    pkNotificacion INT AUTO_INCREMENT PRIMARY KEY,
    fkInstitucion  INT          NOT NULL,
    fkUsuario      INT          NOT NULL,
    tipo           ENUM('lectura_faltante', 'solicitud_cuenta', 'alerta_consumo', 'reporte_nuevo') NOT NULL,
    titulo         VARCHAR(100) NOT NULL,
    mensaje        VARCHAR(255) NOT NULL,
    enlace         VARCHAR(255) NULL,
    -- Evita duplicar el mismo aviso, p. ej. "lectura_faltante:2026-11-20:cierre:7".
    clave_unica    VARCHAR(100) NULL UNIQUE,
    leida          BOOLEAN      NOT NULL DEFAULT FALSE,
    creada_en      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX ix_notificaciones_usuario (fkUsuario, leida),
    CONSTRAINT fk_notificaciones_institucion
        FOREIGN KEY (fkInstitucion) REFERENCES instituciones(pkInstitucion),
    CONSTRAINT fk_notificaciones_usuario
        FOREIGN KEY (fkUsuario) REFERENCES usuarios(pkUsuario) ON DELETE CASCADE
);

-- ---------------------------------------------------------------------
-- 5. Índices de consulta frecuente e integridad
-- ---------------------------------------------------------------------
CREATE INDEX IF NOT EXISTS ix_lecturas_medidor_consulta ON lecturas_medidor (fkInstitucion, tipo, capturada_en);
CREATE INDEX IF NOT EXISTS ix_reportes_consulta         ON reportes (fkInstitucion, estatus, capturado_en);

-- Puntos una sola vez por sesión/reto por alumno (Guía 5.4).
ALTER TABLE puntos_impacto
    ADD UNIQUE KEY IF NOT EXISTS uq_puntos_origen (fkAlumno, origen, id_origen);

-- Puntos que otorga completar cada sesión (configurable por el docente, RNF-M-002).
ALTER TABLE sesiones
    ADD COLUMN IF NOT EXISTS puntos INT NOT NULL DEFAULT 10;
