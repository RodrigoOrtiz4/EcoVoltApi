-- =====================================================================
-- EcoVolt - Migración 016: bitácora de respaldos por institución (03/12/2026).
--
--   Cada noche se genera un respaldo de los datos de cada institución
--   (artisan respaldos:generar) y el Administrativo puede restaurarlo desde
--   la web. Aquí queda registro de cada respaldo generado, cada restauración
--   y cada error, para mostrarlo en la página de Respaldos. También agrega los
--   tipos de aviso respaldo_error y respaldo_restaurado.
--
--   No tiene llave foránea a usuarios: al restaurar se borran y se vuelven a
--   crear las cuentas de la escuela, y este registro debe sobrevivir. Quién
--   restauró se guarda como texto (nombre y correo).
-- =====================================================================

CREATE TABLE IF NOT EXISTS bitacora_respaldos (
    pkBitacoraRespaldo INT AUTO_INCREMENT PRIMARY KEY,
    fkInstitucion      INT          NOT NULL,
    evento             ENUM('generado', 'restaurado', 'error_generar', 'error_restaurar') NOT NULL,
    respaldo           VARCHAR(40)  NULL,
    detalle            VARCHAR(500) NULL,
    usuario            VARCHAR(160) NULL,
    fecha              DATETIME     NOT NULL,
    INDEX ix_bitacora_respaldos (fkInstitucion, fecha),
    CONSTRAINT fk_bitacora_respaldos_institucion
        FOREIGN KEY (fkInstitucion) REFERENCES instituciones(pkInstitucion)
);

-- Avisos a los Administrativos: el respaldo nocturno falló o alguien restauró uno
ALTER TABLE notificaciones
    MODIFY tipo ENUM('lectura_faltante', 'solicitud_cuenta', 'alerta_consumo', 'reporte_nuevo',
                     'curso_publicado', 'lectura_registrada',
                     'reto_publicado', 'retos_por_validar', 'reto_validado', 'reto_rechazado',
                     'respaldo_error', 'respaldo_restaurado') NOT NULL;
