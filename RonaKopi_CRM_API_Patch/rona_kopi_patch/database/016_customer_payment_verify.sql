-- RonaKopi Customer Payment Patch - verification script
-- Run this file AFTER 016_customer_payment_upgrade.sql.
-- Select db_erp_rona in phpMyAdmin before running.
-- This script uses plain SELECT statements (no dynamic SQL / PREPARE).

SELECT DATABASE() AS selected_database;

-- 1. Confirm the required payment columns exist.
SELECT
  'payments_required_columns' AS check_name,
  COUNT(*) AS found_columns,
  8 AS expected_columns,
  (COUNT(*) = 8) AS passed
FROM information_schema.columns
WHERE table_schema = DATABASE()
  AND table_name = 'payments'
  AND column_name IN (
    'applied_amount',
    'evidence_path',
    'notes',
    'status',
    'reversed_at',
    'reversed_by',
    'reversal_reason',
    'reversal_journal_entry_number'
  );

-- 2. Confirm the deposit and OTP tables exist.
SELECT
  'customer_deposit_ledger_exists' AS check_name,
  (COUNT(*) = 1) AS passed
FROM information_schema.tables
WHERE table_schema = DATABASE()
  AND table_name = 'customer_deposit_ledger';

SELECT
  'customer_payment_otp_exists' AS check_name,
  (COUNT(*) = 1) AS passed
FROM information_schema.tables
WHERE table_schema = DATABASE()
  AND table_name = 'customer_payment_otp';

-- 3. Confirm OTP context binding exists.
SELECT
  'payment_otp_context_hash_exists' AS check_name,
  (COUNT(*) = 1) AS passed
FROM information_schema.columns
WHERE table_schema = DATABASE()
  AND table_name = 'customer_payment_otp'
  AND column_name = 'context_hash';

-- 4. Confirm the base Chart of Accounts table exists.
SELECT
  'chart_of_accounts_exists' AS check_name,
  (COUNT(*) = 1) AS passed
FROM information_schema.tables
WHERE table_schema = DATABASE()
  AND table_name = 'chart_of_accounts';

-- 5. Show relevant accounts. An empty result means the listed account codes
-- are not seeded; it does NOT mean that chart_of_accounts is missing.
-- This direct query is safe because the table existence was confirmed above.
SELECT code, name, account_type, is_active
FROM chart_of_accounts
WHERE code IN ('1010', '1020', '1100', '2040')
ORDER BY code;

-- 6. Confirm the payment update trigger exists.
SELECT
  'controlled_payment_reversal_trigger_exists' AS check_name,
  (COUNT(*) = 1) AS passed
FROM information_schema.triggers
WHERE trigger_schema = DATABASE()
  AND trigger_name = 'trg_payments_bu'
  AND event_manipulation = 'UPDATE'
  AND event_object_table = 'payments';

-- 7. Display payment columns for manual inspection.
SHOW COLUMNS FROM payments;

-- 8. Display the active payment trigger definition for manual inspection.
SHOW CREATE TRIGGER trg_payments_bu;
