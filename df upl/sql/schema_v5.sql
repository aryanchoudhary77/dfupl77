-- =====================================================================
--  DREAFIELD - schema_v5.sql  (run AFTER schema_v4.sql)
--  Adds: Headquarters hierarchy (each dealer under one HQ, an HQ manager),
--  and the QR / UTR / screenshot payment-approval flow.
--  Safe to run more than once.
-- =====================================================================
SET NAMES utf8mb4;

-- ---- Headquarters ----------------------------------------------------
CREATE TABLE IF NOT EXISTS headquarters (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  hq_code           VARCHAR(16)  NOT NULL,
  name              VARCHAR(160) NOT NULL,
  region            VARCHAR(80)  NULL,
  state             VARCHAR(60)  NULL,
  address           VARCHAR(400) NULL,
  qr_path           VARCHAR(255) NULL,        -- per-HQ UPI QR (overrides the global one)
  upi_id            VARCHAR(120) NULL,        -- per-HQ UPI id (overrides global)
  manager_admin_id  INT UNSIGNED NULL,        -- the HQ manager (admin_users.id)
  created_by        INT UNSIGNED NULL,
  created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_hq_code (hq_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Each dealer belongs to one HQ; each HQ manager (admin) is scoped to one HQ.
SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dealers' AND COLUMN_NAME = 'headquarter_id') = 0,
  'ALTER TABLE dealers ADD COLUMN headquarter_id INT UNSIGNED NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dealers' AND INDEX_NAME = 'idx_dealer_hq') = 0,
  'ALTER TABLE dealers ADD KEY idx_dealer_hq (headquarter_id)',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admin_users' AND COLUMN_NAME = 'headquarter_id') = 0,
  'ALTER TABLE admin_users ADD COLUMN headquarter_id INT UNSIGNED NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ---- Payment QR / UTR / screenshot -----------------------------------
SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'utr') = 0,
  'ALTER TABLE payments ADD COLUMN utr VARCHAR(40) NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'screenshot_path') = 0,
  'ALTER TABLE payments ADD COLUMN screenshot_path VARCHAR(255) NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Global UPI payment settings (per-HQ values override these)
INSERT INTO app_settings (skey, svalue) VALUES
  ('payment_upi_id', 'dreafield@upi'),
  ('payment_qr_path', '')
ON DUPLICATE KEY UPDATE svalue = svalue;
-- =====================================================================
--  END schema_v5.sql
-- =====================================================================
