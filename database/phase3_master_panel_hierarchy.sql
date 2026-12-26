-- ============================================================================
-- Phase 3: Master Panel Hierarchy Sync - Manual Database Setup Script
-- Target Database: isp_billing_db (MariaDB 10.11+ / MySQL 8+, InnoDB, utf8mb4_unicode_ci)
--
-- HIERARCHY SUPPORTED:
--   Main Client Master Panel (connection_scope = 'master', dealer_id = NULL)
--     -> Main Client Direct Customers (customers.dealer_id IS NULL)
--     -> Main Client Dealers / Sub-Dealers (dealers + external_panel_dealer_links)
--         -> Reported Customer Count & Individual Dealer Customers (customers.dealer_id = X)
--
-- IMPORTANT:
-- 1. Run database/panel_sync_setup.sql first if not already executed.
-- 2. Execute this file manually in phpMyAdmin (Import tab or SQL tab).
-- 3. Existing core tables (dealers, customers, bills, payments, packages)
--    and schema_version are NOT modified.
-- ============================================================================

-- ----------------------------------------------------------------------------
-- Query 1: Update external_panel_connections for Master Panel & Dealer scope
-- Purpose: Allows connection_scope ('master' vs 'dealer'), nullable dealer_id
--          for Main Client Master Panel connections, and scope_key uniqueness
--          so duplicate master connections are prevented even when dealer_id is NULL.
-- ----------------------------------------------------------------------------
ALTER TABLE `external_panel_connections`
  DROP FOREIGN KEY `fk_epc_dealer`;

ALTER TABLE `external_panel_connections`
  ADD COLUMN `connection_scope` ENUM('master','dealer') NOT NULL DEFAULT 'dealer'
    COMMENT 'master = Main Client Master Panel, dealer = single dealer panel' AFTER `id`,
  MODIFY COLUMN `dealer_id` INT(11) NULL DEFAULT NULL
    COMMENT 'NULL for master scope; dealers.id for dealer scope',
  ADD COLUMN `scope_key` VARCHAR(64) NOT NULL DEFAULT ''
    COMMENT 'Deterministic uniqueness key: master or dealer:<id>' AFTER `dealer_id`;

UPDATE `external_panel_connections`
SET `connection_scope` = IF(`dealer_id` IS NULL, 'master', 'dealer'),
    `scope_key` = IF(`dealer_id` IS NULL, 'master', CONCAT('dealer:', `dealer_id`));

ALTER TABLE `external_panel_connections`
  DROP INDEX `uq_epc_dealer_net_user`,
  ADD UNIQUE KEY `uq_epc_scope_net_user` (`scope_key`, `isp_network`, `panel_type`, `username`),
  ADD CONSTRAINT `fk_epc_dealer`
    FOREIGN KEY (`dealer_id`) REFERENCES `dealers` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE;

