-- ============================================================================
-- 014_contact_kyc_verify.sql
-- Verifikasi migration 014. Jalankan di database SALINAN / staging dulu (bukan produksi).
-- Seluruh data uji dibuat di dalam transaksi lalu di-ROLLBACK; tidak ada data uji yang tersisa.
-- Script ini TIDAK menulis hasil sendiri: kolom `verdict` dihitung saat Anda menjalankannya.
-- ============================================================================
USE `db_erp_rona`;

-- ----------------------------------------------------------------------------
-- A. Struktur (baca hasilnya; tidak ada perubahan data)
-- ----------------------------------------------------------------------------
SHOW CREATE TABLE `contact_kyc`;
SHOW CREATE TABLE `contact_kyc_decisions`;
SHOW CREATE TABLE `contact_kyc_file_access`;
SHOW COLUMNS FROM `contacts` WHERE Field IN ('kyc_status', 'kyc_entity_type');
SHOW INDEX FROM `contacts` WHERE Key_name = 'idx_contacts_kyc_status';
SHOW TRIGGERS WHERE `Table` IN ('contact_kyc','contact_kyc_decisions','contact_kyc_file_access','contacts',
                                'invoices','vendor_bills','purchase_orders','sales_orders','crm_leads');
SHOW CREATE FUNCTION `fn_kyc_blocked`;

-- Semua kontak lama harus LEGACY (belum ada KTP):
SELECT `kyc_status`, COUNT(*) AS jumlah FROM `contacts` GROUP BY `kyc_status`;
SELECT COUNT(*) AS baris_contact_kyc_lama FROM `contact_kyc`;   -- diharapkan 0 pada instalasi pertama

