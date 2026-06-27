-- =====================================================================
--  SISTEMA SOPORTE DE PAGOS  —  Innovar Soluciones Web
--  Base de datos: estructura inicial
--  Motor: MySQL / MariaDB  (utf8mb4)
-- =====================================================================

-- ---------------------------------------------------------------------
--  Tabla de registros (unifica los dos formularios: escolar / facturacion)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS pagos (
    id                INT AUTO_INCREMENT PRIMARY KEY,
    tipo              ENUM('escolar','facturacion') NOT NULL,

    -- Campos del formulario
    nombre_estudiante VARCHAR(255) NULL,        -- solo escolar
    numero_factura    VARCHAR(100) NULL,        -- factura en ambos formularios

    -- Archivo de soporte (almacenado de forma segura, servido por descargar.php)
    archivo_guardado  VARCHAR(255) NOT NULL,    -- nombre aleatorio en disco
    archivo_original  VARCHAR(255) NOT NULL,    -- nombre que subió el usuario
    archivo_mime      VARCHAR(120) NULL,
    archivo_tamano    INT NULL,

    -- ----- Campos preparados para la futura lectura con IA/OCR -----
    valor_pago        DECIMAL(15,2) NULL,       -- valor leído del comprobante
    banco             VARCHAR(120)  NULL,       -- banco / entidad
    fecha_pago        DATE          NULL,       -- fecha de la transacción
    referencia        VARCHAR(120)  NULL,       -- nro. de referencia / comprobante
    ocr_estado        ENUM('pendiente','procesado','error','manual') NOT NULL DEFAULT 'pendiente',
    ocr_json          TEXT          NULL,       -- respuesta cruda de la IA (auditoría)

    -- ----- Gestión interna del panel -----
    estado            ENUM('pendiente','verificado','rechazado') NOT NULL DEFAULT 'pendiente',
    notas             TEXT          NULL,
    ip                VARCHAR(45)   NULL,
    user_agent        VARCHAR(255)  NULL,

    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    verificado_at     DATETIME NULL,
    verificado_por    VARCHAR(120) NULL,

    INDEX idx_tipo   (tipo),
    INDEX idx_estado (estado),
    INDEX idx_fecha  (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  Usuarios del panel (empresa)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS usuarios (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    nombre        VARCHAR(120)  NOT NULL,
    email         VARCHAR(160)  NOT NULL UNIQUE,
    password_hash VARCHAR(255)  NOT NULL,
    activo        TINYINT(1)    NOT NULL DEFAULT 1,
    created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ultimo_login  DATETIME      NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
