-- =====================================================================
-- EcoVolt - Catálogos (se cargan siempre, también en producción)
--
--   - Tipos de equipo: catálogo global; el escritorio los usa al registrar activos.
--   - Precios de tarifa CFE: los que usan las calculadoras y el diagnóstico del escritorio.
--
-- Los datos de ejemplo (escuela, cuentas de prueba, grupos, curso) están en seeders/demo/
-- y el instalador solo los carga con APP_ENTORNO=desarrollo.
-- Usa llaves explícitas e INSERT IGNORE para poder ejecutarse más de una vez.
-- =====================================================================

USE ecovolt;

-- ---------------------------------------------------------------------
-- Tipos de equipo (catálogo global)
-- ---------------------------------------------------------------------
INSERT IGNORE INTO tipos (pkTipo, nombre) VALUES
    (1, 'Iluminación'),
    (2, 'Equipo de cómputo'),
    (3, 'Climatización y ventilación'),
    (4, 'Audio y video'),
    (5, 'Electrodomésticos'),
    (6, 'Bombeo de agua'),
    (7, 'Otros');

-- ---------------------------------------------------------------------
-- Precios de tarifa CFE (mismos valores por defecto que el escritorio,
-- CalculadoraTarifaFactory; el escritorio los trata como precios guardados)
-- ---------------------------------------------------------------------
INSERT IGNORE INTO tarifas_precios (codigo, campo, valor) VALUES
    ('1',  'precioBasico', 1.1250), ('1',  'precioIntermedio', 1.3690), ('1',  'precioExcedente', 4.0040),
    ('1A', 'precioBasico', 1.1250), ('1A', 'precioIntermedio', 1.3690), ('1A', 'precioExcedente', 4.0040),
    ('1B', 'precioBasico', 1.1250), ('1B', 'precioIntermedio', 1.3690), ('1B', 'precioExcedente', 4.0040),
    ('1C', 'precioBasico', 1.1250), ('1C', 'precioIntermedio', 1.3690), ('1C', 'precioExcedente', 4.0040),
    ('1D', 'precioBasico', 1.1250), ('1D', 'precioIntermedio', 1.3690), ('1D', 'precioExcedente', 4.0040),
    ('1E', 'precioBasico', 1.1250), ('1E', 'precioIntermedio', 1.3690), ('1E', 'precioExcedente', 4.0040),
    ('1F', 'precioBasico', 1.1250), ('1F', 'precioIntermedio', 1.3690), ('1F', 'precioExcedente', 4.0040),
    ('DAC',   'precioPorKwh', 6.2200), ('DAC',   'cargoFijo', 144.9500), ('DAC',   'cargoDistribucion', 0.0000),
    ('PDBT',  'precioPorKwh', 3.7000), ('PDBT',  'cargoFijo', 120.0000), ('PDBT',  'cargoDistribucion', 0.0000),
    ('GDBT',  'precioPorKwh', 2.8000), ('GDBT',  'cargoFijo', 300.0000), ('GDBT',  'cargoDistribucion', 0.0000),
    ('GDMTO', 'precioPorKwh', 2.2000), ('GDMTO', 'cargoFijo', 700.0000), ('GDMTO', 'cargoDistribucion', 120.0000),
    ('GDMTH', 'precioBase', 1.4000), ('GDMTH', 'precioIntermedio', 1.9200), ('GDMTH', 'precioPunta', 2.2000), ('GDMTH', 'cargoFijo', 335.3600),
    ('DIST',  'precioBase', 1.2000), ('DIST',  'precioIntermedio', 1.8000), ('DIST',  'precioPunta', 3.2000), ('DIST',  'cargoFijo', 826.0000),
    ('DIT',   'precioBase', 1.2000), ('DIT',   'precioIntermedio', 1.8000), ('DIT',   'precioPunta', 3.2000), ('DIT',   'cargoFijo', 826.0000);
