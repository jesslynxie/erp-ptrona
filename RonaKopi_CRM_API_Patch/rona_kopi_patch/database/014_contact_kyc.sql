-- ============================================================================
-- 014_contact_kyc.sql
-- PT Rona Kopi Riau - Verifikasi KTP (KYC) pada Contacts
-- Target : MariaDB 10.4+ (XAMPP) / MySQL 8+ ; phpMyAdmin (SQL / Import) kompatibel, memakai DELIMITER
-- Jalankan SETELAH 001-013 dan RonaKopi_CRM_Contacts_Migration.sql. BACKUP database dulu.
-- Aman dijalankan ulang (idempotent): pemeriksaan kolom/index via information_schema,
-- CREATE TABLE IF NOT EXISTS, DROP TRIGGER IF EXISTS, backfill audit hanya sekali.
--
-- Isi:
--   0. Preflight          : berhenti dengan pesan jelas bila kolom yang dibutuhkan tidak ada
--   1. contacts           : + kyc_status (default LEGACY), + kyc_entity_type, + index
--   2. contact_kyc        : satu baris = satu pengajuan/versi KTP (riwayat tidak pernah ditimpa)
--   3. contact_kyc_decisions    : keputusan ACC / DEC (append-only)
--   4. contact_kyc_file_access  : log setiap pembukaan file KTP (append-only)
--   5. Trigger immutable SR-16 (contact_kyc, decisions, file_access)
--   6. Penjaga contacts.kyc_status -> APPROVED di level database
--   7. Gerbang transaksi : fn_kyc_blocked() + trigger invoices, vendor_bills, purchase_orders,
--                          sales_orders, crm_leads + prosedur sp_confirm_sales_order
--   8. Backfill LEGACY    : satu baris audit_trail 'KYC_BACKFILL_LEGACY'
--
-- PENTING (urutan ulang): trg_invoices_bi, trg_vendor_bills_bi (dari 003) dan
-- trg_crm_leads_bi_contact_required (dari 012) serta sp_confirm_sales_order (dari 003)
-- DIGABUNG di file ini. Bila 003 atau 012 dijalankan ulang, jalankan 014 lagi sesudahnya,
-- jika tidak gerbang KYC pada objek tersebut hilang.
-- ============================================================================
USE `db_erp_rona`;

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 0. PREFLIGHT
--    Memeriksa nama kolom ASLI yang dipakai 014:
--      contacts(id,is_active,metadata)  users(id,role)
--      sales_orders.customer_id   invoices.customer_id
--      purchase_orders.vendor_id  vendor_bills.vendor_id
--      crm_leads.contact_id  <- skema RonaKopi_CRM_Contacts_Migration.sql (lead_id/contact_id),
--                               BUKAN skema 009 (id/customer_id)
--      audit_trail(table_name,record_id,action,new_state,source_document)
--    Total 15 kolom. Bila kurang, script BERHENTI sebelum mengubah apa pun.
-- ----------------------------------------------------------------------------
SELECT VERSION() AS db_version, DATABASE() AS db_name;

DROP PROCEDURE IF EXISTS `sp_014_preflight`;
DELIMITER //
CREATE PROCEDURE `sp_014_preflight`()
BEGIN
    DECLARE v_found INT DEFAULT 0;
    SELECT COUNT(*) INTO v_found
      FROM information_schema.columns
     WHERE table_schema = DATABASE()
       AND (   (table_name = 'contacts'        AND column_name IN ('id', 'is_active', 'metadata'))
            OR (table_name = 'users'           AND column_name IN ('id', 'role'))
            OR (table_name = 'sales_orders'    AND column_name = 'customer_id')
            OR (table_name = 'invoices'        AND column_name = 'customer_id')
            OR (table_name = 'purchase_orders' AND column_name = 'vendor_id')
            OR (table_name = 'vendor_bills'    AND column_name = 'vendor_id')
            OR (table_name = 'crm_leads'       AND column_name = 'contact_id')
            OR (table_name = 'audit_trail'     AND column_name IN ('table_name', 'record_id', 'action', 'new_state', 'source_document')));
    IF v_found <> 15 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = '014 PREFLIGHT: kolom wajib tidak lengkap. Cek crm_leads.contact_id (skema Contacts_Migration) dan customer_id/vendor_id.';
    END IF;
