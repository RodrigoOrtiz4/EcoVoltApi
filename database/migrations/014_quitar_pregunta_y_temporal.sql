-- =====================================================================
-- EcoVolt - Migración 014: quita lo que dejó de usarse el 29/11/2026.
--
--   - Pregunta de seguridad: la recuperación es solo con un código por correo.
--     Se borran usuarios.fkPreguntaSeguridad, usuarios.respuesta_hash y el
--     catálogo preguntas_seguridad.
--   - Contraseña temporal (migración 011): el administrador ya no crea cuentas.
--     Se borra usuarios.debe_cambiar_contrasena.
-- =====================================================================

ALTER TABLE usuarios DROP FOREIGN KEY IF EXISTS fk_usuarios_pregunta;
ALTER TABLE usuarios DROP INDEX IF EXISTS fk_usuarios_pregunta;

ALTER TABLE usuarios
    DROP COLUMN IF EXISTS fkPreguntaSeguridad,
    DROP COLUMN IF EXISTS respuesta_hash,
    DROP COLUMN IF EXISTS debe_cambiar_contrasena;

DROP TABLE IF EXISTS preguntas_seguridad;
