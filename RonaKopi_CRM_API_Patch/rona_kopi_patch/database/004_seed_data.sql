USE `db_erp_rona`;

-- ============================================================================
-- PT RONA KOPI RIAU - ERP DATABASE (MariaDB 10.4+ / phpMyAdmin)
-- File    : 004_seed_data.sql
-- Purpose : Baseline (opening) data for FY2026
-- Requires: 001, 002 and 003 already executed (this file uses the triggers
--           and tables created there; run strictly in order 001 -> 004)
--
-- Opening position (all figures in Rupiah):
--   Stock Valuation 1130 .......... 19.086.000   (15 SKUs, 3 warehouses)
--   Bank 1010 ..................... 20.000.000
--   Accounts Receivable 1100 ......  1.110.000   (INV/2025/0001, customer C002)
--   --------------------------------------------
--   Total Debit ................... 40.196.000
--   Accounts Payable 2010 ......... .   555.000   (BILL/2025/0001, vendor V03)
--   Opening Equity 3010 ........... 39.641.000
--   --------------------------------------------
--   Total Credit .................. 40.196.000
--
-- WARNING : This script EMPTIES every table it seeds (TRUNCATE) and then
--           re-inserts the baseline. Use on a development / fresh database
--           only. Do NOT re-run on a database that holds real transactions.
-- ============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET @OLD_FOREIGN_KEY_CHECKS = @@FOREIGN_KEY_CHECKS;
SET @OLD_SQL_MODE = @@SQL_MODE;
SET SQL_MODE = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION';

-- ----------------------------------------------------------------------------
-- S0. RESET (foreign keys off only while truncating; they are ON for inserts
--     so every seeded row is validated against its parent)
-- ----------------------------------------------------------------------------
SET FOREIGN_KEY_CHECKS = 0;
TRUNCATE TABLE `issue_attachments`;
TRUNCATE TABLE `issue_logs_audit`;
TRUNCATE TABLE `issues_tickets`;
TRUNCATE TABLE `audit_trail`;
TRUNCATE TABLE `journal_lines`;
TRUNCATE TABLE `journal_entries`;
TRUNCATE TABLE `internal_transfers`;
TRUNCATE TABLE `credit_notes`;
TRUNCATE TABLE `vendor_bills`;
TRUNCATE TABLE `invoices`;
TRUNCATE TABLE `manufacturing_orders`;
TRUNCATE TABLE `purchase_orders`;
TRUNCATE TABLE `sales_order_lines`;
TRUNCATE TABLE `sales_orders`;
TRUNCATE TABLE `stock_moves`;
TRUNCATE TABLE `bom_lines`;
TRUNCATE TABLE `bom_headers`;
TRUNCATE TABLE `inventory_stock`;
TRUNCATE TABLE `products`;
TRUNCATE TABLE `warehouses`;
TRUNCATE TABLE `contacts`;
TRUNCATE TABLE `tax_rates`;
TRUNCATE TABLE `chart_of_accounts`;
TRUNCATE TABLE `users`;
TRUNCATE TABLE `roles`;
TRUNCATE TABLE `sr_types`;
TRUNCATE TABLE `sr_categories`;
TRUNCATE TABLE `document_sequences`;
SET FOREIGN_KEY_CHECKS = 1;

-- ----------------------------------------------------------------------------
-- S1. DOCUMENT SEQUENCES (consumed by next_doc_number() in 003)
--     SO and PO continue after the baseline documents SO00007 / PO00007.
--     JE continues after the opening journal entry JE/2026/000001.
-- ----------------------------------------------------------------------------
INSERT INTO `document_sequences` (`prefix`, `description`, `next_number`, `pad_length`, `fiscal_year`) VALUES
    ('SO',   'Sales Order',          8, 5, 2026),
    ('PO',   'Purchase Order',       8, 5, 2026),
    ('INV',  'Customer Invoice',     1, 4, 2026),
    ('MO',   'Manufacturing Order',  1, 5, 2026),
    ('BILL', 'Vendor Bill',          1, 4, 2026),
    ('MJE',  'Manual Journal Entry', 1, 4, 2026),
    ('CN',   'Credit Note',          1, 4, 2026),
    ('TRF',  'Internal Transfer',    1, 5, 2026),
    ('JE',   'Journal Entry',        2, 6, 2026),
    ('TKT',  'Issue Ticket',         1, 5, 2026);

