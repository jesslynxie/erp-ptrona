-- ============================================================================
-- 019_fa2_processor_state_upgrade.sql
-- FA2 SO/PO processor state and retry bookkeeping.
-- Requires migrations 017 and 018. MySQL 8.0+ / InnoDB.
-- Additive only: preserves existing staging rows, payloads, hashes and logs.
-- ============================================================================
USE `db_erp_rona`;

-- Extend the existing state vocabulary while retaining legacy values so this
-- migration is safe for rows already created by the 018 staging integration.
ALTER TABLE `fa2_transaction_staging`
  MODIFY COLUMN `processing_status` ENUM(
    'AwaitingApproval',
    'Not Started',
    'Ready',
    'Processing',
    'Processing Failed',
    'Failed',
    'Manual Intervention Required',
    'Resolved - Ready to Retry',
    'Completed',
    'Invalidated'
  ) NOT NULL DEFAULT 'AwaitingApproval';

-- Counters are stored on the staging row for reliable server-side enforcement.
-- Existing historical rows start at zero; execution history remains append-only
-- in fa2_transaction_execution_log.
ALTER TABLE `fa2_transaction_staging`
  ADD COLUMN `automatic_attempt_count` TINYINT UNSIGNED NOT NULL DEFAULT 0
    AFTER `processing_status`,
  ADD COLUMN `manual_attempt_count` TINYINT UNSIGNED NOT NULL DEFAULT 0
    AFTER `automatic_attempt_count`,
  ADD COLUMN `resolved_by` VARCHAR(10) NULL AFTER `last_error_message`,
  ADD COLUMN `resolved_at` DATETIME NULL AFTER `resolved_by`,
  ADD COLUMN `resolution_notes` VARCHAR(1000) NULL AFTER `resolved_at`,
  ADD KEY `idx_fa2_stage_retry_queue` (`processing_status`, `updated_at`),
  ADD CONSTRAINT `fk_fa2_stage_resolved_by`
    FOREIGN KEY (`resolved_by`) REFERENCES `users`(`id`)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  ADD CONSTRAINT `chk_fa2_stage_auto_attempts` CHECK (`automatic_attempt_count` <= 3),
  ADD CONSTRAINT `chk_fa2_stage_manual_attempts` CHECK (`manual_attempt_count` <= 3);

-- Keep execution log append-only; no updates or deletes are introduced here.
-- The processor must INSERT a new row for each attempt and never rewrite history.
