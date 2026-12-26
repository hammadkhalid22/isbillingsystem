-- Manual review only. Do NOT run automatically.
-- Run once, after reviewing the proposed National Broadband source fields.
-- No existing customer, billing, payment, package, or dealer records are changed.
ALTER TABLE customers
  ADD COLUMN nb_mobile VARCHAR(30) NULL,
  ADD COLUMN nb_major_area VARCHAR(100) NULL,
  ADD COLUMN nb_minor_area VARCHAR(100) NULL,
  ADD COLUMN nb_area_assigned VARCHAR(150) NULL,
  ADD COLUMN nb_source_status VARCHAR(80) NULL,
  ADD COLUMN nb_registration_date DATETIME NULL,
  ADD COLUMN nb_mac_address VARCHAR(64) NULL,
  ADD COLUMN nb_device_model VARCHAR(150) NULL,
  ADD COLUMN nb_ipt_bandwidth_mbps DECIMAL(10,2) NULL,
  ADD COLUMN nb_cdn_bandwidth_mbps DECIMAL(10,2) NULL,
  ADD COLUMN nb_total_bandwidth_mbps DECIMAL(10,2) NULL,
  ADD COLUMN nb_user_category VARCHAR(50) NULL,
  ADD COLUMN nb_expiry_plan VARCHAR(100) NULL,
  ADD COLUMN nb_block_reason VARCHAR(255) NULL,
  ADD COLUMN nb_termination_date DATETIME NULL,
  ADD COLUMN nb_contractor VARCHAR(150) NULL,
  ADD COLUMN nb_sub_contractor VARCHAR(150) NULL,
  ADD COLUMN nb_package_name VARCHAR(150) NULL,
  ADD COLUMN nb_exempted TINYINT(1) NULL,
  ADD COLUMN nb_comments TEXT NULL;
