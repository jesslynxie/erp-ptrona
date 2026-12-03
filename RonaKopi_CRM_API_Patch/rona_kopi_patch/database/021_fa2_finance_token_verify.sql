USE `db_erp_rona`;
SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA='db_erp_rona' AND TABLE_NAME='fa2_transaction_staging'
  AND COLUMN_NAME IN ('finance_token_hash','finance_token_expires_at','finance_token_issued_by','finance_token_used_at','finance_token_attempts')
ORDER BY ORDINAL_POSITION;
