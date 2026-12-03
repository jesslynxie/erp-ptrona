-- Verifikasi migration 023. Semua query bersifat READ-ONLY.
USE `db_erp_rona`;
SELECT TABLE_NAME
FROM information_schema.tables
WHERE table_schema=DATABASE()
  AND table_name IN ('contact_kyc_applications','contact_kyc_application_decisions')
ORDER BY TABLE_NAME;

SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, ACTION_TIMING, EVENT_MANIPULATION
FROM information_schema.triggers
WHERE trigger_schema=DATABASE()
  AND trigger_name IN ('trg_ckya_bu','trg_ckya_bd','trg_ckyad_bu','trg_ckyad_bd')
ORDER BY TRIGGER_NAME;

-- Tabel staging harus independen: tidak boleh mempunyai FK ke contacts.
SELECT CONSTRAINT_NAME, TABLE_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
FROM information_schema.key_column_usage
WHERE table_schema=DATABASE()
  AND table_name='contact_kyc_applications'
  AND referenced_table_name IS NOT NULL;

-- Ringkasan isi staging (normalnya 0 sebelum alur API baru diaktifkan).
SELECT status, COUNT(*) AS total
FROM db_erp_rona.contact_kyc_applications
GROUP BY status
ORDER BY status;

-- Pastikan migration tidak mengubah baris data historis. Bandingkan dengan
-- hasil backup/preflight sebelum menjalankan migration; angka di sini adalah kondisi saat ini.
SELECT
  (SELECT COUNT(*) FROM contacts) AS contacts_total,
  (SELECT COUNT(*) FROM contact_kyc) AS legacy_contact_kyc_total,
  (SELECT COUNT(*) FROM contact_kyc_decisions) AS legacy_kyc_decisions_total;