-- ----------------------------------------------------------------------------
-- B. Uji perilaku
--    T1-T3 HARUS GAGAL (pesan harus dari trigger SR-16, bukan error FK/lain)
--    T4    HARUS BERHASIL
--    T5-T6 tambahan: penjaga APPROVED di contacts, dan kontak LEGACY tidak ikut terblokir
-- ----------------------------------------------------------------------------
DROP PROCEDURE IF EXISTS `sp_014_selftest`;
DELIMITER //
CREATE PROCEDURE `sp_014_selftest`()
BEGIN
    DECLARE v_msg    VARCHAR(512) DEFAULT NULL;
    DECLARE v_user   VARCHAR(10)  DEFAULT NULL;
    DECLARE v_role   VARCHAR(30)  DEFAULT NULL;
    DECLARE v_kyc    BIGINT       DEFAULT NULL;
    DECLARE v_dec    BIGINT       DEFAULT NULL;
    DECLARE v_legacy VARCHAR(10)  DEFAULT NULL;
    DECLARE v_after  VARCHAR(12)  DEFAULT NULL;

    DECLARE CONTINUE HANDLER FOR SQLEXCEPTION
        GET DIAGNOSTICS CONDITION 1 v_msg = MESSAGE_TEXT;

    DROP TEMPORARY TABLE IF EXISTS `tmp_014_selftest`;
    CREATE TEMPORARY TABLE `tmp_014_selftest` (
        `no`       TINYINT       NOT NULL,
        `uji`      VARCHAR(120)  NOT NULL,
        `harapan`  VARCHAR(60)   NOT NULL,
        `hasil`    VARCHAR(512)  NULL,
        `verdict`  VARCHAR(40)   NOT NULL
    ) ENGINE=MEMORY;

    SELECT `id`, `role` INTO v_user, v_role FROM `users` WHERE `is_active` = 1 ORDER BY `id` LIMIT 1;
    SELECT `id` INTO v_legacy FROM `contacts`
     WHERE `kyc_status` = 'LEGACY' AND `contact_type` IN ('Customer', 'Both') ORDER BY `id` LIMIT 1;

    START TRANSACTION;

    -- Data uji (dalam transaksi): kontak PENDING + satu pengajuan PENDING + satu keputusan ACC
    INSERT INTO `contacts` (`id`, `name`, `contact_type`, `kyc_status`)
    VALUES ('ZZKYC01', 'ZZ KYC Self-Test 1', 'Customer', 'PENDING'),
           ('ZZKYC02', 'ZZ KYC Self-Test 2', 'Customer', 'PENDING');

    INSERT INTO `contact_kyc`
        (`contact_id`, `version_no`, `nik_enc`, `nik_hash`, `nik_last4`, `ktp_name`, `ktp_address`,
         `ktp_file`, `ktp_filename`, `ktp_mime`, `ktp_size`, `ktp_sha256`, `submitted_by`)
    VALUES ('ZZKYC01', 1, 'dGVzdA==', REPEAT('a', 64), '1234', 'Uji Coba', NULL,
            'zzfile01', 'ktp.jpg', 'image/jpeg', 1024, REPEAT('c', 64), v_user);
    SET v_kyc = LAST_INSERT_ID();

    INSERT INTO `contact_kyc_decisions` (`kyc_id`, `decision`, `decided_by`, `decided_role`)
    VALUES (v_kyc, 'ACC', v_user, v_role);
    SET v_dec = LAST_INSERT_ID();

    -- T1 HARUS GAGAL: UPDATE contact_kyc.nik_hash
    SET v_msg = NULL;
    UPDATE `contact_kyc` SET `nik_hash` = REPEAT('b', 64) WHERE `id` = v_kyc;
    INSERT INTO `tmp_014_selftest` VALUES (1, 'UPDATE contact_kyc.nik_hash', 'GAGAL (SR-16 contact_kyc)',
        IFNULL(v_msg, '(tidak ada error - baris berubah)'),
        IF(v_msg LIKE 'SR-16 VIOLATION: contact_kyc - %', 'PASS', 'FAIL'));

    -- T2 HARUS GAGAL: DELETE contact_kyc_decisions
    SET v_msg = NULL;
    DELETE FROM `contact_kyc_decisions` WHERE `id` = v_dec;
    INSERT INTO `tmp_014_selftest` VALUES (2, 'DELETE contact_kyc_decisions', 'GAGAL (SR-16 decisions)',
        IFNULL(v_msg, '(tidak ada error - baris terhapus)'),
        IF(v_msg LIKE 'SR-16 VIOLATION: contact_kyc_decisions %', 'PASS', 'FAIL'));

    -- T3 HARUS GAGAL: INSERT invoice untuk kontak PENDING
    --    (so_id sengaja tidak valid: trigger BEFORE INSERT harus menolak LEBIH DULU daripada FK)
    SET v_msg = NULL;
    INSERT INTO `invoices`
        (`id`, `so_id`, `customer_id`, `qty_invoiced`, `net_amount`, `vat_amount`, `gross_amount`,
         `status`, `idempotency_key`)
    VALUES ('INV/ZZ/0001', 'SO-ZZ-NONE', 'ZZKYC01', 1, 100.00, 11.00, 111.00, 'Posted', 'zzkyc:t3');
    INSERT INTO `tmp_014_selftest` VALUES (3, 'INSERT invoice untuk kontak PENDING', 'GAGAL (gerbang KYC)',
        IFNULL(v_msg, '(tidak ada error - invoice terbuat)'),
        IF(v_msg LIKE 'SR-16 VIOLATION: Kontak berstatus KYC%invoice%', 'PASS', 'FAIL'));

    -- T4 HARUS BERHASIL: alur persetujuan lengkap (kyc PENDING->APPROVED, lalu contacts -> APPROVED)
    SET v_msg = NULL;
    UPDATE `contact_kyc` SET `status` = 'APPROVED' WHERE `id` = v_kyc;
    UPDATE `contacts`    SET `kyc_status` = 'APPROVED' WHERE `id` = 'ZZKYC01';
    SELECT `kyc_status` INTO v_after FROM `contacts` WHERE `id` = 'ZZKYC01';
    INSERT INTO `tmp_014_selftest` VALUES (4, 'Alur persetujuan sah (ACC -> APPROVED -> contacts APPROVED)', 'BERHASIL',
        IFNULL(v_msg, CONCAT('tanpa error; contacts.kyc_status = ', IFNULL(v_after, 'NULL'))),
        IF(v_msg IS NULL AND v_after = 'APPROVED', 'PASS', 'FAIL'));

    -- T5 (tambahan) HARUS GAGAL: contacts -> APPROVED tanpa pengajuan/keputusan
    SET v_msg = NULL;
    UPDATE `contacts` SET `kyc_status` = 'APPROVED' WHERE `id` = 'ZZKYC02';
    INSERT INTO `tmp_014_selftest` VALUES (5, 'contacts.kyc_status -> APPROVED tanpa pengajuan KTP', 'GAGAL (penjaga contacts)',
        IFNULL(v_msg, '(tidak ada error)'),
        IF(v_msg LIKE 'SR-16 VIOLATION: kyc_status APPROVED ditolak%', 'PASS', 'FAIL'));

    -- T6 (tambahan): kontak LEGACY (data lama) tidak boleh ditolak oleh gerbang KYC.
    --    Error FK (so_id palsu) adalah hasil yang DIHARAPKAN di sini; yang tidak boleh muncul: pesan KYC.
    SET v_msg = NULL;
    IF v_legacy IS NOT NULL THEN
        INSERT INTO `invoices`
            (`id`, `so_id`, `customer_id`, `qty_invoiced`, `net_amount`, `vat_amount`, `gross_amount`,
             `status`, `idempotency_key`)
        VALUES ('INV/ZZ/0002', 'SO-ZZ-NONE', v_legacy, 1, 100.00, 11.00, 111.00, 'Posted', 'zzkyc:t6');
    END IF;
    INSERT INTO `tmp_014_selftest` VALUES (6, CONCAT('Invoice untuk kontak LEGACY ', IFNULL(v_legacy, '(tidak ada)')),
        'TIDAK ditolak gerbang KYC',
        IFNULL(v_msg, '(tidak ada error)'),
        IF(v_legacy IS NULL, 'SKIP (tidak ada kontak LEGACY)',
           IF(v_msg IS NULL OR v_msg NOT LIKE '%KYC%', 'PASS', 'FAIL')));

    ROLLBACK;   -- semua data uji (kontak, kyc, keputusan, invoice) dibatalkan

    SELECT * FROM `tmp_014_selftest` ORDER BY `no`;
    DROP TEMPORARY TABLE IF EXISTS `tmp_014_selftest`;
END //
DELIMITER ;

CALL `sp_014_selftest`();
DROP PROCEDURE IF EXISTS `sp_014_selftest`;

-- Pastikan tidak ada sisa data uji (diharapkan 0 dan 0):
SELECT COUNT(*) AS sisa_kontak_uji FROM `contacts` WHERE `id` LIKE 'ZZKYC%';
SELECT COUNT(*) AS sisa_kyc_uji    FROM `contact_kyc` WHERE `contact_id` LIKE 'ZZKYC%';
