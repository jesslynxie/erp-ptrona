USE `db_erp_rona`;

-- ============================================================================
-- PT RONA KOPI RIAU - ERP DATABASE (MariaDB 10.4+ / phpMyAdmin)
-- File    : 002_schema_erp_tables.sql
-- Purpose : Operational master data + transaction tables + base inventory view
-- Requires: 001_schema_core.sql already executed (needs `users`)
-- Database: db_erp_rona   (utf8mb4 / utf8mb4_unicode_ci)
--
-- WARNING : Tables are dropped and re-created (DROP TABLE IF EXISTS).
--           Re-running wipes data - development use only.
-- ============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET @OLD_FOREIGN_KEY_CHECKS = @@FOREIGN_KEY_CHECKS;
SET @OLD_SQL_MODE = @@SQL_MODE;
SET FOREIGN_KEY_CHECKS = 0;
SET SQL_MODE = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION';

-- Drop in reverse dependency order (views first)
DROP VIEW  IF EXISTS `v_inventory_available`;
DROP TABLE IF EXISTS `audit_trail`;
DROP TABLE IF EXISTS `journal_lines`;
DROP TABLE IF EXISTS `journal_entries`;
DROP TABLE IF EXISTS `internal_transfers`;
DROP TABLE IF EXISTS `credit_notes`;
DROP TABLE IF EXISTS `vendor_bills`;
DROP TABLE IF EXISTS `invoices`;
DROP TABLE IF EXISTS `manufacturing_orders`;
DROP TABLE IF EXISTS `purchase_orders`;
DROP TABLE IF EXISTS `sales_order_lines`;
DROP TABLE IF EXISTS `sales_orders`;
DROP TABLE IF EXISTS `stock_moves`;
DROP TABLE IF EXISTS `bom_lines`;
DROP TABLE IF EXISTS `bom_headers`;
DROP TABLE IF EXISTS `inventory_stock`;
DROP TABLE IF EXISTS `products`;
DROP TABLE IF EXISTS `warehouses`;
DROP TABLE IF EXISTS `contacts`;
DROP TABLE IF EXISTS `tax_rates`;
DROP TABLE IF EXISTS `chart_of_accounts`;