-- ----------------------------------------------------------------------------
-- S2. SR REGISTRY (rules referenced by the triggers and procedures in 003)
-- ----------------------------------------------------------------------------
INSERT INTO `sr_categories` (`code`, `name`, `description`, `sort_order`) VALUES
    ('INVENTORY',  'Inventory Management',       'Stock control, reservations, transfers', 1),
    ('SALES',      'Sales and Distribution',     'Sales orders, delivery, invoicing, returns', 2),
    ('PURCHASING', 'Purchasing',                 'Purchase orders, receipts, QC, vendor bills', 3),
    ('PRODUCTION', 'Manufacturing',              'BOM consumption and finished goods production', 4),
    ('ACCOUNTING', 'Accounting and Finance',     'Double-entry journals, AR, AP, dashboard accuracy', 5),
    ('COMPLIANCE', 'Compliance and Audit',       'Document uniqueness, idempotency, audit trail', 6);

INSERT INTO `sr_types`
    (`code`, `category_id`, `name`, `description`, `severity_level`, `impact_modules`,
     `default_sla_hours`, `validation_rules`, `enforcement_type`)
VALUES
('SR-04', (SELECT `id` FROM `sr_categories` WHERE `code` = 'INVENTORY'),
 'No physical negative stock',
 'On Hand can never be negative and a delivery or consumption can never exceed physical stock.',
 1, '["Inventory","Sales","Manufacturing"]', 4,
 '{"rule":"on_hand >= 0","layers":["CHECK constraint","trigger trg_inventory_stock_bi/bu","procedure guards"]}', 'Hard'),
('SR-07', (SELECT `id` FROM `sr_categories` WHERE `code` = 'SALES'),
 'Sales discount cap',
 'A sales order discount must be between 0 and 10 percent.',
 3, '["Sales"]', 24,
 '{"rule":"0 <= discount_pct <= 10","layers":["sp_confirm_sales_order"]}', 'Hard'),
('SR-08', (SELECT `id` FROM `sr_categories` WHERE `code` = 'SALES'),
 'Customer credit limit',
 'Unpaid invoices plus open order value plus the new order may not exceed the customer credit limit.',
 2, '["Sales","Accounting"]', 8,
 '{"rule":"fn_customer_exposure + new_gross <= credit_limit","layers":["sp_confirm_sales_order"]}', 'Hard'),
('SR-09', (SELECT `id` FROM `sr_categories` WHERE `code` = 'INVENTORY'),
 'Stock reservation',
 'Reserved stock can never exceed On Hand. A reservation lowers Available, not On Hand; delivery lowers both.',
 2, '["Inventory","Sales"]', 8,
 '{"rule":"reserved <= on_hand","layers":["CHECK constraint","trigger trg_inventory_stock_bi/bu","sp_confirm_sales_order","sp_deliver_sales_order"]}', 'Hard'),
('SR-10', (SELECT `id` FROM `sr_categories` WHERE `code` = 'PURCHASING'),
 'Purchase receipt QC split',
 'Only accepted quantity enters stock and is billed; accepted plus rejected may not exceed received.',
 3, '["Purchase","Inventory"]', 24,
 '{"rule":"qty_accepted + qty_rejected <= qty_received","layers":["CHECK chk_po_qc_split","sp_receive_purchase_order"]}', 'Hard'),
('SR-11', (SELECT `id` FROM `sr_categories` WHERE `code` = 'PRODUCTION'),
 'BOM-driven consumption',
 'Production consumes components strictly according to the active BOM of the finished product.',
 2, '["Manufacturing","Inventory"]', 8,
 '{"rule":"consume = qty_per_unit * qty_to_produce","layers":["sp_execute_manufacturing_order"]}', 'Hard'),
('SR-12', (SELECT `id` FROM `sr_categories` WHERE `code` = 'PRODUCTION'),
 'Idempotent production posting',
 'A Manufacturing Order posts consumption, finished goods receipt and journal exactly once.',
 1, '["Manufacturing","Inventory","Accounting"]', 4,
 '{"rule":"is_produced may go 0 to 1 once, together with status Done","layers":["CHECK chk_mo_done_matches_flag","triggers trg_mo_bi/bu/bd","UNIQUE idempotency_key"]}', 'Hard'),
