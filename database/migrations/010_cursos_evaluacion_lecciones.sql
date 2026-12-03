-- =====================================================================
-- EcoVolt - Migración 010: evaluación del curso y lecciones con bloques.
--
--   Antes: cada sesión tenía su cuestionario inicial y su cuestionario final.
--   Ahora:
--     - El CURSO tiene una sola evaluación (un banco de preguntas). El alumno la contesta
--       al empezar (momento "inicial") y al terminar todas las lecciones (momento "final"),
--       con las mismas preguntas, para medir cuánto aprendió.
--     - Las sesiones pasan a ser LECCIONES: un resumen corto y su contenido en bloques
--       (texto, nota, lista e imagen), en JSON. Pueden tener una pregunta rápida de repaso,
--       opcional y sin calificación (un cuestionario de tipo "repaso" con una pregunta).
--     - Los puntos ya no son por sesión: terminar el curso da puntos fijos (origen "curso").
--
--   El avance anterior de los cursos se reinicia porque sus cuestionarios ya no existen
--   (en esta etapa solo lo tenían los alumnos de demostración, que se vuelven a cargar
--   con database/demo_aprendizaje.php). Los puntos de retos no se tocan.
--   Las preguntas de los cuestionarios finales pasan a la evaluación de su curso.
-- =====================================================================

-- ---------------------------------------------------------------- avance anterior
DELETE FROM intentos_cuestionario;
DELETE FROM avance_sesion;
DELETE FROM puntos_impacto WHERE origen = 'sesion';

ALTER TABLE puntos_impacto MODIFY origen ENUM('reto', 'curso') NOT NULL;

-- ---------------------------------------------------------------- evaluación del curso
ALTER TABLE cuestionarios
    ADD COLUMN IF NOT EXISTS fkCurso INT NULL AFTER pkCuestionario,
    MODIFY fkSesion INT NULL,
    MODIFY tipo ENUM('inicial', 'final', 'evaluacion', 'repaso') NOT NULL;

INSERT INTO cuestionarios (fkCurso, fkSesion, tipo)
    SELECT pkCurso, NULL, 'evaluacion' FROM cursos;

-- Las preguntas de los finales se mueven a la evaluación, en el orden de sus sesiones.
UPDATE preguntas p
  JOIN cuestionarios q ON q.pkCuestionario = p.fkCuestionario AND q.tipo = 'final'
  JOIN sesiones s      ON s.pkSesion = q.fkSesion
  JOIN cuestionarios e ON e.fkCurso = s.fkCurso AND e.tipo = 'evaluacion'
   SET p.fkCuestionario = e.pkCuestionario,
       p.orden = s.numero * 100 + p.orden;

-- Los iniciales (y sus preguntas y opciones, en cascada) ya no se usan.
DELETE FROM cuestionarios WHERE tipo IN ('inicial', 'final');

ALTER TABLE cuestionarios
    MODIFY tipo ENUM('evaluacion', 'repaso') NOT NULL,
    ADD CONSTRAINT fk_cuestionarios_curso
        FOREIGN KEY (fkCurso) REFERENCES cursos(pkCurso) ON DELETE CASCADE,
    ADD UNIQUE KEY uq_cuestionario_curso_tipo (fkCurso, tipo);

-- Cada alumno contesta la evaluación dos veces: al empezar y al terminar.
ALTER TABLE intentos_cuestionario
    ADD COLUMN IF NOT EXISTS momento ENUM('inicial', 'final') NOT NULL DEFAULT 'inicial' AFTER fkCuestionario,
    ADD UNIQUE KEY uq_intento_momento (fkAlumno, fkCuestionario, momento);
ALTER TABLE intentos_cuestionario DROP INDEX uq_intento_alumno_cuestionario;

-- ---------------------------------------------------------------- lecciones con bloques
ALTER TABLE sesiones
    ADD COLUMN IF NOT EXISTS resumen VARCHAR(150) NULL AFTER titulo,
    ADD COLUMN IF NOT EXISTS bloques LONGTEXT NULL CHECK (bloques IS NULL OR JSON_VALID(bloques)) AFTER resumen;

-- El contenido anterior queda como un bloque de texto (sin etiquetas HTML).
UPDATE sesiones
   SET bloques = JSON_ARRAY(JSON_OBJECT('tipo', 'texto', 'texto',
       TRIM(REGEXP_REPLACE(REPLACE(REPLACE(COALESCE(contenido, ''), '</p><p>', '\n\n'), '<br>', '\n'), '<[^>]+>', ''))))
 WHERE COALESCE(contenido, '') <> '';
UPDATE sesiones SET bloques = JSON_ARRAY() WHERE bloques IS NULL;

-- El enlace de material extra queda como una nota.
UPDATE sesiones
   SET bloques = JSON_ARRAY_APPEND(bloques, '$', JSON_OBJECT('tipo', 'nota', 'tono', 'dato', 'titulo', 'Material extra', 'texto', recurso_url))
 WHERE recurso_url IS NOT NULL AND recurso_url <> '';

ALTER TABLE sesiones
    DROP COLUMN contenido,
    DROP COLUMN recurso_url,
    DROP COLUMN puntos;
