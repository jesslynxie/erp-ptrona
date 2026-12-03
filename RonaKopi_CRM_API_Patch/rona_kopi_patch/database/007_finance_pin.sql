USE `db_erp_rona`;

-- ============================================================================
-- 007_finance_pin.sql
-- Purpose : Finance PIN override store (penjualan di bawah HPP / SR-07 revisi)
-- Requires: 006_below_cost_approval.sql (kolom sales_order_lines.below_cost_approved)
-- Notes   : - Tabel singleton (hanya id = 1). Yang disimpan HANYA hash password_hash(), tidak pernah PIN asli.
--           - Baris awal TIDAK di-seed lewat SQL (MariaDB tidak bisa membuat hash PHP). api.php melakukan
--             seed idempoten (INSERT IGNORE) PIN default 8899 dengan must_change = 1 pada pemakaian pertama.
--           - Pemulihan darurat (lupa PIN, akses DB): DELETE FROM finance_pin_config;
--             -> seed ulang otomatis ke PIN default + must_change = 1.
-- ============================================================================

CREATE TABLE IF NOT EXISTS `finance_pin_config` (
    `id`              TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `pin_hash`        VARCHAR(255)     NOT NULL COMMENT 'password_hash() dari PIN (opsional di-HMAC dengan pepper server)',
    `must_change`     TINYINT(1)       NOT NULL DEFAULT 1 COMMENT '1 = masih PIN default/hasil reset, wajib diganti',
    `failed_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Percobaan salah berturut-turut sejak kunci terakhir',
    `locked_until`    DATETIME         NULL COMMENT 'Selama > NOW(), semua verifikasi PIN ditolak',
    `last_failed_at`  DATETIME         NULL,
    `changed_by`      VARCHAR(10)      NULL COMMENT 'users.id yang terakhir mengganti PIN',
    `changed_at`      DATETIME         NULL,
    `created_at`      DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`      DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    CONSTRAINT `chk_fpc_singleton` CHECK (`id` = 1),
    CONSTRAINT `fk_fpc_changed_by` FOREIGN KEY (`changed_by`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Singleton: hash PIN otorisasi Finance + state lockout';