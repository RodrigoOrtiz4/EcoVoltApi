-- =====================================================================
-- EcoVolt - Migración 008: dos avisos nuevos (también se mandan por push).
--
--   curso_publicado:    a los alumnos de los grupos donde el docente publica un curso.
--   lectura_registrada: a los administradores cuando se registra una lectura del medidor.
-- =====================================================================

ALTER TABLE notificaciones
    MODIFY tipo ENUM('lectura_faltante', 'solicitud_cuenta', 'alerta_consumo', 'reporte_nuevo',
                     'curso_publicado', 'lectura_registrada') NOT NULL;
