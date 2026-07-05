-- =====================================================================
--  DREAFIELD — schema_v4.sql  (run AFTER schema_v3.sql)
--  Adds: dealer profile photo, app settings (editable rewards),
--  monthly leaderboard awards, and the dealer referral program.
-- =====================================================================
SET NAMES utf8mb4;

ALTER TABLE dealers ADD COLUMN photo_path VARCHAR(255) NULL;

-- Editable key/value settings (e.g. leaderboard + referral reward amounts)
CREATE TABLE app_settings (
  skey       VARCHAR(48)  NOT NULL,
  svalue     VARCHAR(255) NOT NULL,
  updated_by INT UNSIGNED NULL,
  updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (skey)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One leaderboard award per month (idempotent winner reward)
CREATE TABLE leaderboard_awards (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  period_key  CHAR(7)       NOT NULL,        -- 'YYYY-MM'
  dealer_id   INT UNSIGNED  NOT NULL,
  credits     INT           NOT NULL,
  sales_value DECIMAL(14,2) NOT NULL DEFAULT 0,
  awarded_at  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_leaderboard_period (period_key),
  CONSTRAINT fk_lb_dealer FOREIGN KEY (dealer_id) REFERENCES dealers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Dealer referral program
CREATE TABLE referrals (
  id                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  referrer_dealer_id INT UNSIGNED  NOT NULL,
  referred_name      VARCHAR(120)  NOT NULL,
  referred_business  VARCHAR(180)  NULL,
  referred_mobile    VARCHAR(20)   NOT NULL,
  notes              VARCHAR(400)  NULL,
  status             VARCHAR(12)   NOT NULL DEFAULT 'pending',  -- pending|approved|rejected
  bonus_credits      INT           NOT NULL DEFAULT 0,
  decided_by         INT UNSIGNED  NULL,
  decided_at         DATETIME      NULL,
  created_at         DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_ref_dealer (referrer_dealer_id, status),
  CONSTRAINT fk_ref_dealer FOREIGN KEY (referrer_dealer_id) REFERENCES dealers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO app_settings (skey, svalue) VALUES
  ('leaderboard_reward_credits', '350'),
  ('referral_bonus_credits', '500')
ON DUPLICATE KEY UPDATE svalue = svalue;
-- =====================================================================
--  END schema_v4.sql
-- =====================================================================
