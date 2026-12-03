-- ============================================================================
-- 010_promotions.sql
-- PT Rona Kopi Riau - Master Promosi (diskon otomatis pada baris Sales Order)
-- Jalankan SETELAH 001-009. Aman dijalankan ulang.
-- Diporting dari rona_kopi_erp_combined.html (db.promotions). Tipe promo:
--   product      : berlaku untuk 1 SKU, minimal qty tertentu
--   day_product  : seperti product tetapi hanya pada hari tertentu (0=Min .. 6=Sab)
--   combo        : wajib membeli SEMUA SKU dalam skus_json pada satu Sales Order
-- Aturan diskon mengikuti versi revised: promo hanya MENGISI diskon baris; diskon
-- manual tetap 0-100% dan penjualan di bawah HPP tetap wajib OTP Finance.
-- ============================================================================
USE `db_erp_rona`;

CREATE TABLE IF NOT EXISTS `promotions` (
    `id`           VARCHAR(30)   NOT NULL COMMENT 'PROMO-WE-05',
    `name`         VARCHAR(120)  NOT NULL,
    `promo_type`   ENUM('product','day_product','combo') NOT NULL,
    `sku`          VARCHAR(30)   NULL COMMENT 'wajib untuk product / day_product',
    `skus_json`    LONGTEXT      NULL COMMENT 'JSON array SKU, wajib untuk combo',
    `days_json`    LONGTEXT      NULL COMMENT 'JSON array hari berlaku (0=Min..6=Sab); NULL/[] = setiap hari',
    `min_qty`      DECIMAL(10,2) NOT NULL DEFAULT 1.00,
    `discount_pct` DECIMAL(5,2)  NOT NULL,
    `description`  VARCHAR(255)  NULL,
    `is_approved`  TINYINT(1)    NOT NULL DEFAULT 0 COMMENT 'disetujui Master',
    `is_active`    TINYINT(1)    NOT NULL DEFAULT 1,
    `created_by`   VARCHAR(10)   NULL,
    `approved_by`  VARCHAR(10)   NULL,
    `created_at`   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_promo_sku` (`sku`),
    KEY `idx_promo_active` (`is_active`, `is_approved`),
    CONSTRAINT `chk_promo_discount` CHECK (`discount_pct` > 0 AND `discount_pct` <= 100),
    CONSTRAINT `chk_promo_minqty`   CHECK (`min_qty` >= 1),
    CONSTRAINT `chk_promo_skus_json` CHECK (`skus_json` IS NULL OR JSON_VALID(`skus_json`)),
    CONSTRAINT `chk_promo_days_json` CHECK (`days_json` IS NULL OR JSON_VALID(`days_json`)),
    CONSTRAINT `fk_promo_sku` FOREIGN KEY (`sku`) REFERENCES `products` (`sku`)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Jejak promo pada baris SO (harga & diskon terkunci setelah SO dikonfirmasi)
ALTER TABLE `sales_order_lines`
    ADD COLUMN IF NOT EXISTS `promotion_id`   VARCHAR(30)  NULL COMMENT 'promotions.id yang dipakai baris ini' AFTER `below_cost_approved`,
    ADD COLUMN IF NOT EXISTS `promotion_name` VARCHAR(120) NULL COMMENT 'snapshot nama promo saat order' AFTER `promotion_id`;

-- Data awal (sama dengan combined). Hanya dimasukkan bila SKU-nya ada di master produk.
INSERT IGNORE INTO `promotions`
    (`id`, `name`, `promo_type`, `sku`, `skus_json`, `days_json`, `min_qty`, `discount_pct`, `description`, `is_approved`, `is_active`, `created_by`, `approved_by`)
SELECT 'PROMO-WE-05', 'Weekend Arabika 5%', 'day_product', p.`sku`, NULL, '[5,6,0]', 5, 5.00,
       'Berlaku Jumat-Minggu untuk Arabika 200g, minimal 5 pcs.', 1, 1, 'U001', 'U001'
  FROM `products` p WHERE p.`sku` = 'FG-AR-200';

INSERT IGNORE INTO `promotions`
    (`id`, `name`, `promo_type`, `sku`, `skus_json`, `days_json`, `min_qty`, `discount_pct`, `description`, `is_approved`, `is_active`, `created_by`, `approved_by`)
SELECT 'PROMO-AR-10', 'Arabika Hemat 10%', 'product', p.`sku`, NULL, NULL, 10, 10.00,
       'Berlaku untuk Arabika 200g, minimal 10 pcs.', 1, 1, 'U001', 'U001'
  FROM `products` p WHERE p.`sku` = 'FG-AR-200';

INSERT IGNORE INTO `promotions`
    (`id`, `name`, `promo_type`, `sku`, `skus_json`, `days_json`, `min_qty`, `discount_pct`, `description`, `is_approved`, `is_active`, `created_by`, `approved_by`)
SELECT 'PROMO-COMBO-05', 'Combo Arabika + Robusta 5%', 'combo', NULL, '["FG-AR-200","FG-RB-200"]', NULL, 1, 5.00,
       'Wajib membeli Arabika 200g dan Robusta 200g dalam satu Sales Order.', 1, 1, 'U001', 'U001'
  FROM DUAL
 WHERE (SELECT COUNT(*) FROM `products` WHERE `sku` IN ('FG-AR-200', 'FG-RB-200')) = 2;