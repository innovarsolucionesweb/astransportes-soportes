-- =====================================================================
--  Migracion: roles de usuario del panel
--  Roles: admin (todo) | cartera (gestiona soportes) | consulta (solo lee)
--  Ejecutar UNA vez:  mysql wwwastra_pagos < migracion_roles.sql
-- =====================================================================

ALTER TABLE usuarios
    ADD COLUMN rol ENUM('admin','cartera','consulta') NOT NULL DEFAULT 'cartera' AFTER password_hash;

-- El usuario existente queda como administrador
UPDATE usuarios SET rol = 'admin' WHERE id = 1;
