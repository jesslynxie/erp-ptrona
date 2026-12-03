-- ============================================================================
-- 023_contact_kyc_staging.sql
-- Fondasi staging KYC kontak baru (belum mengaktifkan alur API/UI).
-- Target: MariaDB 10.4+ / MySQL 8+. Jalankan setelah 014_contact_kyc.sql.
-- Aman untuk data lama: tidak UPDATE/DELETE/INSERT ke contacts/contact_kyc.
-- Backup database sebelum menjalankan migration.
-- ============================================================================
USE `db_erp_rona`;
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `contact_kyc_applications` (
  `application_id` CHAR(36) NOT NULL COMMENT 'UUID pengajuan; BUKAN Contact ID',
  `name` VARCHAR(200) NOT NULL,
  `contact_type` ENUM('Customer','Vendor','Both') NOT NULL,
  `city` VARCHAR(100) NULL,
  `address` VARCHAR(1000) NULL,
  `phone` VARCHAR(30) NULL,
  `email` VARCHAR(150) NULL,
  `credit_limit_requested` DECIMAL(18,2) NOT NULL DEFAULT 0.00,
  `payment_terms_requested` VARCHAR(30) NOT NULL DEFAULT 'NET 14',
  `tax_id` VARCHAR(30) NULL,
  `kyc_entity_type` ENUM('PERORANGAN','BADAN_USAHA') NOT NULL,
  `nik_enc` VARCHAR(255) NOT NULL COMMENT 'AES-256-GCM; AAD harus APP|application_id|1',
  `nik_hash` CHAR(64) NOT NULL,
  `nik_last4` CHAR(4) NOT NULL,
  `ktp_name` VARCHAR(200) NOT NULL,
  `ktp_address` TEXT NULL,
  `ktp_file` VARCHAR(80) NOT NULL COMMENT 'Nama file acak di private_uploads/contact_kyc',
  `ktp_filename` VARCHAR(255) NOT NULL,
  `ktp_mime` VARCHAR(50) NOT NULL,
  `ktp_size` INT NOT NULL,
  `ktp_sha256` CHAR(64) NOT NULL,
  `submitted_by` VARCHAR(10) NOT NULL,
  `submitted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `status` ENUM('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING',
  `converted_contact_id` VARCHAR(10) NULL COMMENT 'Diisi hanya saat ACC berhasil; tidak menjadi FK agar histori staging tetap independen',
  PRIMARY KEY (`application_id`),
  KEY `idx_ckya_status_submitted` (`status`,`submitted_at`),
  KEY `idx_ckya_nik_hash` (`nik_hash`),
  KEY `idx_ckya_submitter` (`submitted_by`),
  KEY `idx_ckya_converted_contact` (`converted_contact_id`),
  CONSTRAINT `chk_ckya_credit_nonnegative` CHECK (`credit_limit_requested` >= 0),
  CONSTRAINT `chk_ckya_size_positive` CHECK (`ktp_size` > 0),
  CONSTRAINT `chk_ckya_hash_format` CHECK (`nik_hash` REGEXP '^[0-9a-fA-F]{64}$'),
  CONSTRAINT `chk_ckya_sha_format` CHECK (`ktp_sha256` REGEXP '^[0-9a-fA-F]{64}$'),
  CONSTRAINT `chk_ckya_last4_format` CHECK (`nik_last4` REGEXP '^[0-9]{4}$'),
  CONSTRAINT `fk_ckya_submitter` FOREIGN KEY (`submitted_by`) REFERENCES `users` (`id`)
    ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Pengajuan KYC kontak baru; tidak membuat kontak sebelum ACC';

CREATE TABLE IF NOT EXISTS `contact_kyc_application_decisions` (
  `id` BIGINT NOT NULL AUTO_INCREMENT,
  `application_id` CHAR(36) NOT NULL,
  `decision` ENUM('ACC','DEC') NOT NULL,
  `decided_by` VARCHAR(10) NOT NULL,
  `decided_role` VARCHAR(30) NOT NULL,
  `decided_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `reason` VARCHAR(500) NULL,
  `ip_address` VARCHAR(45) NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ckyad_application` (`application_id`,`decided_at`),
  KEY `idx_ckyad_user` (`decided_by`),
  CONSTRAINT `fk_ckyad_application` FOREIGN KEY (`application_id`)
    REFERENCES `contact_kyc_applications` (`application_id`) ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT `fk_ckyad_user` FOREIGN KEY (`decided_by`) REFERENCES `users` (`id`)
    ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Keputusan pengajuan KYC staging; append-only';

DROP TRIGGER IF EXISTS `trg_ckya_bu`;
DROP TRIGGER IF EXISTS `trg_ckya_bd`;
DROP TRIGGER IF EXISTS `trg_ckyad_bu`;
DROP TRIGGER IF EXISTS `trg_ckyad_bd`;
DELIMITER $$
CREATE TRIGGER `trg_ckya_bu` BEFORE UPDATE ON `contact_kyc_applications`
FOR EACH ROW
BEGIN
  IF NOT (OLD.application_id <=> NEW.application_id)
     OR NOT (OLD.name <=> NEW.name)
     OR NOT (OLD.contact_type <=> NEW.contact_type)
     OR NOT (OLD.city <=> NEW.city)
     OR NOT (OLD.address <=> NEW.address)
     OR NOT (OLD.phone <=> NEW.phone)
     OR NOT (OLD.email <=> NEW.email)
     OR NOT (OLD.credit_limit_requested <=> NEW.credit_limit_requested)
     OR NOT (OLD.payment_terms_requested <=> NEW.payment_terms_requested)
     OR NOT (OLD.tax_id <=> NEW.tax_id)
     OR NOT (OLD.kyc_entity_type <=> NEW.kyc_entity_type)
     OR NOT (OLD.nik_enc <=> NEW.nik_enc)
     OR NOT (OLD.nik_hash <=> NEW.nik_hash)
     OR NOT (OLD.nik_last4 <=> NEW.nik_last4)
     OR NOT (OLD.ktp_name <=> NEW.ktp_name)
     OR NOT (OLD.ktp_address <=> NEW.ktp_address)
     OR NOT (OLD.ktp_file <=> NEW.ktp_file)
     OR NOT (OLD.ktp_filename <=> NEW.ktp_filename)
     OR NOT (OLD.ktp_mime <=> NEW.ktp_mime)
     OR NOT (OLD.ktp_size <=> NEW.ktp_size)
     OR NOT (OLD.ktp_sha256 <=> NEW.ktp_sha256)
     OR NOT (OLD.submitted_by <=> NEW.submitted_by)
     OR NOT (OLD.submitted_at <=> NEW.submitted_at) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='SR-16: data inti pengajuan KYC staging bersifat immutable.';
  END IF;
  IF NOT (OLD.status <=> NEW.status) THEN
    IF OLD.status <> 'PENDING' OR NEW.status NOT IN ('APPROVED','REJECTED') THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='SR-16: status staging hanya boleh PENDING -> APPROVED/REJECTED.';
    END IF;
  END IF;
  IF OLD.converted_contact_id IS NOT NULL AND NOT (OLD.converted_contact_id <=> NEW.converted_contact_id) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='SR-16: Contact ID hasil konversi tidak boleh diubah.';
  END IF;
END$$
CREATE TRIGGER `trg_ckya_bd` BEFORE DELETE ON `contact_kyc_applications`
FOR EACH ROW BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='SR-16: pengajuan KYC staging tidak boleh dihapus.';
END$$
CREATE TRIGGER `trg_ckyad_bu` BEFORE UPDATE ON `contact_kyc_application_decisions`
FOR EACH ROW BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='SR-16: keputusan KYC staging bersifat append-only.';
END$$
CREATE TRIGGER `trg_ckyad_bd` BEFORE DELETE ON `contact_kyc_application_decisions`
FOR EACH ROW BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='SR-16: keputusan KYC staging tidak boleh dihapus.';
END$$
DELIMITER ;

SELECT '023 staging schema installed; existing contacts and contact_kyc rows were not migrated or modified.' AS result;
