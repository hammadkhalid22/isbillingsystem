-- Dealer and customer invoice automation delivery registry.
-- Run manually in phpMyAdmin after reviewing against the current database.
-- No existing invoices, bills, payments, or allocations are changed.

CREATE TABLE IF NOT EXISTS invoice_automation_deliveries (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  automation_key VARCHAR(100) NOT NULL,
  invoice_type ENUM('dealer','portal','customer') NOT NULL,
  bill_id INT NULL,
  dealer_id INT NULL,
  ledger_id INT NULL,
  dealer_invoice_id INT NULL,
  due_date DATE NULL,
  status ENUM('pending','sending','sent','failed','unsupported') NOT NULL DEFAULT 'pending',
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  next_attempt_at DATETIME NULL,
  last_attempt_at DATETIME NULL,
  delivered_at DATETIME NULL,
  last_error TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_invoice_automation_key (automation_key),
  UNIQUE KEY uq_invoice_automation_bill (bill_id),
  INDEX idx_invoice_automation_retry (status, next_attempt_at, id),
  INDEX idx_invoice_automation_dealer (dealer_id, created_at),
  CONSTRAINT fk_invoice_automation_bill FOREIGN KEY (bill_id)
    REFERENCES bills(id) ON DELETE SET NULL,
  CONSTRAINT fk_invoice_automation_dealer FOREIGN KEY (dealer_id)
    REFERENCES dealers(id) ON DELETE SET NULL,
  CONSTRAINT fk_invoice_automation_ledger FOREIGN KEY (ledger_id)
    REFERENCES dealer_invoice_ledgers(id) ON DELETE SET NULL,
  CONSTRAINT fk_invoice_automation_dealer_invoice FOREIGN KEY (dealer_invoice_id)
    REFERENCES dealer_invoices(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
