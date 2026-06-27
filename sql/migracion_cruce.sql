-- =====================================================================
--  Migracion: trazabilidad del cruce soporte -> factura de cartera
--  Ejecutar UNA vez:  mysql wwwastra_pagos < migracion_cruce.sql
-- =====================================================================

ALTER TABLE pagos
    ADD COLUMN factura_aplicada_tabla VARCHAR(40)  NULL AFTER referencia,
    ADD COLUMN factura_aplicada_id    INT          NULL AFTER factura_aplicada_tabla,
    ADD COLUMN factura_aplicada_ref   VARCHAR(120) NULL AFTER factura_aplicada_id,
    ADD COLUMN factura_aplicada_at    DATETIME     NULL AFTER factura_aplicada_ref,
    ADD COLUMN factura_aplicada_por   VARCHAR(120) NULL AFTER factura_aplicada_at;
