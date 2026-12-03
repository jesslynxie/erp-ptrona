-- 024_contact_kyc_application_file_access.sql
-- Log append-only untuk setiap pembukaan file KTP pada pengajuan staging.
-- Jalankan setelah 023_contact_kyc_staging.sql. Tidak mengubah data historis.
USE `db_erp_rona`;
CREATE TABLE IF NOT EXISTS `contact_kyc_application_file_access` (
  `id` BIGINT NOT NULL AUTO_INCREMENT,
  `application_id` CHAR(36) NOT NULL,
  `user_id` VARCHAR(10) NOT NULL,
  `user_role` VARCHAR(30) NOT NULL,
  `accessed_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `ip_address` VARCHAR(45) NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ckya_access_app` (`application_id`,`accessed_at`),
  KEY `idx_ckya_access_user` (`user_id`,`accessed_at`),
  CONSTRAINT `fk_ckya_access_app` FOREIGN KEY (`application_id`) REFERENCES `contact_kyc_applications` (`application_id`) ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT `fk_ckya_access_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Log akses file KTP pengajuan staging; append-only';
DROP TRIGGER IF EXISTS `trg_ckyaa_bu`;
DROP TRIGGER IF EXISTS `trg_ckyaa_bd`;
DELIMITER $$
CREATE TRIGGER `trg_ckyaa_bu` BEFORE UPDATE ON `contact_kyc_application_file_access`
FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='SR-16: log akses file staging bersifat append-only.'; END$$
CREATE TRIGGER `trg_ckyaa_bd` BEFORE DELETE ON `contact_kyc_application_file_access`
FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='SR-16: log akses file staging tidak boleh dihapus.'; END$$
DELIMITER ;
SELECT '024 staging file access log installed.' AS result;
