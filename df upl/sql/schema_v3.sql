-- =====================================================================
--  DREAFIELD — schema_v3.sql  (run AFTER schema_v2.sql)
--  Adds: seasonal catalogue tag, Dealer Target System, Scheme Tracker.
--  The dealer catalogue continues to show only products with active=1 —
--  the admin curates that flag from the new Catalogue management screen.
-- =====================================================================
SET NAMES utf8mb4;

-- Seasonal tag for catalogue curation (Kharif / Rabi / Year-round, etc.)
ALTER TABLE products ADD COLUMN season VARCHAR(40) NULL;

-- ---- Dealer monthly targets ------------------------------------------
CREATE TABLE dealer_targets (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  dealer_id     INT UNSIGNED  NOT NULL,
  period_key    CHAR(7)       NOT NULL,        -- 'YYYY-MM'
  target_amount DECIMAL(14,2) NOT NULL,
  created_by    INT UNSIGNED  NULL,
  created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_target (dealer_id, period_key),
  CONSTRAINT fk_target_dealer FOREIGN KEY (dealer_id) REFERENCES dealers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---- Schemes / trade promotions --------------------------------------
CREATE TABLE schemes (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name           VARCHAR(160)  NOT NULL,
  description    VARCHAR(500)  NULL,
  scheme_type    VARCHAR(8)    NOT NULL,        -- 'units' | 'value'
  target_units   INT           NULL,            -- for unit schemes
  target_value   DECIMAL(14,2) NULL,            -- for value schemes
  reward_credits INT           NOT NULL,        -- reward credits on completion
  product_id     INT UNSIGNED  NULL,            -- specific SKU (unit schemes)
  category       VARCHAR(60)   NULL,            -- product category filter
  scope_category VARCHAR(20)   NULL,            -- min dealer tier eligibility (NULL = all)
  start_date     DATE          NOT NULL,
  end_date       DATE          NOT NULL,
  active         TINYINT(1)    NOT NULL DEFAULT 1,
  created_by     INT UNSIGNED  NULL,
  created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_scheme_active (active, start_date, end_date),
  CONSTRAINT fk_scheme_product FOREIGN KEY (product_id) REFERENCES products(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---- Scheme awards (one per dealer per scheme; ROI + 194R tracking) ---
CREATE TABLE scheme_awards (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  scheme_id   INT UNSIGNED  NOT NULL,
  dealer_id   INT UNSIGNED  NOT NULL,
  credits     INT           NOT NULL,
  awarded_at  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_award (scheme_id, dealer_id),
  CONSTRAINT fk_award_scheme FOREIGN KEY (scheme_id) REFERENCES schemes(id),
  CONSTRAINT fk_award_dealer FOREIGN KEY (dealer_id) REFERENCES dealers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- =====================================================================
--  END schema_v3.sql
-- =====================================================================
