-- =====================================================================
-- EcoVolt - Esquema de la base de datos central
--
-- CONVENCIONES
--   * Llaves primarias:  pk + NombreDeLaEntidad 
--   * Llaves foráneas:   fk + NombreDeLaEntidad  
--   * Las columnas que no son llaves conservan su nombre original.
-- =====================================================================

CREATE DATABASE IF NOT EXISTS ecovolt
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE ecovolt;

CREATE TABLE IF NOT EXISTS instituciones (
    pkInstitucion INT AUTO_INCREMENT PRIMARY KEY,
    nombre        VARCHAR(100) NOT NULL,
    giro          VARCHAR(50)  NOT NULL,
    clave         VARCHAR(20)  NULL UNIQUE,           
    activa        BOOLEAN      NOT NULL DEFAULT TRUE  
);

CREATE TABLE IF NOT EXISTS tarifas_precios (
    pkTarifaPrecio INT AUTO_INCREMENT PRIMARY KEY,
    codigo         VARCHAR(20)   NOT NULL,
    campo          VARCHAR(30)   NOT NULL,
    valor          DECIMAL(10,4) NOT NULL,
    UNIQUE KEY uq_codigo_campo (codigo, campo)
);

CREATE TABLE IF NOT EXISTS bitacora_precios_tarifa (
    pkBitacoraPrecioTarifa INT AUTO_INCREMENT PRIMARY KEY,
    correo_usuario         VARCHAR(50)   NOT NULL,
    fecha                  DATETIME      NOT NULL,
    codigo_tarifa          VARCHAR(20)   NOT NULL,
    campo                  VARCHAR(30)   NOT NULL,
    valor_anterior         DECIMAL(10,4) NOT NULL,
    valor_nuevo            DECIMAL(10,4) NOT NULL
);

