-- =====================================================================
-- EcoVolt - Migración 006: tipo de reporte (RF-021).
--
--   reportes.tipo: 'desperdicio' (luces o equipos encendidos sin uso) o
--   'falla' (algo descompuesto). Los reportes que ya existían quedan como
--   'desperdicio'; la app móvil siempre envía el tipo.
-- =====================================================================

ALTER TABLE reportes
    ADD COLUMN IF NOT EXISTS tipo ENUM('desperdicio', 'falla') NOT NULL DEFAULT 'desperdicio' AFTER fkArea;

CREATE INDEX IF NOT EXISTS ix_reportes_tipo ON reportes (fkInstitucion, tipo);
