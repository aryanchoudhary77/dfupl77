-- =====================================================================
--  DREAFIELD - seed_v3.sql  (run AFTER schema_v3.sql)
--  Season tags, sample schemes, sample monthly targets for the demo.
-- =====================================================================
SET NAMES utf8mb4;

-- Season tags (Kharif season is current in June)
UPDATE products SET season='Kharif'     WHERE category IN ('Seeds','Fertilisers');
UPDATE products SET season='Year-round' WHERE category IN ('Crop Protection','Equipment');

-- Sample schemes (active for the Kharif window). Keep this file re-runnable.
INSERT INTO schemes (name, description, scheme_type, target_units, target_value, reward_credits, product_id, category, scope_category, start_date, end_date, active)
SELECT 'Kharif Urea Push', 'Buy 50 bags of Urea this season and earn 200 reward credits.', 'units', 50, NULL, 200,
       (SELECT id FROM products WHERE sku='FERT-UREA-50' LIMIT 1), NULL, NULL, '2026-04-01', '2026-09-30', 1
WHERE NOT EXISTS (SELECT 1 FROM schemes WHERE name='Kharif Urea Push');

INSERT INTO schemes (name, description, scheme_type, target_units, target_value, reward_credits, product_id, category, scope_category, start_date, end_date, active)
SELECT 'Crop-Protection Drive', 'Buy 240 units of any Crop Protection product and earn 300 credits.', 'units', 240, NULL, 300,
       NULL, 'Crop Protection', NULL, '2026-04-01', '2026-09-30', 1
WHERE NOT EXISTS (SELECT 1 FROM schemes WHERE name='Crop-Protection Drive');

INSERT INTO schemes (name, description, scheme_type, target_units, target_value, reward_credits, product_id, category, scope_category, start_date, end_date, active)
SELECT 'Season Value Booster', 'Purchase Rs.3,00,000 this season and earn 500 credits.', 'value', NULL, 300000, 500,
       NULL, NULL, NULL, '2026-04-01', '2026-09-30', 1
WHERE NOT EXISTS (SELECT 1 FROM schemes WHERE name='Season Value Booster');

INSERT INTO schemes (name, description, scheme_type, target_units, target_value, reward_credits, product_id, category, scope_category, start_date, end_date, active)
SELECT 'Premium Loyalty Bonus', 'Preferred & Premium dealers: Rs.5,00,000 in-season earns 1000 credits.', 'value', NULL, 500000, 1000,
       NULL, NULL, 'Preferred', '2026-04-01', '2026-09-30', 1
WHERE NOT EXISTS (SELECT 1 FROM schemes WHERE name='Premium Loyalty Bonus');

-- Sample monthly targets for June 2026
INSERT INTO dealer_targets (dealer_id, period_key, target_amount, created_by) VALUES
(1, '2026-06', 500000, 1),
(2, '2026-06', 200000, 1),
(3, '2026-06', 400000, 1),
(5, '2026-06', 150000, 1)
ON DUPLICATE KEY UPDATE
  target_amount = VALUES(target_amount),
  created_by = VALUES(created_by);
-- =====================================================================
--  END seed_v3.sql
-- =====================================================================
