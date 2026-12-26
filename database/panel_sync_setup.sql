-- ============================================================================
-- External ISP Panel Integration - Manual Database Setup Script (Phase 1)
-- Target Database: isp_billing_db (MySQL / MariaDB, InnoDB, utf8mb4_unicode_ci)
--
-- IMPORTANT:
-- 1. Execute this file manually in phpMyAdmin (Import tab or SQL tab).
-- 2. Queries are ordered by foreign key dependencies.
-- 3. Existing tables, data, and schema_version are NOT modified.
-- ============================================================================

-- ----------------------------------------------------------------------------
-- Query 1: external_panel_connections
-- Purpose: Stores dealer-wise external ISP Master Panel login configs,
--          encrypted credentials, 24-hour auto-sync schedule, and last status.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `external_panel_connections` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `dealer_id` INT(11) NOT NULL COMMENT 'Links connection to an existing dealer in dealers.id',
  `isp_network` VARCHAR(60) NOT NULL COMMENT 'ISP/Network key (e.g. national_broadband, cybernetics, other_isp)',
  `panel_type` VARCHAR(60) NOT NULL COMMENT 'Panel driver key (e.g. nb_master_panel, cybernetics_master_panel)',
  `connection_label` VARCHAR(120) DEFAULT NULL COMMENT 'Optional admin-friendly connection label',
  `login_url` VARCHAR(500) NOT NULL COMMENT 'Master Panel login page URL (http/https)',
  `username` VARCHAR(120) NOT NULL COMMENT 'Master Panel login username',
  `password_enc` TEXT NOT NULL COMMENT 'AES-256-GCM encrypted password (never plain text)',
  `extra_config_json` TEXT DEFAULT NULL COMMENT 'Optional JSON for custom customer list URL or field overrides',
  `is_active` TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1 = enabled, 0 = disabled',
  `auto_sync_enabled` TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1 = included in automatic 24-hour sync',
  `sync_interval_hours` SMALLINT UNSIGNED NOT NULL DEFAULT 24 COMMENT 'Automatic sync interval in hours (default 24)',
  `last_test_at` DATETIME DEFAULT NULL COMMENT 'Timestamp of last connection test',
  `last_test_status` ENUM('untested','ok','failed') NOT NULL DEFAULT 'untested' COMMENT 'Result of last connection test',
  `last_test_message` VARCHAR(500) DEFAULT NULL COMMENT 'Summary message from last connection test',
  `last_sync_at` DATETIME DEFAULT NULL COMMENT 'Timestamp when last sync completed',
  `next_sync_at` DATETIME DEFAULT NULL COMMENT 'Scheduled timestamp for next automatic sync',
  `last_sync_status` ENUM('never','running','success','partial','failed') NOT NULL DEFAULT 'never' COMMENT 'Status of most recent sync',
  `last_error` TEXT DEFAULT NULL COMMENT 'Last sanitized error message if test or sync failed',
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_epc_dealer_net_user` (`dealer_id`, `isp_network`, `panel_type`, `username`),
  KEY `idx_epc_dealer` (`dealer_id`),
  KEY `idx_epc_due_sync` (`is_active`, `auto_sync_enabled`, `next_sync_at`),
  CONSTRAINT `fk_epc_dealer`
    FOREIGN KEY (`dealer_id`) REFERENCES `dealers` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Query 2: external_panel_package_maps
-- Purpose: Maps external ISP package names/plans to local packages.id
--          so imported customers satisfy dealer_package_rates constraints.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `external_panel_package_maps` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `connection_id` INT(11) NOT NULL COMMENT 'References external_panel_connections.id',
  `external_package_name` VARCHAR(150) NOT NULL COMMENT 'Exact package name returned by external ISP panel',
  `package_id` INT(11) NOT NULL COMMENT 'Mapped local package in packages.id',
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_eppm_conn_pkg` (`connection_id`, `external_package_name`),
  KEY `idx_eppm_package` (`package_id`),
  CONSTRAINT `fk_eppm_connection`
    FOREIGN KEY (`connection_id`) REFERENCES `external_panel_connections` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_eppm_package`
    FOREIGN KEY (`package_id`) REFERENCES `packages` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Query 3: external_panel_customer_links
-- Purpose: Tracks external panel subscriber IDs mapped to local customers.id
--          to prevent duplicate imports and enable safe incremental updates.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `external_panel_customer_links` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `connection_id` INT(11) NOT NULL COMMENT 'References external_panel_connections.id',
  `dealer_id` INT(11) NOT NULL COMMENT 'Dealer owning this synced customer',
  `external_user_id` VARCHAR(120) NOT NULL COMMENT 'Unique subscriber/username from external ISP panel',
  `customer_id` INT(11) NOT NULL COMMENT 'Linked local row in customers.id',
  `external_package_raw` VARCHAR(150) DEFAULT NULL COMMENT 'Last package string seen in external panel',
  `last_payload_hash` CHAR(64) DEFAULT NULL COMMENT 'SHA-256 hash of normalized fields to skip unchanged rows',
  `last_synced_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Timestamp when this customer was last synced',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_epcl_conn_ext_user` (`connection_id`, `external_user_id`),
  UNIQUE KEY `uq_epcl_customer` (`customer_id`),
  KEY `idx_epcl_dealer` (`dealer_id`),
  CONSTRAINT `fk_epcl_connection`
    FOREIGN KEY (`connection_id`) REFERENCES `external_panel_connections` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_epcl_dealer`
    FOREIGN KEY (`dealer_id`) REFERENCES `dealers` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_epcl_customer`
    FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Query 4: external_panel_sync_logs
-- Purpose: Stores audit trail, counts, and error logs for Connection Test,
--          Manual Sync Now, and automatic 24-hour Cron runs.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `external_panel_sync_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `connection_id` INT(11) NOT NULL COMMENT 'References external_panel_connections.id',
  `dealer_id` INT(11) NOT NULL COMMENT 'Dealer ID snapshot for quick filtering',
  `trigger_type` ENUM('test','manual','cron') NOT NULL COMMENT 'How the run was initiated',
  `status` ENUM('running','success','partial','failed') NOT NULL DEFAULT 'running' COMMENT 'Execution outcome',
  `total_fetched` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Total subscriber rows fetched from panel',
  `imported_count` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'New customers inserted',
  `updated_count` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Existing linked customers updated',
  `skipped_count` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Unchanged or skipped rows',
  `error_count` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Per-row errors encountered',
  `error_message` TEXT DEFAULT NULL COMMENT 'Sanitized failure reason or summary warning',
  `details_json` MEDIUMTEXT DEFAULT NULL COMMENT 'Structured warnings (e.g. unmapped packages, collisions)',
  `started_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `finished_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_epsl_conn_started` (`connection_id`, `started_at`, `id`),
  KEY `idx_epsl_dealer_started` (`dealer_id`, `started_at`),
  KEY `idx_epsl_status` (`status`, `started_at`),
  
  CONSTRAINT `fk_epsl_connection`
    FOREIGN KEY (`connection_id`) REFERENCES `external_panel_connections` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_epsl_dealer`
    FOREIGN KEY (`dealer_id`) REFERENCES `dealers` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