CREATE TABLE IF NOT EXISTS recuperaciones_contrasena (
    pkRecuperacionContrasena INT AUTO_INCREMENT PRIMARY KEY,
    correo                   VARCHAR(50)  NOT NULL,
    codigo_hash              VARCHAR(100) NOT NULL,
    fecha_expiracion         DATETIME     NOT NULL,
    usado                    BOOLEAN      NOT NULL DEFAULT FALSE,
    intentos                 INT          NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS usuarios (
    pkUsuario     INT AUTO_INCREMENT PRIMARY KEY,
    nombre        VARCHAR(30)  NOT NULL,
    apellido      VARCHAR(30)  NOT NULL,
    correo        VARCHAR(50)  NOT NULL UNIQUE,
    contrasena    VARCHAR(100) NOT NULL,
    rol           ENUM('ADMINISTRATIVO', 'OPERATIVO', 'DOCENTE', 'RESPONSABLE_LECTURA', 'ALUMNO') NOT NULL,
    telefono      VARCHAR(10),
    fkInstitucion INT NOT NULL,
    estado        ENUM('ACTIVO', 'INACTIVO') NOT NULL DEFAULT 'ACTIVO',
    CONSTRAINT fk_usuarios_institucion
        FOREIGN KEY (fkInstitucion) REFERENCES instituciones(pkInstitucion),
    CONSTRAINT ck_usuarios_correo_minusculas
        CHECK (CAST(correo AS BINARY) = CAST(LOWER(correo) AS BINARY))
);

CREATE TABLE IF NOT EXISTS tipos (
    pkTipo INT AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(40) NOT NULL
);

CREATE TABLE IF NOT EXISTS areas (
    pkArea        INT AUTO_INCREMENT PRIMARY KEY,
    nombre        VARCHAR(40) NOT NULL,
    fkInstitucion INT NOT NULL,
    CONSTRAINT fk_areas_institucion
        FOREIGN KEY (fkInstitucion) REFERENCES instituciones(pkInstitucion)
);

CREATE TABLE IF NOT EXISTS activos (
    pkActivo      INT AUTO_INCREMENT PRIMARY KEY,
    fkTipo        INT          NOT NULL,
    nombre        VARCHAR(60)  NOT NULL,
    fkArea        INT          NOT NULL,
    potencia      DECIMAL(8,2) NOT NULL,
    cantidad      INT          NOT NULL,
    horas         DECIMAL(4,2) NOT NULL,
    dias          DECIMAL(3,1) NOT NULL,
    vida          INT          NOT NULL,
    fecha         DATE         NOT NULL,
    fkInstitucion INT NOT NULL,
    CONSTRAINT fk_activos_tipo
        FOREIGN KEY (fkTipo) REFERENCES tipos(pkTipo),
    CONSTRAINT fk_activos_area
        FOREIGN KEY (fkArea) REFERENCES areas(pkArea),
    CONSTRAINT fk_activos_institucion
        FOREIGN KEY (fkInstitucion) REFERENCES instituciones(pkInstitucion)
);

CREATE TABLE IF NOT EXISTS lecturas (
    pkLectura     INT AUTO_INCREMENT PRIMARY KEY,
    tarifa        VARCHAR(20)   NOT NULL,
    fecha         DATE          NOT NULL,
    lecAnterior   DECIMAL(8,2)  NOT NULL,
    lecActual     DECIMAL(8,2)  NOT NULL,
    consumo       DECIMAL(8,2)  NOT NULL,
    reactiva      DECIMAL(8,2),
    factor        DECIMAL(5,2),
    multiplicador DECIMAL(5,2)  NOT NULL,
    dap           DECIMAL(10,2) NOT NULL,
    monto         DECIMAL(10,2) NOT NULL,
    fkInstitucion INT NOT NULL,
    CONSTRAINT fk_lecturas_institucion
        FOREIGN KEY (fkInstitucion) REFERENCES instituciones(pkInstitucion)
);

CREATE TABLE IF NOT EXISTS diagnosticos (
    pkDiagnostico   INT AUTO_INCREMENT PRIMARY KEY,
    fecha           DATE NOT NULL,
    consumoEsperado DECIMAL(8,2) NOT NULL,
    consumoReal     DECIMAL(8,2) NOT NULL,
    monto_esperado  DECIMAL(10,2) NULL, 
    kwh_ahorrados   DECIMAL(8,2)  NULL, 
    fkInstitucion   INT NOT NULL,
    fkLectura       INT NOT NULL UNIQUE,
    CONSTRAINT fk_diagnosticos_institucion
        FOREIGN KEY (fkInstitucion) REFERENCES instituciones(pkInstitucion),
    CONSTRAINT fk_diagnosticos_lectura
        FOREIGN KEY (fkLectura) REFERENCES lecturas(pkLectura) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS lecturas_medidor (
    pkLecturaMedidor INT AUTO_INCREMENT PRIMARY KEY,
    uuid_cliente     CHAR(36)      NOT NULL UNIQUE,
    fkInstitucion    INT           NOT NULL,
    fkResponsable    INT           NOT NULL,
    tipo             ENUM('cierre', 'inicio') NOT NULL,
    valor_kwh        DECIMAL(10,2) NOT NULL,
    capturada_en     DATETIME      NOT NULL,
    recibida_en      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    foto_url         VARCHAR(255),
    metodo           ENUM('ocr', 'manual') NOT NULL,
    estado           ENUM('por_confirmar', 'pendiente_de_envio', 'en_validacion', 'registrada', 'usada_en_calculo', 'omitida')
                     NOT NULL DEFAULT 'por_confirmar',
    es_atipica       BOOLEAN       NOT NULL DEFAULT FALSE,
    CONSTRAINT fk_lecturas_medidor_institucion
        FOREIGN KEY (fkInstitucion) REFERENCES instituciones(pkInstitucion),
    CONSTRAINT fk_lecturas_medidor_responsable
        FOREIGN KEY (fkResponsable) REFERENCES usuarios(pkUsuario)
);

CREATE TABLE IF NOT EXISTS consumos_fin_semana (
    pkConsumoFinSemana INT AUTO_INCREMENT PRIMARY KEY,
    fkInstitucion      INT           NOT NULL,
    fkLecturaCierre    INT           NOT NULL,
    fkLecturaInicio    INT           NOT NULL,
    consumo_kwh        DECIMAL(10,2) NOT NULL,
    periodo_inicio     DATE          NOT NULL,
    periodo_fin        DATE          NOT NULL,
    calculado_en       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_consumo_lecturas (fkLecturaCierre, fkLecturaInicio),
    CONSTRAINT fk_consumos_institucion
        FOREIGN KEY (fkInstitucion) REFERENCES instituciones(pkInstitucion),
    CONSTRAINT fk_consumos_lectura_cierre
        FOREIGN KEY (fkLecturaCierre) REFERENCES lecturas_medidor(pkLecturaMedidor),
    CONSTRAINT fk_consumos_lectura_inicio
        FOREIGN KEY (fkLecturaInicio) REFERENCES lecturas_medidor(pkLecturaMedidor)
);

CREATE TABLE IF NOT EXISTS alertas (
    pkAlerta           INT AUTO_INCREMENT PRIMARY KEY,
    fkInstitucion      INT          NOT NULL,
    fkConsumoFinSemana INT          NOT NULL,
    mensaje            VARCHAR(255) NOT NULL,
    creada_en          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_alertas_institucion
        FOREIGN KEY (fkInstitucion) REFERENCES instituciones(pkInstitucion),
    CONSTRAINT fk_alertas_consumo
        FOREIGN KEY (fkConsumoFinSemana) REFERENCES consumos_fin_semana(pkConsumoFinSemana)
        ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS umbrales_alerta (
    fkInstitucion INT PRIMARY KEY,
    fantasma_kwh  DECIMAL(10,2) NOT NULL,
    CONSTRAINT fk_umbrales_institucion
        FOREIGN KEY (fkInstitucion) REFERENCES instituciones(pkInstitucion)
);

CREATE TABLE IF NOT EXISTS reportes (
    pkReporte     INT AUTO_INCREMENT PRIMARY KEY,
    uuid_cliente  CHAR(36)     NOT NULL UNIQUE,
    fkInstitucion INT          NOT NULL,
    fkUsuario     INT          NOT NULL,
    fkArea        INT          NOT NULL,
    descripcion   VARCHAR(500) NOT NULL,
    foto_url      VARCHAR(255),
    capturado_en  DATETIME     NOT NULL,
    recibido_en   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    estatus       ENUM('pendiente_de_envio', 'recibido', 'en_atencion', 'resuelto', 'descartado') NOT NULL DEFAULT 'recibido',
    fkAtiende     INT          NULL,
    CONSTRAINT fk_reportes_institucion
        FOREIGN KEY (fkInstitucion) REFERENCES instituciones(pkInstitucion),
    CONSTRAINT fk_reportes_usuario
        FOREIGN KEY (fkUsuario) REFERENCES usuarios(pkUsuario),
    CONSTRAINT fk_reportes_area
        FOREIGN KEY (fkArea) REFERENCES areas(pkArea),
    CONSTRAINT fk_reportes_atiende
        FOREIGN KEY (fkAtiende) REFERENCES usuarios(pkUsuario)
);

CREATE TABLE IF NOT EXISTS historial_estatus_reporte (
    pkHistorialEstatusReporte INT AUTO_INCREMENT PRIMARY KEY,
    fkReporte                 INT      NOT NULL,
    estatus_anterior          ENUM('pendiente_de_envio', 'recibido', 'en_atencion', 'resuelto', 'descartado') NULL,
    estatus_nuevo             ENUM('pendiente_de_envio', 'recibido', 'en_atencion', 'resuelto', 'descartado') NOT NULL,
    fkUsuario                 INT      NOT NULL,
    fecha                     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_historial_reporte
        FOREIGN KEY (fkReporte) REFERENCES reportes(pkReporte) ON DELETE CASCADE,
    CONSTRAINT fk_historial_usuario
        FOREIGN KEY (fkUsuario) REFERENCES usuarios(pkUsuario)
);

CREATE TABLE IF NOT EXISTS grupos (
    pkGrupo       INT AUTO_INCREMENT PRIMARY KEY,
    fkInstitucion INT         NOT NULL,
    fkDocente     INT         NOT NULL,
    nombre        VARCHAR(40) NOT NULL,
    grado         VARCHAR(20) NOT NULL,
    codigo_acceso VARCHAR(10) NOT NULL UNIQUE,
    activo        BOOLEAN     NOT NULL DEFAULT TRUE,
    CONSTRAINT fk_grupos_institucion
        FOREIGN KEY (fkInstitucion) REFERENCES instituciones(pkInstitucion),
    CONSTRAINT fk_grupos_docente
        FOREIGN KEY (fkDocente) REFERENCES usuarios(pkUsuario)
);

CREATE TABLE IF NOT EXISTS alumno_grupo (
    fkAlumno INT  NOT NULL,
    fkGrupo  INT  NOT NULL,
    desde    DATE NOT NULL,
    hasta    DATE NULL,
    PRIMARY KEY (fkAlumno, fkGrupo, desde),
    CONSTRAINT fk_alumno_grupo_alumno
        FOREIGN KEY (fkAlumno) REFERENCES usuarios(pkUsuario),
    CONSTRAINT fk_alumno_grupo_grupo
        FOREIGN KEY (fkGrupo) REFERENCES grupos(pkGrupo)
);

CREATE TABLE IF NOT EXISTS cursos (
    pkCurso       INT AUTO_INCREMENT PRIMARY KEY,
    fkInstitucion INT          NOT NULL,
    fkDocente     INT          NOT NULL,
    titulo        VARCHAR(100) NOT NULL,
    descripcion   TEXT,
    estado        ENUM('guardado', 'publicado') NOT NULL DEFAULT 'guardado',
    CONSTRAINT fk_cursos_institucion
        FOREIGN KEY (fkInstitucion) REFERENCES instituciones(pkInstitucion),
    CONSTRAINT fk_cursos_docente
        FOREIGN KEY (fkDocente) REFERENCES usuarios(pkUsuario)
);

CREATE TABLE IF NOT EXISTS curso_grupo (
    fkCurso      INT      NOT NULL,
    fkGrupo      INT      NOT NULL,
    publicado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (fkCurso, fkGrupo),
    CONSTRAINT fk_curso_grupo_curso
        FOREIGN KEY (fkCurso) REFERENCES cursos(pkCurso) ON DELETE CASCADE,
    CONSTRAINT fk_curso_grupo_grupo
        FOREIGN KEY (fkGrupo) REFERENCES grupos(pkGrupo)
);

CREATE TABLE IF NOT EXISTS sesiones (
    pkSesion    INT AUTO_INCREMENT PRIMARY KEY,
    fkCurso     INT          NOT NULL,
    numero      INT          NOT NULL,
    titulo      VARCHAR(100) NOT NULL,
    contenido   TEXT,
    recurso_url VARCHAR(255),
    UNIQUE KEY uq_sesion_curso_numero (fkCurso, numero),
    CONSTRAINT fk_sesiones_curso
        FOREIGN KEY (fkCurso) REFERENCES cursos(pkCurso) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS cuestionarios (
    pkCuestionario INT AUTO_INCREMENT PRIMARY KEY,
    fkSesion       INT NOT NULL,
    tipo           ENUM('inicial', 'final') NOT NULL,
    UNIQUE KEY uq_cuestionario_sesion_tipo (fkSesion, tipo),
    CONSTRAINT fk_cuestionarios_sesion
        FOREIGN KEY (fkSesion) REFERENCES sesiones(pkSesion) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS preguntas (
    pkPregunta     INT AUTO_INCREMENT PRIMARY KEY,
    fkCuestionario INT          NOT NULL,
    enunciado      VARCHAR(500) NOT NULL,
    tipo           ENUM('opcion_multiple', 'verdadero_falso') NOT NULL,
    orden          INT          NOT NULL,
    CONSTRAINT fk_preguntas_cuestionario
        FOREIGN KEY (fkCuestionario) REFERENCES cuestionarios(pkCuestionario) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS opciones_pregunta (
    pkOpcionPregunta INT AUTO_INCREMENT PRIMARY KEY,
    fkPregunta       INT          NOT NULL,
    texto            VARCHAR(255) NOT NULL,
    es_correcta      BOOLEAN      NOT NULL DEFAULT FALSE,
    CONSTRAINT fk_opciones_pregunta
        FOREIGN KEY (fkPregunta) REFERENCES preguntas(pkPregunta) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS intentos_cuestionario (
    pkIntentoCuestionario INT AUTO_INCREMENT PRIMARY KEY,
    fkAlumno              INT          NOT NULL,
    fkCuestionario        INT          NOT NULL,
    respuestas            JSON,
    calificacion          DECIMAL(5,2) NULL,
    terminado             BOOLEAN      NOT NULL DEFAULT FALSE,
    iniciado_en           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    terminado_en          DATETIME     NULL,
    CONSTRAINT fk_intentos_alumno
        FOREIGN KEY (fkAlumno) REFERENCES usuarios(pkUsuario),
    CONSTRAINT fk_intentos_cuestionario
        FOREIGN KEY (fkCuestionario) REFERENCES cuestionarios(pkCuestionario)
);

CREATE TABLE IF NOT EXISTS avance_sesion (
    fkAlumno      INT NOT NULL,
    fkSesion      INT NOT NULL,
    estado        ENUM('no_iniciada', 'en_curso', 'completada')
                  NOT NULL DEFAULT 'no_iniciada',
    completada_en DATETIME NULL,
    PRIMARY KEY (fkAlumno, fkSesion),
    CONSTRAINT fk_avance_alumno
        FOREIGN KEY (fkAlumno) REFERENCES usuarios(pkUsuario),
    CONSTRAINT fk_avance_sesion
        FOREIGN KEY (fkSesion) REFERENCES sesiones(pkSesion)
);

CREATE TABLE IF NOT EXISTS retos_ahorro (
    pkRetoAhorro  INT AUTO_INCREMENT PRIMARY KEY,
    fkInstitucion INT          NOT NULL,
    titulo        VARCHAR(100) NOT NULL,
    descripcion   TEXT,
    tipo          ENUM('escuela', 'hogar') NOT NULL,
    puntos        INT          NOT NULL,
    activo        BOOLEAN      NOT NULL DEFAULT TRUE,
    CONSTRAINT fk_retos_institucion
        FOREIGN KEY (fkInstitucion) REFERENCES instituciones(pkInstitucion)
);

CREATE TABLE IF NOT EXISTS reto_completado (
    fkAlumno      INT      NOT NULL,
    fkRetoAhorro  INT      NOT NULL,
    completado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (fkAlumno, fkRetoAhorro),
    CONSTRAINT fk_reto_completado_alumno
        FOREIGN KEY (fkAlumno) REFERENCES usuarios(pkUsuario),
    CONSTRAINT fk_reto_completado_reto
        FOREIGN KEY (fkRetoAhorro) REFERENCES retos_ahorro(pkRetoAhorro)
);

CREATE TABLE IF NOT EXISTS puntos_impacto (
    pkPuntoImpacto INT AUTO_INCREMENT PRIMARY KEY,
    fkAlumno       INT      NOT NULL,
    origen         ENUM('sesion', 'reto') NOT NULL,
    id_origen      INT      NOT NULL,
    puntos         INT      NOT NULL,
    fecha          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_puntos_alumno
        FOREIGN KEY (fkAlumno) REFERENCES usuarios(pkUsuario)
);
