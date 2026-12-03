-- RonaKopi customer payment upgrade. Backup database before applying.
-- Requires database/015_accounting_hardening.sql.

INSERT IGNORE INTO chart_of_accounts (code,name,account_type,is_reconcilable,is_active,description)
VALUES ('1020','Cash','Asset',1,1,'Cash on hand'),
       ('2040','Customer Deposits','Liability',1,1,'Customer overpayments held as liability');

ALTER TABLE payments
  ADD COLUMN IF NOT EXISTS applied_amount DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER amount,
  ADD COLUMN IF NOT EXISTS evidence_path VARCHAR(255) NULL AFTER reference,
  ADD COLUMN IF NOT EXISTS notes VARCHAR(1000) NULL AFTER evidence_path,
  ADD COLUMN IF NOT EXISTS status ENUM('Posted','Reversed') NOT NULL DEFAULT 'Posted' AFTER notes,
  ADD COLUMN IF NOT EXISTS reversed_at DATETIME NULL AFTER status,
  ADD COLUMN IF NOT EXISTS reversed_by VARCHAR(10) NULL AFTER reversed_at,
  ADD COLUMN IF NOT EXISTS reversal_reason VARCHAR(500) NULL AFTER reversed_by,
  ADD COLUMN IF NOT EXISTS reversal_journal_entry_number VARCHAR(30) NULL AFTER reversal_reason;

-- Do not UPDATE legacy payment rows here: SR-16 makes payments immutable.
-- Legacy rows keep applied_amount=0 and are interpreted as fully applied by the API
-- (COALESCE/CASE fallback to amount). New rows store their actual applied_amount.

CREATE TABLE IF NOT EXISTS customer_deposit_ledger (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  customer_id VARCHAR(10) NOT NULL,
  payment_id VARCHAR(30) NOT NULL,
  amount DECIMAL(15,2) NOT NULL COMMENT 'positive=deposit added; negative=reversal',
  entry_type ENUM('PaymentOverage','Reversal') NOT NULL,
  description VARCHAR(500) NULL,
  actor_id VARCHAR(10) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_customer_deposit_customer (customer_id),
  KEY idx_customer_deposit_payment (payment_id),
  CONSTRAINT fk_customer_deposit_contact FOREIGN KEY (customer_id) REFERENCES contacts(id) ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT fk_customer_deposit_payment FOREIGN KEY (payment_id) REFERENCES payments(id) ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT fk_customer_deposit_actor FOREIGN KEY (actor_id) REFERENCES users(id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS customer_payment_otp (
  token_id CHAR(32) NOT NULL PRIMARY KEY,
  purpose ENUM('Payment','Reversal') NOT NULL,
  invoice_id VARCHAR(30) NULL,
  payment_id VARCHAR(30) NULL,
  actor_id VARCHAR(10) NOT NULL,
  amount DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  context_hash CHAR(64) NULL,
  otp_code_enc VARCHAR(255) NOT NULL,
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  expires_at DATETIME NOT NULL,
  status ENUM('Pending','Used','Expired','Locked') NOT NULL DEFAULT 'Pending',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  used_at DATETIME NULL,
  KEY idx_payment_otp_status_expiry (status,expires_at),
  KEY idx_payment_otp_actor (actor_id),
  CONSTRAINT fk_payment_otp_actor FOREIGN KEY (actor_id) REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Optional lookup view for contact balance.
CREATE OR REPLACE VIEW v_customer_deposit_balance AS
SELECT c.id AS customer_id, c.name AS customer_name, COALESCE(SUM(d.amount),0.00) AS deposit_balance
FROM contacts c LEFT JOIN customer_deposit_ledger d ON d.customer_id=c.id
GROUP BY c.id,c.name;


-- SR-16 compatibility: payment business fields remain immutable, while a single
-- controlled Posted -> Reversed metadata transition is permitted. This keeps
-- the original payment row/history and requires the reversal journal metadata.
DROP TRIGGER IF EXISTS `trg_payments_bu`;
DELIMITER //
CREATE TRIGGER `trg_payments_bu`
BEFORE UPDATE ON `payments`
FOR EACH ROW
BEGIN
    IF NOT (
        OLD.`id` <=> NEW.`id` AND
        OLD.`payment_type` <=> NEW.`payment_type` AND
        OLD.`partner_id` <=> NEW.`partner_id` AND
        OLD.`invoice_id` <=> NEW.`invoice_id` AND
        OLD.`vendor_bill_id` <=> NEW.`vendor_bill_id` AND
        OLD.`payment_date` <=> NEW.`payment_date` AND
        OLD.`amount` <=> NEW.`amount` AND
        OLD.`method` <=> NEW.`method` AND
        OLD.`account_code` <=> NEW.`account_code` AND
        OLD.`reference` <=> NEW.`reference` AND
        OLD.`journal_entry_number` <=> NEW.`journal_entry_number` AND
        OLD.`idempotency_key` <=> NEW.`idempotency_key` AND
        OLD.`actor_id` <=> NEW.`actor_id` AND
        OLD.`created_at` <=> NEW.`created_at` AND
        OLD.`applied_amount` <=> NEW.`applied_amount` AND
        OLD.`evidence_path` <=> NEW.`evidence_path` AND
        OLD.`notes` <=> NEW.`notes` AND
        OLD.`status` = 'Posted' AND NEW.`status` = 'Reversed' AND
        OLD.`reversed_at` IS NULL AND NEW.`reversed_at` IS NOT NULL AND
        OLD.`reversed_by` IS NULL AND NEW.`reversed_by` IS NOT NULL AND
        OLD.`reversal_reason` IS NULL AND NEW.`reversal_reason` IS NOT NULL AND
        OLD.`reversal_journal_entry_number` IS NULL AND NEW.`reversal_journal_entry_number` IS NOT NULL
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-16 VIOLATION: Payment data is immutable; only a complete Posted-to-Reversed audit transition is allowed.';
    END IF;
END //
DELIMITER ;
