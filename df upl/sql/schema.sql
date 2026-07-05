-- =====================================================================
--  DREAFIELD AGRI SOLUTIONS — DEALER ECOSYSTEM
--  schema.sql  ·  MySQL 8 / MariaDB 10.4+  ·  InnoDB
--
--  Scope of this file: the MONEY PATH (Phase 1 MVP, finance-grade).
--  Auth · RBAC · KYC fields · Catalogue + dealer pricing overlay ·
--  Orders · Invoices (GST) · Append-only Ledger · Payments ·
--  Reward Points · Relationship Score · Credit governance · Audit log.
--
--  Design rules (from the system design docs):
--    1. "Credit Limit" (money)  and  "Reward Points" (loyalty) are
--       TWO separate systems. Never conflate them.
--    2. Available Credit = credit_limit - outstanding - open_order_value
--       (we hold open-order value so a dealer cannot over-commit).
--    3. The ledger is APPEND-ONLY. Balances are derived, never edited
--       in place. Corrections are new entries.
--    4. Every privileged change is written to audit_log.
--
--  NOTE ON EXISTING DATA: the build guide says reuse the existing
--  `products` table. This greenfield script CREATES `products`; if you
--  already have one on Hostinger, skip the CREATE and instead run the
--  ALTER block at the bottom (section 90) to add the B2B columns.
-- =====================================================================

SET NAMES utf8mb4;
SET time_zone = '+05:30';            -- IST; the app also sets this per-connection.

-- Run on a fresh/staging database. Order matters (FK dependencies).