('SR-13', (SELECT `id` FROM `sr_categories` WHERE `code` = 'SALES'),
 'Sales return limit',
 'A validated return cannot exceed delivered quantity not yet returned; a credit note reverses AR, revenue and VAT.',
 2, '["Sales","Inventory","Accounting"]', 8,
 '{"rule":"qty_returned <= qty_delivered","layers":["CHECK chk_so_returned_range","trigger trg_sales_orders_bu","sp_validate_return"]}', 'Hard'),
('SR-15', (SELECT `id` FROM `sr_categories` WHERE `code` = 'INVENTORY'),
 'Zero-sum internal transfer',
 'A transfer moves On Hand between two different warehouses without changing company-wide quantity, valuation or revenue.',
 3, '["Inventory"]', 24,
 '{"rule":"from_warehouse <> to_warehouse; total on_hand unchanged","layers":["CHECK chk_trf_diff_wh","trigger trg_internal_transfers_bi","sp_internal_transfer"]}', 'Hard'),
('SR-16', (SELECT `id` FROM `sr_categories` WHERE `code` = 'COMPLIANCE'),
 'Audit trail and document uniqueness',
 'Documents get unique gap-controlled numbers; stock moves and posted journals are immutable; status changes are logged with old and new state.',
 1, '["Sales","Purchase","Inventory","Manufacturing","Accounting"]', 4,
 '{"rule":"unique numbers + immutable ledgers + audit rows","layers":["next_doc_number","triggers trg_stock_moves_bu/bd","audit triggers on status change"]}', 'Hard'),
('SR-17', (SELECT `id` FROM `sr_categories` WHERE `code` = 'ACCOUNTING'),
 'Balanced ledger and dashboard accuracy',
 'Every journal entry balances before posting and is immutable afterwards; dashboard KPIs are computed from source documents.',
 1, '["Accounting","Sales","Purchase","Inventory"]', 8,
 '{"rule":"sum(debit) = sum(credit)","layers":["trigger trg_journal_entries_bu","views v_trial_balance, v_dashboard_kpi"]}', 'Hard'),
('SR-21', (SELECT `id` FROM `sr_categories` WHERE `code` = 'COMPLIANCE'),
 'Idempotent posting',
 'Every posting document carries a unique, non-blank idempotency_key so a repeated request cannot create a second stock move or journal.',
 1, '["Sales","Purchase","Inventory","Manufacturing","Accounting"]', 4,
 '{"rule":"idempotency_key UNIQUE and NOT blank","layers":["UNIQUE keys","BEFORE INSERT triggers"]}', 'Hard');

-- ----------------------------------------------------------------------------
-- S3. ROLES AND USERS (RBAC)
-- ----------------------------------------------------------------------------
INSERT INTO `roles` (`code`, `name`, `description`, `default_modules`, `is_system`) VALUES
    ('Master',      'Master',      'Full access to every module',   '["sales","purchase","inventory","manufacturing","accounting","dashboard","products","contacts","employees"]', 1),
    ('Sales',       'Sales',       'Sales orders and customers',    '["sales","contacts"]', 1),
    ('Warehouse',   'Warehouse',   'Stock and goods receipt',       '["inventory","purchase"]', 1),
    ('Procurement', 'Procurement', 'Purchasing and vendors',        '["purchase","products","contacts"]', 1),
    ('Finance',     'Finance',     'Accounting and dashboard',      '["accounting","dashboard","contacts"]', 1),
    ('Production',  'Production',  'Manufacturing and stock',       '["manufacturing","inventory"]', 1);

INSERT INTO `users` (`id`, `name`, `role`, `allowed_modules`) VALUES
    ('U001', 'Master Account', 'Master',      '["sales","purchase","inventory","manufacturing","accounting","dashboard","products","contacts","employees"]'),
    ('U002', 'Dina Putri',     'Sales',       '["sales","contacts"]'),
    ('U003', 'Fajar Pratama',  'Warehouse',   '["inventory","purchase"]'),
    ('U004', 'Sari Amelia',    'Procurement', '["purchase","products","contacts"]'),
    ('U005', 'Rizal Akbar',    'Finance',     '["accounting","dashboard","contacts"]'),
    ('U006', 'Nadia Putri',    'Production',  '["manufacturing","inventory"]');

