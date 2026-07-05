-- =====================================================================
--  DREAFIELD — seed_v2.sql  (run AFTER schema_v2.sql)
--  Reward catalogue + invoice templates for the demo.
-- =====================================================================
SET NAMES utf8mb4;

INSERT INTO rewards (name,category,description,credit_cost,inventory,min_category,redemption_rules,active) VALUES
('Amazon Voucher ₹500','Vouchers','Digital Amazon gift voucher worth ₹500.',5000,-1,NULL,'Code issued to your registered email within 24h.',1),
('Amazon Voucher ₹2,000','Vouchers','Digital Amazon gift voucher worth ₹2,000.',19000,-1,NULL,'Code issued within 24h.',1),
('HP Fuel Card ₹1,000','Fuel','Reloadable fuel card accepted at HP outlets.',9800,200,NULL,'Physical card couriered to dispatch address.',1),
('Dreafield Cap & T-shirt','Merchandise','Branded cotton cap and dry-fit t-shirt combo.',2500,500,NULL,'Specify size in notes after redeeming.',1),
('Insulated Field Bottle','Merchandise','1L stainless steel insulated bottle.',1800,500,NULL,NULL,1),
('boAt Wireless Earbuds','Electronics','TWS earbuds with charging case.',22000,80,'Growth',NULL,1),
('Smart Watch','Electronics','Fitness smartwatch with AMOLED display.',38000,40,'Preferred',NULL,1),
('5kg Capacity Mixer Grinder','Appliances','750W mixer grinder, 3 jars.',45000,30,'Growth',NULL,1),
('LED Smart TV 32"','Appliances','HD Ready smart LED television.',120000,15,'Preferred',NULL,1),
('Goa Holiday (2N/3D)','Tours','Couple package, 2 nights, 3-star stay.',180000,10,'Preferred','Travel dates subject to availability.',1),
('Annual Dealer Meet Pass','Company Benefits','VIP access to the Dreafield annual dealer meet.',60000,50,'Preferred','Non-transferable.',1),
('Premium Dealer Tour (Intl)','Tours','International dealer recognition tour.',500000,5,'Premium','Top-tier dealers only.',1);

INSERT INTO invoice_templates (name,doc_type,company_name,logo_path,header_html,footer_html,terms,watermark,accent_color,is_default,active) VALUES
('Standard Tax Invoice','standard','Dreafield Agri Solutions',NULL,
 'GSTIN: 27AAAAA0000A1Z5 · FSSAI/Agri Input Licence: MH-DREAFIELD-0001',
 'This is a computer-generated invoice and does not require a signature.',
 '1. Goods once sold will not be taken back except quality returns within 7 days.\n2. Interest @18% p.a. on overdue payments.\n3. Subject to Pune jurisdiction.',
 NULL,'#1f4d2e',1,1),
('Distributor Invoice','distributor','Dreafield Agri Solutions',NULL,
 'Distributor copy · GSTIN: 27AAAAA0000A1Z5',
 'Distributor pricing applies. Computer-generated invoice.',
 '1. Distributor margins as per agreement.\n2. Interest @18% p.a. on overdue payments.',
 'DISTRIBUTOR','#234b63',0,1),
('Dealer Invoice','dealer','Dreafield Agri Solutions',NULL,
 'Dealer copy · GSTIN: 27AAAAA0000A1Z5',
 'Computer-generated invoice.',
 '1. Dealer net pricing applies.\n2. Interest @18% p.a. on overdue payments.',
 NULL,'#b15334',0,1);
-- =====================================================================
--  END seed_v2.sql
-- =====================================================================
