-- =====================================================================
-- EcoVolt - Semilla 002: contenido del curso de ejemplo (migración 010).
--
--   Curso 1 "Brigada Energética: primeros pasos" (lo crea la semilla demo/001_escuela_demo.sql):
--     - Evaluación de 5 preguntas: la contestan al empezar y otra vez al terminar.
--     - 3 lecciones con bloques (texto, nota, lista) y una pregunta rápida de repaso cada una.
--   Si el curso ya tenía lecciones o evaluación, se reemplazan.
--
--   Bloques (JSON):
--     {"tipo":"texto","texto":"..."}
--     {"tipo":"nota","tono":"consejo|dato|aviso","titulo":"...","texto":"..."}
--     {"tipo":"lista","titulo":"...","elementos":["...","..."]}
--     {"tipo":"imagen","imagen":"lecciones/archivo.jpg","pie":"..."}
-- =====================================================================

DELETE FROM sesiones WHERE fkCurso = 1;
DELETE FROM cuestionarios WHERE fkCurso = 1;

-- ---------------------------------------------------------------- evaluación
INSERT INTO cuestionarios (fkCurso, fkSesion, tipo) SELECT pkCurso, NULL, 'evaluacion' FROM cursos WHERE pkCurso = 1;
SET @evaluacion := (SELECT pkCuestionario FROM cuestionarios WHERE fkCurso = 1 AND tipo = 'evaluacion');

INSERT INTO preguntas (fkCuestionario, enunciado, tipo, orden) VALUES (@evaluacion, '¿Con qué unidad se mide la energía eléctrica que gastamos?', 'opcion_multiple', 1);
SET @p := LAST_INSERT_ID();
INSERT INTO opciones_pregunta (fkPregunta, texto, es_correcta) VALUES
    (@p, 'Kilowatts-hora (kWh)', TRUE), (@p, 'Litros', FALSE), (@p, 'Kilogramos', FALSE), (@p, 'Metros', FALSE);

INSERT INTO preguntas (fkCuestionario, enunciado, tipo, orden) VALUES (@evaluacion, 'Producir electricidad libera CO2 al aire, aunque no lo veamos.', 'verdadero_falso', 2);
SET @p := LAST_INSERT_ID();
INSERT INTO opciones_pregunta (fkPregunta, texto, es_correcta) VALUES (@p, 'Verdadero', TRUE), (@p, 'Falso', FALSE);

INSERT INTO preguntas (fkCuestionario, enunciado, tipo, orden) VALUES (@evaluacion, '¿Qué es el consumo fantasma?', 'opcion_multiple', 3);
SET @p := LAST_INSERT_ID();
INSERT INTO opciones_pregunta (fkPregunta, texto, es_correcta) VALUES
    (@p, 'La energía que gastan los aparatos aunque nadie los use', TRUE),
    (@p, 'La energía que se ahorra al apagar la luz', FALSE),
    (@p, 'La energía de las pilas', FALSE);

INSERT INTO preguntas (fkCuestionario, enunciado, tipo, orden) VALUES (@evaluacion, 'Un cargador conectado sin el celular no gasta nada.', 'verdadero_falso', 4);
SET @p := LAST_INSERT_ID();
INSERT INTO opciones_pregunta (fkPregunta, texto, es_correcta) VALUES (@p, 'Verdadero', FALSE), (@p, 'Falso', TRUE);

INSERT INTO preguntas (fkCuestionario, enunciado, tipo, orden) VALUES (@evaluacion, '¿Qué tipo de lámpara gasta menos energía para dar la misma luz?', 'opcion_multiple', 5);
SET @p := LAST_INSERT_ID();
INSERT INTO opciones_pregunta (fkPregunta, texto, es_correcta) VALUES
    (@p, 'LED', TRUE), (@p, 'Incandescente', FALSE), (@p, 'Fluorescente', FALSE);

