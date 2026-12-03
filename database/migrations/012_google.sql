-- =====================================================================
-- EcoVolt - Migración 012: inicio de sesión con Google.
--
--   Google solo confirma quién es la persona; la cuenta, el rol y la institución
--   siguen siendo los de EcoVolt. Google NO crea cuentas.
--   - google_sub: identificador fijo de la cuenta de Google (el claim "sub").
--     Se guarda la primera vez que alguien entra con un Google cuyo correo es el de
--     su cuenta, o cuando la vincula desde su perfil (si usa otro correo de Google).
--   - google_correo: el correo de esa cuenta de Google, solo para mostrarlo.
-- =====================================================================

ALTER TABLE usuarios
    ADD COLUMN IF NOT EXISTS google_sub    VARCHAR(255) NULL AFTER debe_cambiar_contrasena,
    ADD COLUMN IF NOT EXISTS google_correo VARCHAR(100) NULL AFTER google_sub;

ALTER TABLE usuarios
    ADD UNIQUE INDEX IF NOT EXISTS uq_usuarios_google_sub (google_sub);
