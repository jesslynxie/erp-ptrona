USE `db_erp_rona`;

ALTER TABLE `sales_order_lines`
    ADD COLUMN IF NOT EXISTS `below_cost_approved` TINYINT(1) NOT NULL DEFAULT 0
    COMMENT '1 = harga net di bawah HPP, disetujui via PIN Finance'
    AFTER `subtotal`;