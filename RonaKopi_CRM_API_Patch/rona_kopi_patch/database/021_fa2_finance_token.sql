-- FA2 one-time Finance token gate for Sales Order / Purchase Order execution.
-- Requires migrations 017, 018 and 019. Apply once after taking a DB backup.
USE `db_erp_rona`;

ALTER TABLE `fa2_transaction_staging`
  ADD COLUMN `finance_token_hash` CHAR(64) NULL AFTER `payload_sha256`,
  ADD COLUMN `finance_token_salt` CHAR(32) NULL AFTER `finance_token_hash`,
  ADD COLUMN `finance_token_expires_at` DATETIME NULL AFTER `finance_token_salt`,
  ADD COLUMN `finance_token_issued_by` VARCHAR(10) NULL AFTER `finance_token_expires_at`,
  ADD COLUMN `finance_token_used_at` DATETIME NULL AFTER `finance_token_issued_by`,
  ADD COLUMN `finance_token_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER `finance_token_used_at`,
  ADD KEY `idx_fa2_stage_token_expiry` (`finance_token_expires_at`,`finance_token_used_at`),
  ADD CONSTRAINT `fk_fa2_stage_token_issuer` FOREIGN KEY (`finance_token_issued_by`)
    REFERENCES `users`(`id`) ON UPDATE CASCADE ON DELETE RESTRICT,
  ADD CONSTRAINT `chk_fa2_stage_token_attempts` CHECK (`finance_token_attempts` <= 5);

-- Existing pending requests remain pending and receive no token automatically.
-- Finance must approve them after deployment to issue a fresh token.
