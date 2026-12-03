USE `db_erp_rona`;
SELECT TABLE_NAME
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN ('fa2_transaction_staging','fa2_transaction_execution_log');

SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, ACTION_TIMING, EVENT_MANIPULATION
FROM information_schema.TRIGGERS
WHERE TRIGGER_SCHEMA = DATABASE()
  AND TRIGGER_NAME IN ('trg_fa2_stage_payload_bu','trg_fa2_stage_bd','trg_fa2_exec_bu','trg_fa2_exec_bd')
ORDER BY EVENT_OBJECT_TABLE, TRIGGER_NAME;
