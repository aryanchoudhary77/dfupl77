-- =====================================================================
--  DREAFIELD — schema_v2.sql  (run AFTER schema.sql)
--  Additive migration for: Dealer Management, CSV import, Reward Store,
--  PDF invoice templates, and the behaviour changes:
--    * reward credits never expire
--    * invoice auto-generated when an order is placed
--    * order statuses: pending / approved / processing / cancelled
-- =====================================================================
SET NAMES utf8mb4;

-- ---- Dealers: extra onboarding fields + credit controls --------------
ALTER TABLE dealers
  ADD COLUMN pincode    VARCHAR(10) NULL AFTER district,
  ADD COLUMN territory  VARCHAR(80) NULL AFTER state,
  ADD COLUMN admin_notes VARCHAR(1000) NULL,
  ADD COLUMN credit_frozen TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN temp_limit DECIMAL(14,2) NULL,
  ADD COLUMN temp_limit_expires DATE NULL;

-- ---- Import batch traceability (for rollback) ------------------------
ALTER TABLE orders   ADD COLUMN import_batch_id INT UNSIGNED NULL, ADD KEY idx_ord_batch (import_batch_id);
ALTER TABLE invoices ADD COLUMN import_batch_id INT UNSIGNED NULL, ADD KEY idx_inv_batch (import_batch_id);
ALTER TABLE payments ADD COLUMN import_batch_id INT UNSIGNED NULL, ADD KEY idx_pay_batch (import_batch_id);

-- ---- Rewards catalogue -----------------------------------------------
CREATE TABLE rewards (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name          VARCHAR(180)  NOT NULL,
  category      VARCHAR(40)   NOT NULL,   -- Gifts/Electronics/Vouchers/Tours/Merchandise/Company Benefits/Appliances/Fuel
  description   VARCHAR(600)  NULL,
  image         VARCHAR(255)  NULL,
  credit_cost   INT           NOT NULL,   -- reward points required
  inventory     INT           NOT NULL DEFAULT 0,   -- -1 = unlimited
  min_category  VARCHAR(20)   NULL,        -- tier-gate (NULL = all)
  redemption_rules VARCHAR(600) NULL,
  active        TINYINT(1)    NOT NULL DEFAULT 1,
  created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_reward_cat (category, active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---- Redemptions ------------------------------------------------------
CREATE TABLE redemptions (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  redemption_no  VARCHAR(24)   NOT NULL,
  dealer_id      INT UNSIGNED  NOT NULL,
  reward_id      INT UNSIGNED  NOT NULL,
  reward_name    VARCHAR(180)  NOT NULL,    -- snapshot
  credit_cost    INT           NOT NULL,    -- snapshot
  -- requested -> approved -> processing -> issued -> cancelled
  status         VARCHAR(16)   NOT NULL DEFAULT 'requested',
  shipping_name  VARCHAR(120)  NULL,
  shipping_addr  VARCHAR(400)  NULL,
  voucher_code   VARCHAR(120)  NULL,
  tracking_no    VARCHAR(80)   NULL,
  decided_by     INT UNSIGNED  NULL,
  decided_at     DATETIME      NULL,
  created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_redemption_no (redemption_no),
  KEY idx_redemption_dealer (dealer_id, status),
  CONSTRAINT fk_redemption_dealer FOREIGN KEY (dealer_id) REFERENCES dealers(id),
  CONSTRAINT fk_redemption_reward FOREIGN KEY (reward_id) REFERENCES rewards(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---- Invoice templates (branding / layout) ---------------------------
CREATE TABLE invoice_templates (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name         VARCHAR(80)   NOT NULL,
  doc_type     VARCHAR(40)   NOT NULL DEFAULT 'standard', -- standard/distributor/dealer
  company_name VARCHAR(180)  NOT NULL DEFAULT 'Dreafield Agri Solutions',
  logo_path    VARCHAR(255)  NULL,
  header_html  TEXT          NULL,
  footer_html  TEXT          NULL,
  terms        TEXT          NULL,
  watermark    VARCHAR(60)   NULL,
  accent_color VARCHAR(12)   NULL DEFAULT '#1f4d2e',
  is_default   TINYINT(1)    NOT NULL DEFAULT 0,
  active       TINYINT(1)    NOT NULL DEFAULT 1,
  created_at   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- link an invoice to the template it was rendered with
ALTER TABLE invoices ADD COLUMN template_id INT UNSIGNED NULL;

-- ---- Import batches ---------------------------------------------------
CREATE TABLE import_batches (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  dealer_id    INT UNSIGNED  NULL,
  import_type  VARCHAR(16)   NOT NULL,     -- orders | payments
  filename     VARCHAR(255)  NULL,
  total_rows   INT           NOT NULL DEFAULT 0,
  inserted     INT           NOT NULL DEFAULT 0,
  skipped      INT           NOT NULL DEFAULT 0,
  net_delta    DECIMAL(14,2) NOT NULL DEFAULT 0,   -- signed ledger effect (for rollback)
  status       VARCHAR(16)   NOT NULL DEFAULT 'committed', -- committed | rolledback
  created_by   INT UNSIGNED  NULL,
  created_at   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_batch_dealer (dealer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---- Points: credits never expire ------------------------------------
-- Existing rows keep their expires_on but the app no longer expires them.
-- (cron_points_expiry becomes a no-op; expires_on left for historical record.)

-- ---- Reset any old order statuses to the new set ---------------------
UPDATE orders SET status='processing'
  WHERE status IN ('dispatched','partially_dispatched','delivered');
-- =====================================================================
--  END schema_v2.sql
-- =====================================================================
