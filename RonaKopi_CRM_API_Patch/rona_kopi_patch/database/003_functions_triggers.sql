USE `db_erp_rona`;

-- ============================================================================
-- PT RONA KOPI RIAU - ERP DATABASE (MariaDB 10.4+ / phpMyAdmin)
-- File    : 003_functions_triggers.sql
-- Purpose : Stored functions, integrity triggers, business stored procedures
--           and analytic views.
-- Requires: 001 and 002 already executed (all tables referenced below exist).
-- Rules   : SR-04 / SR-09 stock integrity, SR-07 discount cap, SR-08 credit
--           exposure, SR-10 QC receipt, SR-11 BOM consumption, SR-12 idempotent
--           production, SR-13 returns, SR-15 internal transfer, SR-16 / SR-21
--           audit + idempotency, SR-17 double-entry and dashboard accuracy.
--           SR-21: blank idempotency_key is rejected on every posting table.
-- Notes   : * Uses DELIMITER // ... DELIMITER ; (works in the phpMyAdmin SQL
--             tab and Import tab).
--           * Procedures are transactional: they START TRANSACTION, and on any
--             error ROLLBACK and re-raise the original message. Calling a
--             procedure therefore commits any transaction already open in the
--             same session.
--           * If you import on a server with binary logging enabled and a
--             non-SUPER account you may get error #1418 / #1419 when creating
--             functions; ask the host to enable log_bin_trust_function_creators
--             or run:  SET GLOBAL log_bin_trust_function_creators = 1;
--           * Application convention: run  SET @app_user_id = 'U002';  at the
--             start of a session so ticket audit rows record the real actor.
-- ============================================================================

