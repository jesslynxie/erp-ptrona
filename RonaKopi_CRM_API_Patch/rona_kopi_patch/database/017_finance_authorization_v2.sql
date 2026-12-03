-- ============================================================================
-- 017_finance_authorization_v2.sql
-- Finance Authorization v2 baseline (NO Finance PIN / NO Finance OTP).
-- Requires migrations 001-016. BACKUP DATABASE before applying.
-- Additive only: legacy finance_approvals and customer_payment_otp are preserved.
-- MySQL 8.0+ recommended.
-- ============================================================================
USE `db_erp_rona`;

CREATE TABLE IF NOT EXISTS `fa2_requests` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `request_no` VARCHAR(30) NOT NULL,
  `requester_id` VARCHAR(10) NOT NULL,
  `transaction_type` VARCHAR(40) NOT NULL,
  `document_type` VARCHAR(40) NOT NULL,
  `document_no` VARCHAR(40) NOT NULL,
  `partner_id` VARCHAR(10) NULL,
  `amount` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `risk_level` ENUM('Low','Medium','High') NOT NULL,
  `request_reason` VARCHAR(1000) NOT NULL,
  `payload_hash` CHAR(64) NOT NULL,
  `submission_snapshot_id` BIGINT UNSIGNED NULL,
  `approval_snapshot_id` BIGINT UNSIGNED NULL,
  `authorization_status` ENUM('Pending','Approved','Rejected','Cancelled','Invalidated - Data Changed') NOT NULL DEFAULT 'Pending',
  `processing_status` ENUM('Not Started','Processing','Processing Failed','Manual Intervention Required','Resolved - Ready to Retry','Completed') NOT NULL DEFAULT 'Not Started',
  `submitted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `decided_at` DATETIME NULL,
  `cancelled_at` DATETIME NULL,
  `invalidated_at` DATETIME NULL,
  `invalidated_reason` VARCHAR(1000) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_fa2_request_no` (`request_no`),
  KEY `idx_fa2_requester_status` (`requester_id`,`authorization_status`,`submitted_at`),
  KEY `idx_fa2_document` (`document_type`,`document_no`),
  KEY `idx_fa2_status_risk` (`authorization_status`,`risk_level`,`submitted_at`),
  CONSTRAINT `fk_fa2_requester` FOREIGN KEY (`requester_id`) REFERENCES `users`(`id`) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `fa2_decisions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `request_id` BIGINT UNSIGNED NOT NULL,
  `approver_id` VARCHAR(10) NOT NULL,
  `decision` ENUM('Approved','Rejected') NOT NULL,
  `rejection_reason` VARCHAR(1000) NULL,
  `decided_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `payload_hash_at_decision` CHAR(64) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_fa2_one_decision` (`request_id`),
  KEY `idx_fa2_decision_approver` (`approver_id`,`decided_at`),
  CONSTRAINT `fk_fa2_decision_request` FOREIGN KEY (`request_id`) REFERENCES `fa2_requests`(`id`) ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT `fk_fa2_decision_approver` FOREIGN KEY (`approver_id`) REFERENCES `users`(`id`) ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT `chk_fa2_rejection_reason` CHECK (`decision` <> 'Rejected' OR ( `rejection_reason` IS NOT NULL AND CHAR_LENGTH(TRIM(`rejection_reason`)) > 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `fa2_snapshots` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `request_id` BIGINT UNSIGNED NOT NULL,
  `snapshot_stage` ENUM('Submission','Decision') NOT NULL,
  `document_type` VARCHAR(40) NOT NULL,
  `document_no` VARCHAR(40) NOT NULL,
  `document_created_at` DATETIME NULL,
  `snapshot_created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by` VARCHAR(10) NOT NULL,
  `snapshot_json` LONGTEXT NOT NULL,
  `snapshot_sha256` CHAR(64) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_fa2_snapshot_stage` (`request_id`,`snapshot_stage`),
  KEY `idx_fa2_snapshot_document` (`document_type`,`document_no`),
  CONSTRAINT `fk_fa2_snapshot_request` FOREIGN KEY (`request_id`) REFERENCES `fa2_requests`(`id`) ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT `fk_fa2_snapshot_creator` FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT `chk_fa2_snapshot_json` CHECK (JSON_VALID(`snapshot_json`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `fa2_risk_config_versions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `version_no` INT UNSIGNED NOT NULL,
  `config_status` ENUM('Draft','Scheduled','Active','Superseded','Cancelled') NOT NULL DEFAULT 'Draft',
  `config_json` LONGTEXT NOT NULL,
  `config_sha256` CHAR(64) NOT NULL,
  `created_by` VARCHAR(10) NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `scheduled_at` DATETIME NULL,
  `activated_at` DATETIME NULL,
  `change_reason` VARCHAR(1000) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_fa2_risk_version` (`version_no`),
  KEY `idx_fa2_risk_status_schedule` (`config_status`,`scheduled_at`),
  CONSTRAINT `fk_fa2_risk_creator` FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT `chk_fa2_risk_json` CHECK (JSON_VALID(`config_json`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `fa2_processing_attempts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `request_id` BIGINT UNSIGNED NOT NULL,
  `attempt_type` ENUM('Automatic','Manual') NOT NULL,
  `attempt_no` TINYINT UNSIGNED NOT NULL,
  `attempt_status` ENUM('Started','Succeeded','Failed') NOT NULL,
  `actor_id` VARCHAR(10) NULL,
  `started_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `finished_at` DATETIME NULL,
  `error_code` VARCHAR(100) NULL,
  `error_message` VARCHAR(1000) NULL,
  `resolution_note` VARCHAR(1000) NULL,
  PRIMARY KEY (`id`),
  KEY `idx_fa2_attempt_request` (`request_id`,`attempt_type`,`attempt_no`),
  CONSTRAINT `fk_fa2_attempt_request` FOREIGN KEY (`request_id`) REFERENCES `fa2_requests`(`id`) ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT `fk_fa2_attempt_actor` FOREIGN KEY (`actor_id`) REFERENCES `users`(`id`) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `fa2_events` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `request_id` BIGINT UNSIGNED NOT NULL,
  `event_type` VARCHAR(60) NOT NULL,
  `from_status` VARCHAR(60) NULL,
  `to_status` VARCHAR(60) NULL,
  `actor_id` VARCHAR(10) NULL,
  `event_note` VARCHAR(1000) NULL,
  `event_data` LONGTEXT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_fa2_event_request_time` (`request_id`,`created_at`),
  CONSTRAINT `fk_fa2_event_request` FOREIGN KEY (`request_id`) REFERENCES `fa2_requests`(`id`) ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT `fk_fa2_event_actor` FOREIGN KEY (`actor_id`) REFERENCES `users`(`id`) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Append-only protection for decision and snapshot records.
DELIMITER $$
DROP TRIGGER IF EXISTS `trg_fa2_decisions_bu`$$
CREATE TRIGGER `trg_fa2_decisions_bu` BEFORE UPDATE ON `fa2_decisions`
FOR EACH ROW BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FA2: decision records are immutable.';
END$$
DROP TRIGGER IF EXISTS `trg_fa2_decisions_bd`$$
CREATE TRIGGER `trg_fa2_decisions_bd` BEFORE DELETE ON `fa2_decisions`
FOR EACH ROW BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FA2: decision records cannot be deleted.';
END$$
DROP TRIGGER IF EXISTS `trg_fa2_snapshots_bu`$$
CREATE TRIGGER `trg_fa2_snapshots_bu` BEFORE UPDATE ON `fa2_snapshots`
FOR EACH ROW BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FA2: snapshots are immutable.';
END$$
DROP TRIGGER IF EXISTS `trg_fa2_snapshots_bd`$$
CREATE TRIGGER `trg_fa2_snapshots_bd` BEFORE DELETE ON `fa2_snapshots`
FOR EACH ROW BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FA2: snapshots cannot be deleted.';
END$$
DROP TRIGGER IF EXISTS `trg_fa2_events_bu`$$
CREATE TRIGGER `trg_fa2_events_bu` BEFORE UPDATE ON `fa2_events`
FOR EACH ROW BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FA2: event timeline is append-only.';
END$$
DROP TRIGGER IF EXISTS `trg_fa2_events_bd`$$
CREATE TRIGGER `trg_fa2_events_bd` BEFORE DELETE ON `fa2_events`
FOR EACH ROW BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FA2: event timeline cannot be deleted.';
END$$
DELIMITER ;
