-- =====================================================================
-- EcoVolt - Migración 015: nombre tomado de la cuenta de Google (01/12/2026).
--
--   Cuando alguien crea su cuenta con Google (personal desde la web, alumnos
--   desde la app), su nombre y su apellido se toman de Google y no se pueden
--   editar en EcoVolt (como el correo). nombre_google = 1 marca esas cuentas.
--   Si la persona desvincula Google (solo puede si ya creó una contraseña),
--   la marca se quita y vuelve a poder editar su nombre.
--
--   Las cuentas que ya existían creadas con Google (sin contraseña y con
--   Google vinculado) quedan marcadas.
-- =====================================================================

ALTER TABLE usuarios
    ADD COLUMN nombre_google TINYINT(1) NOT NULL DEFAULT 0 AFTER google_correo;

UPDATE usuarios
   SET nombre_google = 1
 WHERE google_sub IS NOT NULL
   AND contrasena IS NULL;
