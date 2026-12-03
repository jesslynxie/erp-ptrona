-- READ ONLY verification for migration 024
USE `db_erp_rona`;
SELECT TABLE_NAME FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='contact_kyc_application_file_access';
SELECT TRIGGER_NAME,EVENT_OBJECT_TABLE,ACTION_TIMING,EVENT_MANIPULATION FROM information_schema.triggers WHERE trigger_schema=DATABASE() AND trigger_name IN ('trg_ckyaa_bu','trg_ckyaa_bd') ORDER BY TRIGGER_NAME;
SELECT CONSTRAINT_NAME,COLUMN_NAME,REFERENCED_TABLE_NAME FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='contact_kyc_application_file_access' AND referenced_table_name IS NOT NULL ORDER BY CONSTRAINT_NAME;