-- Routines inherit the collation of the database at creation time. Make sure
-- it is utf8mb4_unicode_ci, then re-select the database so the session picks
-- the new default up (avoids error #1267, illegal mix of collations).
ALTER DATABASE `db_erp_rona` CHARACTER SET = utf8mb4 COLLATE = utf8mb4_unicode_ci;
USE `db_erp_rona`;

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET @OLD_SQL_MODE = @@SQL_MODE;
SET SQL_MODE = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION';

-- ============================================================================
-- SECTION 1. STORED FUNCTIONS
-- ============================================================================
DELIMITER //

-- ----------------------------------------------------------------------------
-- F1: next_doc_number - atomic document number generator (SR-16 / SR-21)
--     SO00008 | PO00008 | MO00001 | TRF00001 | TKT00001 (prefix + padded no.)
--     INV/2026/0001 | BILL/2026/0001 | CN/2026/0001 | JE/2026/000001 | MJE/...
--     The row is locked (FOR UPDATE) until the caller transaction ends, so two
--     sessions can never receive the same number.
-- ----------------------------------------------------------------------------
DROP FUNCTION IF EXISTS `next_doc_number` //
CREATE FUNCTION `next_doc_number`(p_prefix VARCHAR(10))
RETURNS VARCHAR(50)
NOT DETERMINISTIC
MODIFIES SQL DATA
SQL SECURITY INVOKER
BEGIN
    DECLARE v_number INT DEFAULT NULL;
    DECLARE v_pad    INT DEFAULT 5;
    DECLARE v_year   INT DEFAULT 0;

    SELECT `next_number`, `pad_length`, `fiscal_year`
      INTO v_number, v_pad, v_year
      FROM `document_sequences`
     WHERE `prefix` = p_prefix
       FOR UPDATE;

    IF v_number IS NULL THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Sequence prefix not found in document_sequences.';
    END IF;

    UPDATE `document_sequences`
       SET `next_number` = `next_number` + 1
     WHERE `prefix` = p_prefix;

    IF p_prefix IN ('INV', 'BILL', 'MJE', 'CN', 'JE') THEN
        RETURN CONCAT(p_prefix, '/', v_year, '/', LPAD(v_number, v_pad, '0'));
    END IF;

    RETURN CONCAT(p_prefix, LPAD(v_number, v_pad, '0'));
END //

-- ----------------------------------------------------------------------------
-- F2: fn_tax_rate - active tax rate by code (e.g. PPN-OUT = 0.1100)
-- ----------------------------------------------------------------------------
DROP FUNCTION IF EXISTS `fn_tax_rate` //
CREATE FUNCTION `fn_tax_rate`(p_code VARCHAR(20))
RETURNS DECIMAL(5,4)
NOT DETERMINISTIC
READS SQL DATA
SQL SECURITY INVOKER
BEGIN
    DECLARE v_rate DECIMAL(5,4) DEFAULT NULL;

    SELECT `rate` INTO v_rate
      FROM `tax_rates`
     WHERE `code` = p_code AND `is_active` = 1;

    IF v_rate IS NULL THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Active tax rate code not found in tax_rates.';
    END IF;

    RETURN v_rate;
END //

-- ----------------------------------------------------------------------------
-- F3: fn_available_qty - Available = On Hand - Reserved (SR-04 / SR-09)
-- ----------------------------------------------------------------------------
DROP FUNCTION IF EXISTS `fn_available_qty` //
CREATE FUNCTION `fn_available_qty`(p_sku VARCHAR(30), p_warehouse VARCHAR(20))
RETURNS DECIMAL(15,4)
NOT DETERMINISTIC
READS SQL DATA
SQL SECURITY INVOKER
BEGIN
    DECLARE v_available DECIMAL(15,4) DEFAULT 0;

    SELECT `on_hand` - `reserved` INTO v_available
      FROM `inventory_stock`
     WHERE `sku` = p_sku AND `warehouse_code` = p_warehouse;

    RETURN COALESCE(v_available, 0);
END //

-- ----------------------------------------------------------------------------
-- F4: fn_customer_exposure - open invoices + not-yet-delivered order value (SR-08)
-- ----------------------------------------------------------------------------
DROP FUNCTION IF EXISTS `fn_customer_exposure` //
CREATE FUNCTION `fn_customer_exposure`(p_customer_id VARCHAR(10))
RETURNS DECIMAL(15,2)
NOT DETERMINISTIC
READS SQL DATA
SQL SECURITY INVOKER
BEGIN
    DECLARE v_unpaid_ar   DECIMAL(15,2) DEFAULT 0;
    DECLARE v_open_orders DECIMAL(15,2) DEFAULT 0;

    SELECT COALESCE(SUM(`gross_amount` - `amount_paid`), 0)
      INTO v_unpaid_ar
      FROM `invoices`
     WHERE `customer_id` = p_customer_id
       AND `status` IN ('Posted', 'Partial');

    SELECT COALESCE(SUM((`qty_ordered` - `qty_delivered`) * `unit_price`
                        * (1 - `discount_pct` / 100) * (1 + `tax_rate`)), 0)
      INTO v_open_orders
      FROM `sales_orders`
     WHERE `customer_id` = p_customer_id
       AND `status` IN ('Confirmed', 'Sales Order', 'Partially Delivered');

    RETURN ROUND(v_unpaid_ar + v_open_orders, 2);
END //

DELIMITER ;

-- ============================================================================
-- SECTION 2. TRIGGERS - integrity enforcement inside the database engine
-- ============================================================================
DELIMITER //

-- ----------------------------------------------------------------------------
-- SR-04 / SR-09: inventory_stock - On Hand and Reserved can never go negative
--                and Reserved can never exceed On Hand (Available >= 0)
-- ----------------------------------------------------------------------------
DROP TRIGGER IF EXISTS `trg_inventory_stock_bi` //
CREATE TRIGGER `trg_inventory_stock_bi`
BEFORE INSERT ON `inventory_stock`
FOR EACH ROW
BEGIN
    IF NEW.`on_hand` < 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-04 VIOLATION: Physical On Hand stock cannot be negative.';
    END IF;
    IF NEW.`reserved` < 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-04 VIOLATION: Reserved stock cannot be negative.';
    END IF;
    IF NEW.`reserved` > NEW.`on_hand` THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-09 VIOLATION: Reserved stock cannot exceed On Hand (Available would be negative).';
    END IF;
END //

DROP TRIGGER IF EXISTS `trg_inventory_stock_bu` //
CREATE TRIGGER `trg_inventory_stock_bu`
BEFORE UPDATE ON `inventory_stock`
FOR EACH ROW
BEGIN
    IF NEW.`on_hand` < 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-04 VIOLATION: Physical On Hand stock cannot be negative.';
    END IF;
    IF NEW.`reserved` < 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-04 VIOLATION: Reserved stock cannot be negative.';
    END IF;
    IF NEW.`reserved` > NEW.`on_hand` THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-09 VIOLATION: Reserved stock cannot exceed On Hand (Available would be negative).';
    END IF;
END //

-- ----------------------------------------------------------------------------
-- SR-16: stock_moves is an immutable ledger (no UPDATE / DELETE)
-- ----------------------------------------------------------------------------
DROP TRIGGER IF EXISTS `trg_stock_moves_bu` //
CREATE TRIGGER `trg_stock_moves_bu`
BEFORE UPDATE ON `stock_moves`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'SR-16 VIOLATION: stock_moves is an immutable ledger. Post a reversing move instead.';
END //

DROP TRIGGER IF EXISTS `trg_stock_moves_bd` //
CREATE TRIGGER `trg_stock_moves_bd`
BEFORE DELETE ON `stock_moves`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'SR-16 VIOLATION: stock_moves is an immutable ledger. Rows cannot be deleted.';
END //

-- ----------------------------------------------------------------------------
-- SR-21: every posting document must carry a non-blank idempotency_key
--        (UNIQUE keys in 002 then make a repeated post impossible).
--        journal_entries and internal_transfers have the same check in their
--        own BEFORE INSERT triggers below.
-- ----------------------------------------------------------------------------
DROP TRIGGER IF EXISTS `trg_stock_moves_bi` //
CREATE TRIGGER `trg_stock_moves_bi`
BEFORE INSERT ON `stock_moves`
FOR EACH ROW
BEGIN
    IF TRIM(COALESCE(NEW.`idempotency_key`, '')) = '' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-21 VIOLATION: idempotency_key is required for every posting.';
    END IF;
END //

DROP TRIGGER IF EXISTS `trg_invoices_bi` //
CREATE TRIGGER `trg_invoices_bi`
BEFORE INSERT ON `invoices`
FOR EACH ROW
BEGIN
    IF TRIM(COALESCE(NEW.`idempotency_key`, '')) = '' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-21 VIOLATION: idempotency_key is required for every posting.';
    END IF;
END //

DROP TRIGGER IF EXISTS `trg_vendor_bills_bi` //
CREATE TRIGGER `trg_vendor_bills_bi`
BEFORE INSERT ON `vendor_bills`
FOR EACH ROW
BEGIN
    IF TRIM(COALESCE(NEW.`idempotency_key`, '')) = '' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-21 VIOLATION: idempotency_key is required for every posting.';
    END IF;
END //

DROP TRIGGER IF EXISTS `trg_credit_notes_bi` //
CREATE TRIGGER `trg_credit_notes_bi`
BEFORE INSERT ON `credit_notes`
FOR EACH ROW
BEGIN
    IF TRIM(COALESCE(NEW.`idempotency_key`, '')) = '' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-21 VIOLATION: idempotency_key is required for every posting.';
    END IF;
END //

-- ----------------------------------------------------------------------------
-- SR-16: sales_orders Header - cancelled orders cannot be re-opened
-- ----------------------------------------------------------------------------
DROP TRIGGER IF EXISTS `trg_sales_orders_bu` //
CREATE TRIGGER `trg_sales_orders_bu`
BEFORE UPDATE ON `sales_orders`
FOR EACH ROW
BEGIN
    IF OLD.`status` = 'Cancelled' AND NEW.`status` <> 'Cancelled' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-16 VIOLATION: A cancelled Sales Order cannot be re-opened.';
    END IF;
END //

-- ----------------------------------------------------------------------------
-- SR-13 & SR-04: sales_order_lines - returned <= delivered <= ordered, never decreasing
-- ----------------------------------------------------------------------------
DROP TRIGGER IF EXISTS `trg_sales_order_lines_bu` //
CREATE TRIGGER `trg_sales_order_lines_bu`
BEFORE UPDATE ON `sales_order_lines`
FOR EACH ROW
BEGIN
    IF NEW.`qty_delivered` > NEW.`qty` THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-04 VIOLATION: Delivered quantity cannot exceed ordered quantity.';
    END IF;
    IF NEW.`qty_returned` > NEW.`qty_delivered` THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-13 VIOLATION: Total returned quantity cannot exceed delivered quantity.';
    END IF;
    IF NEW.`qty_delivered` < OLD.`qty_delivered` OR NEW.`qty_returned` < OLD.`qty_returned` THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-16 VIOLATION: Delivered / returned quantities can only increase.';
    END IF;
END //

-- ----------------------------------------------------------------------------
-- SR-12: manufacturing_orders - production happens exactly once
-- ----------------------------------------------------------------------------
DROP TRIGGER IF EXISTS `trg_mo_bi` //
CREATE TRIGGER `trg_mo_bi`
BEFORE INSERT ON `manufacturing_orders`
FOR EACH ROW
BEGIN
    IF NEW.`is_produced` <> 0 OR NEW.`status` = 'Done' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-12 VIOLATION: A new Manufacturing Order cannot be created as already produced.';
    END IF;
END //

DROP TRIGGER IF EXISTS `trg_mo_bu` //
CREATE TRIGGER `trg_mo_bu`
BEFORE UPDATE ON `manufacturing_orders`
FOR EACH ROW
BEGIN
    -- A produced MO is frozen: nothing that matters may change or be re-executed
    IF OLD.`is_produced` = 1 OR OLD.`status` = 'Done' THEN
        IF NOT (OLD.`finished_sku`        <=> NEW.`finished_sku`)
           OR NOT (OLD.`bom_id`           <=> NEW.`bom_id`)
           OR NOT (OLD.`qty_to_produce`   <=> NEW.`qty_to_produce`)
           OR NOT (OLD.`warehouse_code`   <=> NEW.`warehouse_code`)
           OR NOT (OLD.`component_warehouse` <=> NEW.`component_warehouse`)
           OR NOT (OLD.`status`           <=> NEW.`status`)
           OR NOT (OLD.`is_produced`      <=> NEW.`is_produced`)
           OR NOT (OLD.`total_cost`       <=> NEW.`total_cost`)
           OR NOT (OLD.`completed_at`     <=> NEW.`completed_at`) THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'SR-12 VIOLATION: Completed Manufacturing Order cannot be modified or re-executed.';
        END IF;
    END IF;

    -- is_produced and status Done must move together
    IF (NEW.`status` = 'Done') <> (NEW.`is_produced` = 1) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-12 VIOLATION: status Done and is_produced = 1 must be set together.';
    END IF;

    -- Completing an MO must stamp completion time
    IF NEW.`status` = 'Done' AND OLD.`status` <> 'Done' AND NEW.`completed_at` IS NULL THEN
        SET NEW.`completed_at` = NOW();
    END IF;
END //

DROP TRIGGER IF EXISTS `trg_mo_bd` //
CREATE TRIGGER `trg_mo_bd`
BEFORE DELETE ON `manufacturing_orders`
FOR EACH ROW
BEGIN
    IF OLD.`is_produced` = 1 OR OLD.`status` = 'Done' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-12 VIOLATION: A produced Manufacturing Order cannot be deleted.';
    END IF;
END //

-- ----------------------------------------------------------------------------
-- SR-17: journal_entries / journal_lines - balanced, then immutable
--        Flow: INSERT entry (is_posted = 0) -> INSERT lines -> UPDATE is_posted = 1
-- ----------------------------------------------------------------------------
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
END //

DROP TRIGGER IF EXISTS `trg_journal_entries_bu` //
CREATE TRIGGER `trg_journal_entries_bu`
BEFORE UPDATE ON `journal_entries`
FOR EACH ROW
BEGIN
    DECLARE v_lines  INT           DEFAULT 0;
    DECLARE v_debit  DECIMAL(17,2) DEFAULT 0;
    DECLARE v_credit DECIMAL(17,2) DEFAULT 0;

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
        IF NEW.`posted_at` IS NULL THEN
            SET NEW.`posted_at` = NOW();
        END IF;
    END IF;
END //

DROP TRIGGER IF EXISTS `trg_journal_entries_bd` //
CREATE TRIGGER `trg_journal_entries_bd`
BEFORE DELETE ON `journal_entries`
FOR EACH ROW
BEGIN
    IF OLD.`is_posted` = 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-17 VIOLATION: A posted journal entry cannot be deleted.';
    END IF;
END //

DROP TRIGGER IF EXISTS `trg_journal_lines_bi` //
CREATE TRIGGER `trg_journal_lines_bi`
BEFORE INSERT ON `journal_lines`
FOR EACH ROW
BEGIN
    DECLARE v_posted TINYINT(1) DEFAULT 0;
    SELECT `is_posted` INTO v_posted FROM `journal_entries` WHERE `id` = NEW.`entry_id`;
    IF v_posted = 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-17 VIOLATION: Lines cannot be added to a posted journal entry.';
    END IF;
END //

DROP TRIGGER IF EXISTS `trg_journal_lines_bu` //
CREATE TRIGGER `trg_journal_lines_bu`
BEFORE UPDATE ON `journal_lines`
FOR EACH ROW
BEGIN
    DECLARE v_posted TINYINT(1) DEFAULT 0;
    SELECT `is_posted` INTO v_posted FROM `journal_entries` WHERE `id` = OLD.`entry_id`;
    IF v_posted = 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-17 VIOLATION: Lines of a posted journal entry cannot be changed.';
    END IF;
END //

DROP TRIGGER IF EXISTS `trg_journal_lines_bd` //
CREATE TRIGGER `trg_journal_lines_bd`
BEFORE DELETE ON `journal_lines`
FOR EACH ROW
BEGIN
    DECLARE v_posted TINYINT(1) DEFAULT 0;
    SELECT `is_posted` INTO v_posted FROM `journal_entries` WHERE `id` = OLD.`entry_id`;
    IF v_posted = 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-17 VIOLATION: Lines of a posted journal entry cannot be deleted.';
    END IF;
END //

-- ----------------------------------------------------------------------------
-- SR-16: posted invoices / vendor bills keep their amounts (use a credit note)
-- ----------------------------------------------------------------------------
DROP TRIGGER IF EXISTS `trg_invoices_bu` //
CREATE TRIGGER `trg_invoices_bu`
BEFORE UPDATE ON `invoices`
FOR EACH ROW
BEGIN
    IF OLD.`status` <> 'Draft' AND (
           NOT (OLD.`so_id`        <=> NEW.`so_id`)
        OR NOT (OLD.`customer_id`  <=> NEW.`customer_id`)
        OR NOT (OLD.`qty_invoiced` <=> NEW.`qty_invoiced`)
        OR NOT (OLD.`net_amount`   <=> NEW.`net_amount`)
        OR NOT (OLD.`vat_amount`   <=> NEW.`vat_amount`)
        OR NOT (OLD.`gross_amount` <=> NEW.`gross_amount`)) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-16 VIOLATION: Posted invoice amounts are immutable. Issue a credit note instead.';
    END IF;
END //

DROP TRIGGER IF EXISTS `trg_vendor_bills_bu` //
CREATE TRIGGER `trg_vendor_bills_bu`
BEFORE UPDATE ON `vendor_bills`
FOR EACH ROW
BEGIN
    IF OLD.`status` <> 'Draft' AND (
           NOT (OLD.`po_id`        <=> NEW.`po_id`)
        OR NOT (OLD.`vendor_id`    <=> NEW.`vendor_id`)
        OR NOT (OLD.`net_amount`   <=> NEW.`net_amount`)
        OR NOT (OLD.`vat_amount`   <=> NEW.`vat_amount`)
        OR NOT (OLD.`gross_amount` <=> NEW.`gross_amount`)) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-16 VIOLATION: Posted vendor bill amounts are immutable.';
    END IF;
END //

-- ----------------------------------------------------------------------------
-- SR-15: internal transfer must use two different warehouses (belt and braces)
-- ----------------------------------------------------------------------------
DROP TRIGGER IF EXISTS `trg_internal_transfers_bi` //
CREATE TRIGGER `trg_internal_transfers_bi`
BEFORE INSERT ON `internal_transfers`
FOR EACH ROW
BEGIN
    IF TRIM(COALESCE(NEW.`idempotency_key`, '')) = '' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-21 VIOLATION: idempotency_key is required for every posting.';
    END IF;
    IF NEW.`from_warehouse` = NEW.`to_warehouse` THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-15 VIOLATION: Source and destination warehouse must differ.';
    END IF;
END //

-- ----------------------------------------------------------------------------
-- SR-16: AFTER UPDATE audit trail on the main transactional documents.
--        A row is written only when a tracked field (status, quantities,
--        payment or cost) really changed, so no-op updates add no noise.
-- ----------------------------------------------------------------------------
DROP TRIGGER IF EXISTS `trg_sales_orders_au_audit` //
CREATE TRIGGER `trg_sales_orders_au_audit`
AFTER UPDATE ON `sales_orders`
FOR EACH ROW
BEGIN
    IF NOT (OLD.`status` <=> NEW.`status`)
       OR NOT (OLD.`qty_delivered` <=> NEW.`qty_delivered`)
       OR NOT (OLD.`qty_returned` <=> NEW.`qty_returned`) THEN
        INSERT INTO `audit_trail`
            (`table_name`, `record_id`, `action`, `old_state`, `new_state`,
             `changed_fields`, `actor_id`, `source_document`)
        VALUES
            ('sales_orders', NEW.`id`, 'UPDATE',
             JSON_OBJECT('status', OLD.`status`, 'qty_delivered', OLD.`qty_delivered`, 'qty_returned', OLD.`qty_returned`),
             JSON_OBJECT('status', NEW.`status`, 'qty_delivered', NEW.`qty_delivered`, 'qty_returned', NEW.`qty_returned`),
             JSON_ARRAY('status', 'qty_delivered', 'qty_returned'),
             NEW.`actor_id`, NEW.`id`);
    END IF;
END //

DROP TRIGGER IF EXISTS `trg_purchase_orders_au_audit` //
CREATE TRIGGER `trg_purchase_orders_au_audit`
AFTER UPDATE ON `purchase_orders`
FOR EACH ROW
BEGIN
    IF NOT (OLD.`status` <=> NEW.`status`)
       OR NOT (OLD.`qty_received` <=> NEW.`qty_received`)
       OR NOT (OLD.`qty_accepted` <=> NEW.`qty_accepted`)
       OR NOT (OLD.`is_billed` <=> NEW.`is_billed`) THEN
        INSERT INTO `audit_trail`
            (`table_name`, `record_id`, `action`, `old_state`, `new_state`,
             `changed_fields`, `actor_id`, `source_document`)
        VALUES
            ('purchase_orders', NEW.`id`, 'UPDATE',
             JSON_OBJECT('status', OLD.`status`, 'qty_received', OLD.`qty_received`, 'qty_accepted', OLD.`qty_accepted`, 'is_billed', OLD.`is_billed`),
             JSON_OBJECT('status', NEW.`status`, 'qty_received', NEW.`qty_received`, 'qty_accepted', NEW.`qty_accepted`, 'is_billed', NEW.`is_billed`),
             JSON_ARRAY('status', 'qty_received', 'qty_accepted', 'is_billed'),
             NEW.`actor_id`, NEW.`id`);
    END IF;
END //

DROP TRIGGER IF EXISTS `trg_mo_au_audit` //
CREATE TRIGGER `trg_mo_au_audit`
AFTER UPDATE ON `manufacturing_orders`
FOR EACH ROW
BEGIN
    IF NOT (OLD.`status` <=> NEW.`status`)
       OR NOT (OLD.`is_produced` <=> NEW.`is_produced`)
       OR NOT (OLD.`total_cost` <=> NEW.`total_cost`) THEN
        INSERT INTO `audit_trail`
            (`table_name`, `record_id`, `action`, `old_state`, `new_state`,
             `changed_fields`, `actor_id`, `source_document`)
        VALUES
            ('manufacturing_orders', NEW.`id`, 'UPDATE',
             JSON_OBJECT('status', OLD.`status`, 'is_produced', OLD.`is_produced`, 'total_cost', OLD.`total_cost`),
             JSON_OBJECT('status', NEW.`status`, 'is_produced', NEW.`is_produced`, 'total_cost', NEW.`total_cost`),
             JSON_ARRAY('status', 'is_produced', 'total_cost'),
             NEW.`actor_id`, NEW.`id`);
    END IF;
END //

DROP TRIGGER IF EXISTS `trg_invoices_au_audit` //
CREATE TRIGGER `trg_invoices_au_audit`
AFTER UPDATE ON `invoices`
FOR EACH ROW
BEGIN
    IF NOT (OLD.`status` <=> NEW.`status`)
       OR NOT (OLD.`amount_paid` <=> NEW.`amount_paid`) THEN
        INSERT INTO `audit_trail`
            (`table_name`, `record_id`, `action`, `old_state`, `new_state`,
             `changed_fields`, `actor_id`, `source_document`)
        VALUES
            ('invoices', NEW.`id`, 'UPDATE',
             JSON_OBJECT('status', OLD.`status`, 'amount_paid', OLD.`amount_paid`),
             JSON_OBJECT('status', NEW.`status`, 'amount_paid', NEW.`amount_paid`),
             JSON_ARRAY('status', 'amount_paid'),
             NEW.`actor_id`, NEW.`so_id`);
    END IF;
END //

DROP TRIGGER IF EXISTS `trg_vendor_bills_au_audit` //
CREATE TRIGGER `trg_vendor_bills_au_audit`
AFTER UPDATE ON `vendor_bills`
FOR EACH ROW
BEGIN
    IF NOT (OLD.`status` <=> NEW.`status`)
       OR NOT (OLD.`amount_paid` <=> NEW.`amount_paid`) THEN
        INSERT INTO `audit_trail`
            (`table_name`, `record_id`, `action`, `old_state`, `new_state`,
             `changed_fields`, `actor_id`, `source_document`)
        VALUES
            ('vendor_bills', NEW.`id`, 'UPDATE',
             JSON_OBJECT('status', OLD.`status`, 'amount_paid', OLD.`amount_paid`),
             JSON_OBJECT('status', NEW.`status`, 'amount_paid', NEW.`amount_paid`),
             JSON_ARRAY('status', 'amount_paid'),
             NEW.`actor_id`, NEW.`po_id`);
    END IF;
END //

DROP TRIGGER IF EXISTS `trg_credit_notes_au_audit` //
CREATE TRIGGER `trg_credit_notes_au_audit`
AFTER UPDATE ON `credit_notes`
FOR EACH ROW
BEGIN
    IF NOT (OLD.`status` <=> NEW.`status`) THEN
        INSERT INTO `audit_trail`
            (`table_name`, `record_id`, `action`, `old_state`, `new_state`,
             `changed_fields`, `actor_id`, `source_document`)
        VALUES
            ('credit_notes', NEW.`id`, 'UPDATE',
             JSON_OBJECT('status', OLD.`status`),
             JSON_OBJECT('status', NEW.`status`),
             JSON_ARRAY('status'),
             NEW.`actor_id`, NEW.`so_id`);
    END IF;
END //

-- ----------------------------------------------------------------------------
-- Issue tickets: stamp resolved_at and keep a status / assignment history
-- ----------------------------------------------------------------------------
DROP TRIGGER IF EXISTS `trg_issues_tickets_bu` //
CREATE TRIGGER `trg_issues_tickets_bu`
BEFORE UPDATE ON `issues_tickets`
FOR EACH ROW
BEGIN
    IF NEW.`status` IN ('Resolved', 'Closed') AND NEW.`resolved_at` IS NULL THEN
        SET NEW.`resolved_at` = NOW();
    END IF;
    IF NEW.`status` IN ('Open', 'In Progress', 'Escalated') AND OLD.`status` IN ('Resolved', 'Closed') THEN
        SET NEW.`resolved_at` = NULL;
    END IF;
END //

DROP TRIGGER IF EXISTS `trg_issues_tickets_au_audit` //
CREATE TRIGGER `trg_issues_tickets_au_audit`
AFTER UPDATE ON `issues_tickets`
FOR EACH ROW
BEGIN
    IF NOT (OLD.`status` <=> NEW.`status`)
       OR NOT (OLD.`assigned_to` <=> NEW.`assigned_to`)
       OR NOT (OLD.`resolution` <=> NEW.`resolution`) THEN
        INSERT INTO `issue_logs_audit`
            (`ticket_id`, `action`, `old_state`, `new_state`, `changed_by`, `change_reason`)
        VALUES
            (NEW.`id`, 'Status / Assignment Update',
             JSON_OBJECT('status', OLD.`status`, 'assigned_to', OLD.`assigned_to`, 'resolution', OLD.`resolution`),
             JSON_OBJECT('status', NEW.`status`, 'assigned_to', NEW.`assigned_to`, 'resolution', NEW.`resolution`),
             COALESCE(@app_user_id, NEW.`assigned_to`, NEW.`reported_by`, 'System'),
             'Updated via trigger');
    END IF;
END //

DELIMITER ;

-- ============================================================================
-- SECTION 3. STORED PROCEDURES - core business logic
-- ============================================================================
DELIMITER //

-- ----------------------------------------------------------------------------
-- P0: sp_validate_custom_fields - JSON validity helper for dynamic fields
-- ----------------------------------------------------------------------------
DROP PROCEDURE IF EXISTS `sp_validate_custom_fields` //
CREATE PROCEDURE `sp_validate_custom_fields`(
    IN  p_custom_fields LONGTEXT,
    OUT p_is_valid      TINYINT(1),
    OUT p_message       VARCHAR(255)
)
SQL SECURITY INVOKER
BEGIN
    IF p_custom_fields IS NOT NULL AND JSON_VALID(p_custom_fields) = 0 THEN
        SET p_is_valid = 0;
        SET p_message  = 'Custom fields contain invalid JSON syntax.';
    ELSE
        SET p_is_valid = 1;
        SET p_message  = 'Valid JSON';
    END IF;
END //

-- ----------------------------------------------------------------------------
-- P1: sp_create_issue - open an SR violation / anomaly ticket
-- ----------------------------------------------------------------------------
DROP PROCEDURE IF EXISTS `sp_create_issue` //
CREATE PROCEDURE `sp_create_issue`(
    IN  p_sr_code       VARCHAR(20),
    IN  p_title         VARCHAR(300),
    IN  p_description   TEXT,
    IN  p_severity      INT,
    IN  p_priority      VARCHAR(10),
    IN  p_source_doc    VARCHAR(50),
    IN  p_source_module VARCHAR(30),
    IN  p_reported_by   VARCHAR(100),
    IN  p_assigned_to   VARCHAR(100),
    IN  p_custom_fields LONGTEXT,
    OUT p_ticket_number VARCHAR(30)
)
SQL SECURITY INVOKER
BEGIN
    DECLARE v_ticket_id  VARCHAR(36) DEFAULT NULL;
    DECLARE v_sr_type_id INT         DEFAULT NULL;
    DECLARE v_sla_hours  INT         DEFAULT 24;
    DECLARE v_sr_sev     INT         DEFAULT 3;
    DECLARE v_severity   INT;
    DECLARE v_priority   VARCHAR(10);

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        SET p_ticket_number = NULL;
        RESIGNAL;
    END;

    SET p_ticket_number = NULL;
    START TRANSACTION;

    SELECT `id`, `default_sla_hours`, `severity_level`
      INTO v_sr_type_id, v_sla_hours, v_sr_sev
      FROM `sr_types`
     WHERE `code` = p_sr_code AND `is_active` = 1;

    IF v_sr_type_id IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'SR code not found in sr_types registry.';
    END IF;

    IF p_custom_fields IS NOT NULL AND JSON_VALID(p_custom_fields) = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Custom fields contain invalid JSON syntax.';
    END IF;

    SET v_severity = COALESCE(p_severity, v_sr_sev);
    IF v_severity NOT BETWEEN 1 AND 5 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Severity must be between 1 and 5.';
    END IF;

    SET v_priority = COALESCE(p_priority, 'Medium');
    IF v_priority NOT IN ('Critical', 'High', 'Medium', 'Low') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Priority must be Critical, High, Medium or Low.';
    END IF;

    SET v_ticket_id     = UUID();
    SET p_ticket_number = next_doc_number('TKT');

    INSERT INTO `issues_tickets`
        (`id`, `ticket_number`, `sr_type_id`, `title`, `description`,
         `severity_level`, `status`, `priority`, `source_document`, `source_module`,
         `assigned_to`, `reported_by`, `due_at`, `custom_fields`)
    VALUES
        (v_ticket_id, p_ticket_number, v_sr_type_id, p_title, p_description,
         v_severity, 'Open', v_priority, p_source_doc, p_source_module,
         p_assigned_to, p_reported_by, DATE_ADD(NOW(), INTERVAL v_sla_hours HOUR), p_custom_fields);

    INSERT INTO `issue_logs_audit`
        (`ticket_id`, `action`, `new_state`, `changed_by`, `change_reason`)
    VALUES
        (v_ticket_id, 'Created',
         JSON_OBJECT('ticket_number', p_ticket_number, 'sr_code', p_sr_code, 'status', 'Open', 'severity', v_severity),
         p_reported_by, 'Initial ticket creation');

    COMMIT;
    SELECT p_ticket_number AS `created_ticket_number`;
END //

-- ----------------------------------------------------------------------------
-- P2: sp_confirm_sales_order - validate, reserve stock, create the SO
--     SR-04 / SR-09 reservation lowers Available, never On Hand
--     SR-07 discount 0-10 percent, SR-08 credit exposure
-- ----------------------------------------------------------------------------
DROP PROCEDURE IF EXISTS `sp_confirm_sales_order` //
CREATE PROCEDURE `sp_confirm_sales_order`(
    IN  p_customer_id  VARCHAR(10),
    IN  p_sku          VARCHAR(30),
    IN  p_warehouse    VARCHAR(20),
    IN  p_qty          DECIMAL(10,2),
    IN  p_discount_pct DECIMAL(5,2),
    IN  p_actor_id     VARCHAR(10),
    OUT p_so_id        VARCHAR(20)
)
SQL SECURITY INVOKER
BEGIN
    DECLARE v_price        DECIMAL(15,2) DEFAULT NULL;
    DECLARE v_cost         DECIMAL(15,2) DEFAULT 0;
    DECLARE v_on_hand      DECIMAL(15,4) DEFAULT NULL;
    DECLARE v_available    DECIMAL(15,4) DEFAULT 0;
    DECLARE v_credit_limit DECIMAL(15,2) DEFAULT NULL;
    DECLARE v_tax          DECIMAL(5,4);
    DECLARE v_net          DECIMAL(15,2);
    DECLARE v_gross        DECIMAL(15,2);
    DECLARE v_exposure     DECIMAL(15,2);

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        SET p_so_id = NULL;
        RESIGNAL;
    END;

    SET p_so_id = NULL;
    START TRANSACTION;

    -- 1. Product must exist, be active and saleable
    SELECT `sales_price`, `standard_cost`
      INTO v_price, v_cost
      FROM `products`
     WHERE `sku` = p_sku AND `is_active` = 1;

    IF v_price IS NULL OR v_price <= 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Product not found or not saleable (price <= 0).';
    END IF;

    -- 2. Quantity and discount (SR-07: max 10 percent)
    IF p_qty IS NULL OR p_qty < 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Quantity must be at least 1.';
    END IF;
    IF p_discount_pct IS NULL OR p_discount_pct < 0 OR p_discount_pct > 10 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'SR-07 VIOLATION: Sales discount must be between 0 and 10 percent.';
    END IF;

    -- 3. Available stock check, row locked (SR-04 / SR-09)
    SELECT `on_hand`, (`on_hand` - `reserved`)
      INTO v_on_hand, v_available
      FROM `inventory_stock`
     WHERE `sku` = p_sku AND `warehouse_code` = p_warehouse
       FOR UPDATE;

    IF v_on_hand IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Stock record not found for this SKU and warehouse.';
    END IF;
    IF p_qty > v_available THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'SR-04 VIOLATION: Insufficient available stock. Cannot reserve more than Available.';
    END IF;

    -- 4. Customer and credit exposure (SR-08)
    SELECT `credit_limit`
      INTO v_credit_limit
      FROM `contacts`
     WHERE `id` = p_customer_id AND `is_active` = 1
       AND `contact_type` IN ('Customer', 'Both');

    IF v_credit_limit IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Active customer contact not found.';
    END IF;

    SET v_tax      = fn_tax_rate('PPN-OUT');
    SET v_net      = ROUND(p_qty * v_price * (1 - p_discount_pct / 100), 2);
    SET v_gross    = ROUND(v_net * (1 + v_tax), 2);
    SET v_exposure = fn_customer_exposure(p_customer_id);

    IF (v_exposure + v_gross) > v_credit_limit THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'SR-08 VIOLATION: Customer credit limit exceeded.';
    END IF;

    -- 5. Number, reserve, record
    SET p_so_id = next_doc_number('SO');

    UPDATE `inventory_stock`
       SET `reserved` = `reserved` + p_qty
     WHERE `sku` = p_sku AND `warehouse_code` = p_warehouse;

    INSERT INTO `sales_orders`
        (`id`, `customer_id`, `sku`, `warehouse_code`, `qty_ordered`, `unit_price`,
         `discount_pct`, `tax_rate`, `status`, `actor_id`, `confirmed_at`)
    VALUES
        (p_so_id, p_customer_id, p_sku, p_warehouse, p_qty, v_price,
         p_discount_pct, v_tax, 'Sales Order', p_actor_id, NOW());

    INSERT INTO `stock_moves`
        (`move_type`, `sku`, `warehouse_code`, `quantity`, `unit_cost`,
         `source_document`, `idempotency_key`, `description`, `actor_id`)
    VALUES
        ('Reservation', p_sku, p_warehouse, p_qty, v_cost,
         p_so_id, CONCAT(p_so_id, ':RESERVE'),
         CONCAT('Reserved ', p_qty, ' of ', p_sku, ' for ', p_so_id), p_actor_id);

    COMMIT;
    SELECT p_so_id AS `confirmed_so_id`, v_net AS `net_amount`, v_gross AS `gross_amount`;
END //

-- ----------------------------------------------------------------------------
-- P3: sp_cancel_sales_order - release the reservation (SR-09 cancel_reserve)
--     Only orders with nothing delivered can be cancelled.
-- ----------------------------------------------------------------------------
DROP PROCEDURE IF EXISTS `sp_cancel_sales_order` //
CREATE PROCEDURE `sp_cancel_sales_order`(
    IN p_so_id     VARCHAR(20),
    IN p_actor_id  VARCHAR(10)
)
SQL SECURITY INVOKER
BEGIN
    DECLARE v_sku       VARCHAR(30)   DEFAULT NULL;
    DECLARE v_warehouse VARCHAR(20);
    DECLARE v_ordered   DECIMAL(10,2);
    DECLARE v_delivered DECIMAL(10,2);
    DECLARE v_status    VARCHAR(30);
    DECLARE v_cost      DECIMAL(15,2) DEFAULT 0;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    START TRANSACTION;

    SELECT `sku`, `warehouse_code`, `qty_ordered`, `qty_delivered`, `status`
      INTO v_sku, v_warehouse, v_ordered, v_delivered, v_status
      FROM `sales_orders`
     WHERE `id` = p_so_id
       FOR UPDATE;

    IF v_sku IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Sales Order not found.';
    END IF;
    IF v_delivered > 0 OR v_status NOT IN ('Draft', 'Confirmed', 'Sales Order') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Only Sales Orders with nothing delivered can be cancelled.';
    END IF;

    IF v_status IN ('Confirmed', 'Sales Order') THEN
        SELECT `standard_cost` INTO v_cost FROM `products` WHERE `sku` = v_sku;

        UPDATE `inventory_stock`
           SET `reserved` = GREATEST(0, `reserved` - v_ordered)
         WHERE `sku` = v_sku AND `warehouse_code` = v_warehouse;

        INSERT INTO `stock_moves`
            (`move_type`, `sku`, `warehouse_code`, `quantity`, `unit_cost`,
             `source_document`, `idempotency_key`, `description`, `actor_id`)
        VALUES
            ('Cancel Reservation', v_sku, v_warehouse, -v_ordered, v_cost,
             p_so_id, CONCAT(p_so_id, ':CANCEL'),
             CONCAT('Released reservation of ', v_ordered, ' of ', v_sku, ' (', p_so_id, ' cancelled)'), p_actor_id);
    END IF;

    UPDATE `sales_orders`
       SET `status` = 'Cancelled', `actor_id` = COALESCE(p_actor_id, `actor_id`)
     WHERE `id` = p_so_id;

    COMMIT;
    SELECT p_so_id AS `cancelled_so_id`, v_ordered AS `released_qty`;
END //

-- ----------------------------------------------------------------------------
-- P4: sp_deliver_sales_order - full or partial delivery (SR-04 / SR-09)
--     On Hand and Reserved both fall by the delivered quantity; COGS posted.
-- ----------------------------------------------------------------------------
DROP PROCEDURE IF EXISTS `sp_deliver_sales_order` //
CREATE PROCEDURE `sp_deliver_sales_order`(
    IN p_so_id     VARCHAR(20),
    IN p_qty       DECIMAL(10,2),   -- NULL = deliver the whole remaining quantity
    IN p_actor_id  VARCHAR(10)
)
SQL SECURITY INVOKER
BEGIN
    DECLARE v_sku           VARCHAR(30)   DEFAULT NULL;
    DECLARE v_warehouse     VARCHAR(20);
    DECLARE v_ordered       DECIMAL(10,2);
    DECLARE v_delivered     DECIMAL(10,2);
    DECLARE v_status        VARCHAR(30);
    DECLARE v_remaining     DECIMAL(10,2);
    DECLARE v_deliver       DECIMAL(10,2);
    DECLARE v_new_delivered DECIMAL(10,2);
    DECLARE v_on_hand       DECIMAL(15,4) DEFAULT NULL;
    DECLARE v_cost          DECIMAL(15,2) DEFAULT 0;
    DECLARE v_cogs          DECIMAL(15,2);
    DECLARE v_idem_key      VARCHAR(100);
    DECLARE v_je_id         BIGINT;
    DECLARE v_je_number     VARCHAR(30);

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    START TRANSACTION;

    SELECT `sku`, `warehouse_code`, `qty_ordered`, `qty_delivered`, `status`
      INTO v_sku, v_warehouse, v_ordered, v_delivered, v_status
      FROM `sales_orders`
     WHERE `id` = p_so_id
       FOR UPDATE;

    IF v_sku IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Sales Order not found.';
    END IF;
    IF v_status NOT IN ('Confirmed', 'Sales Order', 'Partially Delivered') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Sales Order status does not allow delivery.';
    END IF;

    SET v_remaining = v_ordered - v_delivered;
    IF v_remaining <= 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'All ordered items have already been delivered.';
    END IF;

    SET v_deliver = COALESCE(p_qty, v_remaining);
    IF v_deliver <= 0 OR v_deliver > v_remaining THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Delivery quantity must be above 0 and not exceed the remaining quantity.';
    END IF;

    -- SR-04: physical stock must cover the delivery
    SELECT s.`on_hand`, p.`standard_cost`
      INTO v_on_hand, v_cost
      FROM `inventory_stock` s
      JOIN `products` p ON p.`sku` = s.`sku`
     WHERE s.`sku` = v_sku AND s.`warehouse_code` = v_warehouse
       FOR UPDATE;

    IF v_on_hand IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Stock record not found for this SKU and warehouse.';
    END IF;
    IF v_on_hand < v_deliver THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'SR-04 VIOLATION: Physical On Hand is less than the delivery quantity.';
    END IF;

    -- SR-09: On Hand and Reserved both decrease
    UPDATE `inventory_stock`
       SET `on_hand`  = `on_hand` - v_deliver,
           `reserved` = GREATEST(0, `reserved` - v_deliver)
     WHERE `sku` = v_sku AND `warehouse_code` = v_warehouse;

    SET v_new_delivered = v_delivered + v_deliver;
    UPDATE `sales_orders`
       SET `qty_delivered` = v_new_delivered,
           `status`        = IF(v_new_delivered >= v_ordered, 'Delivered', 'Partially Delivered'),
           `actor_id`      = COALESCE(p_actor_id, `actor_id`)
     WHERE `id` = p_so_id;

    SET v_idem_key = CONCAT(p_so_id, ':DELIVER:', v_new_delivered);
    INSERT INTO `stock_moves`
        (`move_type`, `sku`, `warehouse_code`, `quantity`, `unit_cost`,
         `source_document`, `idempotency_key`, `description`, `actor_id`)
    VALUES
        ('Delivery', v_sku, v_warehouse, -v_deliver, v_cost,
         p_so_id, v_idem_key,
         CONCAT('Delivered ', v_deliver, ' of ', v_sku, ' for ', p_so_id), p_actor_id);

    -- COGS journal: Dr 5010 COGS, Cr 1130 Stock Valuation
    SET v_cogs = ROUND(v_deliver * v_cost, 2);
    IF v_cogs > 0 THEN
        SET v_je_number = next_doc_number('JE');
        INSERT INTO `journal_entries`
            (`entry_number`, `source`, `source_document`, `description`,
             `idempotency_key`, `is_posted`, `actor_id`)
        VALUES
            (v_je_number, 'Inventory', p_so_id,
             CONCAT('COGS for delivery of ', v_deliver, ' of ', v_sku),
             CONCAT(v_idem_key, ':JE'), 0, p_actor_id);
        SET v_je_id = LAST_INSERT_ID();

        INSERT INTO `journal_lines` (`entry_id`, `account_code`, `debit`, `credit`, `label`) VALUES
            (v_je_id, '5010', v_cogs, 0.00, 'Cost of Goods Sold'),
            (v_je_id, '1130', 0.00, v_cogs, 'Stock Valuation deduction');

        UPDATE `journal_entries` SET `is_posted` = 1 WHERE `id` = v_je_id;
    END IF;

    COMMIT;
    SELECT p_so_id AS `so_id`, v_deliver AS `delivered_qty`, v_cogs AS `cogs_recognized`;
END //

-- ----------------------------------------------------------------------------
-- P5: sp_create_invoice - invoice only what was delivered and not yet invoiced
--     Dr 1100 AR, Cr 4010 Revenue, Cr 2030 VAT Output
-- ----------------------------------------------------------------------------
DROP PROCEDURE IF EXISTS `sp_create_invoice` //
CREATE PROCEDURE `sp_create_invoice`(
    IN  p_so_id     VARCHAR(20),
    IN  p_actor_id  VARCHAR(10),
    OUT p_inv_id    VARCHAR(30)
)
SQL SECURITY INVOKER
BEGIN
    DECLARE v_customer_id VARCHAR(10)   DEFAULT NULL;
    DECLARE v_ordered     DECIMAL(10,2);
    DECLARE v_delivered   DECIMAL(10,2);
    DECLARE v_price       DECIMAL(15,2);
    DECLARE v_discount    DECIMAL(5,2);
    DECLARE v_tax_rate    DECIMAL(5,4);
    DECLARE v_status      VARCHAR(30);
    DECLARE v_invoiced    DECIMAL(10,2) DEFAULT 0;
    DECLARE v_uninvoiced  DECIMAL(10,2);
    DECLARE v_net         DECIMAL(15,2);
    DECLARE v_vat         DECIMAL(15,2);
    DECLARE v_gross       DECIMAL(15,2);
    DECLARE v_idem_key    VARCHAR(100);
    DECLARE v_je_id       BIGINT;
    DECLARE v_je_number   VARCHAR(30);

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        SET p_inv_id = NULL;
        RESIGNAL;
    END;

    SET p_inv_id = NULL;
    START TRANSACTION;

    SELECT `customer_id`, `qty_ordered`, `qty_delivered`, `unit_price`,
           `discount_pct`, `tax_rate`, `status`
      INTO v_customer_id, v_ordered, v_delivered, v_price,
           v_discount, v_tax_rate, v_status
      FROM `sales_orders`
     WHERE `id` = p_so_id
       FOR UPDATE;

    IF v_customer_id IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Sales Order not found.';
    END IF;
    IF v_status = 'Cancelled' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cannot invoice a cancelled Sales Order.';
    END IF;

    SELECT COALESCE(SUM(`qty_invoiced`), 0)
      INTO v_invoiced
      FROM `invoices`
     WHERE `so_id` = p_so_id AND `status` <> 'Cancelled';

    SET v_uninvoiced = v_delivered - v_invoiced;
    IF v_uninvoiced <= 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No uninvoiced delivered quantity available for invoicing.';
    END IF;

    SET v_net   = ROUND(v_uninvoiced * v_price * (1 - v_discount / 100), 2);
    SET v_vat   = ROUND(v_net * v_tax_rate, 2);
    SET v_gross = v_net + v_vat;

    SET p_inv_id   = next_doc_number('INV');
    SET v_idem_key = CONCAT(p_so_id, ':INV:', p_inv_id);

    INSERT INTO `invoices`
        (`id`, `so_id`, `customer_id`, `qty_invoiced`, `net_amount`, `vat_amount`,
         `gross_amount`, `status`, `idempotency_key`, `actor_id`)
    VALUES
        (p_inv_id, p_so_id, v_customer_id, v_uninvoiced, v_net, v_vat,
         v_gross, 'Posted', v_idem_key, p_actor_id);

    IF v_gross > 0 THEN
        SET v_je_number = next_doc_number('JE');
        INSERT INTO `journal_entries`
            (`entry_number`, `source`, `source_document`, `description`,
             `idempotency_key`, `is_posted`, `actor_id`)
        VALUES
            (v_je_number, 'Sales', p_inv_id,
             CONCAT('Invoice ', p_inv_id, ' for ', p_so_id),
             CONCAT(v_idem_key, ':JE'), 0, p_actor_id);
        SET v_je_id = LAST_INSERT_ID();

        INSERT INTO `journal_lines` (`entry_id`, `account_code`, `debit`, `credit`, `label`) VALUES
            (v_je_id, '1100', v_gross, 0.00, 'Accounts Receivable');
        IF v_net > 0 THEN
            INSERT INTO `journal_lines` (`entry_id`, `account_code`, `debit`, `credit`, `label`) VALUES
                (v_je_id, '4010', 0.00, v_net, 'Sales Revenue');
        END IF;
        IF v_vat > 0 THEN
            INSERT INTO `journal_lines` (`entry_id`, `account_code`, `debit`, `credit`, `label`) VALUES
                (v_je_id, '2030', 0.00, v_vat, 'VAT Output (PPN Keluaran)');
        END IF;

        UPDATE `journal_entries` SET `is_posted` = 1 WHERE `id` = v_je_id;
    END IF;

    IF v_delivered >= v_ordered THEN
        UPDATE `sales_orders` SET `status` = 'Completed' WHERE `id` = p_so_id;
    END IF;

    COMMIT;
    SELECT p_inv_id AS `invoice_id`, v_net AS `net_amount`, v_vat AS `vat_amount`, v_gross AS `gross_amount`;
END //

-- ----------------------------------------------------------------------------
-- P6: sp_register_payment - customer payment: Dr 1010 Bank, Cr 1100 AR
-- ----------------------------------------------------------------------------
DROP PROCEDURE IF EXISTS `sp_register_payment` //
CREATE PROCEDURE `sp_register_payment`(
    IN p_invoice_id VARCHAR(30),
    IN p_amount     DECIMAL(15,2),
    IN p_actor_id   VARCHAR(10)
)
SQL SECURITY INVOKER
BEGIN
    DECLARE v_gross     DECIMAL(15,2) DEFAULT NULL;
    DECLARE v_paid      DECIMAL(15,2);
    DECLARE v_status    VARCHAR(30);
    DECLARE v_new_paid  DECIMAL(15,2);
    DECLARE v_idem_key  VARCHAR(100);
    DECLARE v_je_id     BIGINT;
    DECLARE v_je_number VARCHAR(30);

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    START TRANSACTION;

    SELECT `gross_amount`, `amount_paid`, `status`
      INTO v_gross, v_paid, v_status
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

    SET v_new_paid = v_paid + p_amount;

    UPDATE `invoices`
       SET `amount_paid` = v_new_paid,
           `status`      = IF(v_new_paid >= v_gross, 'Paid', 'Partial'),
           `actor_id`    = COALESCE(p_actor_id, `actor_id`)
     WHERE `id` = p_invoice_id;

    SET v_idem_key  = CONCAT(p_invoice_id, ':PAY:', v_new_paid);
    SET v_je_number = next_doc_number('JE');
    INSERT INTO `journal_entries`
        (`entry_number`, `source`, `source_document`, `description`,
         `idempotency_key`, `is_posted`, `actor_id`)
    VALUES
        (v_je_number, 'Payment', p_invoice_id,
         CONCAT('Payment received for ', p_invoice_id, ': ', p_amount),
         v_idem_key, 0, p_actor_id);
    SET v_je_id = LAST_INSERT_ID();

    INSERT INTO `journal_lines` (`entry_id`, `account_code`, `debit`, `credit`, `label`) VALUES
        (v_je_id, '1010', p_amount, 0.00, 'Bank receipt'),
        (v_je_id, '1100', 0.00, p_amount, 'AR reduction');

    UPDATE `journal_entries` SET `is_posted` = 1 WHERE `id` = v_je_id;

    COMMIT;
    SELECT p_invoice_id AS `invoice_id`, p_amount AS `payment_accepted`,
           (v_gross - v_new_paid) AS `remaining_balance`;
END //

-- ----------------------------------------------------------------------------
-- P7: sp_execute_manufacturing_order - SR-11 / SR-12
--     Exactly one BOM consumption, one FG receipt, one balanced journal.
--     A second call raises SR-12 and changes nothing.
-- ----------------------------------------------------------------------------
DROP PROCEDURE IF EXISTS `sp_execute_manufacturing_order` //
CREATE PROCEDURE `sp_execute_manufacturing_order`(
    IN p_mo_id    VARCHAR(20),
    IN p_actor_id VARCHAR(10)
)
SQL SECURITY INVOKER
BEGIN
    DECLARE v_finished_sku VARCHAR(30)   DEFAULT NULL;
    DECLARE v_bom_id       INT;
    DECLARE v_bom_sku      VARCHAR(30)   DEFAULT NULL;
    DECLARE v_qty_produce  DECIMAL(10,2);
    DECLARE v_fg_wh        VARCHAR(20);
    DECLARE v_comp_wh      VARCHAR(20);
    DECLARE v_status       VARCHAR(30);
    DECLARE v_is_produced  TINYINT(1);
    DECLARE v_bom_lines    INT           DEFAULT 0;
    DECLARE v_short_count  INT           DEFAULT 0;
    DECLARE v_total_cost   DECIMAL(15,2) DEFAULT 0.00;
    DECLARE v_fg_cost      DECIMAL(15,2) DEFAULT 0.00;
    DECLARE v_idem_key     VARCHAR(100);
    DECLARE v_je_id        BIGINT;
    DECLARE v_je_number    VARCHAR(30);

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    START TRANSACTION;

    -- 1. Lock the MO and apply the idempotency guard (SR-12)
    SELECT `finished_sku`, `bom_id`, `qty_to_produce`, `warehouse_code`,
           `component_warehouse`, `status`, `is_produced`
      INTO v_finished_sku, v_bom_id, v_qty_produce, v_fg_wh,
           v_comp_wh, v_status, v_is_produced
      FROM `manufacturing_orders`
     WHERE `id` = p_mo_id
       FOR UPDATE;

    IF v_finished_sku IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Manufacturing Order not found.';
    END IF;
    IF v_is_produced = 1 OR v_status = 'Done' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'SR-12 VIOLATION: MO already produced. Duplicate production prevented.';
    END IF;
    IF v_status = 'Cancelled' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cannot produce a cancelled Manufacturing Order.';
    END IF;

    -- 2. BOM must belong to the finished product and have components (SR-11)
    SELECT `finished_sku` INTO v_bom_sku FROM `bom_headers` WHERE `id` = v_bom_id AND `is_active` = 1;
    IF v_bom_sku IS NULL OR v_bom_sku <> v_finished_sku THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Active BOM for the finished product was not found.';
    END IF;

    SELECT COUNT(*) INTO v_bom_lines FROM `bom_lines` WHERE `bom_id` = v_bom_id;
    IF v_bom_lines = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The BOM has no component lines.';
    END IF;

    -- 3. Component availability (SR-04)
    SELECT COUNT(*) INTO v_short_count
      FROM `bom_lines` bl
      LEFT JOIN `inventory_stock` inv
             ON inv.`sku` = bl.`component_sku` AND inv.`warehouse_code` = v_comp_wh
     WHERE bl.`bom_id` = v_bom_id
       AND COALESCE(inv.`on_hand` - inv.`reserved`, 0) < (bl.`qty_per_unit` * v_qty_produce);

    IF v_short_count > 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'SR-04 VIOLATION: Insufficient available raw materials for this MO.';
    END IF;

    -- 4. Consume components, one stock move each
    BEGIN
        DECLARE v_done     TINYINT(1)    DEFAULT 0;
        DECLARE c_sku      VARCHAR(30);
        DECLARE c_qty      DECIMAL(15,4);
        DECLARE c_cost     DECIMAL(15,2);
        DECLARE cur_bom CURSOR FOR
            SELECT bl.`component_sku`,
                   ROUND(bl.`qty_per_unit` * v_qty_produce, 4),
                   p.`standard_cost`
              FROM `bom_lines` bl
              JOIN `products` p ON p.`sku` = bl.`component_sku`
             WHERE bl.`bom_id` = v_bom_id
             ORDER BY bl.`id`;
        DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_done = 1;

        OPEN cur_bom;
        read_loop: LOOP
            FETCH cur_bom INTO c_sku, c_qty, c_cost;
            IF v_done = 1 THEN
                LEAVE read_loop;
            END IF;

            SET v_total_cost = v_total_cost + ROUND(c_qty * c_cost, 2);

            UPDATE `inventory_stock`
               SET `on_hand` = `on_hand` - c_qty
             WHERE `sku` = c_sku AND `warehouse_code` = v_comp_wh;

            INSERT INTO `stock_moves`
                (`move_type`, `sku`, `warehouse_code`, `quantity`, `unit_cost`,
                 `source_document`, `idempotency_key`, `description`, `actor_id`)
            VALUES
                ('Production Consume', c_sku, v_comp_wh, -c_qty, c_cost,
                 p_mo_id, CONCAT(p_mo_id, ':CONSUME:', c_sku),
                 CONCAT('BOM consumption of ', c_qty, ' of ', c_sku, ' for ', p_mo_id), p_actor_id);
        END LOOP;
        CLOSE cur_bom;
    END;

    -- 5. Receive finished goods
    SELECT `standard_cost` INTO v_fg_cost FROM `products` WHERE `sku` = v_finished_sku;

    INSERT INTO `inventory_stock` (`sku`, `warehouse_code`, `on_hand`, `reserved`)
    VALUES (v_finished_sku, v_fg_wh, v_qty_produce, 0)
    ON DUPLICATE KEY UPDATE `on_hand` = `on_hand` + v_qty_produce;

    INSERT INTO `stock_moves`
        (`move_type`, `sku`, `warehouse_code`, `quantity`, `unit_cost`,
         `source_document`, `idempotency_key`, `description`, `actor_id`)
    VALUES
        ('Production Output', v_finished_sku, v_fg_wh, v_qty_produce, v_fg_cost,
         p_mo_id, CONCAT(p_mo_id, ':OUTPUT'),
         CONCAT('Produced ', v_qty_produce, ' of ', v_finished_sku, ' (', p_mo_id, ')'), p_actor_id);

    -- 6. One balanced journal: Dr 1130 (FG capitalised), Cr 1130 (components consumed)
    IF v_total_cost > 0 THEN
        SET v_idem_key  = CONCAT(p_mo_id, ':PRODUCE');
        SET v_je_number = next_doc_number('JE');
        INSERT INTO `journal_entries`
            (`entry_number`, `source`, `source_document`, `description`,
             `idempotency_key`, `is_posted`, `actor_id`)
        VALUES
            (v_je_number, 'Manufacturing', p_mo_id,
             CONCAT('Production ', p_mo_id, ': ', v_qty_produce, ' of ', v_finished_sku),
             v_idem_key, 0, p_actor_id);
        SET v_je_id = LAST_INSERT_ID();

        INSERT INTO `journal_lines` (`entry_id`, `account_code`, `debit`, `credit`, `label`) VALUES
            (v_je_id, '1130', v_total_cost, 0.00, 'Finished goods capitalised into inventory'),
            (v_je_id, '1130', 0.00, v_total_cost, 'Raw materials and packaging consumed');

        UPDATE `journal_entries` SET `is_posted` = 1 WHERE `id` = v_je_id;
    END IF;

    -- 7. Lock the MO: Done + is_produced = 1 in one statement
    UPDATE `manufacturing_orders`
       SET `is_produced`  = 1,
           `status`       = 'Done',
           `total_cost`   = v_total_cost,
           `completed_at` = NOW(),
           `actor_id`     = COALESCE(p_actor_id, `actor_id`)
     WHERE `id` = p_mo_id;

    COMMIT;
    SELECT p_mo_id AS `mo_id`, v_qty_produce AS `produced_qty`, v_total_cost AS `total_production_cost`;
END //

-- ----------------------------------------------------------------------------
-- P8: sp_validate_return - SR-13 return + credit note
--     Max return = delivered - already returned. Restock restores standard cost.
-- ----------------------------------------------------------------------------
DROP PROCEDURE IF EXISTS `sp_validate_return` //
CREATE PROCEDURE `sp_validate_return`(
    IN  p_so_id       VARCHAR(20),
    IN  p_invoice_id  VARCHAR(30),
    IN  p_qty_return  DECIMAL(10,2),
    IN  p_restock_qty DECIMAL(10,2),   -- NULL = restock everything that is returned
    IN  p_actor_id    VARCHAR(10),
    OUT p_cn_id       VARCHAR(30)
)
SQL SECURITY INVOKER
BEGIN
    DECLARE v_sku           VARCHAR(30)   DEFAULT NULL;
    DECLARE v_wh            VARCHAR(20);
    DECLARE v_customer_id   VARCHAR(10);
    DECLARE v_delivered     DECIMAL(10,2);
    DECLARE v_returned      DECIMAL(10,2);
    DECLARE v_unit_price    DECIMAL(15,2);
    DECLARE v_discount      DECIMAL(5,2);
    DECLARE v_tax_rate      DECIMAL(5,4);
    DECLARE v_inv_so        VARCHAR(20)   DEFAULT NULL;
    DECLARE v_inv_qty       DECIMAL(10,2) DEFAULT 0;
    DECLARE v_inv_status    VARCHAR(30);
    DECLARE v_cn_qty_total  DECIMAL(10,2) DEFAULT 0;
    DECLARE v_restock       DECIMAL(10,2);
    DECLARE v_std_cost      DECIMAL(15,2) DEFAULT 0;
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

    SELECT `sku`, `warehouse_code`, `customer_id`, `qty_delivered`, `qty_returned`,
           `unit_price`, `discount_pct`, `tax_rate`
      INTO v_sku, v_wh, v_customer_id, v_delivered, v_returned,
           v_unit_price, v_discount, v_tax_rate
      FROM `sales_orders`
     WHERE `id` = p_so_id
       FOR UPDATE;

    IF v_sku IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Sales Order not found.';
    END IF;

    -- The invoice must belong to this SO and still be valid
    SELECT `so_id`, `qty_invoiced`, `status`
      INTO v_inv_so, v_inv_qty, v_inv_status
      FROM `invoices`
     WHERE `id` = p_invoice_id
       FOR UPDATE;

    IF v_inv_so IS NULL OR v_inv_so <> p_so_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invoice not found for this Sales Order.';
    END IF;
    IF v_inv_status IN ('Draft', 'Cancelled') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cannot credit a draft or cancelled invoice.';
    END IF;

    -- SR-13: upper bounds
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

    -- Credit note amounts
    SET v_net   = ROUND(p_qty_return * v_unit_price * (1 - v_discount / 100), 2);
    SET v_vat   = ROUND(v_net * v_tax_rate, 2);
    SET v_gross = v_net + v_vat;

    SELECT `standard_cost` INTO v_std_cost FROM `products` WHERE `sku` = v_sku;
    SET v_restock_value = ROUND(v_restock * v_std_cost, 2);

    SET p_cn_id    = next_doc_number('CN');
    SET v_idem_key = CONCAT(p_so_id, ':RETURN:', p_cn_id);

    INSERT INTO `credit_notes`
        (`id`, `invoice_id`, `so_id`, `customer_id`, `qty_returned`, `net_amount`,
         `vat_amount`, `gross_amount`, `restock_qty`, `standard_cost_restored`,
         `status`, `idempotency_key`, `actor_id`, `validated_at`)
    VALUES
        (p_cn_id, p_invoice_id, p_so_id, v_customer_id, p_qty_return, v_net,
         v_vat, v_gross, v_restock, v_restock_value,
         'Return Validated', v_idem_key, p_actor_id, NOW());

    UPDATE `sales_orders`
       SET `qty_returned` = `qty_returned` + p_qty_return
     WHERE `id` = p_so_id;

    -- Restock sellable goods at standard cost: Dr 1130, Cr 5010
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

    -- Credit note journal: Dr 4010 Revenue, Dr 2030 VAT Output, Cr 1100 AR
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

-- ----------------------------------------------------------------------------
-- P9: sp_internal_transfer - SR-15 zero-sum movement between warehouses
--     Company totals, valuation and revenue are unchanged.
-- ----------------------------------------------------------------------------
DROP PROCEDURE IF EXISTS `sp_internal_transfer` //
CREATE PROCEDURE `sp_internal_transfer`(
    IN  p_sku      VARCHAR(30),
    IN  p_from_wh  VARCHAR(20),
    IN  p_to_wh    VARCHAR(20),
    IN  p_qty      DECIMAL(15,4),
    IN  p_actor_id VARCHAR(10),
    OUT p_trf_id   VARCHAR(20)
)
SQL SECURITY INVOKER
BEGIN
    DECLARE v_on_hand      DECIMAL(15,4) DEFAULT NULL;
    DECLARE v_available    DECIMAL(15,4) DEFAULT 0;
    DECLARE v_cost         DECIMAL(15,2) DEFAULT 0;
    DECLARE v_dest_ok      VARCHAR(20)   DEFAULT NULL;
    DECLARE v_transfer_val DECIMAL(15,2);
    DECLARE v_idem_key     VARCHAR(100);
    DECLARE v_je_id        BIGINT;
    DECLARE v_je_number    VARCHAR(30);

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        SET p_trf_id = NULL;
        RESIGNAL;
    END;

    SET p_trf_id = NULL;

    IF p_from_wh = p_to_wh THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'SR-15 VIOLATION: Source and destination warehouse must differ.';
    END IF;
    IF p_qty IS NULL OR p_qty <= 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Transfer quantity must be greater than zero.';
    END IF;

    START TRANSACTION;

    SELECT `code` INTO v_dest_ok FROM `warehouses` WHERE `code` = p_to_wh AND `is_active` = 1;
    IF v_dest_ok IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Destination warehouse not found or inactive.';
    END IF;

    SELECT s.`on_hand`, (s.`on_hand` - s.`reserved`), p.`standard_cost`
      INTO v_on_hand, v_available, v_cost
      FROM `inventory_stock` s
      JOIN `products` p ON p.`sku` = s.`sku`
     WHERE s.`sku` = p_sku AND s.`warehouse_code` = p_from_wh
       FOR UPDATE;

    IF v_on_hand IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'SKU record not found in the origin warehouse.';
    END IF;
    IF v_available < p_qty THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'SR-04 / SR-15 VIOLATION: Insufficient available stock in origin warehouse.';
    END IF;

    SET p_trf_id        = next_doc_number('TRF');
    SET v_idem_key      = CONCAT(p_trf_id, ':TRANSFER');
    SET v_transfer_val  = ROUND(p_qty * v_cost, 2);

    UPDATE `inventory_stock`
       SET `on_hand` = `on_hand` - p_qty
     WHERE `sku` = p_sku AND `warehouse_code` = p_from_wh;

    INSERT INTO `inventory_stock` (`sku`, `warehouse_code`, `on_hand`, `reserved`)
    VALUES (p_sku, p_to_wh, p_qty, 0)
    ON DUPLICATE KEY UPDATE `on_hand` = `on_hand` + p_qty;

    INSERT INTO `stock_moves`
        (`move_type`, `sku`, `warehouse_code`, `quantity`, `unit_cost`,
         `source_document`, `idempotency_key`, `description`, `actor_id`)
    VALUES
        ('Internal Transfer', p_sku, p_from_wh, -p_qty, v_cost, p_trf_id,
         CONCAT(v_idem_key, ':OUT'), CONCAT('Transfer out from ', p_from_wh), p_actor_id),
        ('Internal Transfer', p_sku, p_to_wh, p_qty, v_cost, p_trf_id,
         CONCAT(v_idem_key, ':IN'), CONCAT('Transfer in to ', p_to_wh), p_actor_id);

    INSERT INTO `internal_transfers`
        (`id`, `sku`, `from_warehouse`, `to_warehouse`, `quantity`, `unit_cost`,
         `status`, `idempotency_key`, `actor_id`, `completed_at`)
    VALUES
        (p_trf_id, p_sku, p_from_wh, p_to_wh, p_qty, v_cost,
         'Done', v_idem_key, p_actor_id, NOW());

    -- Net-zero journal (Dr 1130 / Cr 1130); revenue account 4010 is never touched
    IF v_transfer_val > 0 THEN
        SET v_je_number = next_doc_number('JE');
        INSERT INTO `journal_entries`
            (`entry_number`, `source`, `source_document`, `description`,
             `idempotency_key`, `is_posted`, `actor_id`)
        VALUES
            (v_je_number, 'Inventory', p_trf_id,
             CONCAT('Internal transfer ', p_trf_id, ': ', p_qty, ' of ', p_sku, ' from ', p_from_wh, ' to ', p_to_wh),
             CONCAT(v_idem_key, ':JE'), 0, p_actor_id);
        SET v_je_id = LAST_INSERT_ID();

        INSERT INTO `journal_lines` (`entry_id`, `account_code`, `debit`, `credit`, `label`) VALUES
            (v_je_id, '1130', v_transfer_val, 0.00, CONCAT('Inventory in at ', p_to_wh)),
            (v_je_id, '1130', 0.00, v_transfer_val, CONCAT('Inventory out from ', p_from_wh));

        UPDATE `journal_entries` SET `is_posted` = 1 WHERE `id` = v_je_id;
    END IF;

    COMMIT;
    SELECT p_trf_id AS `transfer_id`, p_qty AS `transferred_qty`;
END //

-- ----------------------------------------------------------------------------
-- P10: sp_receive_purchase_order - SR-10 QC receipt
--      Only accepted goods increase stock: Dr 1130, Cr 2020 Stock Interim.
-- ----------------------------------------------------------------------------
DROP PROCEDURE IF EXISTS `sp_receive_purchase_order` //
CREATE PROCEDURE `sp_receive_purchase_order`(
    IN p_po_id         VARCHAR(20),
    IN p_received_qty  DECIMAL(10,2),
    IN p_accepted_qty  DECIMAL(10,2),
    IN p_actor_id      VARCHAR(10)
)
SQL SECURITY INVOKER
BEGIN
    DECLARE v_sku           VARCHAR(30)   DEFAULT NULL;
    DECLARE v_wh            VARCHAR(20);
    DECLARE v_price         DECIMAL(15,2);
    DECLARE v_ordered       DECIMAL(10,2);
    DECLARE v_prev_received DECIMAL(10,2);
    DECLARE v_status        VARCHAR(30);
    DECLARE v_new_received  DECIMAL(10,2);
    DECLARE v_rejected      DECIMAL(10,2);
    DECLARE v_accepted_val  DECIMAL(15,2);
    DECLARE v_idem_key      VARCHAR(100);
    DECLARE v_je_id         BIGINT;
    DECLARE v_je_number     VARCHAR(30);

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    START TRANSACTION;

    SELECT `sku`, `warehouse_code`, `unit_price`, `qty_ordered`, `qty_received`, `status`
      INTO v_sku, v_wh, v_price, v_ordered, v_prev_received, v_status
      FROM `purchase_orders`
     WHERE `id` = p_po_id
       FOR UPDATE;

    IF v_sku IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Purchase Order not found.';
    END IF;
    IF v_status NOT IN ('Purchase Order', 'Partially Received') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Purchase Order status does not allow receipt.';
    END IF;
    IF p_received_qty IS NULL OR p_received_qty <= 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Received quantity must be above zero.';
    END IF;

    SET v_new_received = v_prev_received + p_received_qty;
    IF v_new_received > v_ordered THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Total received quantity cannot exceed the ordered quantity.';
    END IF;
    IF p_accepted_qty IS NULL OR p_accepted_qty < 0 OR p_accepted_qty > p_received_qty THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Accepted quantity must be between 0 and the received quantity.';
    END IF;

    SET v_rejected     = p_received_qty - p_accepted_qty;
    SET v_accepted_val = ROUND(p_accepted_qty * v_price, 2);
    SET v_idem_key     = CONCAT(p_po_id, ':RECEIPT:', v_new_received);

    UPDATE `purchase_orders`
       SET `qty_received` = v_new_received,
           `qty_accepted` = `qty_accepted` + p_accepted_qty,
           `qty_rejected` = `qty_rejected` + v_rejected,
           `status`       = IF(v_new_received >= v_ordered, 'Received', 'Partially Received'),
           `actor_id`     = COALESCE(p_actor_id, `actor_id`)
     WHERE `id` = p_po_id;

    IF p_accepted_qty > 0 THEN
        INSERT INTO `inventory_stock` (`sku`, `warehouse_code`, `on_hand`, `reserved`)
        VALUES (v_sku, v_wh, p_accepted_qty, 0)
        ON DUPLICATE KEY UPDATE `on_hand` = `on_hand` + p_accepted_qty;

        INSERT INTO `stock_moves`
            (`move_type`, `sku`, `warehouse_code`, `quantity`, `unit_cost`,
             `source_document`, `idempotency_key`, `description`, `actor_id`)
        VALUES
            ('Receipt', v_sku, v_wh, p_accepted_qty, v_price,
             p_po_id, v_idem_key,
             CONCAT('Received ', p_received_qty, ' (accepted ', p_accepted_qty, ', rejected ', v_rejected, ') for ', p_po_id),
             p_actor_id);

        IF v_accepted_val > 0 THEN
            SET v_je_number = next_doc_number('JE');
            INSERT INTO `journal_entries`
                (`entry_number`, `source`, `source_document`, `description`,
                 `idempotency_key`, `is_posted`, `actor_id`)
            VALUES
                (v_je_number, 'Purchase', p_po_id,
                 CONCAT('Receipt for ', p_po_id, ': accepted ', p_accepted_qty),
                 CONCAT(v_idem_key, ':JE'), 0, p_actor_id);
            SET v_je_id = LAST_INSERT_ID();

            INSERT INTO `journal_lines` (`entry_id`, `account_code`, `debit`, `credit`, `label`) VALUES
                (v_je_id, '1130', v_accepted_val, 0.00, 'Stock Valuation increase'),
                (v_je_id, '2020', 0.00, v_accepted_val, 'Stock Interim Received');

            UPDATE `journal_entries` SET `is_posted` = 1 WHERE `id` = v_je_id;
        END IF;
    END IF;

    COMMIT;
    SELECT p_po_id AS `po_id`, p_accepted_qty AS `accepted_stock_added`, v_rejected AS `rejected_qty`;
END //

-- ----------------------------------------------------------------------------
-- P11: sp_create_vendor_bill - bill the accepted quantity of a PO (once)
--      Dr 2020 Stock Interim, Dr 1140 VAT Input, Cr 2010 Accounts Payable
-- ----------------------------------------------------------------------------
DROP PROCEDURE IF EXISTS `sp_create_vendor_bill` //
CREATE PROCEDURE `sp_create_vendor_bill`(
    IN  p_po_id     VARCHAR(20),
    IN  p_actor_id  VARCHAR(10),
    OUT p_bill_id   VARCHAR(30)
)
SQL SECURITY INVOKER
BEGIN
    DECLARE v_vendor_id VARCHAR(10)   DEFAULT NULL;
    DECLARE v_accepted  DECIMAL(10,2);
    DECLARE v_price     DECIMAL(15,2);
    DECLARE v_tax_rate  DECIMAL(5,4);
    DECLARE v_billed    TINYINT(1);
    DECLARE v_status    VARCHAR(30);
    DECLARE v_net       DECIMAL(15,2);
    DECLARE v_vat       DECIMAL(15,2);
    DECLARE v_gross     DECIMAL(15,2);
    DECLARE v_idem_key  VARCHAR(100);
    DECLARE v_je_id     BIGINT;
    DECLARE v_je_number VARCHAR(30);

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        SET p_bill_id = NULL;
        RESIGNAL;
    END;

    SET p_bill_id = NULL;
    START TRANSACTION;

    SELECT `vendor_id`, `qty_accepted`, `unit_price`, `tax_rate`, `is_billed`, `status`
      INTO v_vendor_id, v_accepted, v_price, v_tax_rate, v_billed, v_status
      FROM `purchase_orders`
     WHERE `id` = p_po_id
       FOR UPDATE;

    IF v_vendor_id IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Purchase Order not found.';
    END IF;
    IF v_status = 'Cancelled' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cannot bill a cancelled Purchase Order.';
    END IF;
    IF v_billed = 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This Purchase Order has already been billed.';
    END IF;
    IF v_accepted <= 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No accepted quantity available to bill.';
    END IF;

    SET v_net   = ROUND(v_accepted * v_price, 2);
    SET v_vat   = ROUND(v_net * v_tax_rate, 2);
    SET v_gross = v_net + v_vat;

    SET p_bill_id  = next_doc_number('BILL');
    SET v_idem_key = CONCAT(p_po_id, ':BILL:', p_bill_id);

    INSERT INTO `vendor_bills`
        (`id`, `po_id`, `vendor_id`, `net_amount`, `vat_amount`, `gross_amount`,
         `status`, `idempotency_key`, `actor_id`)
    VALUES
        (p_bill_id, p_po_id, v_vendor_id, v_net, v_vat, v_gross,
         'Posted', v_idem_key, p_actor_id);

    UPDATE `purchase_orders` SET `is_billed` = 1 WHERE `id` = p_po_id;

    IF v_gross > 0 THEN
        SET v_je_number = next_doc_number('JE');
        INSERT INTO `journal_entries`
            (`entry_number`, `source`, `source_document`, `description`,
             `idempotency_key`, `is_posted`, `actor_id`)
        VALUES
            (v_je_number, 'Purchase', p_bill_id,
             CONCAT('Vendor bill ', p_bill_id, ' for ', p_po_id),
             CONCAT(v_idem_key, ':JE'), 0, p_actor_id);
        SET v_je_id = LAST_INSERT_ID();

        IF v_net > 0 THEN
            INSERT INTO `journal_lines` (`entry_id`, `account_code`, `debit`, `credit`, `label`) VALUES
                (v_je_id, '2020', v_net, 0.00, 'Stock Interim Received cleared');
        END IF;
        IF v_vat > 0 THEN
            INSERT INTO `journal_lines` (`entry_id`, `account_code`, `debit`, `credit`, `label`) VALUES
                (v_je_id, '1140', v_vat, 0.00, 'VAT Input (PPN Masukan)');
        END IF;
        INSERT INTO `journal_lines` (`entry_id`, `account_code`, `debit`, `credit`, `label`) VALUES
            (v_je_id, '2010', 0.00, v_gross, 'Accounts Payable');

        UPDATE `journal_entries` SET `is_posted` = 1 WHERE `id` = v_je_id;
    END IF;

    COMMIT;
    SELECT p_bill_id AS `vendor_bill_id`, v_net AS `net_amount`, v_vat AS `vat_amount`, v_gross AS `gross_amount`;
END //

-- ----------------------------------------------------------------------------
-- P12: sp_register_vendor_payment - Dr 2010 Accounts Payable, Cr 1010 Bank
-- ----------------------------------------------------------------------------
DROP PROCEDURE IF EXISTS `sp_register_vendor_payment` //
CREATE PROCEDURE `sp_register_vendor_payment`(
    IN p_bill_id   VARCHAR(30),
    IN p_amount    DECIMAL(15,2),
    IN p_actor_id  VARCHAR(10)
)
SQL SECURITY INVOKER
BEGIN
    DECLARE v_gross     DECIMAL(15,2) DEFAULT NULL;
    DECLARE v_paid      DECIMAL(15,2);
    DECLARE v_status    VARCHAR(30);
    DECLARE v_new_paid  DECIMAL(15,2);
    DECLARE v_idem_key  VARCHAR(100);
    DECLARE v_je_id     BIGINT;
    DECLARE v_je_number VARCHAR(30);

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    START TRANSACTION;

    SELECT `gross_amount`, `amount_paid`, `status`
      INTO v_gross, v_paid, v_status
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

    SET v_new_paid = v_paid + p_amount;

    UPDATE `vendor_bills`
       SET `amount_paid` = v_new_paid,
           `status`      = IF(v_new_paid >= v_gross, 'Paid', 'Partial'),
           `actor_id`    = COALESCE(p_actor_id, `actor_id`)
     WHERE `id` = p_bill_id;

    SET v_idem_key  = CONCAT(p_bill_id, ':PAY:', v_new_paid);
    SET v_je_number = next_doc_number('JE');
    INSERT INTO `journal_entries`
        (`entry_number`, `source`, `source_document`, `description`,
         `idempotency_key`, `is_posted`, `actor_id`)
    VALUES
        (v_je_number, 'Payment', p_bill_id,
         CONCAT('Payment made for ', p_bill_id, ': ', p_amount),
         v_idem_key, 0, p_actor_id);
    SET v_je_id = LAST_INSERT_ID();

    INSERT INTO `journal_lines` (`entry_id`, `account_code`, `debit`, `credit`, `label`) VALUES
        (v_je_id, '2010', p_amount, 0.00, 'Accounts Payable reduction'),
        (v_je_id, '1010', 0.00, p_amount, 'Bank payment');

    UPDATE `journal_entries` SET `is_posted` = 1 WHERE `id` = v_je_id;

    COMMIT;
    SELECT p_bill_id AS `vendor_bill_id`, p_amount AS `payment_made`,
           (v_gross - v_new_paid) AS `remaining_balance`;
END //

DELIMITER ;

-- ============================================================================
-- SECTION 4. VIEWS - real-time analytics (SR-17). v_inventory_available is in 002.
-- ============================================================================
DROP VIEW IF EXISTS `v_trial_balance`;
CREATE SQL SECURITY INVOKER VIEW `v_trial_balance` AS
SELECT
    a.`code`,
    a.`name`,
    a.`account_type`,
    COALESCE(SUM(CASE WHEN je.`is_posted` = 1 THEN jl.`debit`  ELSE 0 END), 0.00) AS `total_debit`,
    COALESCE(SUM(CASE WHEN je.`is_posted` = 1 THEN jl.`credit` ELSE 0 END), 0.00) AS `total_credit`,
    ROUND(COALESCE(SUM(CASE WHEN je.`is_posted` = 1 THEN jl.`debit` - jl.`credit` ELSE 0 END), 0.00), 2) AS `balance`
FROM `chart_of_accounts` a
LEFT JOIN `journal_lines`   jl ON jl.`account_code` = a.`code`
LEFT JOIN `journal_entries` je ON je.`id` = jl.`entry_id`
GROUP BY a.`code`, a.`name`, a.`account_type`;

DROP VIEW IF EXISTS `v_dashboard_kpi`;
CREATE SQL SECURITY INVOKER VIEW `v_dashboard_kpi` AS
SELECT
    -- Physical stock valuation = on hand x standard cost
    (SELECT COALESCE(SUM(ROUND(i.`on_hand` * p.`standard_cost`, 2)), 0.00)
       FROM `inventory_stock` i
       JOIN `products` p ON p.`sku` = i.`sku`)                                  AS `stock_valuation`,
    -- Accounts Receivable = open invoices - validated credit notes
    ((SELECT COALESCE(SUM(`gross_amount` - `amount_paid`), 0.00)
        FROM `invoices` WHERE `status` IN ('Posted', 'Partial'))
     - (SELECT COALESCE(SUM(`gross_amount`), 0.00)
          FROM `credit_notes` WHERE `status` = 'Return Validated'))             AS `accounts_receivable`,
    -- Accounts Payable = open vendor bills
    (SELECT COALESCE(SUM(`gross_amount` - `amount_paid`), 0.00)
       FROM `vendor_bills` WHERE `status` IN ('Posted', 'Partial'))             AS `accounts_payable`,
    -- Bank (1010), Sales (4010) and COGS (5010) straight from posted journals
    (SELECT COALESCE(SUM(jl.`debit` - jl.`credit`), 0.00)
       FROM `journal_lines` jl
       JOIN `journal_entries` je ON je.`id` = jl.`entry_id` AND je.`is_posted` = 1
      WHERE jl.`account_code` = '1010')                                         AS `bank_balance`,
    (SELECT COALESCE(SUM(jl.`credit` - jl.`debit`), 0.00)
       FROM `journal_lines` jl
       JOIN `journal_entries` je ON je.`id` = jl.`entry_id` AND je.`is_posted` = 1
      WHERE jl.`account_code` = '4010')                                         AS `total_sales`,
    (SELECT COALESCE(SUM(jl.`debit` - jl.`credit`), 0.00)
       FROM `journal_lines` jl
       JOIN `journal_entries` je ON je.`id` = jl.`entry_id` AND je.`is_posted` = 1
      WHERE jl.`account_code` = '5010')                                         AS `total_cogs`;

DROP VIEW IF EXISTS `v_sales_analysis`;
CREATE SQL SECURITY INVOKER VIEW `v_sales_analysis` AS
SELECT
    so.`id`                                              AS `so_number`,
    c.`name`                                             AS `customer_name`,
    sol.`sku`,
    p.`name`                                             AS `product_name`,
    sol.`qty`                                            AS `qty_ordered`,
    sol.`qty_delivered`,
    sol.`qty_returned`,
    sol.`unit_price`,
    sol.`discount_pct`,
    sol.`subtotal`                                       AS `net_amount`,
    ROUND(sol.`subtotal` * 0.11, 2)                      AS `vat_amount`,
    ROUND(sol.`subtotal` * 1.11, 2)                      AS `gross_amount`,
    so.`status`,
    so.`created_at`
FROM `sales_orders` so
JOIN `contacts` c ON c.`id` = so.`customer_id`
JOIN `sales_order_lines` sol ON sol.`so_id` = so.`id`
JOIN `products` p ON p.`sku` = sol.`sku`;

-- ----------------------------------------------------------------------------
-- Restore session settings
-- ----------------------------------------------------------------------------
SET SQL_MODE = @OLD_SQL_MODE;

-- ----------------------------------------------------------------------------
-- QUICK SMOKE TESTS (run manually after 004_seed_data.sql; all commented out)
-- ----------------------------------------------------------------------------
-- CALL sp_confirm_sales_order('C003', 'FG-AR-100', 'WH-PKU-FG', 2, 5, 'U002', @so);
-- CALL sp_deliver_sales_order(@so, NULL, 'U003');
-- CALL sp_create_invoice(@so, 'U005', @inv);
-- CALL sp_register_payment(@inv, 10000.00, 'U005');
-- SELECT * FROM v_inventory_available;  SELECT * FROM v_trial_balance;  SELECT * FROM v_dashboard_kpi;s