-- ----------------------------------------------------------------------------
-- 1. CHART OF ACCOUNTS (double-entry ledger structure)
-- ----------------------------------------------------------------------------
CREATE TABLE `chart_of_accounts` (
    `code`            VARCHAR(10)  NOT NULL COMMENT '1010, 1100, 1130, ...',
    `name`            VARCHAR(100) NOT NULL,
    `account_type`    ENUM('Asset','Liability','Equity','Revenue','Expense') NOT NULL,
    `parent_code`     VARCHAR(10)  NULL,
    `is_reconcilable` TINYINT(1)   NOT NULL DEFAULT 0,
    `is_active`       TINYINT(1)   NOT NULL DEFAULT 1,
    `description`     VARCHAR(255) NULL,
    `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`code`),
    KEY `idx_coa_parent` (`parent_code`),
    KEY `idx_coa_type` (`account_type`),
    CONSTRAINT `fk_coa_parent` FOREIGN KEY (`parent_code`) REFERENCES `chart_of_accounts` (`code`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 2. TAX RATES (PPN / VAT)
-- ----------------------------------------------------------------------------
CREATE TABLE `tax_rates` (
    `code`           VARCHAR(20)  NOT NULL,
    `name`           VARCHAR(100) NOT NULL,
    `rate`           DECIMAL(5,4) NOT NULL COMMENT '0.1100 = 11 percent',
    `tax_type`       ENUM('Sales','Purchase','Exempt') NOT NULL,
    `account_code`   VARCHAR(10)  NULL COMMENT 'GL account used when the tax is posted',
    `effective_from` DATE         NOT NULL DEFAULT '2022-04-01',
    `is_active`      TINYINT(1)   NOT NULL DEFAULT 1,
    `created_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`code`),
    KEY `idx_tax_account` (`account_code`),
    CONSTRAINT `chk_tax_rate_range` CHECK (`rate` >= 0 AND `rate` < 1),
    CONSTRAINT `fk_tax_account` FOREIGN KEY (`account_code`) REFERENCES `chart_of_accounts` (`code`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 3. CONTACTS (customers & vendors, unified partner table)
-- ----------------------------------------------------------------------------
CREATE TABLE `contacts` (
    `id`            VARCHAR(10)   NOT NULL COMMENT 'C001 (customer), V01 (vendor), ...',
    `name`          VARCHAR(200)  NOT NULL,
    `contact_type`  ENUM('Customer','Vendor','Both') NOT NULL,
    `city`          VARCHAR(100)  NULL,
    `address`       TEXT          NULL,
    `phone`         VARCHAR(30)   NULL,
    `email`         VARCHAR(150)  NULL,
    `credit_limit`  DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    `payment_terms` VARCHAR(30)   NOT NULL DEFAULT 'NET 14',
    `tax_id`        VARCHAR(30)   NULL COMMENT 'NPWP',
    `is_active`     TINYINT(1)    NOT NULL DEFAULT 1,
    `metadata`      LONGTEXT      NULL,
    `created_at`    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_contacts_type` (`contact_type`),
    KEY `idx_contacts_name` (`name`),
    CONSTRAINT `chk_contacts_credit_limit` CHECK (`credit_limit` >= 0),
    CONSTRAINT `chk_contacts_metadata_json` CHECK (`metadata` IS NULL OR JSON_VALID(`metadata`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 4. WAREHOUSES / STORAGE LOCATIONS
-- ----------------------------------------------------------------------------
CREATE TABLE `warehouses` (
    `code`          VARCHAR(20)  NOT NULL COMMENT 'WH-PKU-FG, WH-PKU-RAW, WH-DUM-FG',
    `name`          VARCHAR(100) NOT NULL,
    `location_type` ENUM('Internal','Customer','Vendor','Transit','Scrap') NOT NULL DEFAULT 'Internal',
    `city`          VARCHAR(100) NULL,
    `is_active`     TINYINT(1)   NOT NULL DEFAULT 1,
    `created_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 5. PRODUCTS / SKU MASTER
--    is_saleable is a VIRTUAL generated column (no storage, supported by
--    MariaDB 10.2+ and MySQL 5.7+). Never include it in INSERT column lists.
-- ----------------------------------------------------------------------------
CREATE TABLE `products` (
    `sku`           VARCHAR(30)   NOT NULL COMMENT 'FG-AR-200, RM-AR-KG, ...',
    `name`          VARCHAR(200)  NOT NULL,
    `product_type`  ENUM('Finished Good','Raw Material','Packaging','Service') NOT NULL,
    `uom`           VARCHAR(20)   NOT NULL DEFAULT 'pcs',
    `standard_cost` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    `sales_price`   DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    `is_saleable`   TINYINT(1) AS (IF(`sales_price` > 0, 1, 0)) VIRTUAL,
    `is_active`     TINYINT(1)    NOT NULL DEFAULT 1,
    `metadata`      LONGTEXT      NULL,
    `created_at`    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`sku`),
    KEY `idx_products_type` (`product_type`),
    CONSTRAINT `chk_products_cost_nonneg`  CHECK (`standard_cost` >= 0),
    CONSTRAINT `chk_products_price_nonneg` CHECK (`sales_price` >= 0),
    CONSTRAINT `chk_products_metadata_json` CHECK (`metadata` IS NULL OR JSON_VALID(`metadata`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 6. INVENTORY STOCK per SKU x warehouse (SR-04 / SR-09 core table)
--    Rules: on_hand >= 0, reserved >= 0, reserved <= on_hand (=> available >= 0)
--    Enforced twice: CHECK constraints here + triggers in 003 (clear SR messages).
-- ----------------------------------------------------------------------------
CREATE TABLE `inventory_stock` (
    `id`             INT           NOT NULL AUTO_INCREMENT,
    `sku`            VARCHAR(30)   NOT NULL,
    `warehouse_code` VARCHAR(20)   NOT NULL,
    `on_hand`        DECIMAL(15,4) NOT NULL DEFAULT 0.0000,
    `reserved`       DECIMAL(15,4) NOT NULL DEFAULT 0.0000,
    `created_at`     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_inventory_sku_wh` (`sku`, `warehouse_code`),
    KEY `idx_inventory_wh` (`warehouse_code`),
    CONSTRAINT `chk_inventory_on_hand_nonneg` CHECK (`on_hand` >= 0),
    CONSTRAINT `chk_inventory_reserved_nonneg` CHECK (`reserved` >= 0),
    CONSTRAINT `chk_inventory_reserved_le_on_hand` CHECK (`reserved` <= `on_hand`),
    CONSTRAINT `fk_inventory_sku` FOREIGN KEY (`sku`) REFERENCES `products` (`sku`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_inventory_wh` FOREIGN KEY (`warehouse_code`) REFERENCES `warehouses` (`code`)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 7. BILL OF MATERIALS
-- ----------------------------------------------------------------------------
CREATE TABLE `bom_headers` (
    `id`           INT           NOT NULL AUTO_INCREMENT,
    `finished_sku` VARCHAR(30)   NOT NULL,
    `name`         VARCHAR(100)  NOT NULL,
    `output_qty`   DECIMAL(10,4) NOT NULL DEFAULT 1.0000,
    `is_active`    TINYINT(1)    NOT NULL DEFAULT 1,
    `created_at`   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_bom_finished_sku` (`finished_sku`),
    CONSTRAINT `chk_bom_output_qty` CHECK (`output_qty` > 0),
    CONSTRAINT `fk_bom_headers_sku` FOREIGN KEY (`finished_sku`) REFERENCES `products` (`sku`)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `bom_lines` (
    `id`            INT           NOT NULL AUTO_INCREMENT,
    `bom_id`        INT           NOT NULL,
    `component_sku` VARCHAR(30)   NOT NULL,
    `qty_per_unit`  DECIMAL(10,4) NOT NULL COMMENT 'Component qty per ONE finished unit',
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_bom_component` (`bom_id`, `component_sku`),
    KEY `idx_bom_lines_component` (`component_sku`),
    CONSTRAINT `chk_bom_qty_per_unit` CHECK (`qty_per_unit` > 0),
    CONSTRAINT `fk_bom_lines_header` FOREIGN KEY (`bom_id`) REFERENCES `bom_headers` (`id`)
        ON DELETE CASCADE,
    CONSTRAINT `fk_bom_lines_sku` FOREIGN KEY (`component_sku`) REFERENCES `products` (`sku`)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 8. STOCK MOVES - immutable ledger of every stock event
--    SR-16 / SR-21: idempotency_key is UNIQUE, so a repeated post cannot create
--    a second move. Rows can not be updated or deleted (triggers in 003).
-- ----------------------------------------------------------------------------
CREATE TABLE `stock_moves` (
    `id`              BIGINT        NOT NULL AUTO_INCREMENT,
    `move_type`       ENUM('Reservation','Delivery','Receipt','Production Consume',
                           'Production Output','Return Inbound','Internal Transfer',
                           'Adjustment','Cancel Reservation') NOT NULL,
    `sku`             VARCHAR(30)   NOT NULL,
    `warehouse_code`  VARCHAR(20)   NOT NULL,
    `quantity`        DECIMAL(15,4) NOT NULL COMMENT 'Signed: negative = outbound / release',
    `unit_cost`       DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    `total_value`     DECIMAL(19,6) AS (`quantity` * `unit_cost`) VIRTUAL,
    `source_document` VARCHAR(50)   NOT NULL,
    `idempotency_key` VARCHAR(100)  NOT NULL,
    `description`     VARCHAR(500)  NULL,
    `actor_id`        VARCHAR(10)   NULL,
    `created_at`      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_stock_moves_idem` (`idempotency_key`),
    KEY `idx_stock_moves_doc` (`source_document`),
    KEY `idx_stock_moves_sku_wh` (`sku`, `warehouse_code`),
    KEY `idx_stock_moves_wh` (`warehouse_code`),
    KEY `idx_stock_moves_type` (`move_type`),
    KEY `idx_stock_moves_created` (`created_at`),
    KEY `idx_stock_moves_actor` (`actor_id`),
    CONSTRAINT `chk_stock_moves_qty_nonzero` CHECK (`quantity` <> 0),
    CONSTRAINT `chk_stock_moves_cost_nonneg` CHECK (`unit_cost` >= 0),
    CONSTRAINT `fk_stock_moves_sku` FOREIGN KEY (`sku`) REFERENCES `products` (`sku`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_stock_moves_wh` FOREIGN KEY (`warehouse_code`) REFERENCES `warehouses` (`code`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_stock_moves_actor` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 9. SALES ORDERS (Header-Detail Pattern / Odoo 17 Standard)
-- ----------------------------------------------------------------------------
CREATE TABLE `sales_orders` (
    `id`             VARCHAR(20)   NOT NULL COMMENT 'SO00008',
    `customer_id`    VARCHAR(10)   NOT NULL,
    `warehouse_code` VARCHAR(20)   NOT NULL DEFAULT 'WH-PKU-FG',
    `total_amount`   DECIMAL(15,2) NOT NULL DEFAULT 0.00 COMMENT 'Net subtotal before tax',
    `tax_amount`     DECIMAL(15,2) NOT NULL DEFAULT 0.00 COMMENT 'PPN 11%',
    `gross_amount`   DECIMAL(15,2) NOT NULL DEFAULT 0.00 COMMENT 'Total including tax',
    `status`         ENUM('Draft','Confirmed','Sales Order','Partially Delivered',
                          'Delivered','Completed','Cancelled') NOT NULL DEFAULT 'Draft',
    `actor_id`       VARCHAR(10)   NULL,
    `confirmed_at`   DATETIME      NULL,
    `created_at`     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_so_customer` (`customer_id`),
    KEY `idx_so_wh` (`warehouse_code`),
    KEY `idx_so_status` (`status`),
    KEY `idx_so_actor` (`actor_id`),
    CONSTRAINT `fk_so_customer` FOREIGN KEY (`customer_id`) REFERENCES `contacts` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_so_wh` FOREIGN KEY (`warehouse_code`) REFERENCES `warehouses` (`code`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_so_actor` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `sales_order_lines` (
    `id`             BIGINT        NOT NULL AUTO_INCREMENT,
    `so_id`          VARCHAR(20)   NOT NULL,
    `sku`            VARCHAR(30)   NOT NULL,
    `qty`            DECIMAL(10,2) NOT NULL,
    `qty_delivered`  DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `qty_returned`   DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `unit_price`     DECIMAL(15,2) NOT NULL,
    `discount_pct`   DECIMAL(5,2)  NOT NULL DEFAULT 0.00,
    `subtotal`       DECIMAL(15,2) NOT NULL DEFAULT 0.00 COMMENT 'Net amount for this line',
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
-- 10. PURCHASE ORDERS (SR-10: QC split accepted / rejected)
-- ----------------------------------------------------------------------------
CREATE TABLE `purchase_orders` (
    `id`             VARCHAR(20)   NOT NULL COMMENT 'PO00008',
    `vendor_id`      VARCHAR(10)   NOT NULL,
    `sku`            VARCHAR(30)   NOT NULL,
    `warehouse_code` VARCHAR(20)   NOT NULL DEFAULT 'WH-PKU-RAW',
    `qty_ordered`    DECIMAL(10,2) NOT NULL,
    `qty_received`   DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `qty_accepted`   DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `qty_rejected`   DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `unit_price`     DECIMAL(15,2) NOT NULL,
    `tax_rate`       DECIMAL(5,4)  NOT NULL DEFAULT 0.1100,
    `status`         ENUM('Draft','Purchase Order','Partially Received','Received','Cancelled')
                     NOT NULL DEFAULT 'Draft',
    `is_billed`      TINYINT(1)    NOT NULL DEFAULT 0,
    `actor_id`       VARCHAR(10)   NULL,
    `confirmed_at`   DATETIME      NULL,
    `created_at`     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_po_vendor` (`vendor_id`),
    KEY `idx_po_sku` (`sku`),
    KEY `idx_po_wh` (`warehouse_code`),
    KEY `idx_po_status` (`status`),
    KEY `idx_po_actor` (`actor_id`),
    CONSTRAINT `chk_po_qty_pos`       CHECK (`qty_ordered` > 0),
    CONSTRAINT `chk_po_price_nonneg`  CHECK (`unit_price` >= 0),
    CONSTRAINT `chk_po_received_range` CHECK (`qty_received` >= 0 AND `qty_received` <= `qty_ordered`),
    CONSTRAINT `chk_po_qc_split`      CHECK (`qty_accepted` >= 0 AND `qty_rejected` >= 0
                                             AND (`qty_accepted` + `qty_rejected`) <= `qty_received`),
    CONSTRAINT `fk_po_vendor` FOREIGN KEY (`vendor_id`) REFERENCES `contacts` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_po_sku` FOREIGN KEY (`sku`) REFERENCES `products` (`sku`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_po_wh` FOREIGN KEY (`warehouse_code`) REFERENCES `warehouses` (`code`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_po_actor` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 11. MANUFACTURING ORDERS (SR-11 BOM consumption, SR-12 idempotent production)
--     is_produced is the SR-12 guard flag; it may only go 0 -> 1 once, together
--     with status = 'Done' (CHECK below + triggers in 003).
-- ----------------------------------------------------------------------------
CREATE TABLE `manufacturing_orders` (
    `id`                  VARCHAR(20)   NOT NULL COMMENT 'MO00001',
    `finished_sku`        VARCHAR(30)   NOT NULL,
    `bom_id`              INT           NOT NULL,
    `qty_to_produce`      DECIMAL(10,2) NOT NULL,
    `warehouse_code`      VARCHAR(20)   NOT NULL DEFAULT 'WH-PKU-FG' COMMENT 'Finished-goods destination',
    `component_warehouse` VARCHAR(20)   NOT NULL DEFAULT 'WH-PKU-RAW' COMMENT 'Where BOM components are consumed',
    `status`              ENUM('Draft','In Progress','Done','Cancelled') NOT NULL DEFAULT 'Draft',
    `is_produced`         TINYINT(1)    NOT NULL DEFAULT 0 COMMENT 'SR-12 idempotency flag',
    `total_cost`          DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    `actor_id`            VARCHAR(10)   NULL,
    `completed_at`        DATETIME      NULL,
    `created_at`          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_mo_sku` (`finished_sku`),
    KEY `idx_mo_bom` (`bom_id`),
    KEY `idx_mo_wh` (`warehouse_code`),
    KEY `idx_mo_comp_wh` (`component_warehouse`),
    KEY `idx_mo_status` (`status`),
    KEY `idx_mo_actor` (`actor_id`),
    CONSTRAINT `chk_mo_qty_pos`    CHECK (`qty_to_produce` > 0),
    CONSTRAINT `chk_mo_flag_bool`  CHECK (`is_produced` IN (0, 1)),
    CONSTRAINT `chk_mo_done_matches_flag` CHECK (
        (`status` = 'Done' AND `is_produced` = 1) OR (`status` <> 'Done' AND `is_produced` = 0)
    ),
    CONSTRAINT `fk_mo_sku` FOREIGN KEY (`finished_sku`) REFERENCES `products` (`sku`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_mo_bom` FOREIGN KEY (`bom_id`) REFERENCES `bom_headers` (`id`)
        ON DELETE RESTRICT,
    CONSTRAINT `fk_mo_wh` FOREIGN KEY (`warehouse_code`) REFERENCES `warehouses` (`code`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_mo_comp_wh` FOREIGN KEY (`component_warehouse`) REFERENCES `warehouses` (`code`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_mo_actor` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 12. INVOICES (customer invoices, raised from delivered quantity)
-- ----------------------------------------------------------------------------
CREATE TABLE `invoices` (
    `id`              VARCHAR(30)   NOT NULL COMMENT 'INV/2026/0001',
    `so_id`           VARCHAR(20)   NOT NULL,
    `customer_id`     VARCHAR(10)   NOT NULL,
    `qty_invoiced`    DECIMAL(10,2) NOT NULL,
    `net_amount`      DECIMAL(15,2) NOT NULL,
    `vat_amount`      DECIMAL(15,2) NOT NULL,
    `gross_amount`    DECIMAL(15,2) NOT NULL,
    `amount_paid`     DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    `status`          ENUM('Draft','Posted','Partial','Paid','Cancelled') NOT NULL DEFAULT 'Posted',
    `idempotency_key` VARCHAR(100)  NOT NULL,
    `actor_id`        VARCHAR(10)   NULL,
    `posted_at`       DATETIME      NULL DEFAULT CURRENT_TIMESTAMP,
    `created_at`      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_invoices_idem` (`idempotency_key`),
    KEY `idx_inv_so` (`so_id`),
    KEY `idx_inv_customer` (`customer_id`),
    KEY `idx_inv_status` (`status`),
    KEY `idx_inv_actor` (`actor_id`),
    CONSTRAINT `chk_inv_qty_pos`     CHECK (`qty_invoiced` > 0),
    CONSTRAINT `chk_inv_gross_sum`   CHECK (`gross_amount` = `net_amount` + `vat_amount`),
    CONSTRAINT `chk_inv_paid_range`  CHECK (`amount_paid` >= 0 AND `amount_paid` <= `gross_amount`),
    CONSTRAINT `fk_inv_so` FOREIGN KEY (`so_id`) REFERENCES `sales_orders` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_inv_customer` FOREIGN KEY (`customer_id`) REFERENCES `contacts` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_inv_actor` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 13. VENDOR BILLS
-- ----------------------------------------------------------------------------
CREATE TABLE `vendor_bills` (
    `id`              VARCHAR(30)   NOT NULL COMMENT 'BILL/2026/0001',
    `po_id`           VARCHAR(20)   NOT NULL,
    `vendor_id`       VARCHAR(10)   NOT NULL,
    `net_amount`      DECIMAL(15,2) NOT NULL,
    `vat_amount`      DECIMAL(15,2) NOT NULL,
    `gross_amount`    DECIMAL(15,2) NOT NULL,
    `amount_paid`     DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    `status`          ENUM('Draft','Posted','Partial','Paid','Cancelled') NOT NULL DEFAULT 'Posted',
    `idempotency_key` VARCHAR(100)  NOT NULL,
    `actor_id`        VARCHAR(10)   NULL,
    `posted_at`       DATETIME      NULL DEFAULT CURRENT_TIMESTAMP,
    `created_at`      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_bills_idem` (`idempotency_key`),
    KEY `idx_bill_po` (`po_id`),
    KEY `idx_bill_vendor` (`vendor_id`),
    KEY `idx_bill_status` (`status`),
    KEY `idx_bill_actor` (`actor_id`),
    CONSTRAINT `chk_bill_gross_sum`  CHECK (`gross_amount` = `net_amount` + `vat_amount`),
    CONSTRAINT `chk_bill_paid_range` CHECK (`amount_paid` >= 0 AND `amount_paid` <= `gross_amount`),
    CONSTRAINT `fk_bill_po` FOREIGN KEY (`po_id`) REFERENCES `purchase_orders` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_bill_vendor` FOREIGN KEY (`vendor_id`) REFERENCES `contacts` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_bill_actor` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 14. CREDIT NOTES (SR-13: validated sales return -> credit note)
-- ----------------------------------------------------------------------------
CREATE TABLE `credit_notes` (
    `id`                     VARCHAR(30)   NOT NULL COMMENT 'CN/2026/0001',
    `invoice_id`             VARCHAR(30)   NOT NULL,
    `so_id`                  VARCHAR(20)   NOT NULL,
    `customer_id`            VARCHAR(10)   NOT NULL,
    `qty_returned`           DECIMAL(10,2) NOT NULL,
    `net_amount`             DECIMAL(15,2) NOT NULL,
    `vat_amount`             DECIMAL(15,2) NOT NULL,
    `gross_amount`           DECIMAL(15,2) NOT NULL,
    `restock_qty`            DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `standard_cost_restored` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    `status`                 ENUM('Return Draft','Return Validated','Cancelled') NOT NULL DEFAULT 'Return Draft',
    `idempotency_key`        VARCHAR(100)  NOT NULL,
    `actor_id`               VARCHAR(10)   NULL,
    `validated_at`           DATETIME      NULL,
    `created_at`             DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`             DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_cn_idem` (`idempotency_key`),
    KEY `idx_cn_invoice` (`invoice_id`),
    KEY `idx_cn_so` (`so_id`),
    KEY `idx_cn_customer` (`customer_id`),
    KEY `idx_cn_actor` (`actor_id`),
    CONSTRAINT `chk_cn_qty_pos`     CHECK (`qty_returned` > 0),
    CONSTRAINT `chk_cn_gross_sum`   CHECK (`gross_amount` = `net_amount` + `vat_amount`),
    CONSTRAINT `chk_cn_restock_range` CHECK (`restock_qty` >= 0 AND `restock_qty` <= `qty_returned`),
    CONSTRAINT `fk_cn_inv` FOREIGN KEY (`invoice_id`) REFERENCES `invoices` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_cn_so` FOREIGN KEY (`so_id`) REFERENCES `sales_orders` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_cn_customer` FOREIGN KEY (`customer_id`) REFERENCES `contacts` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_cn_actor` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 15. INTERNAL TRANSFERS (SR-15: zero-sum warehouse-to-warehouse movement)
-- ----------------------------------------------------------------------------
CREATE TABLE `internal_transfers` (
    `id`              VARCHAR(20)   NOT NULL COMMENT 'TRF00001',
    `sku`             VARCHAR(30)   NOT NULL,
    `from_warehouse`  VARCHAR(20)   NOT NULL,
    `to_warehouse`    VARCHAR(20)   NOT NULL,
    `quantity`        DECIMAL(15,4) NOT NULL,
    `unit_cost`       DECIMAL(15,2) NOT NULL,
    `status`          ENUM('Draft','In Progress','Done','Cancelled') NOT NULL DEFAULT 'Draft',
    `idempotency_key` VARCHAR(100)  NOT NULL,
    `actor_id`        VARCHAR(10)   NULL,
    `completed_at`    DATETIME      NULL,
    `created_at`      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_trf_idem` (`idempotency_key`),
    KEY `idx_trf_sku` (`sku`),
    KEY `idx_trf_from` (`from_warehouse`),
    KEY `idx_trf_to` (`to_warehouse`),
    KEY `idx_trf_actor` (`actor_id`),
    CONSTRAINT `chk_trf_diff_wh`  CHECK (`from_warehouse` <> `to_warehouse`),
    CONSTRAINT `chk_trf_qty_pos`  CHECK (`quantity` > 0),
    CONSTRAINT `fk_trf_sku` FOREIGN KEY (`sku`) REFERENCES `products` (`sku`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    -- NOTE: no ON UPDATE CASCADE here. MariaDB (error 1901) forbids a CHECK
    -- constraint on a column that also carries a cascading FK action.
    CONSTRAINT `fk_trf_from_wh` FOREIGN KEY (`from_warehouse`) REFERENCES `warehouses` (`code`)
        ON DELETE RESTRICT,
    CONSTRAINT `fk_trf_to_wh` FOREIGN KEY (`to_warehouse`) REFERENCES `warehouses` (`code`)
        ON DELETE RESTRICT,
    CONSTRAINT `fk_trf_actor` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 16. JOURNAL ENTRIES & LINES (SR-17 double-entry ledger)
--     An entry is created as a DRAFT (is_posted = 0), its lines are added, then
--     it is posted with UPDATE ... SET is_posted = 1. The trigger in 003 refuses
--     to post an unbalanced entry and makes posted entries immutable.
-- ----------------------------------------------------------------------------
CREATE TABLE `journal_entries` (
    `id`              BIGINT       NOT NULL AUTO_INCREMENT,
    `entry_number`    VARCHAR(30)  NOT NULL COMMENT 'JE/2026/000001',
    `source`          ENUM('Sales','Purchase','Inventory','Manufacturing','Payment',
                           'Receipt','Return','Manual','Opening') NOT NULL,
    `source_document` VARCHAR(50)  NOT NULL,
    `description`     VARCHAR(500) NOT NULL,
    `idempotency_key` VARCHAR(100) NOT NULL,
    `is_posted`       TINYINT(1)   NOT NULL DEFAULT 0,
    `actor_id`        VARCHAR(10)  NULL,
    `posted_at`       DATETIME     NULL,
    `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_je_entry_number` (`entry_number`),
    UNIQUE KEY `uq_je_idem` (`idempotency_key`),
    KEY `idx_je_source_doc` (`source_document`),
    KEY `idx_je_source` (`source`),
    KEY `idx_je_actor` (`actor_id`),
    CONSTRAINT `chk_je_posted_bool` CHECK (`is_posted` IN (0, 1)),
    CONSTRAINT `fk_je_actor` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `journal_lines` (
    `id`           BIGINT        NOT NULL AUTO_INCREMENT,
    `entry_id`     BIGINT        NOT NULL,
    `account_code` VARCHAR(10)   NOT NULL,
    `debit`        DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    `credit`       DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    `label`        VARCHAR(255)  NULL,
    `created_at`   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_jl_entry` (`entry_id`),
    KEY `idx_jl_account` (`account_code`),
    CONSTRAINT `chk_jl_debit_nonneg`  CHECK (`debit` >= 0),
    CONSTRAINT `chk_jl_credit_nonneg` CHECK (`credit` >= 0),
    CONSTRAINT `chk_jl_debit_xor_credit` CHECK (
        (`debit` > 0 AND `credit` = 0) OR (`debit` = 0 AND `credit` > 0)
    ),
    CONSTRAINT `fk_jl_entry` FOREIGN KEY (`entry_id`) REFERENCES `journal_entries` (`id`)
        ON DELETE CASCADE,
    CONSTRAINT `fk_jl_account` FOREIGN KEY (`account_code`) REFERENCES `chart_of_accounts` (`code`)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 17. GLOBAL AUDIT TRAIL (SR-16)
-- ----------------------------------------------------------------------------
CREATE TABLE `audit_trail` (
    `id`              BIGINT       NOT NULL AUTO_INCREMENT,
    `table_name`      VARCHAR(50)  NOT NULL,
    `record_id`       VARCHAR(50)  NOT NULL,
    `action`          VARCHAR(20)  NOT NULL,
    `old_state`       LONGTEXT     NULL,
    `new_state`       LONGTEXT     NULL,
    `changed_fields`  LONGTEXT     NULL,
    `actor_id`        VARCHAR(10)  NULL,
    `actor_role`      VARCHAR(30)  NULL,
    `ip_address`      VARCHAR(45)  NULL,
    `session_id`      VARCHAR(100) NULL,
    `source_document` VARCHAR(50)  NULL,
    `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_audit_table` (`table_name`),
    KEY `idx_audit_record` (`record_id`),
    KEY `idx_audit_actor` (`actor_id`),
    KEY `idx_audit_created` (`created_at`),
    KEY `idx_audit_source` (`source_document`),
    CONSTRAINT `chk_audit_old_json`     CHECK (`old_state` IS NULL OR JSON_VALID(`old_state`)),
    CONSTRAINT `chk_audit_new_json`     CHECK (`new_state` IS NULL OR JSON_VALID(`new_state`)),
    CONSTRAINT `chk_audit_changed_json` CHECK (`changed_fields` IS NULL OR JSON_VALID(`changed_fields`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 18. VIEW: v_inventory_available (On Hand / Reserved / Available / valuation)
--     SQL SECURITY INVOKER avoids error #1449 (missing DEFINER) after a move
--     between servers or MySQL users.
-- ----------------------------------------------------------------------------
CREATE SQL SECURITY INVOKER VIEW `v_inventory_available` AS
SELECT
    i.`id`,
    i.`sku`,
    i.`warehouse_code`,
    p.`name`          AS `product_name`,
    p.`product_type`  AS `product_type`,
    w.`name`          AS `warehouse_name`,
    i.`on_hand`,
    i.`reserved`,
    (i.`on_hand` - i.`reserved`) AS `available`,
    p.`standard_cost`,
    p.`sales_price`,
    ROUND(i.`on_hand` * p.`standard_cost`, 2) AS `stock_value`
FROM `inventory_stock` i
JOIN `products`   p ON p.`sku`  = i.`sku`
JOIN `warehouses` w ON w.`code` = i.`warehouse_code`;

-- ----------------------------------------------------------------------------
-- Restore session settings
-- ----------------------------------------------------------------------------
SET SQL_MODE = @OLD_SQL_MODE;
SET FOREIGN_KEY_CHECKS = @OLD_FOREIGN_KEY_CHECKS;