-- ----------------------------------------------------------------------------
-- S4. CHART OF ACCOUNTS
--     2020 Stock Interim Received is posted by sp_receive_purchase_order and
--     cleared by sp_create_vendor_bill, so it must exist.
-- ----------------------------------------------------------------------------
INSERT INTO `chart_of_accounts` (`code`, `name`, `account_type`, `is_reconcilable`, `description`) VALUES
    ('1010', 'Bank',                   'Asset',     1, 'Operating bank account'),
    ('1100', 'Accounts Receivable',    'Asset',     1, 'Customer invoices not yet paid'),
    ('1130', 'Stock Valuation',        'Asset',     0, 'Inventory at standard cost'),
    ('1140', 'VAT Input',              'Asset',     0, 'PPN Masukan - creditable purchase VAT'),
    ('1200', 'Work in Progress',       'Asset',     0, 'Production in progress'),
    ('2010', 'Accounts Payable',       'Liability', 1, 'Vendor bills not yet paid'),
    ('2020', 'Stock Interim Received', 'Liability', 0, 'Goods received, vendor bill not yet posted'),
    ('2030', 'VAT Output',             'Liability', 0, 'PPN Keluaran - sales VAT payable'),
    ('3010', 'Opening Equity',         'Equity',    0, 'Opening balance equity'),
    ('4010', 'Sales Revenue',          'Revenue',   0, 'Net sales'),
    ('5010', 'Cost of Goods Sold',     'Expense',   0, 'Standard cost of delivered goods'),
    ('5110', 'Purchase Price Variance','Expense',   0, 'PPV - purchase price vs standard cost');

INSERT INTO `tax_rates` (`code`, `name`, `rate`, `tax_type`, `account_code`) VALUES
    ('PPN-OUT', 'PPN Keluaran 11%', 0.1100, 'Sales',    '2030'),
    ('PPN-IN',  'PPN Masukan 11%',  0.1100, 'Purchase', '1140');

-- ----------------------------------------------------------------------------
-- S5. WAREHOUSES
-- ----------------------------------------------------------------------------
INSERT INTO `warehouses` (`code`, `name`, `location_type`, `city`) VALUES
    ('WH-PKU-RAW', 'Gudang Bahan Baku Pekanbaru',   'Internal', 'Pekanbaru'),
    ('WH-PKU-FG',  'Gudang Produk Jadi Pekanbaru',  'Internal', 'Pekanbaru'),
    ('WH-DUM-FG',  'Gudang Distribusi Dumai',       'Internal', 'Dumai');

-- ----------------------------------------------------------------------------
-- S6. CONTACTS
--     C001-C003 and V01-V03 come from the ERP specification.
--     C004-C006 and V04 are placeholder partners: replace with real data.
-- ----------------------------------------------------------------------------
INSERT INTO `contacts` (`id`, `name`, `contact_type`, `city`, `credit_limit`, `payment_terms`) VALUES
    ('C001', 'Toko Oleh-Oleh Lancang Kuning', 'Customer', 'Pekanbaru', 1500000.00, 'NET 14'),
    ('C002', 'CV Kopi Pelita Riau',           'Customer', 'Pekanbaru', 3000000.00, 'NET 30'),
    ('C003', 'Kafe Muara Rasa',               'Customer', 'Dumai',     2000000.00, 'NET 14'),
    ('C004', 'Minimarket Berkah Dumai',       'Customer', 'Dumai',     2500000.00, 'NET 14'),
    ('C005', 'Hotel Pesisir Indah',           'Customer', 'Pekanbaru', 4000000.00, 'NET 30'),
    ('C006', 'Warung Kopi Tepian Siak',       'Customer', 'Pekanbaru', 1000000.00, 'NET 7'),
    ('V01',  'Koperasi Arabika Gayo',         'Vendor',   'Aceh Tengah', 0.00, 'NET 14'),
    ('V02',  'CV Robusta Kerinci',            'Vendor',   'Kerinci',     0.00, 'NET 14'),
    ('V03',  'PT Kemasan Sumatra',            'Vendor',   'Medan',       0.00, 'NET 30'),
    ('V04',  'CV Cetak Label Andalas',        'Vendor',   'Padang',      0.00, 'NET 14');