END //
DELIMITER ;

CALL `sp_014_preflight`();
DROP PROCEDURE IF EXISTS `sp_014_preflight`;

-- Trigger yang SUDAH ada pada tabel target (hanya membaca; untuk dicocokkan dengan daftar di header)
SELECT event_object_table AS tabel, trigger_name, action_timing, event_manipulation
  FROM information_schema.triggers
 WHERE trigger_schema = DATABASE()
   AND event_object_table IN ('contacts','invoices','vendor_bills','purchase_orders','sales_orders','crm_leads')
 ORDER BY event_object_table, action_timing, event_manipulation, trigger_name;

-- ----------------------------------------------------------------------------
-- 1. ALTER TABLE contacts (diperiksa dulu; semua baris lama otomatis LEGACY lewat DEFAULT)
-- ----------------------------------------------------------------------------
SET @c := (SELECT COUNT(*) FROM information_schema.columns
            WHERE table_schema = DATABASE() AND table_name = 'contacts' AND column_name = 'kyc_status');
SET @ddl := IF(@c = 0,
    'ALTER TABLE `contacts` ADD COLUMN `kyc_status` ENUM(''LEGACY'',''PENDING'',''APPROVED'',''REJECTED'') NOT NULL DEFAULT ''LEGACY'' COMMENT ''LEGACY = data lama tanpa KTP; PENDING/REJECTED = diblokir untuk transaksi'' AFTER `is_active`',
    'SELECT ''contacts.kyc_status sudah ada - dilewati'' AS info');
PREPARE stmt_ddl FROM @ddl; EXECUTE stmt_ddl; DEALLOCATE PREPARE stmt_ddl;

SET @c := (SELECT COUNT(*) FROM information_schema.columns
            WHERE table_schema = DATABASE() AND table_name = 'contacts' AND column_name = 'kyc_entity_type');
SET @ddl := IF(@c = 0,
    'ALTER TABLE `contacts` ADD COLUMN `kyc_entity_type` ENUM(''PERORANGAN'',''BADAN_USAHA'') NULL DEFAULT NULL COMMENT ''jenis entitas pada pengajuan KYC'' AFTER `kyc_status`',
    'SELECT ''contacts.kyc_entity_type sudah ada - dilewati'' AS info');
PREPARE stmt_ddl FROM @ddl; EXECUTE stmt_ddl; DEALLOCATE PREPARE stmt_ddl;

SET @c := (SELECT COUNT(*) FROM information_schema.statistics
            WHERE table_schema = DATABASE() AND table_name = 'contacts' AND index_name = 'idx_contacts_kyc_status');
SET @ddl := IF(@c = 0,
    'ALTER TABLE `contacts` ADD INDEX `idx_contacts_kyc_status` (`kyc_status`)',
    'SELECT ''idx_contacts_kyc_status sudah ada - dilewati'' AS info');
PREPARE stmt_ddl FROM @ddl; EXECUTE stmt_ddl; DEALLOCATE PREPARE stmt_ddl;

