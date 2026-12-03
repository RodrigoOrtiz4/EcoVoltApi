-- =====================================================================
-- EcoVolt - Migración 004: recurso pedagógico (RF-024 a RF-037).
--
--   - Cada cuestionario se contesta UNA vez por alumno: la prueba inicial mide lo que
--     sabía antes de la sesión y la final lo que aprendió (RF-025, RF-037).
--   - Índices para el avance por grupo y la tabla de posiciones.
-- =====================================================================

ALTER TABLE intentos_cuestionario
    ADD UNIQUE KEY IF NOT EXISTS uq_intento_alumno_cuestionario (fkAlumno, fkCuestionario);

CREATE INDEX IF NOT EXISTS ix_puntos_alumno ON puntos_impacto (fkAlumno);
CREATE INDEX IF NOT EXISTS ix_alumno_grupo_vigente ON alumno_grupo (fkGrupo, hasta);
CREATE INDEX IF NOT EXISTS ix_grupos_docente ON grupos (fkDocente, activo);
CREATE INDEX IF NOT EXISTS ix_cursos_docente ON cursos (fkDocente, estado);
