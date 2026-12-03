-- Rona Kopi ERP - Sales Order Salesman Assignment
-- Additive migration. Does not update or rewrite existing Sales Order rows.
-- IMPORTANT: Select database db_erp_rona in phpMyAdmin before running this file.
-- This version intentionally does not query INFORMATION_SCHEMA because the
-- current MySQL account may not have permission to read that schema.

-- Pre-check (run this first). If salesman_id is already listed, do not run
-- the ALTER TABLE statement below; the column migration has already been done.
SHOW COLUMNS FROM sales_orders LIKE 'salesman_id';

-- Run this ALTER TABLE only when the pre-check above returns zero rows.
ALTER TABLE sales_orders
    ADD COLUMN salesman_id VARCHAR(10) NULL AFTER actor_id,
    ADD KEY idx_so_salesman (salesman_id),
    ADD CONSTRAINT fk_so_salesman
        FOREIGN KEY (salesman_id) REFERENCES users(id)
        ON UPDATE CASCADE
        ON DELETE SET NULL;

-- Verification (does not access INFORMATION_SCHEMA).
SHOW COLUMNS FROM sales_orders LIKE 'salesman_id';
SHOW INDEX FROM sales_orders WHERE Key_name = 'idx_so_salesman';
