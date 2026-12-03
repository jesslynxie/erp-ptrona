-- ============================================================================
-- 012_crm_lead_standards.sql
-- PT Rona Kopi Riau - CRM: standar Nama Lead + anti-duplikat + Contact wajib
-- Target : MariaDB 10.4+ / MySQL 8+ (phpMyAdmin kompatibel, memakai DELIMITER)
-- Jalankan SETELAH RonaKopi_CRM_Contacts_Migration.sql (tabel crm_leads versi
-- lead_id / lead_name / contact_id yang dipakai api.php).
-- Aman dijalankan ulang (idempoten).
--
-- Isi:
--   1. fn_crm_title_case()  : fungsi Title Case, aturannya SAMA dengan
--                             crm_normalize_lead_name() di api.php
--   2. Rapikan nama Lead lama (+ catat audit_trail lama -> baru)
--   3. Nama Lead lama yang kembar setelah dirapikan: yang TERTUA dipertahankan,
--      sisanya diberi akhiran " (Duplikat LEAD-xxxx)" (+ audit_trail)
--   4. UNIQUE INDEX uq_crm_leads_name (anti-duplikat nama persis, tidak peka huruf besar/kecil)
--   5. Trigger: Lead BARU wajib punya contact_id (Lead lama yang NULL dibiarkan)
--
-- PENTING: backup database dulu (Export di phpMyAdmin) sebelum menjalankan.
-- ============================================================================
USE `db_erp_rona`;

-- ----------------------------------------------------------------------------
-- 1. Fungsi Title Case
--    Aturan: samakan kutip/strip, hapus spasi ganda, huruf pertama tiap kata
--    kapital, sisanya kecil; singkatan badan usaha (PT, CV, UD, ...) tetap
--    kapital; "Tbk" khusus; kata sambung (dan, di, ke, dari, untuk, yang, and,
--    of, the) kecil kecuali kata pertama; D'Kopi -> D'Kopi.
-- ----------------------------------------------------------------------------
DROP FUNCTION IF EXISTS fn_crm_title_case;

