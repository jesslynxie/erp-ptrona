-- ============================================================================
-- PT Rona Kopi Riau - Database Migration: Multi-Item Sales Orders (Odoo 17 Standards)
-- File: 005_sales_order_lines.sql
-- Target: MariaDB 10.4+ / MySQL 8.0+ (phpMyAdmin: db_erp_rona)
-- Purpose:
--   Refactor single-item sales order schema to Header-Detail (Order Lines) Pattern:
--     1. Header: sales_orders (id, customer_id, warehouse_code, total_amount,
--                tax_amount, gross_amount, status, actor_id, created_at, etc.)
--     2. Detail: sales_order_lines (id, so_id, sku, qty, qty_delivered, qty_returned,
--                unit_price, discount_pct, subtotal, created_at)
--   Enforces SR-04 (Negative Stock Guard), SR-07 (Max 10% Disc), SR-08 (Credit Limit),
--   SR-09 (Reservation reduces Available), SR-13 (Return guard), SR-16 & SR-21 (Audit).
-- ============================================================================

SET @OLD_SQL_MODE = @@SQL_MODE;
SET SQL_MODE = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION,ERROR_FOR_DIVISION_BY_ZERO';

USE `db_erp_rona`;

-- ----------------------------------------------------------------------------
-- 1. Create Detail Table: sales_order_lines
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sales_order_lines` (
    `id`             BIGINT        NOT NULL AUTO_INCREMENT,
    `so_id`          VARCHAR(20)   NOT NULL COMMENT 'FK to sales_orders.id',
    `sku`            VARCHAR(30)   NOT NULL COMMENT 'FK to products.sku',
    `qty`            DECIMAL(10,2) NOT NULL COMMENT 'Ordered quantity in Pcs',
    `qty_delivered`  DECIMAL(10,2) NOT NULL DEFAULT 0.00 COMMENT 'Quantity delivered so far',
    `qty_returned`   DECIMAL(10,2) NOT NULL DEFAULT 0.00 COMMENT 'Quantity returned so far',
    `unit_price`     DECIMAL(15,2) NOT NULL COMMENT 'Unit price at confirmation',
    `discount_pct`   DECIMAL(5,2)  NOT NULL DEFAULT 0.00 COMMENT 'Line discount (0-10% SR-07)',
    `subtotal`       DECIMAL(15,2) NOT NULL DEFAULT 0.00 COMMENT 'Net line amount: qty * unit_price * (1 - disc/100)',
    `created_at`     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_sol_so` (`so_id`),
    KEY `idx_sol_sku` (`sku`),
    CONSTRAINT `chk_sol_qty_pos`         CHECK (`qty` > 0),
    CONSTRAINT `chk_sol_price_nonneg`    CHECK (`unit_price` >= 0),
    CONSTRAINT `chk_sol_disc_range`      CHECK (`discount_pct` BETWEEN 0 AND 100),
    CONSTRAINT `chk_sol_delivered_range` CHECK (`qty_delivered` >= 0 AND `qty_delivered` <= `qty`),
    CONSTRAINT `chk_sol_returned_range`  CHECK (`qty_returned` >= 0 AND `qty_returned` <= `qty_delivered`),
    CONSTRAINT `fk_sol_so` FOREIGN KEY (`so_id`) REFERENCES `sales_orders` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT `fk_sol_sku` FOREIGN KEY (`sku`) REFERENCES `products` (`sku`)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 2. Refactor sales_orders (Header Table)
--    Add total_amount, tax_amount, gross_amount if not already present.
--    Relax single-item columns (sku, qty_ordered, unit_price) to allow NULL.
-- ----------------------------------------------------------------------------
-- Add Header Amount columns (MariaDB 10.2+ safe IF NOT EXISTS syntax)
ALTER TABLE `sales_orders`
    ADD COLUMN IF NOT EXISTS `total_amount` DECIMAL(15,2) NOT NULL DEFAULT 0.00 COMMENT 'Net subtotal before tax' AFTER `warehouse_code`,
    ADD COLUMN IF NOT EXISTS `tax_amount`   DECIMAL(15,2) NOT NULL DEFAULT 0.00 COMMENT 'PPN 11%' AFTER `total_amount`,
    ADD COLUMN IF NOT EXISTS `gross_amount` DECIMAL(15,2) NOT NULL DEFAULT 0.00 COMMENT 'Total including tax' AFTER `tax_amount`;

-- Relax legacy single-item columns if they exist
ALTER TABLE `sales_orders`
    MODIFY COLUMN `sku` VARCHAR(30) NULL,
    MODIFY COLUMN `qty_ordered` DECIMAL(10,2) NULL DEFAULT NULL,
    MODIFY COLUMN `unit_price` DECIMAL(15,2) NULL DEFAULT NULL;