-- ----------------------------------------------------------------------------
-- S7. PRODUCTS (15 SKUs). Standard cost of every finished good equals its
--     component cost: RM kg-cost x kg + pouch + label (LB-STD 2.000).
--     is_saleable is a generated column and is not inserted.
-- ----------------------------------------------------------------------------
INSERT INTO `products` (`sku`, `name`, `product_type`, `uom`, `standard_cost`, `sales_price`) VALUES
    ('FG-AR-100', 'Arabika Gayo Bubuk 100g',    'Finished Good', 'pcs', 12000.00, 24000.00),
    ('FG-AR-200', 'Arabika Gayo Bubuk 200g',    'Finished Good', 'pcs', 22000.00, 40000.00),
    ('FG-AR-500', 'Arabika Gayo Bubuk 500g',    'Finished Good', 'pcs', 48000.00, 85000.00),
    ('FG-RB-100', 'Robusta Kerinci Bubuk 100g', 'Finished Good', 'pcs', 10000.00, 20000.00),
    ('FG-RB-200', 'Robusta Kerinci Bubuk 200g', 'Finished Good', 'pcs', 18000.00, 34000.00),
    ('FG-RB-500', 'Robusta Kerinci Bubuk 500g', 'Finished Good', 'pcs', 38000.00, 70000.00),
    ('FG-BL-100', 'Blend Riau Bubuk 100g',      'Finished Good', 'pcs', 11000.00, 22000.00),
    ('FG-BL-200', 'Blend Riau Bubuk 200g',      'Finished Good', 'pcs', 20000.00, 37000.00),
    ('FG-BL-500', 'Blend Riau Bubuk 500g',      'Finished Good', 'pcs', 43000.00, 78000.00),
    ('RM-AR-KG',  'Biji Arabika Sangrai (kg)',  'Raw Material',  'kg',  80000.00,     0.00),
    ('RM-RB-KG',  'Biji Robusta Sangrai (kg)',  'Raw Material',  'kg',  60000.00,     0.00),
    ('PK-100',    'Pouch Kemasan 100g (pcs)',   'Packaging',     'pcs',  2000.00,     0.00),
    ('PK-200',    'Pouch Kemasan 200g (pcs)',   'Packaging',     'pcs',  4000.00,     0.00),
    ('PK-500',    'Pouch Kemasan 500g (pcs)',   'Packaging',     'pcs',  6000.00,     0.00),
    ('LB-STD',    'Label Cetak Merek (pcs)',    'Packaging',     'pcs',  2000.00,     0.00);

-- ----------------------------------------------------------------------------
-- S8. OPENING INVENTORY (on_hand per SKU x warehouse). Total valuation at
--     standard cost = Rp 19.086.000 (checked at the end of this file).
--     Only FG-AR-200 at WH-PKU-FG carries a reservation (SO00007, 5 pcs).
-- ----------------------------------------------------------------------------
INSERT INTO `inventory_stock` (`sku`, `warehouse_code`, `on_hand`, `reserved`) VALUES
    -- WH-PKU-RAW : raw material and packaging
    ('RM-AR-KG',  'WH-PKU-RAW',  50.0000, 0.0000),
    ('RM-RB-KG',  'WH-PKU-RAW',  60.0000, 0.0000),
    ('PK-100',    'WH-PKU-RAW', 250.0000, 0.0000),
    ('PK-200',    'WH-PKU-RAW', 100.0000, 0.0000),
    ('PK-500',    'WH-PKU-RAW', 100.0000, 0.0000),
    ('LB-STD',    'WH-PKU-RAW', 500.0000, 0.0000),
    -- WH-PKU-FG : finished goods Pekanbaru
    ('FG-AR-100', 'WH-PKU-FG',   35.0000, 0.0000),
    ('FG-AR-200', 'WH-PKU-FG',   40.0000, 5.0000),
    ('FG-AR-500', 'WH-PKU-FG',   34.0000, 0.0000),
    ('FG-RB-100', 'WH-PKU-FG',   42.0000, 0.0000),
    ('FG-RB-200', 'WH-PKU-FG',   50.0000, 0.0000),
    ('FG-RB-500', 'WH-PKU-FG',   14.0000, 0.0000),
    ('FG-BL-100', 'WH-PKU-FG',   50.0000, 0.0000),
    ('FG-BL-200', 'WH-PKU-FG',   44.0000, 0.0000),
    ('FG-BL-500', 'WH-PKU-FG',   20.0000, 0.0000),
    -- WH-DUM-FG : finished goods Dumai
    ('FG-AR-100', 'WH-DUM-FG',   40.0000, 0.0000),
    ('FG-AR-200', 'WH-DUM-FG',   34.0000, 0.0000),
    ('FG-RB-200', 'WH-DUM-FG',   38.0000, 0.0000);

