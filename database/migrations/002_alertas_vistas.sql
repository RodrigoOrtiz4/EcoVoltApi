-- =====================================================================
-- EcoVolt - Migración 002: las alertas no se atienden, se marcan como VISTAS.
--
--   estado:      'nueva' | 'atendida'  ->  'nueva' | 'vista'
--   fkAtendio    -> fkVio      (quién la vio)
--   atendida_en  -> vista_en   (cuándo)
--   nota         -> se elimina (ya no se registra qué se hizo)
-- =====================================================================

ALTER TABLE alertas MODIFY estado ENUM('nueva', 'atendida', 'vista') NOT NULL DEFAULT 'nueva';
UPDATE alertas SET estado = 'vista' WHERE estado = 'atendida';
ALTER TABLE alertas MODIFY estado ENUM('nueva', 'vista') NOT NULL DEFAULT 'nueva';

ALTER TABLE alertas DROP FOREIGN KEY fk_alertas_atendio;
ALTER TABLE alertas
    CHANGE COLUMN fkAtendio fkVio INT NULL,
    CHANGE COLUMN atendida_en vista_en DATETIME NULL,
    DROP COLUMN nota;
ALTER TABLE alertas
    ADD CONSTRAINT fk_alertas_vio FOREIGN KEY (fkVio) REFERENCES usuarios(pkUsuario);
