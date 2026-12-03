-- ============================================================================
-- 013_login_security.sql
-- PT Rona Kopi Riau - Keamanan login (drag captcha + batas percobaan gagal)
-- Jalankan SETELAH 001-012. Aman dijalankan ulang.
-- ============================================================================
USE `db_erp_rona`;

CREATE TABLE IF NOT EXISTS `login_attempts` (
    `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `email`        VARCHAR(150) NOT NULL,
    `ip_address`   VARCHAR(45)  NOT NULL,
    `success`      TINYINT(1)   NOT NULL DEFAULT 0,
    `attempted_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_la_email` (`email`, `success`, `attempted_at`),
    KEY `idx_la_ip`    (`ip_address`, `success`, `attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;