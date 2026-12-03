-- ============================================================================
-- 008_finance_approvals.sql
-- PT Rona Kopi Riau - Dynamic OTP (transaction-bound) untuk Sales Order di bawah HPP
-- Jalankan SETELAH 001-006. Aman dijalankan ulang (IF NOT EXISTS / DROP TRIGGER IF EXISTS).
-- ============================================================================
USE `db_erp_rona`;

-- ----------------------------------------------------------------------------
-- 1. finance_approvals: satu baris = satu permintaan persetujuan untuk SATU payload order
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `finance_approvals` (
    `token_id`        CHAR(32)         NOT NULL COMMENT 'approval_id acak (128-bit hex), tidak berurutan / tidak bisa ditebak',
    `so_payload_hash` CHAR(64)         NOT NULL COMMENT 'SHA-256 dari {pemohon, pelanggan, gudang, item sku/qty/diskon} - mengikat OTP ke isi order',
    `admin_id`        VARCHAR(10)      NOT NULL COMMENT 'users.id pemohon (Sales/Admin) yang mengirim order',
    `customer_id`     VARCHAR(10)      NOT NULL,
    `details_json`    LONGTEXT         NOT NULL COMMENT 'snapshot: nama pemohon/pelanggan, item, diskon %, HPP, rugi margin, signature harga',
    `otp_code`        VARCHAR(255)     NOT NULL COMMENT 'AES-256-GCM (base64 iv|tag|cipher, AAD=token_id). BUKAN plaintext.',
    `attempts`        TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'jumlah OTP salah; 3 = LOCKED',
    `released_to`     VARCHAR(10)      NULL COMMENT 'users.id Finance/Master yang pertama kali melihat OTP (konteks approver)',
    `released_at`     DATETIME         NULL,
    `created_at`      DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `expires_at`      DATETIME         NOT NULL COMMENT 'created_at + 15 menit (dihitung oleh DB, bukan PHP)',
    `approved_at`     DATETIME         NULL,
    `so_id`           VARCHAR(20)      NULL COMMENT 'SO yang lahir dari persetujuan ini',
    `status`          ENUM('PENDING','APPROVED','EXPIRED','LOCKED') NOT NULL DEFAULT 'PENDING'
                      COMMENT 'EXPIRED = lewat TTL atau digantikan payload baru; LOCKED = 3x OTP salah',
    PRIMARY KEY (`token_id`),
    KEY `idx_fa_status_exp` (`status`, `expires_at`),
    KEY `idx_fa_admin`      (`admin_id`, `status`, `created_at`),
    KEY `idx_fa_payload`    (`so_payload_hash`),
    KEY `idx_fa_so`         (`so_id`),
    CONSTRAINT `chk_fa_details_json` CHECK (JSON_VALID(`details_json`)),
    CONSTRAINT `fk_fa_admin`    FOREIGN KEY (`admin_id`)    REFERENCES `users`    (`id`) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_fa_customer` FOREIGN KEY (`customer_id`) REFERENCES `contacts` (`id`) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 2. Imutabilitas: field inti tidak boleh diubah, status terminal tidak boleh dibuka lagi,
--    baris tidak boleh dihapus (jejak audit persetujuan).
-- ----------------------------------------------------------------------------
DROP TRIGGER IF EXISTS `trg_fa_bu`;
DROP TRIGGER IF EXISTS `trg_fa_bd`;
DROP TRIGGER IF EXISTS `trg_audit_trail_bu`;
DROP TRIGGER IF EXISTS `trg_audit_trail_bd`;

DELIMITER $$

CREATE TRIGGER `trg_fa_bu` BEFORE UPDATE ON `finance_approvals`
FOR EACH ROW
BEGIN
    IF NOT (OLD.`token_id` <=> NEW.`token_id`) OR NOT (OLD.`so_payload_hash` <=> NEW.`so_payload_hash`)
       OR NOT (OLD.`admin_id` <=> NEW.`admin_id`) OR NOT (OLD.`customer_id` <=> NEW.`customer_id`)
       OR NOT (OLD.`details_json` <=> NEW.`details_json`) OR NOT (OLD.`otp_code` <=> NEW.`otp_code`)
       OR NOT (OLD.`created_at` <=> NEW.`created_at`) OR NOT (OLD.`expires_at` <=> NEW.`expires_at`) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-16 VIOLATION: finance_approvals - payload, OTP, dan masa berlaku bersifat immutable.';
    END IF;
    IF OLD.`status` <> 'PENDING' AND (NOT (OLD.`status` <=> NEW.`status`) OR NOT (OLD.`so_id` <=> NEW.`so_id`)
       OR NOT (OLD.`approved_at` <=> NEW.`approved_at`)) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-16 VIOLATION: finance_approvals berstatus final tidak dapat diubah / dibuka kembali.';
    END IF;
END$$

CREATE TRIGGER `trg_fa_bd` BEFORE DELETE ON `finance_approvals`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'SR-16 VIOLATION: finance_approvals adalah jejak persetujuan, baris tidak boleh dihapus.';
END$$

-- audit_trail menjadi append-only (SR-16). Catatan: TRUNCATE pada 004_seed_data.sql tidak memicu trigger DELETE.
CREATE TRIGGER `trg_audit_trail_bu` BEFORE UPDATE ON `audit_trail`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'SR-16 VIOLATION: audit_trail bersifat append-only (immutable).';
END$$

CREATE TRIGGER `trg_audit_trail_bd` BEFORE DELETE ON `audit_trail`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'SR-16 VIOLATION: audit_trail bersifat append-only (immutable).';
END$$

DELIMITER ;