-- Opening stock moves: one positive Adjustment per stock row, so the stock
-- ledger reconciles with inventory_stock from day one (SR-16 traceability).
INSERT INTO `stock_moves`
    (`move_type`, `sku`, `warehouse_code`, `quantity`, `unit_cost`,
     `source_document`, `idempotency_key`, `description`, `actor_id`, `created_at`)
SELECT 'Adjustment', i.`sku`, i.`warehouse_code`, i.`on_hand`, p.`standard_cost`,
       'OPENING-2026', CONCAT('OPENING:', i.`sku`, ':', i.`warehouse_code`),
       'Opening stock balance FY2026', 'U001', '2026-01-01 00:00:00'
  FROM `inventory_stock` i
  JOIN `products` p ON p.`sku` = i.`sku`
 ORDER BY i.`id`;

-- ----------------------------------------------------------------------------
-- S9. BILL OF MATERIALS - FG-AR-200 (per 1 pcs)
--     0.2 kg RM-AR-KG @80.000 = 16.000 + PK-200 4.000 + LB-STD 2.000 = 22.000
-- ----------------------------------------------------------------------------
INSERT INTO `bom_headers` (`id`, `finished_sku`, `name`, `output_qty`) VALUES
    (1, 'FG-AR-200', 'BOM Arabika Gayo Bubuk 200g', 1.0000);

INSERT INTO `bom_lines` (`bom_id`, `component_sku`, `qty_per_unit`) VALUES
    (1, 'RM-AR-KG', 0.2000),
    (1, 'PK-200',   1.0000),
    (1, 'LB-STD',   1.0000);

-- ----------------------------------------------------------------------------
-- S10. OPENING JOURNAL ENTRY JE/2026/000001
--      Created as a draft, lines added, then posted. The trigger in 003
--      refuses to post unless Debit = Credit (SR-17).
-- ----------------------------------------------------------------------------
INSERT INTO `journal_entries`
    (`entry_number`, `source`, `source_document`, `description`,
     `idempotency_key`, `is_posted`, `actor_id`, `created_at`)
VALUES
    ('JE/2026/000001', 'Opening', 'OPENING-2026',
     'Opening balance PT Rona Kopi Riau FY2026', 'OPENING:2026:JE', 0, 'U001', '2026-01-01 00:00:00');

SET @opening_je = LAST_INSERT_ID();

INSERT INTO `journal_lines` (`entry_id`, `account_code`, `debit`, `credit`, `label`, `created_at`) VALUES
    (@opening_je, '1130', 19086000.00,        0.00, 'Stock Valuation - opening inventory',    '2026-01-01 00:00:00'),
    (@opening_je, '1010', 20000000.00,        0.00, 'Bank - opening balance',                 '2026-01-01 00:00:00'),
    (@opening_je, '1100',  1110000.00,        0.00, 'Accounts Receivable - INV/2025/0001 (C002)', '2026-01-01 00:00:00'),
    (@opening_je, '2010',        0.00,   555000.00, 'Accounts Payable - BILL/2025/0001 (V03)',    '2026-01-01 00:00:00'),
    (@opening_je, '3010',        0.00, 39641000.00, 'Opening Equity',                         '2026-01-01 00:00:00');

