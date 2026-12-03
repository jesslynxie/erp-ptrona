-- ============================================================================
-- 009_crm_pipeline.sql
-- PT Rona Kopi Riau - CRM Pipeline: Lead -> Opportunity -> Quotation -> Sales Order
-- Jalankan SETELAH 001-008. Aman dijalankan ulang (IF NOT EXISTS / INSERT IGNORE).
-- Diporting dari rona_kopi_erp_combined.html (db.leads / db.opportunities / db.quotations)
-- dengan perubahan: Quotation kini MULTI-ITEM (header + lines) agar sejalan dengan
-- sales_orders / sales_order_lines (migrasi 005).
-- ============================================================================
USE `db_erp_rona`;

-- ----------------------------------------------------------------------------
-- 1. Generator nomor dokumen (dipakai next_doc_number): LEAD0001, OPP0001, QT0001
-- ----------------------------------------------------------------------------
INSERT IGNORE INTO `document_sequences` (`prefix`, `description`, `next_number`, `pad_length`, `fiscal_year`) VALUES
    ('LEAD', 'CRM Lead',        1, 4, 2026),
    ('OPP',  'CRM Opportunity', 1, 4, 2026),
    ('QT',   'CRM Quotation',   1, 4, 2026);

-- ----------------------------------------------------------------------------
-- 2. crm_leads
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `crm_leads` (
    `id`               VARCHAR(20)   NOT NULL COMMENT 'LEAD0001',
    `customer_id`      VARCHAR(10)   NOT NULL COMMENT 'contacts.id (Customer/Both)',
    `description`      VARCHAR(255)  NOT NULL,
    `expected_revenue` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    `stage`            ENUM('New','Qualified','Proposition','Won','Lost') NOT NULL DEFAULT 'New',
    `opportunity_id`   VARCHAR(20)   NULL,
    `quotation_id`     VARCHAR(20)   NULL,
    `sales_order_id`   VARCHAR(20)   NULL,
    `actor_id`         VARCHAR(10)   NULL,
    `created_at`       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_lead_customer` (`customer_id`),
    KEY `idx_lead_stage` (`stage`),
    CONSTRAINT `chk_lead_revenue_nonneg` CHECK (`expected_revenue` >= 0),
    CONSTRAINT `fk_lead_customer` FOREIGN KEY (`customer_id`) REFERENCES `contacts` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_lead_actor` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 3. crm_opportunities (hasil konversi Lead)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `crm_opportunities` (
    `id`               VARCHAR(20)   NOT NULL COMMENT 'OPP0001',
    `lead_id`          VARCHAR(20)   NOT NULL,
    `customer_id`      VARCHAR(10)   NOT NULL,
    `expected_revenue` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    `stage`            ENUM('Qualified','Proposition','Won','Lost') NOT NULL DEFAULT 'Qualified',
    `quotation_id`     VARCHAR(20)   NULL,
    `sales_order_id`   VARCHAR(20)   NULL,
    `actor_id`         VARCHAR(10)   NULL,
    `created_at`       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_opp_lead` (`lead_id`),
    KEY `idx_opp_customer` (`customer_id`),
    KEY `idx_opp_stage` (`stage`),
    CONSTRAINT `fk_opp_lead` FOREIGN KEY (`lead_id`) REFERENCES `crm_leads` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_opp_customer` FOREIGN KEY (`customer_id`) REFERENCES `contacts` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_opp_actor` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 4. crm_quotations (header) + crm_quotation_lines (detail, multi-item)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `crm_quotations` (
    `id`             VARCHAR(20)   NOT NULL COMMENT 'QT0001',
    `opportunity_id` VARCHAR(20)   NOT NULL,
    `lead_id`        VARCHAR(20)   NOT NULL,
    `customer_id`    VARCHAR(10)   NOT NULL,
    `warehouse_code` VARCHAR(20)   NOT NULL DEFAULT 'WH-PKU-FG',
    `total_amount`   DECIMAL(15,2) NOT NULL DEFAULT 0.00 COMMENT 'Net subtotal sebelum PPN',
    `tax_amount`     DECIMAL(15,2) NOT NULL DEFAULT 0.00 COMMENT 'PPN 11%',
    `gross_amount`   DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    `status`         ENUM('Draft','Converted','Cancelled') NOT NULL DEFAULT 'Draft',
    `sales_order_id` VARCHAR(20)   NULL COMMENT 'SO hasil konversi quotation ini',
    `actor_id`       VARCHAR(10)   NULL,
    `created_at`     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_qt_opportunity` (`opportunity_id`),
    KEY `idx_qt_customer` (`customer_id`),
    KEY `idx_qt_status` (`status`),
    CONSTRAINT `fk_qt_opp` FOREIGN KEY (`opportunity_id`) REFERENCES `crm_opportunities` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_qt_customer` FOREIGN KEY (`customer_id`) REFERENCES `contacts` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_qt_wh` FOREIGN KEY (`warehouse_code`) REFERENCES `warehouses` (`code`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_qt_actor` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `crm_quotation_lines` (
    `id`           BIGINT        NOT NULL AUTO_INCREMENT,
    `quotation_id` VARCHAR(20)   NOT NULL,
    `sku`          VARCHAR(30)   NOT NULL,
    `qty`          DECIMAL(10,2) NOT NULL,
    `unit_price`   DECIMAL(15,2) NOT NULL,
    `discount_pct` DECIMAL(5,2)  NOT NULL DEFAULT 0.00,
    `subtotal`     DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    `created_at`   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_qtl_qt` (`quotation_id`),
    CONSTRAINT `chk_qtl_qty_pos`   CHECK (`qty` > 0),
    CONSTRAINT `chk_qtl_price_nn`  CHECK (`unit_price` >= 0),
    CONSTRAINT `chk_qtl_disc`      CHECK (`discount_pct` BETWEEN 0 AND 100),
    CONSTRAINT `fk_qtl_qt`  FOREIGN KEY (`quotation_id`) REFERENCES `crm_quotations` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT `fk_qtl_sku` FOREIGN KEY (`sku`) REFERENCES `products` (`sku`)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;