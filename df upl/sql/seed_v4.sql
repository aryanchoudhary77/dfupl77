-- =====================================================================
--  DREAFIELD — seed_v4.sql  (run AFTER schema_v4.sql)
-- =====================================================================
SET NAMES utf8mb4;
UPDATE invoice_templates SET logo_path = 'assets/logo.svg' WHERE logo_path IS NULL OR logo_path = '';
-- =====================================================================
