-- Manual upgrade for separate dealer billing models, portal period invoices,
-- and manual monthly outstanding snapshots.
-- Prerequisites: select the application database; dealers, dealer_invoices,
-- dealer_payment_allocations, and dealer_payments already exist. No invoice,
-- payment, allocation, or ledger rows are deleted or rewritten. Existing dealer
-- models default to Manual; configure portal dealers explicitly in Master Settings.
-- Run this upgrade before invoice_automation_setup.sql.

SET @portal_sql = IF(
  EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dealers' AND COLUMN_NAME = 'billing_model'),
  'SELECT 1',
  'ALTER TABLE dealers ADD COLUMN billing_model ENUM(''manual'',''portal'') NOT NULL DEFAULT ''manual'' AFTER portal_enabled'
);
PREPARE portal_stmt FROM @portal_sql; EXECUTE portal_stmt; DEALLOCATE PREPARE portal_stmt;

SET @portal_sql = IF(
  EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dealers' AND COLUMN_NAME = 'portal_invoice_day'),
  'SELECT 1',
  'ALTER TABLE dealers ADD COLUMN portal_invoice_day TINYINT UNSIGNED NULL AFTER billing_model'
);
PREPARE portal_stmt FROM @portal_sql; EXECUTE portal_stmt; DEALLOCATE PREPARE portal_stmt;

SET @portal_sql = IF(
  EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dealer_invoices' AND COLUMN_NAME = 'billing_period'),
  'SELECT 1',
  'ALTER TABLE dealer_invoices ADD COLUMN billing_period CHAR(7) NULL AFTER invoice_date'
);
PREPARE portal_stmt FROM @portal_sql; EXECUTE portal_stmt; DEALLOCATE PREPARE portal_stmt;

SET @portal_sql = IF(
  EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dealer_invoices' AND COLUMN_NAME = 'invoice_kind'),
  'SELECT 1',
  'ALTER TABLE dealer_invoices ADD COLUMN invoice_kind ENUM(''legacy'',''portal'',''manual_period'') NOT NULL DEFAULT ''legacy'' AFTER billing_period'
);
PREPARE portal_stmt FROM @portal_sql; EXECUTE portal_stmt; DEALLOCATE PREPARE portal_stmt;

SET @portal_sql = IF(EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dealer_invoices' AND COLUMN_NAME = 'opening_balance_snapshot'), 'SELECT 1', 'ALTER TABLE dealer_invoices ADD COLUMN opening_balance_snapshot DECIMAL(24,2) NOT NULL DEFAULT 0 AFTER grand_total');
PREPARE portal_stmt FROM @portal_sql; EXECUTE portal_stmt; DEALLOCATE PREPARE portal_stmt;
SET @portal_sql = IF(EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dealer_invoices' AND COLUMN_NAME = 'total_payable_snapshot'), 'SELECT 1', 'ALTER TABLE dealer_invoices ADD COLUMN total_payable_snapshot DECIMAL(24,2) NOT NULL DEFAULT 0 AFTER opening_balance_snapshot');
PREPARE portal_stmt FROM @portal_sql; EXECUTE portal_stmt; DEALLOCATE PREPARE portal_stmt;
SET @portal_sql = IF(EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dealer_invoices' AND COLUMN_NAME = 'payments_received_snapshot'), 'SELECT 1', 'ALTER TABLE dealer_invoices ADD COLUMN payments_received_snapshot DECIMAL(24,2) NOT NULL DEFAULT 0 AFTER total_payable_snapshot');
PREPARE portal_stmt FROM @portal_sql; EXECUTE portal_stmt; DEALLOCATE PREPARE portal_stmt;
SET @portal_sql = IF(EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dealer_invoices' AND COLUMN_NAME = 'remaining_balance_snapshot'), 'SELECT 1', 'ALTER TABLE dealer_invoices ADD COLUMN remaining_balance_snapshot DECIMAL(24,2) NOT NULL DEFAULT 0 AFTER payments_received_snapshot');
PREPARE portal_stmt FROM @portal_sql; EXECUTE portal_stmt; DEALLOCATE PREPARE portal_stmt;

-- Period invoices created by the earlier portal-only implementation are retained
-- and classified as portal rows so their history and payment references remain valid.
UPDATE dealer_invoices SET invoice_kind = 'portal'
WHERE billing_period IS NOT NULL AND invoice_kind = 'legacy';

SET @portal_sql = IF(
  EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dealer_invoices' AND INDEX_NAME = 'uq_dealer_invoice_period'),
  'ALTER TABLE dealer_invoices DROP INDEX uq_dealer_invoice_period',
  'SELECT 1'
);
PREPARE portal_stmt FROM @portal_sql; EXECUTE portal_stmt; DEALLOCATE PREPARE portal_stmt;
SET @portal_sql = IF(
  EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dealer_invoices' AND INDEX_NAME = 'uq_dealer_invoice_period_model'),
  'SELECT 1',
  'ALTER TABLE dealer_invoices ADD UNIQUE KEY uq_dealer_invoice_period_model (dealer_id, billing_period, invoice_kind)'
);
PREPARE portal_stmt FROM @portal_sql; EXECUTE portal_stmt; DEALLOCATE PREPARE portal_stmt;

ALTER TABLE dealer_payment_allocations
  MODIFY COLUMN invoice_type ENUM('legacy','ledger','portal','manual_period') NOT NULL;

-- Upgrade an existing delivery table if present; otherwise setup.sql creates it.
SET @portal_sql = IF(
  EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'invoice_automation_deliveries'),
  'ALTER TABLE invoice_automation_deliveries MODIFY COLUMN invoice_type ENUM(''dealer'',''portal'',''manual_period'',''customer'') NOT NULL',
  'SELECT 1'
);
PREPARE portal_stmt FROM @portal_sql; EXECUTE portal_stmt; DEALLOCATE PREPARE portal_stmt;
SET @portal_sql = IF(
  EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'invoice_automation_deliveries')
  AND NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'invoice_automation_deliveries' AND COLUMN_NAME = 'dealer_invoice_id'),
  'ALTER TABLE invoice_automation_deliveries ADD COLUMN dealer_invoice_id INT NULL AFTER ledger_id',
  'SELECT 1'
);
PREPARE portal_stmt FROM @portal_sql; EXECUTE portal_stmt; DEALLOCATE PREPARE portal_stmt;
SET @portal_sql = IF(
  EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'invoice_automation_deliveries')
  AND NOT EXISTS (SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'invoice_automation_deliveries' AND CONSTRAINT_NAME = 'fk_invoice_automation_dealer_invoice'),
  'ALTER TABLE invoice_automation_deliveries ADD CONSTRAINT fk_invoice_automation_dealer_invoice FOREIGN KEY (dealer_invoice_id) REFERENCES dealer_invoices(id) ON DELETE SET NULL',
  'SELECT 1'
);
PREPARE portal_stmt FROM @portal_sql; EXECUTE portal_stmt; DEALLOCATE PREPARE portal_stmt;
