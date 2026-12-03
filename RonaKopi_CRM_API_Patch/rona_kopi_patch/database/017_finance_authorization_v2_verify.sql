-- Verification for 017_finance_authorization_v2.sql
USE `db_erp_rona`;
SELECT 'fa2_requests' AS object_name, COUNT(*) AS exists_count FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='fa2_requests'
UNION ALL SELECT 'fa2_decisions', COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='fa2_decisions'
UNION ALL SELECT 'fa2_snapshots', COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='fa2_snapshots'
UNION ALL SELECT 'fa2_risk_config_versions', COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='fa2_risk_config_versions'
UNION ALL SELECT 'fa2_processing_attempts', COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='fa2_processing_attempts'
UNION ALL SELECT 'fa2_events', COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='fa2_events';

SELECT trigger_name, event_object_table, action_timing, event_manipulation
FROM information_schema.triggers
WHERE trigger_schema=DATABASE() AND trigger_name LIKE 'trg_fa2_%'
ORDER BY event_object_table, trigger_name;

-- Legacy objects are intentionally retained; no destructive migration is performed.
SELECT table_name FROM information_schema.tables
WHERE table_schema=DATABASE() AND table_name IN ('finance_approvals','customer_payment_otp');