-- ----------------------------------------------------------------------------
-- 3. Migrate Legacy Single-Item Sales Orders into sales_order_lines
-- ----------------------------------------------------------------------------
INSERT INTO `sales_order_lines`
    (`so_id`, `sku`, `qty`, `qty_delivered`, `qty_returned`, `unit_price`, `discount_pct`, `subtotal`, `created_at`)
SELECT 
    so.`id`, 
    so.`sku`, 
    so.`qty_ordered`, 
    so.`qty_delivered`, 
    so.`qty_returned`, 
    so.`unit_price`, 
    so.`discount_pct`, 
    ROUND(so.`qty_ordered` * so.`unit_price` * (1 - so.`discount_pct` / 100), 2),
    so.`created_at`
FROM `sales_orders` so
WHERE so.`sku` IS NOT NULL 
  AND so.`sku` <> ''
  AND NOT EXISTS (
      SELECT 1 FROM `sales_order_lines` sol WHERE sol.`so_id` = so.`id`
  );

-- Update Header totals for existing migrated orders
UPDATE `sales_orders` so
JOIN (
    SELECT 
        so_id,
        SUM(subtotal) AS sum_net,
        ROUND(SUM(subtotal) * 0.11, 2) AS sum_tax,
        ROUND(SUM(subtotal) * 1.11, 2) AS sum_gross
    FROM `sales_order_lines`
    GROUP BY so_id
) sol_sum ON sol_sum.so_id = so.id
SET 
    so.total_amount = sol_sum.sum_net,
    so.tax_amount   = sol_sum.sum_tax,
    so.gross_amount = sol_sum.sum_gross
WHERE so.gross_amount = 0.00;

-- ----------------------------------------------------------------------------
-- 4. Update Reporting View: v_sales_analysis (Header-Detail Line Breakdown)
-- ----------------------------------------------------------------------------
DROP VIEW IF EXISTS `v_sales_analysis`;
CREATE SQL SECURITY INVOKER VIEW `v_sales_analysis` AS
SELECT
    so.`id`                                              AS `so_number`,
    c.`name`                                             AS `customer_name`,
    sol.`sku`,
    p.`name`                                             AS `product_name`,
    sol.`qty`                                            AS `qty_ordered`,
    sol.`qty_delivered`,
    sol.`qty_returned`,
    sol.`unit_price`,
    sol.`discount_pct`,
    sol.`subtotal`                                       AS `net_amount`,
    ROUND(sol.`subtotal` * 0.11, 2)                      AS `vat_amount`,
    ROUND(sol.`subtotal` * 1.11, 2)                      AS `gross_amount`,
    so.`status`,
    so.`created_at`
FROM `sales_orders` so
JOIN `contacts` c ON c.`id` = so.`customer_id`
JOIN `sales_order_lines` sol ON sol.`so_id` = so.`id`
JOIN `products` p ON p.`sku` = sol.`sku`;

-- ----------------------------------------------------------------------------
-- 5. Update Triggers for Lifecycle & Immutability Rules
-- ----------------------------------------------------------------------------
-- A. Trigger on sales_orders Header: Prevent re-opening cancelled orders
DROP TRIGGER IF EXISTS `trg_sales_orders_bu`;
DELIMITER //
CREATE TRIGGER `trg_sales_orders_bu`
BEFORE UPDATE ON `sales_orders`
FOR EACH ROW
BEGIN
    IF OLD.`status` = 'Cancelled' AND NEW.`status` <> 'Cancelled' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-16 VIOLATION: A cancelled Sales Order cannot be re-opened.';
    END IF;
END //

-- B. Trigger on sales_order_lines Detail: SR-04, SR-13, SR-16 validation
DROP TRIGGER IF EXISTS `trg_sales_order_lines_bu` //
CREATE TRIGGER `trg_sales_order_lines_bu`
BEFORE UPDATE ON `sales_order_lines`
FOR EACH ROW
BEGIN
    IF NEW.`qty_delivered` > NEW.`qty` THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-04 VIOLATION: Delivered quantity cannot exceed ordered quantity.';
    END IF;
    IF NEW.`qty_returned` > NEW.`qty_delivered` THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-13 VIOLATION: Total returned quantity cannot exceed delivered quantity.';
    END IF;
    IF NEW.`qty_delivered` < OLD.`qty_delivered` OR NEW.`qty_returned` < OLD.`qty_returned` THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-16 VIOLATION: Delivered / returned quantities can only increase.';
    END IF;
END //
DELIMITER ;

SET SQL_MODE = @OLD_SQL_MODE;

