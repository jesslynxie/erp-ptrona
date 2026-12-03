USE `db_erp_rona`;

SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'fa2_transaction_staging'
  AND COLUMN_NAME IN (
    'processing_status', 'automatic_attempt_count', 'manual_attempt_count',
    'resolved_by', 'resolved_at', 'resolution_notes'
  )
ORDER BY ORDINAL_POSITION;

SELECT INDEX_NAME, COLUMN_NAME, SEQ_IN_INDEX
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'fa2_transaction_staging'
  AND INDEX_NAME = 'idx_fa2_stage_retry_queue'
ORDER BY SEQ_IN_INDEX;

SELECT CONSTRAINT_NAME, CONSTRAINT_TYPE
FROM information_schema.TABLE_CONSTRAINTS
WHERE CONSTRAINT_SCHEMA = DATABASE()
  AND TABLE_NAME = 'fa2_transaction_staging'
  AND CONSTRAINT_NAME IN (
    'fk_fa2_stage_resolved_by',
    'chk_fa2_stage_auto_attempts',
    'chk_fa2_stage_manual_attempts'
  )
ORDER BY CONSTRAINT_NAME;
