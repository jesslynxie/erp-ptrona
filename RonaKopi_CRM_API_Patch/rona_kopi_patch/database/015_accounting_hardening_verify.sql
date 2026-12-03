-- ============================================================================
-- 015_accounting_hardening_verify.sql  (READ-ONLY: hanya SELECT)
-- Jalankan SETELAH 015_accounting_hardening.sql. Kolom "expected" menyatakan
-- nilai yang seharusnya muncul; skrip ini belum pernah dijalankan oleh penyusun.
-- ============================================================================
USE `db_erp_rona`;

-- 1. Objek baru ada?
SELECT 'journal_entries.entry_date' AS item, COUNT(*) AS found, 1 AS expected
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'journal_entries' AND COLUMN_NAME = 'entry_date'
UNION ALL
SELECT 'invoices faktur columns (4)', COUNT(*), 4
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'invoices'
   AND COLUMN_NAME IN ('tax_transaction_code','dpp_nilai_lain','faktur_pajak_no','faktur_pajak_date')
UNION ALL
SELECT 'vendor_bills faktur columns (2)', COUNT(*), 2
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vendor_bills'
   AND COLUMN_NAME IN ('vendor_faktur_no','vendor_faktur_date')
UNION ALL
SELECT 'tables payments + accounting_settings', COUNT(*), 2
  FROM information_schema.TABLES
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('payments','accounting_settings')
UNION ALL
SELECT 'triggers (journal bi/bu, payments bi/bu/bd)', COUNT(*), 5
  FROM information_schema.TRIGGERS
 WHERE TRIGGER_SCHEMA = DATABASE()
   AND TRIGGER_NAME IN ('trg_journal_entries_bi','trg_journal_entries_bu',
                        'trg_payments_bi','trg_payments_bu','trg_payments_bd')
UNION ALL
SELECT 'procedures (payment v2 x2, return line)', COUNT(*), 3
  FROM information_schema.ROUTINES
 WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_TYPE = 'PROCEDURE'
   AND ROUTINE_NAME IN ('sp_register_payment_v2','sp_register_vendor_payment_v2','sp_validate_return_line')
UNION ALL
SELECT 'COA new accounts (7)', COUNT(*), 7
  FROM chart_of_accounts WHERE code IN ('1020','1150','2050','3020','5120','6010','6020')
UNION ALL
SELECT 'document_sequences PAY', COUNT(*), 1
  FROM document_sequences WHERE prefix = 'PAY';

-- 2. Integritas data
SELECT 'journal entries tanpa entry_date' AS item, COUNT(*) AS found, 0 AS expected
  FROM journal_entries WHERE entry_date IS NULL
UNION ALL
SELECT 'jurnal posted tidak balance', COUNT(*), 0
  FROM (SELECT je.id
          FROM journal_entries je JOIN journal_lines jl ON jl.entry_id = je.id
         WHERE je.is_posted = 1
         GROUP BY je.id
        HAVING ROUND(SUM(jl.debit) - SUM(jl.credit), 2) <> 0) x
UNION ALL
SELECT 'invoice aktif tanpa jurnal Sales', COUNT(*), 0
  FROM invoices i
 WHERE i.status IN ('Posted','Partial','Paid')
   AND NOT EXISTS (SELECT 1 FROM journal_entries je
                    WHERE je.source = 'Sales' AND je.source_document = i.id AND je.is_posted = 1);

-- 3. Lock date saat ini (NULL = belum ada periode yang dikunci)
SELECT setting_key, setting_date, updated_by, updated_at
  FROM accounting_settings WHERE setting_key = 'lock_date';

-- 4. Tes manual (JANGAN dijalankan di database produksi; isi ID dengan data demo):
--   CALL sp_register_payment_v2('<INV_ID>', 1000.00, CURDATE(), 'Bank Transfer', 'TES', 'U005', @pay);
--   SELECT @pay;  SELECT * FROM payments ORDER BY created_at DESC LIMIT 3;
--   -- Tes lock date (harus ditolak dengan pesan ACC-02):
--   UPDATE accounting_settings SET setting_date = CURDATE() WHERE setting_key = 'lock_date';
--   CALL sp_register_payment_v2('<INV_ID>', 1000.00, CURDATE(), 'Bank Transfer', 'TES2', 'U005', @pay2);
--   UPDATE accounting_settings SET setting_date = NULL WHERE setting_key = 'lock_date';