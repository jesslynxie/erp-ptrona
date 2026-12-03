-- ============================================================================
-- 015_accounting_hardening.sql
-- PT Rona Kopi Riau ERP - Accounting hardening (Odoo-style structure +
-- Indonesian PPN compliance). STATUS: ditulis tetapi BELUM DIJALANKAN pada
-- MariaDB/MySQL (tidak ada engine di lingkungan penyusun). Jalankan di salinan
-- database dulu, lalu jalankan 015_accounting_hardening_verify.sql.
--
-- Engine   : MariaDB 10.4+ (memakai ADD COLUMN/INDEX IF NOT EXISTS, seperti 005)
-- Prasyarat: 001 - 014 sudah dijalankan. Backup database penuh sebelum import.
-- Aman diulang (idempotent) untuk bagian DDL; bagian backfill hanya menyentuh
-- baris dengan entry_date IS NULL.
--
-- Isi:
--   1. COA tambahan (Cash, Retained Earnings, Opex, dll)
--   2. accounting_settings (lock date) + journal_entries.entry_date
--      + trigger posting yang menolak tanggal <= lock date
--   3. Kolom Faktur Pajak / DPP Nilai Lain (invoices) dan faktur vendor (bills)
--   4. Tabel payments (tanggal bayar, metode, kas/bank) + sequence PAY
--   5. sp_register_payment_v2, sp_register_vendor_payment_v2
--   6. sp_validate_return_line (retur berbasis sales_order_lines)
-- ============================================================================

SET @OLD_SQL_MODE = @@SQL_MODE;
SET SQL_MODE = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION,ERROR_FOR_DIVISION_BY_ZERO';

USE `db_erp_rona`;

-- ----------------------------------------------------------------------------
-- 1. CHART OF ACCOUNTS: akun yang dibutuhkan laporan & jurnal manual.
--    INSERT IGNORE: akun yang sudah ada tidak diubah. Sesuaikan nama/kode
--    dengan COA resmi perusahaan bila berbeda.
-- ----------------------------------------------------------------------------
INSERT IGNORE INTO `chart_of_accounts`
    (`code`, `name`, `account_type`, `is_reconcilable`, `description`) VALUES
    ('1020', 'Cash',                          'Asset',     1, 'Kas tunai / petty cash'),
    ('1150', 'Prepaid Tax (PPh)',             'Asset',     0, 'PPh 22/23 dibayar dimuka / kredit pajak'),
    ('2050', 'VAT Payable (PPN Kurang Bayar)','Liability', 0, 'Settlement PPN Keluaran - PPN Masukan'),
    ('3020', 'Retained Earnings',             'Equity',    0, 'Laba ditahan'),
    ('5120', 'Inventory Adjustment',          'Expense',   0, 'Selisih stok opname / scrap'),
    ('6010', 'Operating Expenses',            'Expense',   0, 'Beban operasional umum'),
    ('6020', 'Bank Charges',                  'Expense',   0, 'Biaya administrasi bank');