UPDATE `journal_entries`
   SET `is_posted` = 1, `posted_at` = '2026-01-01 00:00:00'
 WHERE `id` = @opening_je;

-- ----------------------------------------------------------------------------
-- S11. BASELINE DOCUMENTS
--      SO00007 : open Sales Order, C001, 5 pcs FG-AR-200, reserved
--      SO00006 + INV/2025/0001 : prior-period delivery to C002, still unpaid
--                (sub-ledger of the opening AR 1.110.000 = 1.000.000 + 11% VAT)
--      PO00007 + BILL/2025/0001 : prior-period purchase from V03, received,
--                billed and unpaid (sub-ledger of the opening AP 555.000
--                = 500.000 + 11% VAT). Its stock is inside the opening stock.
-- ----------------------------------------------------------------------------
INSERT INTO `sales_orders`
    (`id`, `customer_id`, `warehouse_code`, `total_amount`, `tax_amount`, `gross_amount`,
     `status`, `actor_id`, `confirmed_at`, `created_at`)
VALUES
    ('SO00006', 'C002', 'WH-PKU-FG', 1000000.00, 110000.00, 1110000.00,
     'Completed', 'U002', '2025-12-20 09:00:00', '2025-12-20 09:00:00'),
    ('SO00007', 'C001', 'WH-PKU-FG',  200000.00,  22000.00,  222000.00,
     'Sales Order', 'U002', '2026-10-30 09:00:00', '2026-10-30 09:00:00');

INSERT INTO `sales_order_lines`
    (`so_id`, `sku`, `qty`, `qty_delivered`, `qty_returned`,
     `unit_price`, `discount_pct`, `subtotal`, `created_at`)
VALUES
    ('SO00006', 'FG-AR-200', 25.00, 25.00, 0.00,
     40000.00, 0.00, 1000000.00, '2025-12-20 09:00:00'),
    ('SO00007', 'FG-AR-200',  5.00,  0.00, 0.00,
     40000.00, 0.00,  200000.00, '2026-10-30 09:00:00');

INSERT INTO `stock_moves`
    (`move_type`, `sku`, `warehouse_code`, `quantity`, `unit_cost`,
     `source_document`, `idempotency_key`, `description`, `actor_id`, `created_at`)
VALUES
    ('Reservation', 'FG-AR-200', 'WH-PKU-FG', 5.0000, 22000.00,
     'SO00007', 'SO00007:RESERVE', 'Reserved 5 of FG-AR-200 for SO00007', 'U002', '2026-10-30 09:00:00');

INSERT INTO `invoices`
    (`id`, `so_id`, `customer_id`, `qty_invoiced`, `net_amount`, `vat_amount`, `gross_amount`,
     `amount_paid`, `status`, `idempotency_key`, `actor_id`, `posted_at`, `created_at`)
VALUES
    ('INV/2025/0001', 'SO00006', 'C002', 25.00, 1000000.00, 110000.00, 1110000.00,
     0.00, 'Posted', 'SO00006:INV:INV/2025/0001', 'U005', '2025-12-20 10:00:00', '2025-12-20 10:00:00');

INSERT INTO `purchase_orders`
    (`id`, `vendor_id`, `sku`, `warehouse_code`, `qty_ordered`, `qty_received`, `qty_accepted`, `qty_rejected`,
     `unit_price`, `tax_rate`, `status`, `is_billed`, `actor_id`, `confirmed_at`, `created_at`)
VALUES
    ('PO00007', 'V03', 'PK-100', 'WH-PKU-RAW', 250.00, 250.00, 250.00, 0.00,
     2000.00, 0.1100, 'Received', 1, 'U004', '2025-12-15 09:00:00', '2025-12-15 09:00:00');

INSERT INTO `vendor_bills`
    (`id`, `po_id`, `vendor_id`, `net_amount`, `vat_amount`, `gross_amount`,
     `amount_paid`, `status`, `idempotency_key`, `actor_id`, `posted_at`, `created_at`)
VALUES
    ('BILL/2025/0001', 'PO00007', 'V03', 500000.00, 55000.00, 555000.00,
     0.00, 'Posted', 'PO00007:BILL:BILL/2025/0001', 'U005', '2025-12-22 10:00:00', '2025-12-22 10:00:00');