-- ----------------------------------------------------------------------------
-- 2. contact_kyc : satu baris = satu pengajuan (versi) KTP
--    * FK ke contacts ON UPDATE RESTRICT (bukan CASCADE): contact_id ikut dalam AAD enkripsi NIK
--      (contact_id|version_no). Mengganti contacts.id akan membuat NIK tidak bisa didekripsi, dan
--      aksi CASCADE tidak memicu trigger immutable.
--    * nik_enc  : AES-256-GCM, base64(iv12|tag16|cipher), sama dengan fa_encrypt() di api.php,
--                 AAD = contact_id|version_no. NIK tidak pernah disimpan sebagai plaintext.
--    * nik_hash : HMAC-SHA256(NIK, pepper dari env) - cek duplikat tanpa membuka NIK.
--                 Sengaja BUKAN UNIQUE (aturan bisnis butuh pengecualian); cek duplikat di backend.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `contact_kyc` (
    `id`           BIGINT       NOT NULL AUTO_INCREMENT,
    `contact_id`   VARCHAR(10)  NOT NULL,
    `version_no`   INT          NOT NULL,
    `nik_enc`      VARCHAR(255) NOT NULL COMMENT 'AES-256-GCM base64(iv|tag|cipher), AAD = contact_id|version_no',
    `nik_hash`     CHAR(64)     NOT NULL COMMENT 'HMAC-SHA256 NIK + pepper env (hex); untuk cek duplikat',
    `nik_last4`    CHAR(4)      NOT NULL COMMENT '4 digit terakhir NIK untuk tampilan',
    `ktp_name`     VARCHAR(200) NOT NULL,
    `ktp_address`  TEXT         NULL,
    `ktp_file`     VARCHAR(80)  NOT NULL COMMENT 'nama file acak di penyimpanan',
    `ktp_filename` VARCHAR(255) NOT NULL COMMENT 'nama file asli dari pengunggah',
    `ktp_mime`     VARCHAR(50)  NOT NULL,
    `ktp_size`     INT          NOT NULL,
    `ktp_sha256`   CHAR(64)     NOT NULL,
    `submitted_by` VARCHAR(10)  NOT NULL,
    `submitted_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `status`       ENUM('PENDING','APPROVED','REJECTED','SUPERSEDED') NOT NULL DEFAULT 'PENDING',
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ckyc_contact_version` (`contact_id`, `version_no`),
    KEY `idx_ckyc_nik_hash`  (`nik_hash`),
    KEY `idx_ckyc_status`    (`status`),
    KEY `idx_ckyc_submitter` (`submitted_by`),
    CONSTRAINT `chk_ckyc_version`   CHECK (`version_no` >= 1),
    CONSTRAINT `chk_ckyc_size`      CHECK (`ktp_size` > 0),
    CONSTRAINT `chk_ckyc_nik_hash`  CHECK (`nik_hash` REGEXP '^[0-9a-fA-F]{64}$'),
    CONSTRAINT `chk_ckyc_sha256`    CHECK (`ktp_sha256` REGEXP '^[0-9a-fA-F]{64}$'),
    CONSTRAINT `chk_ckyc_last4`     CHECK (`nik_last4` REGEXP '^[0-9]{4}$'),
    CONSTRAINT `fk_ckyc_contact`   FOREIGN KEY (`contact_id`)   REFERENCES `contacts` (`id`)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT `fk_ckyc_submitter` FOREIGN KEY (`submitted_by`) REFERENCES `users` (`id`)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Riwayat pengajuan KTP per kontak; kolom inti immutable (trigger SR-16)';

-- ----------------------------------------------------------------------------
-- 3. contact_kyc_decisions (append-only)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `contact_kyc_decisions` (
    `id`           BIGINT       NOT NULL AUTO_INCREMENT,
    `kyc_id`       BIGINT       NOT NULL,
    `decision`     ENUM('ACC','DEC') NOT NULL,
    `decided_by`   VARCHAR(10)  NOT NULL,
    `decided_role` VARCHAR(30)  NOT NULL COMMENT 'snapshot users.role saat memutuskan',
    `decided_at`   DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    `reason`       VARCHAR(500) NULL,
    `ip_address`   VARCHAR(45)  NULL,
    PRIMARY KEY (`id`),
    KEY `idx_ckycd_kyc`  (`kyc_id`, `decision`),
    KEY `idx_ckycd_user` (`decided_by`),
    CONSTRAINT `fk_ckycd_kyc`  FOREIGN KEY (`kyc_id`)     REFERENCES `contact_kyc` (`id`)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT `fk_ckycd_user` FOREIGN KEY (`decided_by`) REFERENCES `users` (`id`)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Keputusan ACC/DEC verifikasi KTP; append-only (trigger SR-16)';

-- ----------------------------------------------------------------------------
-- 4. contact_kyc_file_access (append-only; satu baris per pembukaan file KTP)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `contact_kyc_file_access` (
    `id`          BIGINT      NOT NULL AUTO_INCREMENT,
    `kyc_id`      BIGINT      NOT NULL,
    `user_id`     VARCHAR(10) NOT NULL,
    `user_role`   VARCHAR(30) NOT NULL,
    `accessed_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    `ip_address`  VARCHAR(45) NULL,
    PRIMARY KEY (`id`),
    KEY `idx_ckyca_kyc`  (`kyc_id`, `accessed_at`),
    KEY `idx_ckyca_user` (`user_id`, `accessed_at`),
    CONSTRAINT `fk_ckyca_kyc`  FOREIGN KEY (`kyc_id`)  REFERENCES `contact_kyc` (`id`)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT `fk_ckyca_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Log pembukaan file KTP; append-only (trigger SR-16)';

-- ----------------------------------------------------------------------------
-- 5. Trigger immutable SR-16
-- ----------------------------------------------------------------------------
DROP TRIGGER IF EXISTS `trg_contact_kyc_bu`;
DROP TRIGGER IF EXISTS `trg_contact_kyc_bd`;
DROP TRIGGER IF EXISTS `trg_contact_kyc_decisions_bu`;
DROP TRIGGER IF EXISTS `trg_contact_kyc_decisions_bd`;
DROP TRIGGER IF EXISTS `trg_contact_kyc_file_access_bu`;
DROP TRIGGER IF EXISTS `trg_contact_kyc_file_access_bd`;

DELIMITER $$

CREATE TRIGGER `trg_contact_kyc_bu` BEFORE UPDATE ON `contact_kyc`
FOR EACH ROW
BEGIN
    -- kolom inti tidak boleh berubah; hanya `status` yang boleh bergerak
    IF NOT (OLD.`id` <=> NEW.`id`) OR NOT (OLD.`contact_id` <=> NEW.`contact_id`)
       OR NOT (OLD.`version_no` <=> NEW.`version_no`) OR NOT (OLD.`nik_enc` <=> NEW.`nik_enc`)
       OR NOT (OLD.`nik_hash` <=> NEW.`nik_hash`) OR NOT (OLD.`nik_last4` <=> NEW.`nik_last4`)
       OR NOT (OLD.`ktp_name` <=> NEW.`ktp_name`) OR NOT (OLD.`ktp_address` <=> NEW.`ktp_address`)
       OR NOT (OLD.`ktp_file` <=> NEW.`ktp_file`) OR NOT (OLD.`ktp_filename` <=> NEW.`ktp_filename`)
       OR NOT (OLD.`ktp_mime` <=> NEW.`ktp_mime`) OR NOT (OLD.`ktp_size` <=> NEW.`ktp_size`)
       OR NOT (OLD.`ktp_sha256` <=> NEW.`ktp_sha256`)
       OR NOT (OLD.`submitted_by` <=> NEW.`submitted_by`) OR NOT (OLD.`submitted_at` <=> NEW.`submitted_at`) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-16 VIOLATION: contact_kyc - data KTP/NIK, versi, dan pengaju bersifat immutable.';
    END IF;
    IF NOT (OLD.`status` <=> NEW.`status`) THEN
        IF OLD.`status` <> 'PENDING' THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'SR-16 VIOLATION: contact_kyc berstatus final tidak dapat diubah / dibuka kembali.';
        END IF;
        IF NEW.`status` NOT IN ('APPROVED', 'REJECTED', 'SUPERSEDED') THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'SR-16 VIOLATION: contact_kyc status hanya boleh PENDING -> APPROVED/REJECTED/SUPERSEDED.';
        END IF;
    END IF;
END$$

CREATE TRIGGER `trg_contact_kyc_bd` BEFORE DELETE ON `contact_kyc`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'SR-16 VIOLATION: contact_kyc adalah arsip verifikasi KTP, baris tidak boleh dihapus.';
END$$

CREATE TRIGGER `trg_contact_kyc_decisions_bu` BEFORE UPDATE ON `contact_kyc_decisions`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'SR-16 VIOLATION: contact_kyc_decisions bersifat append-only (immutable).';
END$$

CREATE TRIGGER `trg_contact_kyc_decisions_bd` BEFORE DELETE ON `contact_kyc_decisions`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'SR-16 VIOLATION: contact_kyc_decisions bersifat append-only (immutable).';
END$$

CREATE TRIGGER `trg_contact_kyc_file_access_bu` BEFORE UPDATE ON `contact_kyc_file_access`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'SR-16 VIOLATION: contact_kyc_file_access bersifat append-only (immutable).';
END$$

CREATE TRIGGER `trg_contact_kyc_file_access_bd` BEFORE DELETE ON `contact_kyc_file_access`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'SR-16 VIOLATION: contact_kyc_file_access bersifat append-only (immutable).';
END$$

DELIMITER ;

-- ----------------------------------------------------------------------------
-- 6. Penjaga contacts.kyc_status di level database (bukan hanya PHP)
--    BU : menjadi APPROVED hanya bila pengajuan contact_kyc TERBARU (version_no terbesar) berstatus
--         APPROVED DAN sudah punya baris keputusan ACC. Selain itu status tidak boleh kembali ke
--         LEGACY (agar gerbang transaksi tidak bisa dilewati dengan mengembalikan status).
--    BI : kontak baru tidak boleh langsung APPROVED (belum mungkin ada pengajuan untuk id baru).
--    Hanya PERPINDAHAN ke APPROVED yang diperiksa, sehingga ubah alamat/telepon kontak yang sudah
--    APPROVED tidak ikut terblokir saat ada pengajuan versi baru yang masih PENDING.
-- ----------------------------------------------------------------------------
DROP TRIGGER IF EXISTS `trg_contacts_bu_kyc_guard`;
DROP TRIGGER IF EXISTS `trg_contacts_bi_kyc_guard`;

DELIMITER $$

CREATE TRIGGER `trg_contacts_bu_kyc_guard` BEFORE UPDATE ON `contacts`
FOR EACH ROW
BEGIN
    DECLARE v_kyc_id BIGINT      DEFAULT NULL;
    DECLARE v_status VARCHAR(12) DEFAULT NULL;
    DECLARE v_acc    INT         DEFAULT 0;

    IF NEW.`kyc_status` = 'LEGACY' AND OLD.`kyc_status` <> 'LEGACY' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-16 VIOLATION: contacts.kyc_status tidak boleh dikembalikan ke LEGACY.';
    END IF;

    IF NEW.`kyc_status` = 'APPROVED' AND OLD.`kyc_status` <> 'APPROVED' THEN
        SELECT `id`, `status` INTO v_kyc_id, v_status
          FROM `contact_kyc`
         WHERE `contact_id` = NEW.`id`
         ORDER BY `version_no` DESC
         LIMIT 1;

        IF v_kyc_id IS NULL THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'SR-16 VIOLATION: kyc_status APPROVED ditolak - kontak ini belum punya pengajuan KTP.';
        END IF;
        IF v_status <> 'APPROVED' THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'SR-16 VIOLATION: kyc_status APPROVED ditolak - pengajuan KTP terbaru belum APPROVED.';
        END IF;

        SELECT COUNT(*) INTO v_acc
          FROM `contact_kyc_decisions`
         WHERE `kyc_id` = v_kyc_id AND `decision` = 'ACC';

        IF v_acc = 0 THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'SR-16 VIOLATION: kyc_status APPROVED ditolak - belum ada keputusan ACC untuk pengajuan KTP terbaru.';
        END IF;
    END IF;
END$$

CREATE TRIGGER `trg_contacts_bi_kyc_guard` BEFORE INSERT ON `contacts`
FOR EACH ROW
BEGIN
    IF NEW.`kyc_status` = 'APPROVED' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-16 VIOLATION: kontak baru tidak boleh langsung berstatus KYC APPROVED.';
    END IF;
END$$

DELIMITER ;

-- ----------------------------------------------------------------------------
-- 7. Gerbang transaksi
--    fn_kyc_blocked(id) = 1 bila kontak berstatus PENDING atau REJECTED. LEGACY dan APPROVED lolos.
--    NULL / id yang tidak ada -> 0 (FK yang menangani id tidak valid, lead lama tanpa contact tetap jalan).
--    Kolom asli: invoices.customer_id, vendor_bills.vendor_id, purchase_orders.vendor_id,
--                sales_orders.customer_id, crm_leads.contact_id.
--    Hanya INSERT yang dijaga: dokumen lama tetap bisa dibayar / dikirim / diubah statusnya.
-- ----------------------------------------------------------------------------
DROP FUNCTION IF EXISTS `fn_kyc_blocked`;
DELIMITER //
CREATE FUNCTION `fn_kyc_blocked`(p_contact_id VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci)
RETURNS TINYINT(1)
READS SQL DATA
BEGIN
    DECLARE v_status VARCHAR(12) DEFAULT NULL;
    IF p_contact_id IS NULL THEN
        RETURN 0;
    END IF;
    SELECT `kyc_status` INTO v_status FROM `contacts` WHERE `id` = p_contact_id;
    RETURN IF(v_status IN ('PENDING', 'REJECTED'), 1, 0);
END //
DELIMITER ;

-- 7a. Digabung ke trigger yang sudah ada (logika asli dipertahankan, gerbang KYC ditambahkan di akhir)
DROP TRIGGER IF EXISTS `trg_invoices_bi`;
DROP TRIGGER IF EXISTS `trg_vendor_bills_bi`;
DROP TRIGGER IF EXISTS `trg_crm_leads_bi_contact_required`;

DELIMITER //

CREATE TRIGGER `trg_invoices_bi`
BEFORE INSERT ON `invoices`
FOR EACH ROW
BEGIN
    -- [003] SR-21
    IF TRIM(COALESCE(NEW.`idempotency_key`, '')) = '' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-21 VIOLATION: idempotency_key is required for every posting.';
    END IF;
    -- [014] KYC
    IF fn_kyc_blocked(NEW.`customer_id`) = 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-16 VIOLATION: Kontak berstatus KYC PENDING/REJECTED tidak boleh dipakai pada invoice.';
    END IF;
END //

CREATE TRIGGER `trg_vendor_bills_bi`
BEFORE INSERT ON `vendor_bills`
FOR EACH ROW
BEGIN
    -- [003] SR-21
    IF TRIM(COALESCE(NEW.`idempotency_key`, '')) = '' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-21 VIOLATION: idempotency_key is required for every posting.';
    END IF;
    -- [014] KYC
    IF fn_kyc_blocked(NEW.`vendor_id`) = 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-16 VIOLATION: Kontak berstatus KYC PENDING/REJECTED tidak boleh dipakai pada vendor bill.';
    END IF;
END //

CREATE TRIGGER trg_crm_leads_bi_contact_required
BEFORE INSERT ON crm_leads
FOR EACH ROW
BEGIN
    -- [012] Lead baru wajib punya Contact
    IF NEW.contact_id IS NULL OR CHAR_LENGTH(TRIM(NEW.contact_id)) = 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Lead baru wajib terhubung ke Contact (contacts.id).';
    END IF;
    -- [014] KYC
    IF fn_kyc_blocked(NEW.contact_id) = 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-16 VIOLATION: Kontak berstatus KYC PENDING/REJECTED tidak boleh dipakai pada lead.';
    END IF;
END //

DELIMITER ;

-- 7b. Tabel yang TIDAK punya trigger BEFORE INSERT di 001-013: trigger baru (tidak menimpa apa pun).
--     api.php membuat SO dan PO lewat INSERT langsung, bukan lewat prosedur, sehingga prosedur saja
--     tidak cukup. MariaDB >= 10.2.3 dan MySQL >= 5.7.2 mengizinkan beberapa trigger per event.
DROP TRIGGER IF EXISTS `trg_sales_orders_bi_kyc`;
DROP TRIGGER IF EXISTS `trg_purchase_orders_bi_kyc`;

DELIMITER //

CREATE TRIGGER `trg_sales_orders_bi_kyc`
BEFORE INSERT ON `sales_orders`
FOR EACH ROW
BEGIN
    IF fn_kyc_blocked(NEW.`customer_id`) = 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-16 VIOLATION: Kontak berstatus KYC PENDING/REJECTED tidak boleh dipakai pada Sales Order.';
    END IF;
END //

CREATE TRIGGER `trg_purchase_orders_bi_kyc`
BEFORE INSERT ON `purchase_orders`
FOR EACH ROW
BEGIN
    IF fn_kyc_blocked(NEW.`vendor_id`) = 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SR-16 VIOLATION: Kontak berstatus KYC PENDING/REJECTED tidak boleh dipakai pada Purchase Order.';
    END IF;
END //

DELIMITER ;

-- 7c. Prosedur pembuatan Sales Order (003: sp_confirm_sales_order) - salinan PERSIS dari 003,
--     hanya ditambah satu pemeriksaan KYC tepat setelah pemeriksaan contacts.is_active.

DELIMITER //
DROP PROCEDURE IF EXISTS `sp_confirm_sales_order` //
CREATE PROCEDURE `sp_confirm_sales_order`(
    IN  p_customer_id  VARCHAR(10),
    IN  p_sku          VARCHAR(30),
    IN  p_warehouse    VARCHAR(20),
    IN  p_qty          DECIMAL(10,2),
    IN  p_discount_pct DECIMAL(5,2),
    IN  p_actor_id     VARCHAR(10),
    OUT p_so_id        VARCHAR(20)
)
SQL SECURITY INVOKER
BEGIN
    DECLARE v_price        DECIMAL(15,2) DEFAULT NULL;
    DECLARE v_cost         DECIMAL(15,2) DEFAULT 0;
    DECLARE v_on_hand      DECIMAL(15,4) DEFAULT NULL;
    DECLARE v_available    DECIMAL(15,4) DEFAULT 0;
    DECLARE v_credit_limit DECIMAL(15,2) DEFAULT NULL;
    DECLARE v_tax          DECIMAL(5,4);
    DECLARE v_net          DECIMAL(15,2);
    DECLARE v_gross        DECIMAL(15,2);
    DECLARE v_exposure     DECIMAL(15,2);

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        SET p_so_id = NULL;
        RESIGNAL;
    END;

    SET p_so_id = NULL;
    START TRANSACTION;

    -- 1. Product must exist, be active and saleable
    SELECT `sales_price`, `standard_cost`
      INTO v_price, v_cost
      FROM `products`
     WHERE `sku` = p_sku AND `is_active` = 1;

    IF v_price IS NULL OR v_price <= 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Product not found or not saleable (price <= 0).';
    END IF;

    -- 2. Quantity and discount (SR-07: max 10 percent)
    IF p_qty IS NULL OR p_qty < 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Quantity must be at least 1.';
    END IF;
    IF p_discount_pct IS NULL OR p_discount_pct < 0 OR p_discount_pct > 10 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'SR-07 VIOLATION: Sales discount must be between 0 and 10 percent.';
    END IF;

    -- 3. Available stock check, row locked (SR-04 / SR-09)
    SELECT `on_hand`, (`on_hand` - `reserved`)
      INTO v_on_hand, v_available
      FROM `inventory_stock`
     WHERE `sku` = p_sku AND `warehouse_code` = p_warehouse
       FOR UPDATE;

    IF v_on_hand IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Stock record not found for this SKU and warehouse.';
    END IF;
    IF p_qty > v_available THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'SR-04 VIOLATION: Insufficient available stock. Cannot reserve more than Available.';
    END IF;

    -- 4. Customer and credit exposure (SR-08)
    SELECT `credit_limit`
      INTO v_credit_limit
      FROM `contacts`
     WHERE `id` = p_customer_id AND `is_active` = 1
       AND `contact_type` IN ('Customer', 'Both');

    IF v_credit_limit IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Active customer contact not found.';
    END IF;

    -- [014] KYC: kontak PENDING / REJECTED tidak boleh dipakai pada Sales Order
    IF fn_kyc_blocked(p_customer_id) = 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'SR-16 VIOLATION: Kontak berstatus KYC PENDING/REJECTED tidak boleh dipakai pada Sales Order.';
    END IF;

    SET v_tax      = fn_tax_rate('PPN-OUT');
    SET v_net      = ROUND(p_qty * v_price * (1 - p_discount_pct / 100), 2);
    SET v_gross    = ROUND(v_net * (1 + v_tax), 2);
    SET v_exposure = fn_customer_exposure(p_customer_id);

    IF (v_exposure + v_gross) > v_credit_limit THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'SR-08 VIOLATION: Customer credit limit exceeded.';
    END IF;

    -- 5. Number, reserve, record
    SET p_so_id = next_doc_number('SO');

    UPDATE `inventory_stock`
       SET `reserved` = `reserved` + p_qty
     WHERE `sku` = p_sku AND `warehouse_code` = p_warehouse;

    INSERT INTO `sales_orders`
        (`id`, `customer_id`, `sku`, `warehouse_code`, `qty_ordered`, `unit_price`,
         `discount_pct`, `tax_rate`, `status`, `actor_id`, `confirmed_at`)
    VALUES
        (p_so_id, p_customer_id, p_sku, p_warehouse, p_qty, v_price,
         p_discount_pct, v_tax, 'Sales Order', p_actor_id, NOW());

    INSERT INTO `stock_moves`
        (`move_type`, `sku`, `warehouse_code`, `quantity`, `unit_cost`,
         `source_document`, `idempotency_key`, `description`, `actor_id`)
    VALUES
        ('Reservation', p_sku, p_warehouse, p_qty, v_cost,
         p_so_id, CONCAT(p_so_id, ':RESERVE'),
         CONCAT('Reserved ', p_qty, ' of ', p_sku, ' for ', p_so_id), p_actor_id);

    COMMIT;
    SELECT p_so_id AS `confirmed_so_id`, v_net AS `net_amount`, v_gross AS `gross_amount`;
END //
DELIMITER ;

-- ----------------------------------------------------------------------------
-- 8. Backfill: TIDAK ada baris contact_kyc untuk data lama. Semua kontak yang ada (C001-C006,
--    V01-V04, dst.) sudah LEGACY lewat DEFAULT kolom dan tetap berjalan tanpa KTP.
--    Satu baris audit_trail mencatat daftar id kontak yang ditandai LEGACY (hanya dibuat sekali).
-- ----------------------------------------------------------------------------
SET SESSION group_concat_max_len = 1048576;

INSERT INTO `audit_trail`
    (`table_name`, `record_id`, `action`, `old_state`, `new_state`, `changed_fields`,
     `actor_id`, `actor_role`, `source_document`, `created_at`)
SELECT 'contacts', '014_contact_kyc', 'KYC_BACKFILL_LEGACY', NULL,
       CONCAT('{"kyc_status":"LEGACY","count":', COUNT(*),
              ',"contact_ids":[', GROUP_CONCAT(JSON_QUOTE(`id`) ORDER BY `id` SEPARATOR ','), ']}'),
       '["kyc_status"]', NULL, NULL, '014_contact_kyc', NOW()
  FROM `contacts`
 WHERE `kyc_status` = 'LEGACY'
HAVING COUNT(*) > 0
   AND NOT EXISTS (SELECT 1 FROM `audit_trail` WHERE `action` = 'KYC_BACKFILL_LEGACY');

-- ----------------------------------------------------------------------------
-- Ringkasan (hanya membaca)
-- ----------------------------------------------------------------------------
SELECT `kyc_status`, COUNT(*) AS jumlah_kontak FROM `contacts` GROUP BY `kyc_status`;
SELECT `id`, `action`, `new_state` FROM `audit_trail` WHERE `action` = 'KYC_BACKFILL_LEGACY';
-- Setiap baris di bawah harus punya gerbang KYC (kolom memakai_gerbang_kyc = 1)
SELECT event_object_table AS tabel, trigger_name,
       (action_statement LIKE '%fn_kyc_blocked%') AS memakai_gerbang_kyc
  FROM information_schema.triggers
 WHERE trigger_schema = DATABASE()
   AND trigger_name IN ('trg_invoices_bi','trg_vendor_bills_bi','trg_crm_leads_bi_contact_required',
                        'trg_sales_orders_bi_kyc','trg_purchase_orders_bi_kyc')
 ORDER BY event_object_table;
SELECT routine_name, (routine_definition LIKE '%fn_kyc_blocked%') AS memakai_gerbang_kyc
  FROM information_schema.routines
 WHERE routine_schema = DATABASE() AND routine_name = 'sp_confirm_sales_order';