-- ----------------------------------------------------------------------------
-- Query 2: Create external_panel_dealer_links table
-- Purpose: Links external Master Panel dealers/sub-dealers to local dealers.id,
--          prevents duplicate dealer creation, and tracks reported vs synced counts.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `external_panel_dealer_links` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `connection_id` INT(11) NOT NULL COMMENT 'References external_panel_connections.id',
  `external_dealer_id` VARCHAR(120) NOT NULL COMMENT 'Unique dealer ID/code from Master Panel',
  `external_dealer_name` VARCHAR(150) NOT NULL COMMENT 'Dealer name reported by Master Panel',
  `external_dealer_username` VARCHAR(120) DEFAULT NULL COMMENT 'Dealer username reported by Master Panel',
  `dealer_id` INT(11) NOT NULL COMMENT 'Mapped local row in dealers.id',
  `reported_customer_count` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Total customer count reported by Master Panel',
  `synced_customer_count` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Actual customers linked locally for this dealer',
  `last_payload_hash` CHAR(64) DEFAULT NULL COMMENT 'SHA-256 hash of dealer payload for incremental updates',
  `last_synced_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Timestamp when dealer metadata/count was synced',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_epdl_conn_ext_dealer` (`connection_id`, `external_dealer_id`),
  UNIQUE KEY `uq_epdl_dealer` (`dealer_id`),
  KEY `idx_epdl_conn` (`connection_id`),
  CONSTRAINT `fk_epdl_connection`
    FOREIGN KEY (`connection_id`) REFERENCES `external_panel_connections` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_epdl_dealer`
    FOREIGN KEY (`dealer_id`) REFERENCES `dealers` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Query 3: Update external_panel_customer_links for Direct vs Dealer ownership
-- Purpose: Allows NULL dealer_id for Main Client direct customers, adds
--          owner_type ('direct' | 'dealer'), external_dealer_id, and
--          owner_scope_key so direct and dealer customers never mix or collide.
-- ----------------------------------------------------------------------------
ALTER TABLE `external_panel_customer_links`
  DROP FOREIGN KEY `fk_epcl_dealer`;

ALTER TABLE `external_panel_customer_links`
  MODIFY COLUMN `dealer_id` INT(11) NULL DEFAULT NULL
    COMMENT 'NULL for direct customers; dealers.id for dealer customers',
  ADD COLUMN `owner_type` ENUM('direct','dealer') NOT NULL DEFAULT 'dealer'
    COMMENT 'direct = Main Client direct customer, dealer = dealer customer' AFTER `dealer_id`,
  ADD COLUMN `external_dealer_id` VARCHAR(120) NULL DEFAULT NULL
    COMMENT 'External dealer ID when owner_type = dealer' AFTER `owner_type`,
  ADD COLUMN `owner_scope_key` VARCHAR(140) NOT NULL DEFAULT 'direct'
    COMMENT 'direct or dealer:<external_dealer_id> uniqueness key' AFTER `external_dealer_id`;

UPDATE `external_panel_customer_links`
SET `owner_type` = IF(`dealer_id` IS NULL, 'direct', 'dealer'),
    `owner_scope_key` = IF(`dealer_id` IS NULL, 'direct', CONCAT('local_dealer:', `dealer_id`));

ALTER TABLE `external_panel_customer_links`
  ADD KEY `idx_epcl_conn` (`connection_id`),
  ADD UNIQUE KEY `uq_epcl_conn_scope_ext_user` (`connection_id`, `owner_scope_key`, `external_user_id`),
  DROP INDEX `uq_epcl_conn_ext_user`,
  ADD KEY `idx_epcl_owner_dealer` (`connection_id`, `owner_type`, `external_dealer_id`),
  ADD CONSTRAINT `fk_epcl_dealer`
    FOREIGN KEY (`dealer_id`) REFERENCES `dealers` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE;

-- ----------------------------------------------------------------------------
-- Query 4: Update external_panel_sync_logs for Master Panel hierarchy metrics
-- Purpose: Allows nullable dealer_id for master-level sync logs and adds
--          counters for direct customers, sub-dealers, and dealer customers.
-- ----------------------------------------------------------------------------
ALTER TABLE `external_panel_sync_logs`
  DROP FOREIGN KEY `fk_epsl_dealer`;

ALTER TABLE `external_panel_sync_logs`
  MODIFY COLUMN `dealer_id` INT(11) NULL DEFAULT NULL
    COMMENT 'NULL for master hierarchy runs; dealers.id for single-dealer runs',
  ADD COLUMN `direct_fetched` INT UNSIGNED NOT NULL DEFAULT 0
    COMMENT 'Direct customers fetched from Master Panel' AFTER `status`,
  ADD COLUMN `dealers_fetched` INT UNSIGNED NOT NULL DEFAULT 0
    COMMENT 'Sub-dealers fetched from Master Panel' AFTER `direct_fetched`,
  ADD COLUMN `dealers_imported` INT UNSIGNED NOT NULL DEFAULT 0
    COMMENT 'New sub-dealers created in dealers table' AFTER `dealers_fetched`,
  ADD COLUMN `dealers_updated` INT UNSIGNED NOT NULL DEFAULT 0
    COMMENT 'Existing linked sub-dealers updated' AFTER `dealers_imported`,
  ADD COLUMN `dealer_customers_fetched` INT UNSIGNED NOT NULL DEFAULT 0
    COMMENT 'Total dealer-owned customers fetched across sub-dealers' AFTER `dealers_updated`,
  ADD CONSTRAINT `fk_epsl_dealer`
    FOREIGN KEY (`dealer_id`) REFERENCES `dealers` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE;
