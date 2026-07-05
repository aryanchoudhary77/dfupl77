-- =====================================================================
--  DREAFIELD - seed_v5.sql  (run AFTER schema_v5.sql)
--  Demo headquarters, dealer assignment, an HQ-manager login.
-- =====================================================================
SET NAMES utf8mb4;

INSERT INTO headquarters (id, hq_code, name, region, state, created_by) VALUES
 (1, 'HQ-WEST',  'West Zone HQ - Pune',     'West',  'Maharashtra', 1),
 (2, 'HQ-NORTH', 'North Zone HQ - Ludhiana','North', 'Punjab',      1),
 (3, 'HQ-SOUTH', 'South Zone HQ - Belgaum', 'South', 'Karnataka',   1)
ON DUPLICATE KEY UPDATE
  hq_code = VALUES(hq_code),
  name = VALUES(name),
  region = VALUES(region),
  state = VALUES(state),
  created_by = VALUES(created_by);

-- HQ manager login (scoped to West). Password: Manager@12345
INSERT INTO admin_users (name, email, mobile, password_hash, role, headquarter_id, is_active) VALUES
 ('Vikram Joshi', 'hq.west@dreafield.test', '9810000005',
  '$2b$10$ameyW9v/dVFhBbNbPmTX4uT6cVUuxIbLQ1dT1dWuHauduchpiRoJG', 'hq_manager', 1, 1)
ON DUPLICATE KEY UPDATE
  name = VALUES(name),
  mobile = VALUES(mobile),
  password_hash = VALUES(password_hash),
  role = VALUES(role),
  headquarter_id = VALUES(headquarter_id),
  is_active = VALUES(is_active);

UPDATE headquarters
SET manager_admin_id = (SELECT id FROM admin_users WHERE email='hq.west@dreafield.test' LIMIT 1)
WHERE id = 1;

-- Assign existing demo dealers to HQs by state
UPDATE dealers SET headquarter_id = 1 WHERE state IN ('Maharashtra','Gujarat');
UPDATE dealers SET headquarter_id = 2 WHERE state = 'Punjab';
UPDATE dealers SET headquarter_id = 3 WHERE state = 'Karnataka';
-- =====================================================================
--  END seed_v5.sql
-- =====================================================================
