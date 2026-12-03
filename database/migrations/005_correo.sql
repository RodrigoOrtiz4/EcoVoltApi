-- =====================================================================
-- EcoVolt - Migración 005: se entra con CORREO (regresa al nombre del escritorio).
--
--   - usuarios.identificador  -> usuarios.correo  (siempre un correo, en minúsculas)
--   - Las cuentas que tenían nombre de usuario reciben "@escuela.edu.mx"
--     (admin.ecovolt -> admin.ecovolt@escuela.edu.mx).
--   - intentos_acceso.identificador -> intentos_acceso.correo
--
-- Se puede aplicar sobre una base anterior o sobre una nueva (schema.sql ya usa
-- "correo"): cada paso revisa si hace falta.
-- =====================================================================

-- La restricción de minúsculas usa la columna: se quita antes de renombrarla.
ALTER TABLE usuarios DROP CONSTRAINT IF EXISTS ck_usuarios_identificador_minusculas;

ALTER TABLE usuarios CHANGE COLUMN IF EXISTS identificador correo VARCHAR(50) NOT NULL;

-- Índice único con el nombre de la columna nueva.
ALTER TABLE usuarios DROP INDEX IF EXISTS identificador;
ALTER TABLE usuarios ADD UNIQUE INDEX IF NOT EXISTS correo (correo);

-- Nombres de usuario -> correo de la escuela.
UPDATE usuarios SET correo = CONCAT(correo, '@escuela.edu.mx') WHERE correo NOT LIKE '%@%';

ALTER TABLE usuarios DROP CONSTRAINT IF EXISTS ck_usuarios_correo_minusculas;
ALTER TABLE usuarios ADD CONSTRAINT ck_usuarios_correo_minusculas
    CHECK (CAST(correo AS BINARY) = CAST(LOWER(correo) AS BINARY));

-- Intentos de acceso (bloqueo temporal tras varios fallos).
ALTER TABLE intentos_acceso DROP INDEX IF EXISTS ix_intentos_identificador;
ALTER TABLE intentos_acceso CHANGE COLUMN IF EXISTS identificador correo VARCHAR(50) NOT NULL;
ALTER TABLE intentos_acceso ADD INDEX IF NOT EXISTS ix_intentos_correo (tipo, correo, fecha);
