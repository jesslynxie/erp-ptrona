-- ============================================================================
-- PT RONA KOPI RIAU - ERP DATABASE (MariaDB 10.4+ / phpMyAdmin)
-- File    : 001_schema_core.sql
-- Purpose : Database creation, core settings, document sequences, RBAC
--           (roles + users), SR rule registry, issue / ticket management
-- Database: db_erp_rona   (utf8mb4 / utf8mb4_unicode_ci)
-- Order   : 001 -> 002 -> 003 -> 004   (run strictly in this order)
--
-- WARNING : Every table is created with DROP TABLE IF EXISTS so the script can
--           be re-run safely on a development database. Do NOT re-run on a
--           database that already holds production data.
-- ============================================================================

-- The database must exist before USE can work, so it is created (if needed)
-- and selected as the very first statements of this file.
CREATE DATABASE IF NOT EXISTS `db_erp_rona`
    DEFAULT CHARACTER SET utf8mb4
    DEFAULT COLLATE utf8mb4_unicode_ci;

-- Force the default collation even if the database was created earlier with
-- phpMyAdmin's default (utf8mb4_general_ci). Stored routines inherit this
-- collation, so a mismatch would cause error #1267 (illegal mix of collations).
ALTER DATABASE `db_erp_rona`
    CHARACTER SET = utf8mb4
    COLLATE = utf8mb4_unicode_ci;

USE `db_erp_rona`;

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET @OLD_FOREIGN_KEY_CHECKS = @@FOREIGN_KEY_CHECKS;
SET @OLD_SQL_MODE = @@SQL_MODE;
SET FOREIGN_KEY_CHECKS = 0;
SET SQL_MODE = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION';

