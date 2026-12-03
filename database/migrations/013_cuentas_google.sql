-- =====================================================================
-- EcoVolt - Migración 013: cuentas creadas con Google (29/11/2026).
--
--   Quien solicita su cuenta con Google (personal desde la web, alumnos desde la app)
--   no tiene contraseña en EcoVolt: contrasena queda NULL y entra con Google.
--   Si algún día necesita una contraseña (p. ej. para el escritorio), la crea con
--   un código enviado a su correo; desde entonces su cuenta funciona como cualquier otra.
--
--   Ese mismo día se quitaron la pregunta de seguridad y la contraseña temporal
--   (el administrador ya no crea cuentas); sus columnas las borra la migración 014.
-- =====================================================================

ALTER TABLE usuarios
    MODIFY contrasena VARCHAR(100) NULL;