-- ----------------------------------------------------------------------------
-- 2. ACCOUNTING SETTINGS (lock date) + ACCOUNTING DATE pada jurnal
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `accounting_settings` (
    `setting_key`  VARCHAR(50)  NOT NULL,
    `setting_date` DATE         NULL,
    `setting_text` VARCHAR(255) NULL,
    `updated_by`   VARCHAR(10)  NULL,
    `updated_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `accounting_settings` (`setting_key`, `setting_date`, `setting_text`)
VALUES ('lock_date', NULL, 'Jurnal bertanggal pada/sebelum tanggal ini tidak boleh diposting');

ALTER TABLE `journal_entries`
    ADD COLUMN IF NOT EXISTS `entry_date` DATE NULL AFTER `source_document`;

-- Trigger lama menolak UPDATE pada jurnal ter-posting; lepas dulu untuk backfill,
-- versi baru dipasang di bawah (bagian 2b).
DROP TRIGGER IF EXISTS `trg_journal_entries_bu`;

-- Backfill: tanggal akuntansi = tanggal posting. Jurnal saldo awal (Opening)
-- diberi tanggal 1 Januari tahun pembuatannya.
UPDATE `journal_entries`
   SET `entry_date` = IF(`source` = 'Opening',
                         MAKEDATE(YEAR(`created_at`), 1),
                         DATE(COALESCE(`posted_at`, `created_at`)))
 WHERE `entry_date` IS NULL;

ALTER TABLE `journal_entries`
    ADD INDEX IF NOT EXISTS `idx_je_entry_date` (`entry_date`);

-- ----------------------------------------------------------------------------
-- 3. PPN COMPLIANCE: Faktur Pajak & DPP Nilai Lain (BKP non-mewah)
--    PPN = 12% x DPP nilai lain (11/12 x harga jual) = efektif 11%; angka
--    vat_amount yang sudah ada TIDAK diubah.
-- ----------------------------------------------------------------------------
ALTER TABLE `invoices`
    ADD COLUMN IF NOT EXISTS `tax_transaction_code` CHAR(2) NOT NULL DEFAULT '04' AFTER `vat_amount`,
    ADD COLUMN IF NOT EXISTS `dpp_nilai_lain` DECIMAL(15,2)
        GENERATED ALWAYS AS (ROUND(`net_amount` * 11 / 12, 2)) VIRTUAL AFTER `tax_transaction_code`,
    ADD COLUMN IF NOT EXISTS `faktur_pajak_no`   VARCHAR(30) NULL AFTER `dpp_nilai_lain`,
    ADD COLUMN IF NOT EXISTS `faktur_pajak_date` DATE        NULL AFTER `faktur_pajak_no`;

ALTER TABLE `invoices`
    ADD UNIQUE INDEX IF NOT EXISTS `uq_invoices_faktur` (`faktur_pajak_no`);

ALTER TABLE `vendor_bills`
    ADD COLUMN IF NOT EXISTS `vendor_faktur_no`   VARCHAR(30) NULL AFTER `vat_amount`,
    ADD COLUMN IF NOT EXISTS `vendor_faktur_date` DATE        NULL AFTER `vendor_faktur_no`;

ALTER TABLE `vendor_bills`
    ADD UNIQUE INDEX IF NOT EXISTS `uq_bills_vendor_faktur` (`vendor_id`, `vendor_faktur_no`);

-- ----------------------------------------------------------------------------
-- 4. PAYMENTS (Odoo account.payment): tanggal bayar, metode, akun kas/bank
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `payments` (
    `id`                   VARCHAR(30)   NOT NULL COMMENT 'PAY00001',
    `payment_type`         ENUM('Inbound','Outbound') NOT NULL,
    `partner_id`           VARCHAR(10)   NOT NULL,
    `invoice_id`           VARCHAR(30)   NULL,
    `vendor_bill_id`       VARCHAR(30)   NULL,
    `payment_date`         DATE          NOT NULL,
    `amount`               DECIMAL(15,2) NOT NULL,
    `method`               ENUM('Bank Transfer','Cash','Other') NOT NULL DEFAULT 'Bank Transfer',
    `account_code`         VARCHAR(10)   NOT NULL COMMENT '1010 Bank / 1020 Cash',
    `reference`            VARCHAR(100)  NULL,
    `journal_entry_number` VARCHAR(30)   NULL,
    `idempotency_key`      VARCHAR(100)  NOT NULL,
    `actor_id`             VARCHAR(10)   NULL,
    `created_at`           DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_payments_idem` (`idempotency_key`),
    KEY `idx_pay_partner` (`partner_id`),
    KEY `idx_pay_invoice` (`invoice_id`),
    KEY `idx_pay_bill` (`vendor_bill_id`),
    KEY `idx_pay_date` (`payment_date`),
    CONSTRAINT `chk_pay_amount_pos` CHECK (`amount` > 0),
    CONSTRAINT `fk_pay_partner` FOREIGN KEY (`partner_id`) REFERENCES `contacts` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_pay_invoice` FOREIGN KEY (`invoice_id`) REFERENCES `invoices` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_pay_bill` FOREIGN KEY (`vendor_bill_id`) REFERENCES `vendor_bills` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_pay_account` FOREIGN KEY (`account_code`) REFERENCES `chart_of_accounts` (`code`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_pay_actor` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Sequence PAY (prefix tanpa slash, mengikuti pola SO/PO di next_doc_number)
INSERT IGNORE INTO `document_sequences` (`prefix`, `description`, `next_number`, `pad_length`, `fiscal_year`)
VALUES ('PAY', 'Payment', 1, 5, 2026);

-- ----------------------------------------------------------------------------
-- 5. TRIGGERS + PROCEDURES
-- ----------------------------------------------------------------------------
DELIMITER //

-- 5a. journal_entries: entry_date otomatis saat INSERT
DROP TRIGGER IF EXISTS `trg_journal_entries_bi` //
CREATE TRIGGER `trg_journal_entries_bi`
BEFORE INSERT ON `journal_entries`
FOR EACH ROW
BEGIN
    IF TRIM(COALESCE(NEW.`idempotency_key`, '')) = '' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-21 VIOLATION: idempotency_key is required for every posting.';
    END IF;
    IF NEW.`is_posted` = 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-17 VIOLATION: Create the entry as draft (is_posted = 0), add lines, then post it.';
    END IF;
    IF NEW.`entry_date` IS NULL THEN
        SET NEW.`entry_date` = CURDATE();
    END IF;
END //

-- 5b. journal_entries: balanced + immutable (SR-17) + lock date (ACC-02)
DROP TRIGGER IF EXISTS `trg_journal_entries_bu` //
CREATE TRIGGER `trg_journal_entries_bu`
BEFORE UPDATE ON `journal_entries`
FOR EACH ROW
BEGIN
    DECLARE v_lines  INT           DEFAULT 0;
    DECLARE v_debit  DECIMAL(17,2) DEFAULT 0;
    DECLARE v_credit DECIMAL(17,2) DEFAULT 0;
    DECLARE v_lock   DATE          DEFAULT NULL;

    IF OLD.`is_posted` = 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-17 VIOLATION: A posted journal entry is immutable. Post a reversing entry.';
    END IF;

    IF NEW.`is_posted` = 1 THEN
        SELECT COUNT(*), COALESCE(SUM(`debit`), 0), COALESCE(SUM(`credit`), 0)
          INTO v_lines, v_debit, v_credit
          FROM `journal_lines`
         WHERE `entry_id` = OLD.`id`;

        IF v_lines < 2 THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'SR-17 VIOLATION: A journal entry needs at least two lines before posting.';
        END IF;
        IF v_debit <> v_credit THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'SR-17 VIOLATION: Journal entry is unbalanced (total debit <> total credit).';
        END IF;
        IF NEW.`entry_date` IS NULL THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'ACC-01 VIOLATION: entry_date (accounting date) is required before posting.';
        END IF;

        SELECT `setting_date` INTO v_lock
          FROM `accounting_settings`
         WHERE `setting_key` = 'lock_date';

        IF v_lock IS NOT NULL AND NEW.`entry_date` <= v_lock THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'ACC-02 VIOLATION: Accounting date is on or before the lock date; the period is closed.';
        END IF;

        IF NEW.`posted_at` IS NULL THEN
            SET NEW.`posted_at` = NOW();
        END IF;
    END IF;
END //

-- 5c. payments: tepat satu dokumen sumber (trigger, bukan CHECK, supaya
--     kompatibel dengan aturan MySQL 8 untuk kolom yang punya FK action) + immutable (SR-16)
DROP TRIGGER IF EXISTS `trg_payments_bi` //
CREATE TRIGGER `trg_payments_bi`
BEFORE INSERT ON `payments`
FOR EACH ROW
BEGIN
    IF NOT (
        (NEW.`payment_type` = 'Inbound'  AND NEW.`invoice_id` IS NOT NULL AND NEW.`vendor_bill_id` IS NULL) OR
        (NEW.`payment_type` = 'Outbound' AND NEW.`vendor_bill_id` IS NOT NULL AND NEW.`invoice_id` IS NULL)
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'A payment must reference exactly one document matching its type (Inbound = invoice, Outbound = vendor bill).';
    END IF;
END //

DROP TRIGGER IF EXISTS `trg_payments_bu` //
CREATE TRIGGER `trg_payments_bu`
BEFORE UPDATE ON `payments`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'SR-16 VIOLATION: A payment record is immutable.';
END //

DROP TRIGGER IF EXISTS `trg_payments_bd` //
CREATE TRIGGER `trg_payments_bd`
BEFORE DELETE ON `payments`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'SR-16 VIOLATION: A payment record cannot be deleted.';
END //

-- 5d. Customer payment v2: Dr 1010 Bank / 1020 Cash, Cr 1100 AR
DROP PROCEDURE IF EXISTS `sp_register_payment_v2` //
CREATE PROCEDURE `sp_register_payment_v2`(
    IN  p_invoice_id   VARCHAR(30),
    IN  p_amount       DECIMAL(15,2),
    IN  p_payment_date DATE,
    IN  p_method       VARCHAR(20),
    IN  p_reference    VARCHAR(100),
    IN  p_actor_id     VARCHAR(10),
    OUT p_payment_id   VARCHAR(30)
)
SQL SECURITY INVOKER
BEGIN
    DECLARE v_gross     DECIMAL(15,2) DEFAULT NULL;
    DECLARE v_paid      DECIMAL(15,2);
    DECLARE v_status    VARCHAR(30);
    DECLARE v_customer  VARCHAR(10);
    DECLARE v_inv_date  DATE;
    DECLARE v_new_paid  DECIMAL(15,2);
    DECLARE v_date      DATE;
    DECLARE v_method    VARCHAR(20);
    DECLARE v_account   VARCHAR(10);
    DECLARE v_idem_key  VARCHAR(100);
    DECLARE v_je_id     BIGINT;
    DECLARE v_je_number VARCHAR(30);

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        SET p_payment_id = NULL;
        RESIGNAL;
    END;

    SET p_payment_id = NULL;
    SET v_date   = COALESCE(p_payment_date, CURDATE());
    SET v_method = IF(p_method IS NULL OR TRIM(p_method) = '', 'Bank Transfer', TRIM(p_method));

    IF v_method NOT IN ('Bank Transfer', 'Cash', 'Other') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Payment method must be Bank Transfer, Cash or Other.';
    END IF;
    IF v_date > CURDATE() THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Payment date cannot be in the future.';
    END IF;
    SET v_account = IF(v_method = 'Cash', '1020', '1010');

    START TRANSACTION;

    SELECT `gross_amount`, `amount_paid`, `status`, `customer_id`,
           DATE(COALESCE(`posted_at`, `created_at`))
      INTO v_gross, v_paid, v_status, v_customer, v_inv_date
      FROM `invoices`
     WHERE `id` = p_invoice_id
       FOR UPDATE;

    IF v_gross IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invoice not found.';
    END IF;
    IF v_status NOT IN ('Posted', 'Partial') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invoice is not open for payment (already paid, draft or cancelled).';
    END IF;
    IF p_amount IS NULL OR p_amount <= 0 OR p_amount > (v_gross - v_paid) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Payment must be above 0 and not exceed the remaining balance.';
    END IF;
    IF v_date < v_inv_date THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Payment date cannot be earlier than the invoice date.';
    END IF;

    SET v_new_paid = v_paid + p_amount;

    UPDATE `invoices`
       SET `amount_paid` = v_new_paid,
           `status`      = IF(v_new_paid >= v_gross, 'Paid', 'Partial'),
           `actor_id`    = COALESCE(p_actor_id, `actor_id`)
     WHERE `id` = p_invoice_id;

    SET p_payment_id = next_doc_number('PAY');
    SET v_idem_key   = CONCAT(p_invoice_id, ':PAY:', v_new_paid);
    SET v_je_number  = next_doc_number('JE');

    INSERT INTO `journal_entries`
        (`entry_number`, `source`, `source_document`, `entry_date`, `description`,
         `idempotency_key`, `is_posted`, `actor_id`)
    VALUES
        (v_je_number, 'Payment', p_invoice_id, v_date,
         CONCAT('Payment ', p_payment_id, ' received for ', p_invoice_id, ': ', p_amount),
         v_idem_key, 0, p_actor_id);
    SET v_je_id = LAST_INSERT_ID();

    INSERT INTO `payments`
        (`id`, `payment_type`, `partner_id`, `invoice_id`, `payment_date`, `amount`,
         `method`, `account_code`, `reference`, `journal_entry_number`, `idempotency_key`, `actor_id`)
    VALUES
        (p_payment_id, 'Inbound', v_customer, p_invoice_id, v_date, p_amount,
         v_method, v_account, NULLIF(TRIM(p_reference), ''), v_je_number, v_idem_key, p_actor_id);

    INSERT INTO `journal_lines` (`entry_id`, `account_code`, `debit`, `credit`, `label`) VALUES
        (v_je_id, v_account, p_amount, 0.00, CONCAT(v_method, ' receipt')),
        (v_je_id, '1100',    0.00, p_amount, 'AR reduction');

    UPDATE `journal_entries` SET `is_posted` = 1 WHERE `id` = v_je_id;

    COMMIT;
    SELECT p_payment_id AS `payment_id`, p_invoice_id AS `invoice_id`,
           p_amount AS `payment_accepted`, (v_gross - v_new_paid) AS `remaining_balance`;
END //

-- 5e. Vendor payment v2: Dr 2010 AP, Cr 1010 Bank / 1020 Cash
DROP PROCEDURE IF EXISTS `sp_register_vendor_payment_v2` //
CREATE PROCEDURE `sp_register_vendor_payment_v2`(
    IN  p_bill_id      VARCHAR(30),
    IN  p_amount       DECIMAL(15,2),
    IN  p_payment_date DATE,
    IN  p_method       VARCHAR(20),
    IN  p_reference    VARCHAR(100),
    IN  p_actor_id     VARCHAR(10),
    OUT p_payment_id   VARCHAR(30)
)
SQL SECURITY INVOKER
BEGIN
    DECLARE v_gross     DECIMAL(15,2) DEFAULT NULL;
    DECLARE v_paid      DECIMAL(15,2);
    DECLARE v_status    VARCHAR(30);
    DECLARE v_vendor    VARCHAR(10);
    DECLARE v_bill_date DATE;
    DECLARE v_new_paid  DECIMAL(15,2);
    DECLARE v_date      DATE;
    DECLARE v_method    VARCHAR(20);
    DECLARE v_account   VARCHAR(10);
    DECLARE v_idem_key  VARCHAR(100);
    DECLARE v_je_id     BIGINT;
    DECLARE v_je_number VARCHAR(30);

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        SET p_payment_id = NULL;
        RESIGNAL;
    END;

    SET p_payment_id = NULL;
    SET v_date   = COALESCE(p_payment_date, CURDATE());
    SET v_method = IF(p_method IS NULL OR TRIM(p_method) = '', 'Bank Transfer', TRIM(p_method));

    IF v_method NOT IN ('Bank Transfer', 'Cash', 'Other') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Payment method must be Bank Transfer, Cash or Other.';
    END IF;
    IF v_date > CURDATE() THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Payment date cannot be in the future.';
    END IF;
    SET v_account = IF(v_method = 'Cash', '1020', '1010');

    START TRANSACTION;

    SELECT `gross_amount`, `amount_paid`, `status`, `vendor_id`,
           DATE(COALESCE(`posted_at`, `created_at`))
      INTO v_gross, v_paid, v_status, v_vendor, v_bill_date
      FROM `vendor_bills`
     WHERE `id` = p_bill_id
       FOR UPDATE;

    IF v_gross IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Vendor bill not found.';
    END IF;
    IF v_status NOT IN ('Posted', 'Partial') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Vendor bill is not open for payment (already paid, draft or cancelled).';
    END IF;
    IF p_amount IS NULL OR p_amount <= 0 OR p_amount > (v_gross - v_paid) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Payment must be above 0 and not exceed the remaining balance.';
    END IF;
    IF v_date < v_bill_date THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Payment date cannot be earlier than the vendor bill date.';
    END IF;

    SET v_new_paid = v_paid + p_amount;

    UPDATE `vendor_bills`
       SET `amount_paid` = v_new_paid,
           `status`      = IF(v_new_paid >= v_gross, 'Paid', 'Partial'),
           `actor_id`    = COALESCE(p_actor_id, `actor_id`)
     WHERE `id` = p_bill_id;

    SET p_payment_id = next_doc_number('PAY');
    SET v_idem_key   = CONCAT(p_bill_id, ':PAY:', v_new_paid);
    SET v_je_number  = next_doc_number('JE');

    INSERT INTO `journal_entries`
        (`entry_number`, `source`, `source_document`, `entry_date`, `description`,
         `idempotency_key`, `is_posted`, `actor_id`)
    VALUES
        (v_je_number, 'Payment', p_bill_id, v_date,
         CONCAT('Payment ', p_payment_id, ' made for ', p_bill_id, ': ', p_amount),
         v_idem_key, 0, p_actor_id);
    SET v_je_id = LAST_INSERT_ID();

    INSERT INTO `payments`
        (`id`, `payment_type`, `partner_id`, `vendor_bill_id`, `payment_date`, `amount`,
         `method`, `account_code`, `reference`, `journal_entry_number`, `idempotency_key`, `actor_id`)
    VALUES
        (p_payment_id, 'Outbound', v_vendor, p_bill_id, v_date, p_amount,
         v_method, v_account, NULLIF(TRIM(p_reference), ''), v_je_number, v_idem_key, p_actor_id);

    INSERT INTO `journal_lines` (`entry_id`, `account_code`, `debit`, `credit`, `label`) VALUES
        (v_je_id, '2010',    p_amount, 0.00, 'Accounts Payable reduction'),
        (v_je_id, v_account, 0.00, p_amount, CONCAT(v_method, ' payment'));

    UPDATE `journal_entries` SET `is_posted` = 1 WHERE `id` = v_je_id;

    COMMIT;
    SELECT p_payment_id AS `payment_id`, p_bill_id AS `vendor_bill_id`,
           p_amount AS `payment_made`, (v_gross - v_new_paid) AS `remaining_balance`;
END //

-- 5f. Sales return per baris SO (sp_validate_return lama membaca kolom
--     sales_orders.sku/unit_price yang NULL pada SO multi-line).
--     Dr 4010 Revenue, Dr 2030 VAT Output, Cr 1100 AR (credit note);
--     Dr 1130 Stock, Cr 5010 COGS (restock pada standard cost).
DROP PROCEDURE IF EXISTS `sp_validate_return_line` //
CREATE PROCEDURE `sp_validate_return_line`(
    IN  p_invoice_id  VARCHAR(30),
    IN  p_line_id     BIGINT,
    IN  p_qty_return  DECIMAL(10,2),
    IN  p_restock_qty DECIMAL(10,2),   -- NULL = restock semua yang diretur
    IN  p_actor_id    VARCHAR(10),
    OUT p_cn_id       VARCHAR(30)
)
SQL SECURITY INVOKER
BEGIN
    DECLARE v_so_id         VARCHAR(20)   DEFAULT NULL;
    DECLARE v_customer_id   VARCHAR(10);
    DECLARE v_inv_status    VARCHAR(30);
    DECLARE v_inv_qty       DECIMAL(10,2);
    DECLARE v_inv_net       DECIMAL(15,2);
    DECLARE v_inv_vat       DECIMAL(15,2);
    DECLARE v_wh            VARCHAR(20);
    DECLARE v_sku           VARCHAR(30)   DEFAULT NULL;
    DECLARE v_delivered     DECIMAL(10,2);
    DECLARE v_returned      DECIMAL(10,2);
    DECLARE v_unit_price    DECIMAL(15,2);
    DECLARE v_discount      DECIMAL(5,2);
    DECLARE v_cn_qty_total  DECIMAL(10,2) DEFAULT 0;
    DECLARE v_restock       DECIMAL(10,2);
    DECLARE v_std_cost      DECIMAL(15,2) DEFAULT 0;
    DECLARE v_tax_rate      DECIMAL(7,4)  DEFAULT 0;
    DECLARE v_net           DECIMAL(15,2);
    DECLARE v_vat           DECIMAL(15,2);
    DECLARE v_gross         DECIMAL(15,2);
    DECLARE v_restock_value DECIMAL(15,2);
    DECLARE v_idem_key      VARCHAR(100);
    DECLARE v_je_id         BIGINT;
    DECLARE v_je_number     VARCHAR(30);

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        SET p_cn_id = NULL;
        RESIGNAL;
    END;

    SET p_cn_id = NULL;
    START TRANSACTION;

    SELECT `so_id`, `customer_id`, `status`, `qty_invoiced`, `net_amount`, `vat_amount`
      INTO v_so_id, v_customer_id, v_inv_status, v_inv_qty, v_inv_net, v_inv_vat
      FROM `invoices`
     WHERE `id` = p_invoice_id
       FOR UPDATE;

    IF v_so_id IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invoice not found.';
    END IF;
    IF v_inv_status IN ('Draft', 'Cancelled') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cannot credit a draft or cancelled invoice.';
    END IF;

    SELECT `warehouse_code` INTO v_wh FROM `sales_orders` WHERE `id` = v_so_id;

    SELECT `sku`, `qty_delivered`, `qty_returned`, `unit_price`, `discount_pct`
      INTO v_sku, v_delivered, v_returned, v_unit_price, v_discount
      FROM `sales_order_lines`
     WHERE `id` = p_line_id AND `so_id` = v_so_id
       FOR UPDATE;

    IF v_sku IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Sales order line not found for this invoice.';
    END IF;

    IF p_qty_return IS NULL OR p_qty_return <= 0 OR p_qty_return > (v_delivered - v_returned) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'SR-13 VIOLATION: Return quantity exceeds delivered quantity not yet returned.';
    END IF;

    SELECT COALESCE(SUM(`qty_returned`), 0)
      INTO v_cn_qty_total
      FROM `credit_notes`
     WHERE `invoice_id` = p_invoice_id AND `status` = 'Return Validated';

    IF p_qty_return > (v_inv_qty - v_cn_qty_total) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'SR-13 VIOLATION: Return quantity exceeds invoiced quantity not yet credited.';
    END IF;

    SET v_restock = COALESCE(p_restock_qty, p_qty_return);
    IF v_restock < 0 OR v_restock > p_qty_return THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Restock quantity must be between 0 and the returned quantity.';
    END IF;

    -- Tarif efektif diambil dari invoice asal (hindari ketergantungan pada kolom legacy)
    IF v_inv_net > 0 THEN
        SET v_tax_rate = ROUND(v_inv_vat / v_inv_net, 4);
    END IF;

    SET v_net   = ROUND(p_qty_return * v_unit_price * (1 - v_discount / 100), 2);
    SET v_vat   = ROUND(v_net * v_tax_rate, 2);
    SET v_gross = v_net + v_vat;

    SELECT `standard_cost` INTO v_std_cost FROM `products` WHERE `sku` = v_sku;
    SET v_restock_value = ROUND(v_restock * v_std_cost, 2);

    SET p_cn_id    = next_doc_number('CN');
    SET v_idem_key = CONCAT(v_so_id, ':RETURN:', p_cn_id);

    INSERT INTO `credit_notes`
        (`id`, `invoice_id`, `so_id`, `customer_id`, `qty_returned`, `net_amount`,
         `vat_amount`, `gross_amount`, `restock_qty`, `standard_cost_restored`,
         `status`, `idempotency_key`, `actor_id`, `validated_at`)
    VALUES
        (p_cn_id, p_invoice_id, v_so_id, v_customer_id, p_qty_return, v_net,
         v_vat, v_gross, v_restock, v_restock_value,
         'Return Validated', v_idem_key, p_actor_id, NOW());

    UPDATE `sales_order_lines`
       SET `qty_returned` = `qty_returned` + p_qty_return
     WHERE `id` = p_line_id;

    IF v_restock > 0 THEN
        INSERT INTO `inventory_stock` (`sku`, `warehouse_code`, `on_hand`, `reserved`)
        VALUES (v_sku, v_wh, v_restock, 0)
        ON DUPLICATE KEY UPDATE `on_hand` = `on_hand` + v_restock;

        INSERT INTO `stock_moves`
            (`move_type`, `sku`, `warehouse_code`, `quantity`, `unit_cost`,
             `source_document`, `idempotency_key`, `description`, `actor_id`)
        VALUES
            ('Return Inbound', v_sku, v_wh, v_restock, v_std_cost,
             p_cn_id, CONCAT(v_idem_key, ':RESTOCK'),
             CONCAT('Restocked ', v_restock, ' of ', v_sku, ' from ', p_cn_id), p_actor_id);

        IF v_restock_value > 0 THEN
            SET v_je_number = next_doc_number('JE');
            INSERT INTO `journal_entries`
                (`entry_number`, `source`, `source_document`, `description`,
                 `idempotency_key`, `is_posted`, `actor_id`)
            VALUES
                (v_je_number, 'Return', p_cn_id,
                 CONCAT('Inventory restored from return ', p_cn_id),
                 CONCAT(v_idem_key, ':RESTOCK:JE'), 0, p_actor_id);
            SET v_je_id = LAST_INSERT_ID();

            INSERT INTO `journal_lines` (`entry_id`, `account_code`, `debit`, `credit`, `label`) VALUES
                (v_je_id, '1130', v_restock_value, 0.00, 'Inventory restored at standard cost'),
                (v_je_id, '5010', 0.00, v_restock_value, 'COGS reversal (restock)');

            UPDATE `journal_entries` SET `is_posted` = 1 WHERE `id` = v_je_id;
        END IF;
    END IF;

    IF v_gross > 0 THEN
        SET v_je_number = next_doc_number('JE');
        INSERT INTO `journal_entries`
            (`entry_number`, `source`, `source_document`, `description`,
             `idempotency_key`, `is_posted`, `actor_id`)
        VALUES
            (v_je_number, 'Return', p_cn_id,
             CONCAT('Credit note ', p_cn_id, ' for returned goods'),
             CONCAT(v_idem_key, ':JE'), 0, p_actor_id);
        SET v_je_id = LAST_INSERT_ID();

        IF v_net > 0 THEN
            INSERT INTO `journal_lines` (`entry_id`, `account_code`, `debit`, `credit`, `label`) VALUES
                (v_je_id, '4010', v_net, 0.00, 'Revenue reversal (return)');
        END IF;
        IF v_vat > 0 THEN
            INSERT INTO `journal_lines` (`entry_id`, `account_code`, `debit`, `credit`, `label`) VALUES
                (v_je_id, '2030', v_vat, 0.00, 'VAT Output reversal (return)');
        END IF;
        INSERT INTO `journal_lines` (`entry_id`, `account_code`, `debit`, `credit`, `label`) VALUES
            (v_je_id, '1100', 0.00, v_gross, 'AR reduction (credit note)');

        UPDATE `journal_entries` SET `is_posted` = 1 WHERE `id` = v_je_id;
    END IF;

    COMMIT;
    SELECT p_cn_id AS `credit_note_id`, v_gross AS `ar_reduced`, v_restock_value AS `inventory_restored`;
END //

DELIMITER ;

SET SQL_MODE = @OLD_SQL_MODE;