-- ----------------------------------------------------------------------------
-- 1. DOCUMENT SEQUENCES (SR-16 / SR-21: unique, gap-controlled document numbers)
--    Consumed by the function next_doc_number() created in 003.
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS `document_sequences`;
CREATE TABLE `document_sequences` (
    `id`          INT          NOT NULL AUTO_INCREMENT,
    `prefix`      VARCHAR(10)  NOT NULL,
    `description` VARCHAR(200) NULL,
    `next_number` INT          NOT NULL DEFAULT 1,
    `pad_length`  INT          NOT NULL DEFAULT 5,
    `fiscal_year` INT          NOT NULL,
    `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_docseq_prefix` (`prefix`),
    CONSTRAINT `chk_docseq_next_positive` CHECK (`next_number` > 0),
    CONSTRAINT `chk_docseq_pad_range`     CHECK (`pad_length` BETWEEN 3 AND 10)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 2. RBAC - ROLES
--    default_modules / allowed_modules hold JSON arrays, e.g. ["sales","contacts"].
--    JSON is stored as LONGTEXT + JSON_VALID() check (identical behaviour on
--    MariaDB and MySQL, no JSONB / PostgreSQL types).
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS `roles`;
CREATE TABLE `roles` (
    `code`            VARCHAR(30)  NOT NULL,
    `name`            VARCHAR(100) NOT NULL,
    `description`     VARCHAR(255) NULL,
    `default_modules` LONGTEXT     NULL COMMENT 'JSON array of module keys granted by default',
    `is_system`       TINYINT(1)   NOT NULL DEFAULT 0,
    `is_active`       TINYINT(1)   NOT NULL DEFAULT 1,
    `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`code`),
    CONSTRAINT `chk_roles_modules_json` CHECK (`default_modules` IS NULL OR JSON_VALID(`default_modules`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 3. RBAC - USERS
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS `users`;
CREATE TABLE `users` (
    `id`              VARCHAR(10)  NOT NULL COMMENT 'U001, U002, ...',
    `name`            VARCHAR(100) NOT NULL,
    `role`            VARCHAR(30)  NOT NULL,
    `email`           VARCHAR(150) NULL,
    `allowed_modules` LONGTEXT     NULL COMMENT 'JSON array of module keys for this user',
    `is_active`       TINYINT(1)   NOT NULL DEFAULT 1,
    `password_hash`   VARCHAR(255) NULL COMMENT 'bcrypt/argon2 hash set by the application',
    `last_login_at`   DATETIME     NULL,
    `metadata`        LONGTEXT     NULL,
    `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_users_email` (`email`),
    KEY `idx_users_role` (`role`),
    CONSTRAINT `chk_users_modules_json`  CHECK (`allowed_modules` IS NULL OR JSON_VALID(`allowed_modules`)),
    CONSTRAINT `chk_users_metadata_json` CHECK (`metadata` IS NULL OR JSON_VALID(`metadata`)),
    CONSTRAINT `fk_users_role` FOREIGN KEY (`role`) REFERENCES `roles` (`code`)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 4. SR CATEGORIES & SR TYPES - metadata-driven business-rule registry
--    New SR codes can be added later with plain INSERTs (no DDL change).
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS `sr_types`;
DROP TABLE IF EXISTS `sr_categories`;

CREATE TABLE `sr_categories` (
    `id`          INT          NOT NULL AUTO_INCREMENT,
    `code`        VARCHAR(20)  NOT NULL,
    `name`        VARCHAR(100) NOT NULL,
    `description` VARCHAR(255) NULL,
    `is_active`   TINYINT(1)   NOT NULL DEFAULT 1,
    `sort_order`  INT          NOT NULL DEFAULT 0,
    `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_sr_categories_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `sr_types` (
    `id`                INT          NOT NULL AUTO_INCREMENT,
    `code`              VARCHAR(20)  NOT NULL,
    `category_id`       INT          NOT NULL,
    `name`              VARCHAR(200) NOT NULL,
    `description`       TEXT         NOT NULL,
    `severity_level`    INT          NOT NULL DEFAULT 3,
    `impact_modules`    LONGTEXT     NULL COMMENT 'JSON array, e.g. ["Inventory","Sales"]',
    `default_sla_hours` INT          NOT NULL DEFAULT 24,
    `validation_rules`  LONGTEXT     NULL COMMENT 'Machine-readable rule definition (JSON)',
    `enforcement_type`  ENUM('Hard','Soft','Advisory') NOT NULL DEFAULT 'Hard',
    `is_active`         TINYINT(1)   NOT NULL DEFAULT 1,
    `metadata`          LONGTEXT     NULL COMMENT 'Dynamic extensible attributes (JSON)',
    `created_at`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_sr_types_code` (`code`),
    KEY `idx_sr_types_category` (`category_id`),
    CONSTRAINT `chk_sr_types_severity` CHECK (`severity_level` BETWEEN 1 AND 5),
    CONSTRAINT `chk_sr_types_sla`      CHECK (`default_sla_hours` > 0),
    CONSTRAINT `chk_sr_types_impact_json` CHECK (`impact_modules` IS NULL OR JSON_VALID(`impact_modules`)),
    CONSTRAINT `chk_sr_types_rules_json`  CHECK (`validation_rules` IS NULL OR JSON_VALID(`validation_rules`)),
    CONSTRAINT `chk_sr_types_meta_json`   CHECK (`metadata` IS NULL OR JSON_VALID(`metadata`)),
    CONSTRAINT `fk_sr_types_category` FOREIGN KEY (`category_id`) REFERENCES `sr_categories` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 5. ISSUE MANAGEMENT - TICKETS (SR violation / anomaly tracking)
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS `issue_attachments`;
DROP TABLE IF EXISTS `issue_logs_audit`;
DROP TABLE IF EXISTS `issues_tickets`;

CREATE TABLE `issues_tickets` (
    `id`              VARCHAR(36)  NOT NULL COMMENT 'UUID',
    `ticket_number`   VARCHAR(30)  NOT NULL,
    `sr_type_id`      INT          NOT NULL,
    `title`           VARCHAR(300) NOT NULL,
    `description`     TEXT         NULL,
    `severity_level`  INT          NOT NULL,
    `status`          ENUM('Open','In Progress','Resolved','Closed','Escalated') NOT NULL DEFAULT 'Open',
    `priority`        ENUM('Critical','High','Medium','Low') NOT NULL DEFAULT 'Medium',
    `source_document` VARCHAR(50)  NULL,
    `source_module`   VARCHAR(30)  NULL,
    `assigned_to`     VARCHAR(100) NULL,
    `reported_by`     VARCHAR(100) NOT NULL,
    `resolution`      TEXT         NULL,
    `due_at`          DATETIME     NULL,
    `resolved_at`     DATETIME     NULL,
    `custom_fields`   LONGTEXT     NULL COMMENT 'Dynamic per-SR fields (JSON), no DDL change needed',
    `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_issues_ticket_number` (`ticket_number`),
    KEY `idx_issues_sr_type` (`sr_type_id`),
    KEY `idx_issues_status` (`status`),
    KEY `idx_issues_source` (`source_document`),
    CONSTRAINT `chk_issues_severity`    CHECK (`severity_level` BETWEEN 1 AND 5),
    CONSTRAINT `chk_issues_custom_json` CHECK (`custom_fields` IS NULL OR JSON_VALID(`custom_fields`)),
    CONSTRAINT `fk_issues_sr_type` FOREIGN KEY (`sr_type_id`) REFERENCES `sr_types` (`id`)
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `issue_logs_audit` (
    `id`            BIGINT       NOT NULL AUTO_INCREMENT,
    `ticket_id`     VARCHAR(36)  NOT NULL,
    `action`        VARCHAR(50)  NOT NULL,
    `old_state`     LONGTEXT     NULL,
    `new_state`     LONGTEXT     NULL,
    `changed_by`    VARCHAR(100) NOT NULL,
    `change_reason` TEXT         NULL,
    `metadata`      LONGTEXT     NULL,
    `created_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_issue_logs_ticket`  (`ticket_id`),
    KEY `idx_issue_logs_created` (`created_at`),
    CONSTRAINT `chk_issue_logs_old_json` CHECK (`old_state` IS NULL OR JSON_VALID(`old_state`)),
    CONSTRAINT `chk_issue_logs_new_json` CHECK (`new_state` IS NULL OR JSON_VALID(`new_state`)),
    CONSTRAINT `chk_issue_logs_meta_json` CHECK (`metadata` IS NULL OR JSON_VALID(`metadata`)),
    CONSTRAINT `fk_issue_logs_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `issues_tickets` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `issue_attachments` (
    `id`              BIGINT       NOT NULL AUTO_INCREMENT,
    `ticket_id`       VARCHAR(36)  NOT NULL,
    `file_name`       VARCHAR(255) NOT NULL,
    `file_type`       VARCHAR(100) NULL,
    `file_size_bytes` BIGINT       NULL,
    `file_path`       VARCHAR(500) NOT NULL,
    `uploaded_by`     VARCHAR(100) NOT NULL,
    `description`     VARCHAR(255) NULL,
    `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_issue_attachments_ticket` (`ticket_id`),
    CONSTRAINT `chk_issue_att_size` CHECK (`file_size_bytes` IS NULL OR `file_size_bytes` >= 0),
    CONSTRAINT `fk_issue_attachments_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `issues_tickets` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Restore session settings
-- ----------------------------------------------------------------------------
SET SQL_MODE = @OLD_SQL_MODE;
SET FOREIGN_KEY_CHECKS = @OLD_FOREIGN_KEY_CHECKS;