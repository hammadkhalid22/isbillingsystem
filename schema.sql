-- ISP Billing System database (schema version 20)
-- install.php ye file khud chalata hai.

CREATE TABLE IF NOT EXISTS users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(50) NOT NULL UNIQUE,
  role ENUM('super_admin','admin') NOT NULL DEFAULT 'admin',
  full_name VARCHAR(100),
  email VARCHAR(254) NULL,
  profile_photo VARCHAR(255) NULL,
  password_hash VARCHAR(255) NOT NULL,
  must_change_password TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS packages (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  price DECIMAL(12,2) NOT NULL DEFAULT 0,
  description VARCHAR(255),
  active TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS areas (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL UNIQUE,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dealers (
  id INT AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(30) NOT NULL UNIQUE,
  name VARCHAR(150) NOT NULL,
  username VARCHAR(50) NOT NULL UNIQUE,
  email VARCHAR(254) NULL,
  password_hash VARCHAR(255) NOT NULL,
  cnic VARCHAR(20) NULL,
  phone VARCHAR(30) NULL,
  area VARCHAR(255) NULL,
  cnic_front_image VARCHAR(255) NULL,
  cnic_back_image VARCHAR(255) NULL,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  portal_enabled TINYINT(1) NOT NULL DEFAULT 0,
  billing_model ENUM('manual','portal') NOT NULL DEFAULT 'manual',
  portal_invoice_day TINYINT UNSIGNED NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_dealers_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS password_reset_otps (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  account_type ENUM('user','dealer') NULL,
  account_id INT NULL,
  email_hash CHAR(64) NOT NULL,
  ip_hash CHAR(64) NOT NULL,
  code_hash VARCHAR(255) NULL,
  expires_at DATETIME NULL,
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  used_at DATETIME NULL,
  INDEX idx_password_reset_email_created (email_hash, created_at),
  INDEX idx_password_reset_ip_created (ip_hash, created_at),
  INDEX idx_password_reset_account (account_type, account_id, used_at),
  INDEX idx_password_reset_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dealer_package_rates (
  id INT AUTO_INCREMENT PRIMARY KEY,
  dealer_id INT NOT NULL,
  package_id INT NOT NULL,
  custom_rate DECIMAL(12,2) NOT NULL DEFAULT 0,
  selling_price DECIMAL(12,2) NULL,
  assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_dealer_package_rate (dealer_id, package_id),
  CONSTRAINT fk_rate_dealer FOREIGN KEY (dealer_id) REFERENCES dealers(id) ON DELETE CASCADE,
  CONSTRAINT fk_rate_package FOREIGN KEY (package_id) REFERENCES packages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dealer_package_allocations (
  id INT AUTO_INCREMENT PRIMARY KEY,
  dealer_id INT NOT NULL,
  package_id INT NOT NULL,
  quantity INT NOT NULL DEFAULT 0,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_dealer_package_allocation (dealer_id, package_id),
  CONSTRAINT fk_allocation_dealer FOREIGN KEY (dealer_id) REFERENCES dealers(id) ON DELETE CASCADE,
  CONSTRAINT fk_allocation_package FOREIGN KEY (package_id) REFERENCES packages(id) ON DELETE CASCADE,
  CONSTRAINT fk_allocation_dealer_package_rate FOREIGN KEY (dealer_id, package_id)
    REFERENCES dealer_package_rates(dealer_id, package_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dealer_invoices (
  id INT AUTO_INCREMENT PRIMARY KEY,
  invoice_number VARCHAR(40) NOT NULL UNIQUE,
  dealer_id INT NOT NULL,
  invoice_date DATE NOT NULL,
  billing_period CHAR(7) NULL,
  invoice_kind ENUM('legacy','portal','manual_period') NOT NULL DEFAULT 'legacy',
  dealer_name_snapshot VARCHAR(150) NOT NULL,
  dealer_code_snapshot VARCHAR(30) NOT NULL,
  dealer_phone_snapshot VARCHAR(30) NULL,
  dealer_cnic_snapshot VARCHAR(20) NULL,
  dealer_area_snapshot VARCHAR(255) NULL,
  company_name_snapshot VARCHAR(150) NOT NULL,
  company_phone_snapshot VARCHAR(100) NULL,
  company_address_snapshot VARCHAR(255) NULL,
  currency_snapshot VARCHAR(20) NOT NULL DEFAULT 'Rs',
  total_quantity BIGINT UNSIGNED NOT NULL DEFAULT 0,
  grand_total DECIMAL(24,2) NOT NULL DEFAULT 0,
  opening_balance_snapshot DECIMAL(24,2) NOT NULL DEFAULT 0,
  total_payable_snapshot DECIMAL(24,2) NOT NULL DEFAULT 0,
  payments_received_snapshot DECIMAL(24,2) NOT NULL DEFAULT 0,
  remaining_balance_snapshot DECIMAL(24,2) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_dealer_invoice_date (dealer_id, invoice_date, id),
  UNIQUE KEY uq_dealer_invoice_period_model (dealer_id, billing_period, invoice_kind),
  CONSTRAINT fk_dealer_invoice_dealer FOREIGN KEY (dealer_id) REFERENCES dealers(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dealer_invoice_items (
  id INT AUTO_INCREMENT PRIMARY KEY,
  invoice_id INT NOT NULL,
  package_id INT NULL,
  package_name_snapshot VARCHAR(100) NOT NULL,
  quantity INT UNSIGNED NOT NULL,
  wholesale_rate_snapshot DECIMAL(12,2) NOT NULL,
  package_total_snapshot DECIMAL(22,2) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_dealer_invoice_item_package (package_id),
  CONSTRAINT fk_dealer_invoice_item_invoice FOREIGN KEY (invoice_id)
    REFERENCES dealer_invoices(id) ON DELETE CASCADE,
  CONSTRAINT fk_dealer_invoice_item_package FOREIGN KEY (package_id)
    REFERENCES packages(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dealer_invoice_ledgers (
  id INT AUTO_INCREMENT PRIMARY KEY,
  invoice_number VARCHAR(40) NOT NULL UNIQUE,
  dealer_id INT NOT NULL UNIQUE,
  invoice_date DATE NOT NULL,
  dealer_name_snapshot VARCHAR(150) NOT NULL,
  dealer_code_snapshot VARCHAR(30) NOT NULL,
  dealer_phone_snapshot VARCHAR(30) NULL,
  dealer_cnic_snapshot VARCHAR(20) NULL,
  dealer_area_snapshot VARCHAR(255) NULL,
  company_name_snapshot VARCHAR(150) NOT NULL,
  company_phone_snapshot VARCHAR(100) NULL,
  company_address_snapshot VARCHAR(255) NULL,
  currency_snapshot VARCHAR(20) NOT NULL DEFAULT 'Rs',
  total_quantity BIGINT UNSIGNED NOT NULL DEFAULT 0,
  grand_total DECIMAL(24,2) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_dealer_invoice_ledger_dealer FOREIGN KEY (dealer_id) REFERENCES dealers(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dealer_invoice_ledger_items (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ledger_id INT NOT NULL,
  package_id INT NULL,
  purchase_date DATE NOT NULL,
  package_name_snapshot VARCHAR(100) NOT NULL,
  quantity INT UNSIGNED NOT NULL,
  wholesale_rate_snapshot DECIMAL(12,2) NOT NULL,
  package_total_snapshot DECIMAL(22,2) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_dealer_invoice_ledger_date (ledger_id, purchase_date, id),
  INDEX idx_dealer_invoice_ledger_package (ledger_id, package_id),
  CONSTRAINT fk_dealer_invoice_ledger_item_ledger FOREIGN KEY (ledger_id)
    REFERENCES dealer_invoice_ledgers(id) ON DELETE CASCADE,
  CONSTRAINT fk_dealer_invoice_ledger_item_package FOREIGN KEY (package_id)
    REFERENCES packages(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dealer_payments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  dealer_id INT NOT NULL,
  amount DECIMAL(14,2) NOT NULL,
  paid_at DATETIME NOT NULL,
  method VARCHAR(30) NOT NULL,
  reference VARCHAR(100) NULL,
  notes VARCHAR(1000) NULL,
  received_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_dealer_payment_date (dealer_id, paid_at, id),
  CONSTRAINT fk_dealer_payment_dealer FOREIGN KEY (dealer_id)
    REFERENCES dealers(id) ON DELETE RESTRICT,
  CONSTRAINT fk_dealer_payment_receiver FOREIGN KEY (received_by)
    REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dealer_payment_allocations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  dealer_payment_id BIGINT UNSIGNED NOT NULL,
  invoice_type ENUM('legacy','ledger','portal','manual_period') NOT NULL,
  invoice_id INT NOT NULL,
  amount DECIMAL(14,2) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_dealer_payment_invoice (dealer_payment_id, invoice_type, invoice_id),
  INDEX idx_dealer_payment_allocation_invoice (invoice_type, invoice_id),
  CONSTRAINT fk_settlement_payment_allocation_payment FOREIGN KEY (dealer_payment_id)
    REFERENCES dealer_payments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS customers (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(150) NOT NULL,
  user_id VARCHAR(60) NULL,
  phone VARCHAR(30) NOT NULL,
  phone2 VARCHAR(30) NULL,
  phone3 VARCHAR(30) NULL,
  cnic VARCHAR(20) NULL,
  address TEXT,
  package_id INT NULL,
  dealer_id INT NULL,
  area_id INT NULL,
  start_date DATE NULL,
  expiry_date DATETIME NULL,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  reminders_off TINYINT(1) NOT NULL DEFAULT 0,
  notes TEXT,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_expiry (expiry_date),
  INDEX idx_phone (phone),
  INDEX idx_cnic (cnic),
  UNIQUE KEY uq_user_id (user_id),
  INDEX idx_area (area_id),
  INDEX idx_customer_dealer_package (dealer_id, package_id),
  CONSTRAINT fk_customer_dealer_package_rate FOREIGN KEY (dealer_id, package_id)
    REFERENCES dealer_package_rates(dealer_id, package_id),
  CONSTRAINT fk_cust_pkg FOREIGN KEY (package_id) REFERENCES packages(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bills (
  id INT AUTO_INCREMENT PRIMARY KEY,
  customer_id INT NOT NULL,
  package_name VARCHAR(100),
  amount DECIMAL(12,2) NOT NULL,
  paid_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  bill_month CHAR(7) NULL,
  period_from DATETIME NULL,
  period_to DATETIME NULL,
  status ENUM('unpaid','partial','paid') NOT NULL DEFAULT 'unpaid',
  method VARCHAR(30) NULL,
  paid_at DATETIME NULL,
  notes VARCHAR(255),
  created_by VARCHAR(100),
  received_by VARCHAR(100),
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_bill_cust (customer_id),
  INDEX idx_bill_status (status),
  INDEX idx_bill_month (bill_month),
  CONSTRAINT fk_bill_cust FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Customer se mili har payment (poori ya thori). Bills mein FIFO (purana pehle) jama hoti hai.
CREATE TABLE IF NOT EXISTS payments (
  id INT AUTO_INCREMENT PRIMARY KEY,
  customer_id INT NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  method VARCHAR(30),
  paid_at DATETIME NOT NULL,
  notes VARCHAR(255),
  received_by VARCHAR(100),
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_pay_cust (customer_id),
  INDEX idx_pay_date (paid_at),
  CONSTRAINT fk_pay_cust3 FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Kaunsi payment kis bill mein kitni jama hui
CREATE TABLE IF NOT EXISTS payment_allocations (
  id INT AUTO_INCREMENT PRIMARY KEY,
  payment_id INT NOT NULL,
  bill_id INT NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  INDEX idx_alloc_pay (payment_id),
  INDEX idx_alloc_bill (bill_id),
  CONSTRAINT fk_alloc_pay FOREIGN KEY (payment_id) REFERENCES payments(id) ON DELETE CASCADE,
  CONSTRAINT fk_alloc_bill FOREIGN KEY (bill_id) REFERENCES bills(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Customer promises are a follow-up record; they do not create or change bills.
CREATE TABLE IF NOT EXISTS payment_promises (
  id INT AUTO_INCREMENT PRIMARY KEY,
  customer_id INT NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  promised_date DATE NOT NULL,
  note VARCHAR(255) NULL,
  starting_payment_id INT NOT NULL DEFAULT 0,
  created_by VARCHAR(100) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_promise_customer_date (customer_id, promised_date, id),
  CONSTRAINT fk_promise_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Payments are also reconciled against promises, oldest promise first.
CREATE TABLE IF NOT EXISTS promise_payment_allocations (
  id INT AUTO_INCREMENT PRIMARY KEY,
  promise_id INT NOT NULL,
  payment_id INT NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  UNIQUE KEY uq_promise_payment (promise_id, payment_id),
  INDEX idx_promise_alloc_payment (payment_id),
  CONSTRAINT fk_promise_alloc_promise FOREIGN KEY (promise_id) REFERENCES payment_promises(id) ON DELETE CASCADE,
  CONSTRAINT fk_promise_alloc_payment FOREIGN KEY (payment_id) REFERENCES payments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS messages (
  id INT AUTO_INCREMENT PRIMARY KEY,
  customer_id INT NULL,
  customer_name VARCHAR(150),
  phone VARCHAR(30),
  kind VARCHAR(20),
  expiry_date DATETIME NULL,
  body TEXT,
  status VARCHAR(10),
  response TEXT,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_msg_lookup (customer_id, kind, expiry_date),
  CONSTRAINT fk_msg_cust FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settings (
  skey VARCHAR(50) PRIMARY KEY,
  svalue TEXT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Har login koshish (kamyab / nakaam) — lock aur login history ke liye
CREATE TABLE IF NOT EXISTS login_attempts (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NULL,
  username VARCHAR(60),
  ip VARCHAR(45),
  user_agent VARCHAR(255),
  success TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_la_user (username, created_at),
  INDEX idx_la_ip (ip, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Mobile app (Android) ke login tokens
CREATE TABLE IF NOT EXISTS api_tokens (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  token_hash CHAR(64) NOT NULL UNIQUE,
  device VARCHAR(100),
  ip VARCHAR(45),
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  last_used DATETIME NULL,
  INDEX idx_tok_user (user_id),
  CONSTRAINT fk_tok_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dealer_impersonation_sessions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  admin_user_id INT NOT NULL,
  dealer_id INT NOT NULL,
  started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  ended_at DATETIME NULL,
  INDEX idx_impersonation_admin_started (admin_user_id, started_at),
  INDEX idx_impersonation_dealer_started (dealer_id, started_at),
  INDEX idx_impersonation_ended (ended_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dealer_impersonation_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  impersonation_id BIGINT UNSIGNED NOT NULL,
  admin_user_id INT NOT NULL,
  dealer_id INT NOT NULL,
  event_type VARCHAR(30) NOT NULL,
  page_name VARCHAR(100) NULL,
  action_name VARCHAR(100) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_impersonation_event_session (impersonation_id, created_at),
  INDEX idx_impersonation_event_admin (admin_user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
