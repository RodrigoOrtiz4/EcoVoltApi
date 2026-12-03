-- =====================================================================
-- EcoVolt - Migración 003: reportes de desperdicio y fallas (RF-021 a RF-023).
--
--   historial_estatus_reporte.comentario: nota opcional de quien cambia el estatus
--   (p. ej. el motivo de un descarte o lo que se reparó).
-- =====================================================================

ALTER TABLE historial_estatus_reporte
    ADD COLUMN IF NOT EXISTS comentario VARCHAR(255) NULL AFTER estatus_nuevo;

CREATE INDEX IF NOT EXISTS ix_historial_reporte ON historial_estatus_reporte (fkReporte, fecha);