-- Audit trail rows for the baseline documents (SR-16)
INSERT INTO `audit_trail`
    (`table_name`, `record_id`, `action`, `old_state`, `new_state`, `changed_fields`, `actor_id`, `source_document`, `created_at`)
VALUES
    ('sales_orders',    'SO00006',        'INSERT', NULL, JSON_OBJECT('status', 'Completed',   'qty_ordered', 25, 'qty_delivered', 25), JSON_ARRAY('status', 'qty_ordered', 'qty_delivered'), 'U002', 'SO00006',        '2025-12-20 09:00:00'),
    ('invoices',        'INV/2025/0001',  'INSERT', NULL, JSON_OBJECT('status', 'Posted',      'gross_amount', 1110000),                   JSON_ARRAY('status', 'gross_amount'),                'U005', 'SO00006',        '2025-12-20 10:00:00'),
    ('purchase_orders', 'PO00007',        'INSERT', NULL, JSON_OBJECT('status', 'Received',    'qty_received', 250, 'is_billed', 1),       JSON_ARRAY('status', 'qty_received', 'is_billed'),   'U004', 'PO00007',        '2025-12-15 09:00:00'),
    ('vendor_bills',    'BILL/2025/0001', 'INSERT', NULL, JSON_OBJECT('status', 'Posted',      'gross_amount', 555000),                    JSON_ARRAY('status', 'gross_amount'),                'U005', 'PO00007',        '2025-12-22 10:00:00'),
    ('sales_orders',    'SO00007',        'INSERT', NULL, JSON_OBJECT('status', 'Sales Order', 'qty_ordered', 5, 'qty_delivered', 0),      JSON_ARRAY('status', 'qty_ordered', 'qty_delivered'), 'U002', 'SO00007',        '2026-10-30 09:00:00');

-- ----------------------------------------------------------------------------
-- S12. SELF-CHECK - every row below must show ok = 1
-- ----------------------------------------------------------------------------
SELECT 'Stock valuation = 19.086.000'  AS `check_name`,
       (SELECT `stock_valuation` FROM `v_dashboard_kpi`) = 19086000.00 AS `ok`
UNION ALL
SELECT 'Journal 1130 = stock valuation',
       (SELECT `balance` FROM `v_trial_balance` WHERE `code` = '1130') = (SELECT `stock_valuation` FROM `v_dashboard_kpi`)
UNION ALL
SELECT 'Opening journal Debit = Credit = 40.196.000',
       (SELECT SUM(`debit`) FROM `journal_lines`) = 40196000.00
   AND (SELECT SUM(`credit`) FROM `journal_lines`) = 40196000.00
UNION ALL
SELECT 'AR sub-ledger = journal 1100 = 1.110.000',
       (SELECT `accounts_receivable` FROM `v_dashboard_kpi`) = 1110000.00
   AND (SELECT `balance` FROM `v_trial_balance` WHERE `code` = '1100') = 1110000.00
UNION ALL
SELECT 'AP sub-ledger = journal 2010 = 555.000',
       (SELECT `accounts_payable` FROM `v_dashboard_kpi`) = 555000.00
   AND (SELECT `balance` FROM `v_trial_balance` WHERE `code` = '2010') = -555000.00
UNION ALL
SELECT 'Bank = 20.000.000',
       (SELECT `bank_balance` FROM `v_dashboard_kpi`) = 20000000.00
UNION ALL
SELECT 'Opening stock moves = inventory On Hand',
       (SELECT COALESCE(SUM(`quantity`), 0) FROM `stock_moves` WHERE `move_type` = 'Adjustment')
     = (SELECT SUM(`on_hand`) FROM `inventory_stock`)
UNION ALL
SELECT 'Reserved total = 5 (SO00007 only)',
       (SELECT SUM(`reserved`) FROM `inventory_stock`) = 5.0000;

-- ----------------------------------------------------------------------------
-- Restore session settings
-- ----------------------------------------------------------------------------
SET SQL_MODE = @OLD_SQL_MODE;
SET FOREIGN_KEY_CHECKS = @OLD_FOREIGN_KEY_CHECKS;