-- ---------------------------------------------------------------------
-- 01. COMPANY-SIDE USERS (admin realm) + RBAC
-- ---------------------------------------------------------------------
CREATE TABLE admin_users (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name            VARCHAR(120)  NOT NULL,
  email           VARCHAR(190)  NOT NULL,
  mobile          VARCHAR(20)   NULL,
  password_hash   VARCHAR(255)  NOT NULL,
  -- admin · finance · catalogue_manager · support_agent · sales_rep · regional_manager
  role            VARCHAR(40)   NOT NULL,
  territory       VARCHAR(80)   NULL,        -- scope for reps / managers
  must_reset      TINYINT(1)    NOT NULL DEFAULT 0,
  twofa_secret    VARCHAR(64)   NULL,        -- base32 TOTP secret; required for finance
  twofa_enabled   TINYINT(1)    NOT NULL DEFAULT 0,
  is_active       TINYINT(1)    NOT NULL DEFAULT 1,
  last_login_at   DATETIME      NULL,
  created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_admin_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 02. DEALER ACCOUNTS  (the business entity, not the login)
--     created by Admin only — no public self-registration.
-- ---------------------------------------------------------------------
CREATE TABLE dealers (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  dealer_code       VARCHAR(16)   NOT NULL,        -- DLR-0001
  business_name     VARCHAR(180)  NOT NULL,
  owner_name        VARCHAR(120)  NOT NULL,
  mobile            VARCHAR(20)   NOT NULL,
  email             VARCHAR(190)  NULL,
  gstin             VARCHAR(15)   NULL,
  pan               VARCHAR(10)   NULL,
  agri_licence_no   VARCHAR(60)   NULL,            -- seeds/fertiliser/pesticide licence
  state             VARCHAR(60)   NOT NULL,
  district          VARCHAR(80)   NULL,
  address           VARCHAR(400)  NULL,
  dealer_type       VARCHAR(40)   NULL,

  -- status gates transacting. Only 'active' may place orders.
  -- pending · active · inactive · suspended · blocked
  status            VARCHAR(20)   NOT NULL DEFAULT 'pending',

  -- ---- FINANCIAL (Credit Limit = money) ----
  -- Available = credit_limit - outstanding - open_order_value
  credit_limit      DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  baseline_limit    DECIMAL(14,2) NOT NULL DEFAULT 0.00,   -- manual floor for thin-history dealers
  outstanding       DECIMAL(14,2) NOT NULL DEFAULT 0.00,   -- unpaid invoice value (mirror of ledger)
  open_order_value  DECIMAL(14,2) NOT NULL DEFAULT 0.00,   -- placed-but-not-yet-invoiced (held credit)
  grace_days        SMALLINT      NOT NULL DEFAULT 30,      -- payment terms / grace window
  overdue_flag      TINYINT(1)    NOT NULL DEFAULT 0,
  overdue_amount    DECIMAL(14,2) NOT NULL DEFAULT 0.00,

  -- ---- CLASSIFICATION (single unified tier system) ----
  -- New(0-39) Developing(40-59) Growth(60-79) Preferred(80-89) Premium(90-100)
  category          VARCHAR(20)   NOT NULL DEFAULT 'New',
  pricing_group     VARCHAR(40)   NOT NULL DEFAULT 'default',
  relationship_score TINYINT UNSIGNED NOT NULL DEFAULT 0,   -- admin-only, hidden from dealer
  risk_level        VARCHAR(10)   NOT NULL DEFAULT 'green',  -- green/yellow/red, admin-only
  data_confidence   VARCHAR(10)   NOT NULL DEFAULT 'low',    -- low/medium/high (history depth)

  -- ---- LOYALTY (Reward Points = NOT money) ----
  points_balance    INT           NOT NULL DEFAULT 0,

  kyc_status        VARCHAR(20)   NOT NULL DEFAULT 'pending', -- pending/approved/rejected
  agreement_version VARCHAR(20)   NULL,
  agreement_accepted_at DATETIME  NULL,

  created_by        INT UNSIGNED  NULL,            -- admin_users.id
  created_at        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_dealer_code (dealer_code),
  KEY idx_dealer_status (status),
  KEY idx_dealer_risk (risk_level),
  KEY idx_dealer_category (category),
  CONSTRAINT fk_dealer_creator FOREIGN KEY (created_by) REFERENCES admin_users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 03. DEALER USERS (the people who log in; many per dealer)
--     roles: owner · staff · accountant
-- ---------------------------------------------------------------------
CREATE TABLE dealer_users (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  dealer_id           INT UNSIGNED NOT NULL,
  name                VARCHAR(120) NOT NULL,
  mobile              VARCHAR(20)  NOT NULL,
  email               VARCHAR(190) NULL,
  password_hash       VARCHAR(255) NOT NULL,
  role                VARCHAR(20)  NOT NULL DEFAULT 'owner',  -- owner/staff/accountant
  must_reset          TINYINT(1)   NOT NULL DEFAULT 1,        -- temp password forces reset
  temp_expires_at     DATETIME     NULL,                      -- single-use temp password expiry
  mobile_verified     TINYINT(1)   NOT NULL DEFAULT 0,
  email_verified      TINYINT(1)   NOT NULL DEFAULT 0,
  twofa_secret        VARCHAR(64)  NULL,
  twofa_enabled       TINYINT(1)   NOT NULL DEFAULT 0,
  is_active           TINYINT(1)   NOT NULL DEFAULT 1,
  last_login_at       DATETIME     NULL,
  created_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_dealer_user_mobile (mobile),
  KEY idx_dealer_user_dealer (dealer_id),
  CONSTRAINT fk_duser_dealer FOREIGN KEY (dealer_id) REFERENCES dealers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 04. OTP REQUESTS (login OTP, reset, verification) — hashed + expiring
-- ---------------------------------------------------------------------
CREATE TABLE otp_requests (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  subject_type  VARCHAR(12)  NOT NULL,   -- 'dealer' | 'admin'
  subject_id    INT UNSIGNED NOT NULL,   -- dealer_users.id | admin_users.id
  purpose       VARCHAR(20)  NOT NULL,   -- login | reset | verify_mobile
  otp_hash      VARCHAR(255) NOT NULL,
  expires_at    DATETIME     NOT NULL,
  attempts      TINYINT      NOT NULL DEFAULT 0,
  consumed_at   DATETIME     NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_otp_lookup (subject_type, subject_id, purpose)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 05. LOGIN ATTEMPTS — throttling / lockout
-- ---------------------------------------------------------------------
CREATE TABLE login_attempts (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  realm        VARCHAR(12)  NOT NULL,    -- 'dealer' | 'admin'
  identifier   VARCHAR(190) NOT NULL,    -- mobile or email tried
  ip           VARCHAR(45)  NULL,
  success      TINYINT(1)   NOT NULL DEFAULT 0,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_attempts_window (realm, identifier, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 10. PRODUCTS (catalogue)  — extend your EXISTING table instead if present
-- ---------------------------------------------------------------------
CREATE TABLE products (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  sku           VARCHAR(40)   NOT NULL,
  name          VARCHAR(200)  NOT NULL,
  category      VARCHAR(60)   NULL,        -- Seeds / Fertilisers / Crop Protection / Equipment
  image         VARCHAR(255)  NULL,
  mrp           DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  base_price    DECIMAL(12,2) NOT NULL DEFAULT 0.00,   -- default dealer net price (fallback)
  hsn_code      VARCHAR(12)   NULL,
  gst_rate      DECIMAL(5,2)  NOT NULL DEFAULT 0.00,    -- % (e.g. 5.00, 18.00)
  pack_size     INT           NULL,        -- units per case
  moq           INT           NOT NULL DEFAULT 1,       -- minimum order quantity
  batch_tracked TINYINT(1)    NOT NULL DEFAULT 0,
  active        TINYINT(1)    NOT NULL DEFAULT 1,
  created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_product_sku (sku),
  KEY idx_product_active (active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11. DEALER PRICING OVERLAY (B2B net price by pricing group; falls back to base_price)
CREATE TABLE dealer_pricing (
  product_id    INT UNSIGNED  NOT NULL,
  pricing_group VARCHAR(40)   NOT NULL,
  net_price     DECIMAL(12,2) NOT NULL,
  PRIMARY KEY (product_id, pricing_group),
  CONSTRAINT fk_dp_product FOREIGN KEY (product_id) REFERENCES products(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 20. ORDERS + ITEMS
--     status flow: pending -> approved -> processing -> dispatched
--                  -> partially_dispatched -> delivered -> cancelled -> returned
-- ---------------------------------------------------------------------
CREATE TABLE orders (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_no        VARCHAR(24)   NOT NULL,
  dealer_id       INT UNSIGNED  NOT NULL,
  placed_by       INT UNSIGNED  NULL,        -- dealer_users.id (or admin acting on behalf)
  placed_by_admin INT UNSIGNED  NULL,        -- admin_users.id if placed by a rep
  status          VARCHAR(24)   NOT NULL DEFAULT 'pending',
  subtotal        DECIMAL(14,2) NOT NULL DEFAULT 0.00,   -- taxable value
  gst_amount      DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  total           DECIMAL(14,2) NOT NULL DEFAULT 0.00,    -- subtotal + gst
  notes           VARCHAR(400)  NULL,
  approved_by     INT UNSIGNED  NULL,
  approved_at     DATETIME      NULL,
  invoiced        TINYINT(1)    NOT NULL DEFAULT 0,
  created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_order_no (order_no),
  KEY idx_order_dealer (dealer_id, created_at),
  KEY idx_order_status (status),
  CONSTRAINT fk_order_dealer FOREIGN KEY (dealer_id) REFERENCES dealers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE order_items (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_id    INT UNSIGNED  NOT NULL,
  product_id  INT UNSIGNED  NOT NULL,
  sku         VARCHAR(40)   NOT NULL,        -- snapshot
  name        VARCHAR(200)  NOT NULL,        -- snapshot
  qty         INT           NOT NULL,
  unit_price  DECIMAL(12,2) NOT NULL,        -- net price at time of order
  gst_rate    DECIMAL(5,2)  NOT NULL,
  line_total  DECIMAL(14,2) NOT NULL,        -- qty*unit_price (taxable)
  PRIMARY KEY (id),
  KEY idx_oi_order (order_id),
  CONSTRAINT fk_oi_order   FOREIGN KEY (order_id)   REFERENCES orders(id),
  CONSTRAINT fk_oi_product FOREIGN KEY (product_id) REFERENCES products(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 30. INVOICES (GST) — created when an order is dispatched/invoiced.
--     This is when value moves from open_order_value -> outstanding.
-- ---------------------------------------------------------------------
CREATE TABLE invoices (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  invoice_no      VARCHAR(24)   NOT NULL,
  order_id        INT UNSIGNED  NULL,
  dealer_id       INT UNSIGNED  NOT NULL,
  invoice_date    DATE          NOT NULL,
  due_date        DATE          NOT NULL,
  taxable_value   DECIMAL(14,2) NOT NULL,
  cgst            DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  sgst            DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  igst            DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  total           DECIMAL(14,2) NOT NULL,
  amount_paid     DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  status          VARCHAR(12)   NOT NULL DEFAULT 'open',   -- open / partial / paid
  gstin           VARCHAR(15)   NULL,
  place_of_supply VARCHAR(60)   NULL,
  irn             VARCHAR(80)   NULL,        -- e-invoice reference (Phase 2/3)
  ewaybill_no     VARCHAR(20)   NULL,
  source          VARCHAR(12)   NOT NULL DEFAULT 'live',   -- live | imported
  created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_invoice_no (invoice_no),
  KEY idx_inv_dealer (dealer_id, status),
  KEY idx_inv_due (due_date),
  CONSTRAINT fk_inv_dealer FOREIGN KEY (dealer_id) REFERENCES dealers(id),
  CONSTRAINT fk_inv_order  FOREIGN KEY (order_id)  REFERENCES orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 40. LEDGER — APPEND-ONLY statement of account. Source of truth.
--     debit  = increases what the dealer owes (invoice)
--     credit = decreases it (payment, credit note, adjustment)
--     balance_after is computed under the dealer row lock at insert time.
--     NEVER UPDATE OR DELETE A ROW HERE. Corrections are new entries.
-- ---------------------------------------------------------------------
CREATE TABLE ledger_entries (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  dealer_id     INT UNSIGNED  NOT NULL,
  entry_date    DATE          NOT NULL,
  type          VARCHAR(6)    NOT NULL,        -- 'debit' | 'credit'
  category      VARCHAR(20)   NOT NULL,        -- opening|invoice|payment|credit_note|adjustment|return
  amount        DECIMAL(14,2) NOT NULL,        -- always positive; sign comes from `type`
  ref_type      VARCHAR(20)   NULL,            -- invoice|payment|order|manual
  ref_id        INT UNSIGNED  NULL,
  ref_no        VARCHAR(40)   NULL,
  narration     VARCHAR(255)  NULL,
  balance_after DECIMAL(14,2) NOT NULL,        -- running outstanding after this entry
  created_by    INT UNSIGNED  NULL,            -- admin_users.id (NULL = system/cron)
  created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_ledger_dealer (dealer_id, id),
  CONSTRAINT fk_ledger_dealer FOREIGN KEY (dealer_id) REFERENCES dealers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 50. PAYMENTS + ALLOCATIONS
-- ---------------------------------------------------------------------
CREATE TABLE payments (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  dealer_id     INT UNSIGNED  NOT NULL,
  amount        DECIMAL(14,2) NOT NULL,
  mode          VARCHAR(16)   NOT NULL,        -- upi|netbanking|card|neft|rtgs|cheque|adjustment
  reference_no  VARCHAR(60)   NULL,            -- UTR / cheque no / gateway id
  status        VARCHAR(12)   NOT NULL DEFAULT 'pending', -- pending|verified|rejected
  is_online     TINYINT(1)    NOT NULL DEFAULT 0,
  recorded_by   INT UNSIGNED  NULL,            -- admin who recorded (offline) or NULL if gateway
  verified_by   INT UNSIGNED  NULL,
  paid_at       DATETIME      NULL,
  created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_pay_dealer (dealer_id, status),
  CONSTRAINT fk_pay_dealer FOREIGN KEY (dealer_id) REFERENCES dealers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payment_allocations (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  payment_id  INT UNSIGNED  NOT NULL,
  invoice_id  INT UNSIGNED  NOT NULL,
  amount      DECIMAL(14,2) NOT NULL,
  PRIMARY KEY (id),
  KEY idx_alloc_payment (payment_id),
  KEY idx_alloc_invoice (invoice_id),
  CONSTRAINT fk_alloc_payment FOREIGN KEY (payment_id) REFERENCES payments(id),
  CONSTRAINT fk_alloc_invoice FOREIGN KEY (invoice_id) REFERENCES invoices(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 60. REWARD POINTS LEDGER (loyalty — NOT money)
-- ---------------------------------------------------------------------
CREATE TABLE points_ledger (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  dealer_id   INT UNSIGNED NOT NULL,
  type        VARCHAR(8)   NOT NULL,        -- earn | redeem | expire | adjust
  points      INT          NOT NULL,        -- positive earn, negative redeem/expire
  ref_type    VARCHAR(20)  NULL,            -- invoice | redemption | scheme | manual
  ref_id      INT UNSIGNED NULL,
  narration   VARCHAR(255) NULL,
  earned_on   DATE         NULL,            -- for expiry windows
  expires_on  DATE         NULL,
  expired     TINYINT(1)   NOT NULL DEFAULT 0,
  created_by  INT UNSIGNED NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_points_dealer (dealer_id, id),
  KEY idx_points_expiry (expires_on, expired),
  CONSTRAINT fk_points_dealer FOREIGN KEY (dealer_id) REFERENCES dealers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 70. CREDIT-LIMIT CHANGE REQUESTS — maker-checker / override governance
--     Large changes require a second approver (segregation of duties).
-- ---------------------------------------------------------------------
CREATE TABLE credit_limit_changes (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  dealer_id     INT UNSIGNED  NOT NULL,
  old_limit     DECIMAL(14,2) NOT NULL,
  new_limit     DECIMAL(14,2) NOT NULL,
  reason_code   VARCHAR(40)   NOT NULL,
  reason        VARCHAR(400)  NOT NULL,
  requested_by  INT UNSIGNED  NOT NULL,       -- maker
  status        VARCHAR(12)   NOT NULL DEFAULT 'applied', -- applied | pending | approved | rejected
  approved_by   INT UNSIGNED  NULL,            -- checker (must differ from maker)
  decided_at    DATETIME      NULL,
  created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_clc_dealer (dealer_id),
  KEY idx_clc_status (status),
  CONSTRAINT fk_clc_dealer FOREIGN KEY (dealer_id) REFERENCES dealers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 71. SCORE HISTORY — why a score/category changed (audit + future ML labels)
CREATE TABLE score_history (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  dealer_id       INT UNSIGNED NOT NULL,
  old_score       TINYINT UNSIGNED NULL,
  new_score       TINYINT UNSIGNED NOT NULL,
  old_category    VARCHAR(20) NULL,
  new_category    VARCHAR(20) NOT NULL,
  components_json TEXT NULL,         -- breakdown A..E for explainability
  reason          VARCHAR(255) NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_score_dealer (dealer_id, id),
  CONSTRAINT fk_score_dealer FOREIGN KEY (dealer_id) REFERENCES dealers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 80. AUDIT LOG — immutable record of every privileged action.
--     Append-only (no UPDATE/DELETE). Enforced in code + by convention.
-- ---------------------------------------------------------------------
CREATE TABLE audit_log (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  actor_type   VARCHAR(12)  NOT NULL,        -- admin | dealer | system
  actor_id     INT UNSIGNED NULL,
  actor_name   VARCHAR(120) NULL,
  action       VARCHAR(60)  NOT NULL,        -- e.g. credit_limit.update
  entity_type  VARCHAR(40)  NULL,            -- dealer | order | payment | ...
  entity_id    VARCHAR(40)  NULL,
  old_value    TEXT         NULL,
  new_value    TEXT         NULL,
  reason       VARCHAR(400) NULL,
  ip           VARCHAR(45)  NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_audit_entity (entity_type, entity_id),
  KEY idx_audit_actor (actor_type, actor_id),
  KEY idx_audit_time (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- 90. ALTER-ONLY BLOCK — use this INSTEAD of section 10 if you already
--     have a `products` table on Hostinger. Adjust column names to match
--     your real table first (price/active/image are common defaults).
-- =====================================================================
-- ALTER TABLE products
--   ADD COLUMN hsn_code      VARCHAR(12)  NULL,
--   ADD COLUMN gst_rate      DECIMAL(5,2) NOT NULL DEFAULT 0.00,
--   ADD COLUMN pack_size     INT          NULL,
--   ADD COLUMN moq           INT          NOT NULL DEFAULT 1,
--   ADD COLUMN batch_tracked TINYINT(1)   NOT NULL DEFAULT 0;
-- =====================================================================
--  END schema.sql
-- =====================================================================
