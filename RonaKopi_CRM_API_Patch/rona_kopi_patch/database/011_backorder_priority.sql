-- ============================================================================
-- 011_backorder_priority.sql
-- PT Rona Kopi Riau - Priority Order & Backorder (stok fisik TIDAK PERNAH negatif)
-- Jalankan SETELAH 001-010. Aman dijalankan ulang.
-- Diporting dari rona_kopi_erp_combined.html (isPriority / reservedQty / backorderQty).
--
-- Aturan bisnis:
--   * Order biasa : stok kurang => ditolak (SR-04 & SR-09, tidak berubah).
--   * Priority    : stok kurang => hanya qty yang tersedia yang direservasi; sisanya menjadi
--                   `qty_backorder` pada baris SO. WAJIB OTP Finance (tabel finance_approvals,
--                   migrasi 008) sebelum backorder dibuat.
--   * Saat stok masuk (penerimaan PO / produksi MO) backorder dialokasikan otomatis
--     secara FIFO (SO terlama dulu) oleh api.php -> allocate_backorders().
--   * Pengiriman hanya untuk qty yang sudah direservasi:
--       deliverable = qty - qty_delivered - qty_backorder
-- ============================================================================
USE `db_erp_rona`;

ALTER TABLE `sales_orders`
    ADD COLUMN IF NOT EXISTS `is_priority`  TINYINT(1)  NOT NULL DEFAULT 0 COMMENT '1 = Priority Order (boleh backorder dgn OTP Finance)' AFTER `gross_amount`,
    ADD COLUMN IF NOT EXISTS `quotation_id` VARCHAR(20) NULL COMMENT 'crm_quotations.id sumber SO (bila dari CRM)' AFTER `is_priority`;

ALTER TABLE `sales_order_lines`
    ADD COLUMN IF NOT EXISTS `qty_backorder` DECIMAL(10,2) NOT NULL DEFAULT 0.00
        COMMENT 'Qty belum terreservasi (menunggu stok). Reserved = qty - qty_delivered - qty_backorder' AFTER `qty_returned`;

-- Invarian: backorder tidak boleh negatif dan tidak boleh melebihi sisa yang belum terkirim
ALTER TABLE `sales_order_lines`
    ADD CONSTRAINT IF NOT EXISTS `chk_sol_backorder_range`
        CHECK (`qty_backorder` >= 0 AND `qty_backorder` <= `qty` - `qty_delivered`);

-- Percepat pencarian baris yang menunggu stok
ALTER TABLE `sales_order_lines`
    ADD INDEX IF NOT EXISTS `idx_sol_backorder` (`qty_backorder`, `sku`);

ALTER TABLE `sales_orders`
    ADD INDEX IF NOT EXISTS `idx_so_priority` (`is_priority`, `status`);