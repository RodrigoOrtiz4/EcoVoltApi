-- =====================================================================
-- EcoVolt - Migración 007: teléfonos que reciben notificaciones push (guía 7.9).
--
--   dispositivos: un teléfono por fila, identificado por su ID de instalación de
--   Firebase (FID). Si otra persona inicia sesión en el mismo teléfono, el FID
--   pasa a esa persona. Se borra al cerrar sesión o cuando Firebase avisa que ya
--   no existe (la app se desinstaló).
-- =====================================================================

CREATE TABLE IF NOT EXISTS dispositivos (
    pkDispositivo INT AUTO_INCREMENT PRIMARY KEY,
    fkUsuario     INT NOT NULL,
    fid           VARCHAR(255) NOT NULL,
    plataforma    ENUM('android', 'ios') NOT NULL DEFAULT 'android',
    creado_en     DATETIME NOT NULL,
    ultimo_uso    DATETIME NOT NULL,
    UNIQUE KEY uq_dispositivos_fid (fid),
    KEY ix_dispositivos_usuario (fkUsuario),
    CONSTRAINT fk_dispositivos_usuario FOREIGN KEY (fkUsuario) REFERENCES usuarios(pkUsuario) ON DELETE CASCADE
);
