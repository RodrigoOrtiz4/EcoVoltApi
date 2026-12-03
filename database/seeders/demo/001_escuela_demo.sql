-- =====================================================================
-- EcoVolt - Escuela de demostración (SOLO DESARROLLO)
--
-- Una institución, un administrador y cuentas de prueba por rol, áreas,
-- 13 grupos (RNF-R-002), un curso de ejemplo (su contenido, en la semilla 002)
-- y umbrales de alerta. El instalador solo la carga con APP_ENTORNO=desarrollo:
-- las contraseñas de las cuentas de prueba están publicadas en database/README.md.
-- Los catálogos (tipos de equipo y precios de tarifa) están en seeders/000_catalogos.sql.
--
-- Antes se llamaba seeders/001_datos_iniciales.sql.
-- Usa llaves explícitas e INSERT IGNORE para poder ejecutarse más de una vez.
-- =====================================================================

USE ecovolt;

-- ---------------------------------------------------------------------
-- Institución
-- ---------------------------------------------------------------------
INSERT IGNORE INTO instituciones (pkInstitucion, nombre, giro, clave, activa) VALUES
    (1, 'Escuela Primaria Héroes de Chapultepec', 'Educación básica', 'HCHAP-TUL', TRUE);

-- ---------------------------------------------------------------------
-- Usuarios de prueba (correo en minúsculas; hash BCrypt con prefijo $2a$,
-- compatible con jbcrypt del escritorio). Sin pregunta de seguridad: la web
-- les pedirá configurarla en su primer inicio de sesión.
-- ---------------------------------------------------------------------
INSERT IGNORE INTO usuarios (pkUsuario, nombre, apellido, correo, contrasena, rol, telefono, fkInstitucion, estado) VALUES
    (1, 'Administrador', 'EcoVolt', 'admin.ecovolt@escuela.edu.mx',
        '$2a$10$kbCzyB6j9MmW3xGw1JMu.eOf.z9sg3dbqaZbxA3.L3JsqLWtlNq1W', 'ADMINISTRATIVO', '7715550101', 1, 'ACTIVO'),
    (2, 'Docente', 'Demostración', 'docente.demo@escuela.edu.mx',
        '$2a$10$kbCzyB6j9MmW3xGw1JMu.eOf.z9sg3dbqaZbxA3.L3JsqLWtlNq1W', 'DOCENTE', '7715550102', 1, 'ACTIVO'),
    (3, 'Operativo', 'Demostración', 'operativo.demo@escuela.edu.mx',
        '$2a$10$kbCzyB6j9MmW3xGw1JMu.eOf.z9sg3dbqaZbxA3.L3JsqLWtlNq1W', 'OPERATIVO', '7715550103', 1, 'ACTIVO'),
    (4, 'Responsable', 'Lectura', 'lectura.demo@escuela.edu.mx',
        '$2a$10$kbCzyB6j9MmW3xGw1JMu.eOf.z9sg3dbqaZbxA3.L3JsqLWtlNq1W', 'RESPONSABLE_LECTURA', '7715550104', 1, 'ACTIVO');

-- ---------------------------------------------------------------------
-- Áreas de la escuela (los tipos de equipo están en seeders/000_catalogos.sql)
-- ---------------------------------------------------------------------
INSERT IGNORE INTO areas (pkArea, nombre, fkInstitucion) VALUES
    (1, 'Dirección', 1),
    (2, 'Aulas', 1),
    (3, 'Sala de cómputo', 1),
    (4, 'Biblioteca', 1),
    (5, 'Patio y exteriores', 1),
    (6, 'Sanitarios', 1),
    (7, 'Cooperativa', 1),
    (8, 'Bodega', 1);

-- ---------------------------------------------------------------------
-- Umbrales de alerta (valores PROVISIONALES: el Apéndice A del SRS los deja
-- por definir con el Ing. Karim Bretón Lugo y el Director; editables en la web)
-- ---------------------------------------------------------------------
INSERT IGNORE INTO umbrales_alerta (fkInstitucion, fantasma_kwh, excesivo_pct, semanas_comparacion, semanas_minimas) VALUES
    (1, 5.00, 30.00, 0, 3);

-- ---------------------------------------------------------------------
-- 13 grupos (RNF-R-002), todos a cargo del docente de prueba
-- ---------------------------------------------------------------------
INSERT IGNORE INTO grupos (pkGrupo, fkInstitucion, fkDocente, nombre, grado, codigo_acceso, activo) VALUES
    (1,  1, 2, '1° A', '1°', 'W265N4', TRUE),
    (2,  1, 2, '1° B', '1°', 'GT8939', TRUE),
    (3,  1, 2, '2° A', '2°', 'ATGW8F', TRUE),
    (4,  1, 2, '2° B', '2°', 'TNJK9M', TRUE),
    (5,  1, 2, '3° A', '3°', 'UVNWU9', TRUE),
    (6,  1, 2, '3° B', '3°', 'AUTSVU', TRUE),
    (7,  1, 2, '4° A', '4°', 'MS6ZT8', TRUE),
    (8,  1, 2, '4° B', '4°', 'R5XU5D', TRUE),
    (9,  1, 2, '5° A', '5°', 'W9BMJW', TRUE),
    (10, 1, 2, '5° B', '5°', '953RS7', TRUE),
    (11, 1, 2, '6° A', '6°', 'YS667B', TRUE),
    (12, 1, 2, '6° B', '6°', 'Y7SGG6', TRUE),
    (13, 1, 2, '6° C', '6°', 'B5SR24', TRUE);

-- ---------------------------------------------------------------------
-- Retos de ahorro: no hay retos iniciales. Cada docente crea los suyos desde la web
-- (migración 009); los puntos dependen del tipo: escuela 10, hogar 15.
-- ---------------------------------------------------------------------

-- ---------------------------------------------------------------------
-- Curso de ejemplo publicado en los 13 grupos
-- ---------------------------------------------------------------------
INSERT IGNORE INTO cursos (pkCurso, fkInstitucion, fkDocente, titulo, descripcion, estado) VALUES
    (1, 1, 2, 'Brigada Energética: primeros pasos',
        'Aprende qué es la energía eléctrica, de dónde viene y cómo cuidarla en la escuela y en casa.',
        'publicado');

INSERT IGNORE INTO curso_grupo (fkCurso, fkGrupo)
    SELECT 1, pkGrupo FROM grupos WHERE fkInstitucion = 1;

-- Sus lecciones y su evaluación están en la semilla 002_curso_ejemplo.sql (migración 010).
