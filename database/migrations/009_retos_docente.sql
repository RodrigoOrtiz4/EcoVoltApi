-- =====================================================================
-- EcoVolt - Migración 009: retos creados por el docente y validados por él.
--
--   - El docente crea sus retos (borrador → publicado en sus grupos). Publicado, su
--     contenido ya no cambia; solo sus grupos. La fecha límite es opcional.
--   - Los retos sin docente son EJEMPLOS: el docente los copia para crear los suyos.
--   - Los puntos dependen del tipo: escuela 10, hogar 15.
--   - El alumno ENVÍA el reto desde la app (foto de evidencia opcional). El docente lo
--     valida (y entonces se dan los puntos) o lo rechaza con un motivo; uno rechazado se
--     puede volver a enviar. La foto se borra al validarlo o rechazarlo.
--   - Lo que ya estaba completado pasa como validado (con sus puntos ya dados).
-- =====================================================================

ALTER TABLE retos_ahorro
    ADD COLUMN IF NOT EXISTS fkDocente    INT  NULL AFTER fkInstitucion,
    ADD COLUMN IF NOT EXISTS estado       ENUM('guardado', 'publicado') NOT NULL DEFAULT 'guardado' AFTER puntos,
    ADD COLUMN IF NOT EXISTS fecha_limite DATE NULL AFTER estado,
    ADD COLUMN IF NOT EXISTS creado_en    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP;

ALTER TABLE retos_ahorro
    ADD CONSTRAINT fk_retos_docente FOREIGN KEY (fkDocente) REFERENCES usuarios(pkUsuario);

CREATE INDEX IF NOT EXISTS ix_retos_docente ON retos_ahorro (fkDocente, estado);

UPDATE retos_ahorro SET puntos = IF(tipo = 'hogar', 15, 10) WHERE fkDocente IS NULL;

CREATE TABLE IF NOT EXISTS reto_grupo (
    fkReto       INT      NOT NULL,
    fkGrupo      INT      NOT NULL,
    publicado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (fkReto, fkGrupo),
    CONSTRAINT fk_reto_grupo_reto
        FOREIGN KEY (fkReto) REFERENCES retos_ahorro(pkRetoAhorro) ON DELETE CASCADE,
    CONSTRAINT fk_reto_grupo_grupo
        FOREIGN KEY (fkGrupo) REFERENCES grupos(pkGrupo)
);

-- Un envío por alumno y reto; si se rechaza y lo vuelve a mandar, se actualiza la misma fila.
CREATE TABLE IF NOT EXISTS envios_reto (
    pkEnvioReto INT AUTO_INCREMENT PRIMARY KEY,
    fkReto      INT          NOT NULL,
    fkAlumno    INT          NOT NULL,
    fkGrupo     INT          NULL,
    estado      ENUM('por_validar', 'validado', 'rechazado') NOT NULL DEFAULT 'por_validar',
    comentario  VARCHAR(300) NULL,
    foto_url    VARCHAR(255) NULL,
    motivo      VARCHAR(200) NULL,
    veces       INT          NOT NULL DEFAULT 1,
    enviado_en  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    revisado_en DATETIME     NULL,
    fkRevisor   INT          NULL,
    UNIQUE KEY uq_envio_reto_alumno (fkReto, fkAlumno),
    KEY ix_envios_grupo_estado (fkGrupo, estado),
    CONSTRAINT fk_envios_reto
        FOREIGN KEY (fkReto) REFERENCES retos_ahorro(pkRetoAhorro) ON DELETE CASCADE,
    CONSTRAINT fk_envios_alumno
        FOREIGN KEY (fkAlumno) REFERENCES usuarios(pkUsuario),
    CONSTRAINT fk_envios_grupo
        FOREIGN KEY (fkGrupo) REFERENCES grupos(pkGrupo),
    CONSTRAINT fk_envios_revisor
        FOREIGN KEY (fkRevisor) REFERENCES usuarios(pkUsuario)
);

INSERT IGNORE INTO envios_reto (fkReto, fkAlumno, fkGrupo, estado, enviado_en, revisado_en)
SELECT rc.fkRetoAhorro, rc.fkAlumno,
       (SELECT ag.fkGrupo FROM alumno_grupo ag WHERE ag.fkAlumno = rc.fkAlumno AND ag.hasta IS NULL LIMIT 1),
       'validado', rc.completado_en, rc.completado_en
  FROM reto_completado rc;

DROP TABLE IF EXISTS reto_completado;

ALTER TABLE notificaciones
    MODIFY tipo ENUM('lectura_faltante', 'solicitud_cuenta', 'alerta_consumo', 'reporte_nuevo',
                     'curso_publicado', 'lectura_registrada',
                     'reto_publicado', 'retos_por_validar', 'reto_validado', 'reto_rechazado') NOT NULL;
