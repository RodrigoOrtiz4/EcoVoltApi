-- =====================================================================
-- EcoVolt - Migración 011: contraseña temporal.
--
--   Cuando el administrador crea una cuenta, o alguien (administrador o docente)
--   restablece la contraseña de otra persona, esa contraseña es TEMPORAL: la conoce
--   quien la asignó. Al iniciar sesión la persona debe cambiarla por una propia antes
--   de usar cualquier otra función (la API responde 403 CAMBIO_CONTRASENA_REQUERIDO).
--   Las cuentas que ya existen no se marcan.
-- =====================================================================

ALTER TABLE usuarios
    ADD COLUMN IF NOT EXISTS debe_cambiar_contrasena TINYINT(1) NOT NULL DEFAULT 0 AFTER contrasena;
