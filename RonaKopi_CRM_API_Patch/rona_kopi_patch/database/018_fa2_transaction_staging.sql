-- ============================================================================
-- 018_fa2_transaction_staging.sql
-- Additive preparation for FA2-gated Sales Order / Purchase Order processing.
-- Requires migrations 001-017 and MySQL 8.0+.
-- IMPORTANT: This migration only adds durable staging structures. It does NOT
-- by itself redirect create_sales_order/create_purchase_order or execute them.
-- Deploy to staging first; back up the database.
-- ============================================================================
USE `db_erp_rona`;

CREATE TABLE IF NOT EXISTS `fa2_transaction_staging` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `request_id` BIGINT UNSIGNED NOT NULL,
  `transaction_type` ENUM('SalesOrder','PurchaseOrder') NOT NULL,
  `idempotency_key` VARCHAR(100) NOT NULL,
  `payload_json` LONGTEXT NOT NULL,
  `payload_sha256` CHAR(64) NOT NULL,
  `processing_status` ENUM('AwaitingApproval','Ready','Processing','Completed','Failed','Invalidated') NOT NULL DEFAULT 'AwaitingApproval',
  `result_document_no` VARCHAR(40) NULL,
  `last_error_code` VARCHAR(100) NULL,
  `last_error_message` VARCHAR(1000) NULL,
  `created_by` VARCHAR(10) NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `processed_at` DATETIME NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_fa2_stage_request` (`request_id`),
  UNIQUE KEY `uq_fa2_stage_idempotency` (`idempotency_key`),
  KEY `idx_fa2_stage_status_created` (`processing_status`,`created_at`),
  KEY `idx_fa2_stage_type_status` (`transaction_type`,`processing_status`),
  CONSTRAINT `fk_fa2_stage_request` FOREIGN KEY (`request_id`) REFERENCES `fa2_requests`(`id`) ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT `fk_fa2_stage_creator` FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT `chk_fa2_stage_payload_json` CHECK (JSON_VALID(`payload_json`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `fa2_transaction_execution_log` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `staging_id` BIGINT UNSIGNED NOT NULL,
  `attempt_no` TINYINT UNSIGNED NOT NULL,
  `execution_status` ENUM('Started','Succeeded','Failed','Skipped') NOT NULL,
  `payload_sha256` CHAR(64) NOT NULL,
  `document_no` VARCHAR(40) NULL,
  `error_code` VARCHAR(100) NULL,
  `error_message` VARCHAR(1000) NULL,
  `started_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `finished_at` DATETIME NULL,
  PRIMARY KEY (`id`),
  KEY `idx_fa2_exec_stage_attempt` (`staging_id`,`attempt_no`),
  CONSTRAINT `fk_fa2_exec_staging` FOREIGN KEY (`staging_id`) REFERENCES `fa2_transaction_staging`(`id`) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER $$
DROP TRIGGER IF EXISTS `trg_fa2_stage_payload_bu`$$
CREATE TRIGGER `trg_fa2_stage_payload_bu` BEFORE UPDATE ON `fa2_transaction_staging`
FOR EACH ROW BEGIN
  IF NOT (OLD.payload_json <=> NEW.payload_json)
     OR NOT (OLD.payload_sha256 <=> NEW.payload_sha256)
     OR NOT (OLD.request_id <=> NEW.request_id)
     OR NOT (OLD.transaction_type <=> NEW.transaction_type)
     OR NOT (OLD.idempotency_key <=> NEW.idempotency_key)
     OR NOT (OLD.created_by <=> NEW.created_by) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FA2 staging: approved payload identity is immutable; create a new authorization request.';
  END IF;
END$$
DROP TRIGGER IF EXISTS `trg_fa2_stage_bd`$$
CREATE TRIGGER `trg_fa2_stage_bd` BEFORE DELETE ON `fa2_transaction_staging`
FOR EACH ROW BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FA2 staging records cannot be deleted.';
END$$
DROP TRIGGER IF EXISTS `trg_fa2_exec_bu`$$
CREATE TRIGGER `trg_fa2_exec_bu` BEFORE UPDATE ON `fa2_transaction_execution_log`
FOR EACH ROW BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FA2 execution log is append-only.';
END$$
DROP TRIGGER IF EXISTS `trg_fa2_exec_bd`$$
CREATE TRIGGER `trg_fa2_exec_bd` BEFORE DELETE ON `fa2_transaction_execution_log`
FOR EACH ROW BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FA2 execution log cannot be deleted.';
END$$
DELIMITER ;
