-- =====================================================================
-- EcoVolt - Semilla 003: teléfono en las cuentas de prueba.
--
--   Desde el 28/11/2026 el apellido y el teléfono (10 dígitos) son obligatorios en la API,
--   la web y la app. Las cuentas de prueba se habían creado sin teléfono; aquí reciben uno
--   ficticio (771 555 01xx) para que puedan editar sus datos sin que se les pida.
--   Los alumnos de demostración (database/demo_aprendizaje.php) ya se crean con teléfono.
-- =====================================================================

UPDATE usuarios SET telefono = '7715550101' WHERE correo = 'admin.ecovolt@escuela.edu.mx' AND (telefono IS NULL OR telefono = '');
UPDATE usuarios SET telefono = '7715550102' WHERE correo = 'docente.demo@escuela.edu.mx' AND (telefono IS NULL OR telefono = '');
UPDATE usuarios SET telefono = '7715550103' WHERE correo = 'operativo.demo@escuela.edu.mx' AND (telefono IS NULL OR telefono = '');
UPDATE usuarios SET telefono = '7715550104' WHERE correo = 'lectura.demo@escuela.edu.mx' AND (telefono IS NULL OR telefono = '');
UPDATE usuarios SET telefono = '7715550105' WHERE correo = 'operativo2.demo@escuela.edu.mx' AND (telefono IS NULL OR telefono = '');
UPDATE usuarios SET telefono = '7715550106' WHERE correo = 'operativo3.demo@escuela.edu.mx' AND (telefono IS NULL OR telefono = '');
