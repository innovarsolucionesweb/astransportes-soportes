-- =====================================================================
--  Migracion: persistencia del cuadre de bancos
--  Ejecutar UNA vez:  mysql wwwastra_pagos < migracion_extractos.sql
-- =====================================================================

CREATE TABLE IF NOT EXISTS extractos (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    archivo_nombre  VARCHAR(255) NOT NULL,
    archivo_hash    CHAR(64) NOT NULL,
    cuenta          VARCHAR(40)  NULL,
    nit             VARCHAR(30)  NULL,
    saldo           VARCHAR(40)  NULL,
    fecha_consulta  VARCHAR(40)  NULL,
    n_verde         INT NOT NULL DEFAULT 0,
    n_amarillo      INT NOT NULL DEFAULT 0,
    n_rojo          INT NOT NULL DEFAULT 0,
    n_egresos       INT NOT NULL DEFAULT 0,
    subido_por      VARCHAR(120) NOT NULL,
    created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hash (archivo_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS extracto_movs (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    extracto_id     INT NOT NULL,
    fecha_mov       DATE NOT NULL,
    descripcion     VARCHAR(255) NOT NULL,
    canal           VARCHAR(30)  NOT NULL DEFAULT '',
    referencia      VARCHAR(255) NOT NULL DEFAULT '',
    valor           DECIMAL(15,2) NOT NULL,
    es_ingreso      TINYINT(1) NOT NULL DEFAULT 1,
    nivel           VARCHAR(10)  NULL,           -- verde | amarillo | rojo
    motivo          VARCHAR(120) NULL,
    -- Gestion de cartera (campos de Andrea)
    nit_nombre      VARCHAR(180) NULL,
    rc              VARCHAR(60)  NULL,
    observacion     VARCHAR(500) NULL,
    estado_gestion  ENUM('pendiente','realizado','sin_identificar','no_aplica')
                    NOT NULL DEFAULT 'pendiente',
    gestionado_por  VARCHAR(120) NULL,
    gestionado_at   DATETIME NULL,
    -- Cruce con cartera (Parte 3)
    factura_aplicada_tabla VARCHAR(40)  NULL,
    factura_aplicada_id    INT          NULL,
    factura_aplicada_ref   VARCHAR(120) NULL,
    factura_aplicada_at    DATETIME     NULL,
    factura_aplicada_por   VARCHAR(120) NULL,
    CONSTRAINT fk_ext FOREIGN KEY (extracto_id) REFERENCES extractos(id) ON DELETE CASCADE,
    KEY idx_ext (extracto_id, es_ingreso),
    KEY idx_estado (estado_gestion)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