-- ---------------------------------------------------------------- lección 1
INSERT INTO sesiones (fkCurso, numero, titulo, resumen, bloques) VALUES (1, 1, '¿Qué es la electricidad?', 'La energía que mueve la escuela y tu casa.',
'[{"tipo":"texto","texto":"La electricidad es la energía que hace funcionar los focos, las computadoras, los ventiladores y el refrigerador. Llega a la escuela por cables desde las plantas que la producen."},
{"tipo":"nota","tono":"dato","titulo":"¿Cómo se mide?","texto":"En kilowatts-hora (kWh). Un foco LED encendido 10 horas gasta más o menos 0.1 kWh."},
{"tipo":"lista","titulo":"En el salón usan electricidad","elementos":["Las lámparas del techo","El proyector y la computadora","Los ventiladores o el aire acondicionado","Los cargadores de celulares y tabletas"]},
{"tipo":"nota","tono":"aviso","titulo":"Contamina aunque no se vea","texto":"Producir cada kWh libera cerca de 0.444 kg de CO2 al aire. Por eso ahorrar energía también cuida el planeta."}]');
SET @s := LAST_INSERT_ID();
INSERT INTO cuestionarios (fkCurso, fkSesion, tipo) VALUES (NULL, @s, 'repaso');
SET @q := LAST_INSERT_ID();
INSERT INTO preguntas (fkCuestionario, enunciado, tipo, orden) VALUES (@q, '¿Cuál de estos aparatos usa electricidad?', 'opcion_multiple', 1);
SET @p := LAST_INSERT_ID();
INSERT INTO opciones_pregunta (fkPregunta, texto, es_correcta) VALUES (@p, 'El proyector', TRUE), (@p, 'Un libro', FALSE), (@p, 'Una mochila', FALSE);

-- ---------------------------------------------------------------- lección 2
INSERT INTO sesiones (fkCurso, numero, titulo, resumen, bloques) VALUES (1, 2, 'Cazadores de consumo fantasma', 'Aparatos que gastan aunque nadie los use.',
'[{"tipo":"texto","texto":"El consumo fantasma es la energía que gastan los aparatos aunque nadie los esté usando: un cargador conectado sin el celular, una bocina en espera o un proyector con la luz roja encendida."},
{"tipo":"nota","tono":"consejo","titulo":"Desconecta al final del día","texto":"Si un aparato tiene una lucecita encendida, sigue gastando. Apágalo desde el botón o desconéctalo con ayuda de un adulto."},
{"tipo":"lista","titulo":"Dónde buscar fantasmas","elementos":["Cargadores sin celular","Bocinas y proyectores en espera","Impresoras encendidas todo el día","Computadoras con la pantalla apagada pero prendidas"]},
{"tipo":"nota","tono":"dato","titulo":"Pista del fin de semana","texto":"Si la escuela está vacía y el medidor sigue avanzando, hay un fantasma que cazar."}]');
SET @s := LAST_INSERT_ID();
INSERT INTO cuestionarios (fkCurso, fkSesion, tipo) VALUES (NULL, @s, 'repaso');
SET @q := LAST_INSERT_ID();
INSERT INTO preguntas (fkCuestionario, enunciado, tipo, orden) VALUES (@q, 'Una bocina con la luz encendida sigue gastando energía.', 'verdadero_falso', 1);
SET @p := LAST_INSERT_ID();
INSERT INTO opciones_pregunta (fkPregunta, texto, es_correcta) VALUES (@p, 'Verdadero', TRUE), (@p, 'Falso', FALSE);

-- ---------------------------------------------------------------- lección 3
INSERT INTO sesiones (fkCurso, numero, titulo, resumen, bloques) VALUES (1, 3, 'Iluminación eficiente', 'Incandescente, fluorescente y LED.',
'[{"tipo":"texto","texto":"No todas las lámparas gastan lo mismo para dar la misma luz. Las incandescentes convierten casi toda la energía en calor; las LED la convierten mucho más en luz."},
{"tipo":"nota","tono":"consejo","titulo":"LED","texto":"Usa alrededor de 75 % menos energía que una incandescente que ilumina lo mismo y dura muchas veces más."},
{"tipo":"lista","titulo":"Ideas para el salón","elementos":["Apaga la fila de lámparas junto a la ventana si el salón se ve bien","Mantén limpias ventanas y lámparas","Acomoda los lugares de lectura cerca de la luz"]},
{"tipo":"nota","tono":"dato","titulo":"Cuánto se ahorra","texto":"Si un salón apaga 4 de sus 8 lámparas LED de 30 W durante 3 horas, ahorra 0.36 kWh cada día."}]');
SET @s := LAST_INSERT_ID();
INSERT INTO cuestionarios (fkCurso, fkSesion, tipo) VALUES (NULL, @s, 'repaso');
SET @q := LAST_INSERT_ID();
INSERT INTO preguntas (fkCuestionario, enunciado, tipo, orden) VALUES (@q, '¿Qué conviene hacer si el salón se ve bien con la luz del sol?', 'opcion_multiple', 1);
SET @p := LAST_INSERT_ID();
INSERT INTO opciones_pregunta (fkPregunta, texto, es_correcta) VALUES
    (@p, 'Apagar las lámparas junto a la ventana', TRUE), (@p, 'Prender todas las lámparas', FALSE), (@p, 'Cerrar las cortinas', FALSE);
