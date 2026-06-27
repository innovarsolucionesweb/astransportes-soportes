-- Tabla de notificaciones (Fase 1 del sistema de conciliación con RC)
-- Creada: 2026-06-27
CREATE TABLE IF NOT EXISTS notificaciones (
  id INT AUTO_INCREMENT PRIMARY KEY,
  tipo VARCHAR(40) NOT NULL DEFAULT 'general',
  titulo VARCHAR(200) NOT NULL,
  mensaje VARCHAR(500) NULL,
  factura_ref VARCHAR(120) NULL,
  rc VARCHAR(60) NULL,
  enlace VARCHAR(255) NULL,
  estado ENUM('pendiente','confirmada','descartada') NOT NULL DEFAULT 'pendiente',
  para_usuario VARCHAR(120) NULL,
  creada_por VARCHAR(120) NULL,
  creada_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  resuelta_at DATETIME NULL,
  resuelta_por VARCHAR(120) NULL,
  INDEX idx_estado (estado),
  INDEX idx_para (para_usuario),
  INDEX idx_factura (factura_ref)
);