DELIMITER //
CREATE FUNCTION fn_crm_title_case(p_in VARCHAR(500) CHARACTER SET utf8mb4)
RETURNS VARCHAR(500) CHARACTER SET utf8mb4
DETERMINISTIC
BEGIN
    DECLARE s       VARCHAR(500) CHARACTER SET utf8mb4;
    DECLARE out_s   VARCHAR(500) CHARACTER SET utf8mb4 DEFAULT '';
    DECLARE w       VARCHAR(500) CHARACTER SET utf8mb4 DEFAULT '';
    DECLARE lw      VARCHAR(500) CHARACTER SET utf8mb4;
    DECLARE uw      VARCHAR(500) CHARACTER SET utf8mb4;
    DECLARE t       VARCHAR(500) CHARACTER SET utf8mb4;
    DECLARE c       VARCHAR(4)   CHARACTER SET utf8mb4;
    DECLARE nx      VARCHAR(4)   CHARACTER SET utf8mb4;
    DECLARE i       INT DEFAULT 1;
    DECLARE n       INT;
    DECLARE is_first TINYINT DEFAULT 1;

    IF p_in IS NULL THEN
        RETURN NULL;
    END IF;

    -- samakan tanda kutip & strip tipografis
    SET s = REPLACE(REPLACE(REPLACE(REPLACE(p_in,
              CONVERT(UNHEX('E28099') USING utf8mb4), ''''),
              CONVERT(UNHEX('E28098') USING utf8mb4), ''''),
              CONVERT(UNHEX('E28093') USING utf8mb4), '-'),
              CONVERT(UNHEX('E28094') USING utf8mb4), '-');
    -- spasi tak-terlihat (NBSP, zero-width, BOM) -> spasi biasa
    SET s = REPLACE(s, CONVERT(UNHEX('C2A0')   USING utf8mb4), ' ');
    SET s = REPLACE(s, CONVERT(UNHEX('E2808B') USING utf8mb4), ' ');
    SET s = REPLACE(s, CONVERT(UNHEX('E2808C') USING utf8mb4), ' ');
    SET s = REPLACE(s, CONVERT(UNHEX('E2808D') USING utf8mb4), ' ');
    SET s = REPLACE(s, CONVERT(UNHEX('EFBBBF') USING utf8mb4), ' ');
    -- hapus spasi ganda / tab / baris baru, lalu trim
    SET s = TRIM(REGEXP_REPLACE(s, '[[:space:]]+', ' '));
    SET n = CHAR_LENGTH(s);

    -- i = n + 1 dipakai sebagai "akhir teks" untuk membuang kata terakhir
    WHILE i <= n + 1 DO
        SET c  = IF(i <= n, SUBSTRING(s, i, 1), '');
        SET nx = IF(i < n,  SUBSTRING(s, i + 1, 1), '');

        IF i <= n AND (c REGEXP '[[:alnum:]]'
                       OR (c = '''' AND w <> '' AND nx REGEXP '[[:alnum:]]')) THEN
            SET w = CONCAT(w, c);                       -- masih di dalam kata
        ELSE
            IF w <> '' THEN                             -- kata selesai -> ubah
                SET lw = LOWER(w);
                SET uw = UPPER(w);
                IF FIND_IN_SET(uw, 'PT,CV,UD,PD,TB,KUD,KPRI,UMKM,BUMN,BUMD,CO,LTD,INC,RM,RS,HQ') > 0 THEN
                    SET t = uw;
                ELSEIF lw = 'tbk' THEN
                    SET t = 'Tbk';
                ELSEIF is_first = 0 AND FIND_IN_SET(lw, 'dan,di,ke,dari,untuk,yang,and,of,the') > 0 THEN
                    SET t = lw;
                ELSE
                    SET t = CONCAT(UPPER(LEFT(lw, 1)), SUBSTRING(lw, 2));
                    IF CHAR_LENGTH(lw) > 2 AND SUBSTRING(lw, 2, 1) = '''' THEN
                        SET t = CONCAT(LEFT(t, 2), UPPER(SUBSTRING(t, 3, 1)), SUBSTRING(t, 4));
                    END IF;
                END IF;
                SET out_s = CONCAT(out_s, t);
                SET w = '';
                SET is_first = 0;
            END IF;
            IF i <= n THEN
                SET out_s = CONCAT(out_s, c);           -- pemisah dipertahankan apa adanya
            END IF;
        END IF;
        SET i = i + 1;
    END WHILE;

    RETURN out_s;
END//
DELIMITER ;

-- ----------------------------------------------------------------------------
-- 2. Rapikan nama Lead lama (audit_trail dicatat sebelum diubah)
--    BINARY dipakai agar perbedaan huruf besar/kecil ikut terdeteksi.
-- ----------------------------------------------------------------------------
INSERT INTO audit_trail
    (table_name, record_id, action, old_state, new_state, changed_fields, actor_id, source_document, created_at)
SELECT 'crm_leads', l.lead_id, 'UPDATE',
       JSON_OBJECT('lead_name', l.lead_name),
       JSON_OBJECT('lead_name', fn_crm_title_case(l.lead_name)),
       '["lead_name"]', NULL, '012_crm_lead_standards', NOW()
FROM crm_leads l
WHERE BINARY fn_crm_title_case(l.lead_name) <> BINARY l.lead_name;

UPDATE crm_leads
SET lead_name = fn_crm_title_case(lead_name)
WHERE BINARY fn_crm_title_case(lead_name) <> BINARY lead_name;

-- ----------------------------------------------------------------------------
-- 3. Nama kembar (tidak peka huruf besar/kecil) pada data lama.
--    Lead dengan lead_id terkecil dipertahankan; sisanya diberi akhiran unik.
-- ----------------------------------------------------------------------------
DROP TEMPORARY TABLE IF EXISTS tmp_crm_dup_fix;
CREATE TEMPORARY TABLE tmp_crm_dup_fix AS
SELECT l.lead_id,
       l.lead_name AS old_name,
       CONCAT(LEFT(l.lead_name, 200 - CHAR_LENGTH(CONCAT(' (Duplikat ', l.lead_id, ')'))),
              ' (Duplikat ', l.lead_id, ')') AS new_name
FROM crm_leads l
JOIN (SELECT lead_name, MIN(lead_id) AS keep_id
      FROM crm_leads
      GROUP BY lead_name
      HAVING COUNT(*) > 1) d ON d.lead_name = l.lead_name
WHERE l.lead_id <> d.keep_id;

INSERT INTO audit_trail
    (table_name, record_id, action, old_state, new_state, changed_fields, actor_id, source_document, created_at)
SELECT 'crm_leads', t.lead_id, 'UPDATE',
       JSON_OBJECT('lead_name', t.old_name),
       JSON_OBJECT('lead_name', t.new_name),
       '["lead_name"]', NULL, '012_crm_lead_standards', NOW()
FROM tmp_crm_dup_fix t;

UPDATE crm_leads l
JOIN tmp_crm_dup_fix t ON t.lead_id = l.lead_id
SET l.lead_name = t.new_name;

-- Laporan: Lead yang diberi akhiran "(Duplikat ...)" - periksa & ganti namanya secara manual bila perlu.
SELECT lead_id, old_name, new_name FROM tmp_crm_dup_fix ORDER BY lead_id;
DROP TEMPORARY TABLE IF EXISTS tmp_crm_dup_fix;

-- ----------------------------------------------------------------------------
-- 4. UNIQUE INDEX anti-duplikat nama persis (collation utf8mb4_unicode_ci = tidak peka huruf besar/kecil)
--    Dibuat lewat information_schema agar kompatibel MariaDB & MySQL 8 serta aman dijalankan ulang.
-- ----------------------------------------------------------------------------
SET @idx_exists := (
    SELECT COUNT(*) FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'crm_leads' AND index_name = 'uq_crm_leads_name'
);
SET @ddl := IF(@idx_exists = 0,
    'ALTER TABLE crm_leads ADD UNIQUE KEY uq_crm_leads_name (lead_name)',
    'SELECT ''Index uq_crm_leads_name sudah ada - dilewati'' AS info');
PREPARE stmt_idx FROM @ddl;
EXECUTE stmt_idx;
DEALLOCATE PREPARE stmt_idx;

-- ----------------------------------------------------------------------------
-- 5. Lead BARU wajib punya Contact. Hanya INSERT yang dijaga: Lead lama dengan
--    contact_id NULL tetap boleh diubah (stage, revenue, dll.) tanpa diblokir.
-- ----------------------------------------------------------------------------
DROP TRIGGER IF EXISTS trg_crm_leads_bi_contact_required;

DELIMITER //
CREATE TRIGGER trg_crm_leads_bi_contact_required
BEFORE INSERT ON crm_leads
FOR EACH ROW
BEGIN
    IF NEW.contact_id IS NULL OR CHAR_LENGTH(TRIM(NEW.contact_id)) = 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Lead baru wajib terhubung ke Contact (contacts.id).';
    END IF;
END//
DELIMITER ;

-- ----------------------------------------------------------------------------
-- Verifikasi (hanya membaca)
-- ----------------------------------------------------------------------------
SELECT lead_id, lead_name, contact_id FROM crm_leads ORDER BY lead_id;
SELECT lead_id, lead_name FROM crm_leads WHERE contact_id IS NULL ORDER BY lead_id;  -- Lead lama tanpa contact: sengaja dibiarkan
SHOW INDEX FROM crm_leads WHERE Key_name = 'uq_crm_leads_name';
