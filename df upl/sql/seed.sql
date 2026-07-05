-- =====================================================================
--  DREAFIELD — seed.sql  ·  demo data (run AFTER schema.sql)
--  All financial figures are internally consistent: dealers.outstanding
--  equals each dealer's open-invoice balance and the opening ledger entry.
--  Demo passwords are in README.md.
-- =====================================================================
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS=0;
DELETE FROM payment_allocations;
DELETE FROM payments;
DELETE FROM points_ledger;
DELETE FROM ledger_entries;
DELETE FROM order_items;
DELETE FROM orders;
DELETE FROM invoices;
DELETE FROM dealer_pricing;
DELETE FROM products;
DELETE FROM dealer_users;
DELETE FROM credit_limit_changes;
DELETE FROM score_history;
DELETE FROM otp_requests;
DELETE FROM login_attempts;
DELETE FROM audit_log;
DELETE FROM dealers;
DELETE FROM admin_users;
ALTER TABLE payment_allocations AUTO_INCREMENT=1;
ALTER TABLE payments AUTO_INCREMENT=1;
ALTER TABLE points_ledger AUTO_INCREMENT=1;
ALTER TABLE ledger_entries AUTO_INCREMENT=1;
ALTER TABLE order_items AUTO_INCREMENT=1;
ALTER TABLE orders AUTO_INCREMENT=1;
ALTER TABLE invoices AUTO_INCREMENT=1;
ALTER TABLE products AUTO_INCREMENT=1;
ALTER TABLE dealer_users AUTO_INCREMENT=1;
ALTER TABLE credit_limit_changes AUTO_INCREMENT=1;
ALTER TABLE score_history AUTO_INCREMENT=1;
ALTER TABLE otp_requests AUTO_INCREMENT=1;
ALTER TABLE login_attempts AUTO_INCREMENT=1;
ALTER TABLE audit_log AUTO_INCREMENT=1;
ALTER TABLE dealers AUTO_INCREMENT=1;
ALTER TABLE admin_users AUTO_INCREMENT=1;
SET FOREIGN_KEY_CHECKS=1;

-- Admin / company-side users
INSERT INTO admin_users (id,name,email,mobile,password_hash,role,territory,twofa_secret,twofa_enabled,is_active) VALUES
(1,'Rahul Verma','admin@dreafield.test','9810000001','$2b$10$LJOJVfIkq7jN49xB/Hgu6ulV0aM1PZCJ4n/DgPf2LuBO7QtkKalRe','admin',NULL,NULL,0,1),
(2,'Priya Nair','finance@dreafield.test','9810000002','$2b$10$1/MVpexW5ABP7KznTSNGTuMG.gGteRc80uRUqbTbEyvNCrzwpv1Jq','finance',NULL,'67HV7IXYQZ7F2PIP4HJJTG3WTC4I22QT',1,1),
(3,'Imran Qureshi','catalogue@dreafield.test','9810000003','$2b$10$CK4F1hgABYqOS3nx56xozOVcnHaBxrKMzn9p439mrIsPZ9pYo9lWG','catalogue_manager',NULL,NULL,0,1),
(4,'Deepa Iyer','rm@dreafield.test','9810000004','$2b$10$ameyW9v/dVFhBbNbPmTX4uT6cVUuxIbLQ1dT1dWuHauduchpiRoJG','regional_manager','West',NULL,0,1);

-- Catalogue
INSERT INTO products (id,sku,name,category,mrp,base_price,hsn_code,gst_rate,pack_size,moq,batch_tracked,active) VALUES
(1,'SEED-HYB-501','Hybrid Maize Seed 5kg','Seeds',1800.00,1500.00,'1209',5.00,4,4,1,1),
(2,'SEED-PDY-220','Paddy Seed 10kg','Seeds',1200.00,980.00,'1006',5.00,5,5,1,1),
(3,'FERT-UREA-50','Urea 50kg Bag','Fertilisers',1400.00,1266.00,'3102',5.00,1,10,0,1),
(4,'FERT-DAP-50','DAP 50kg Bag','Fertilisers',1700.00,1350.00,'3105',5.00,1,10,1,1),
(5,'CP-INSECT-1L','Imida Insecticide 1L','Crop Protection',950.00,720.00,'3808',18.00,12,12,1,1),
(6,'CP-FUNGI-500','Mancozeb Fungicide 500ml','Crop Protection',640.00,480.00,'3808',18.00,20,20,1,1),
(7,'EQ-SPRAYER','Knapsack Sprayer 16L','Equipment',2600.00,1950.00,'8424',18.00,1,2,0,1),
(8,'CP-HERB-1L','Glypho Herbicide 1L','Crop Protection',1100.00,820.00,'3808',18.00,12,12,1,1);

-- Dealer pricing overlays
INSERT INTO dealer_pricing (product_id,pricing_group,net_price) VALUES
(1,'premium',1440.00),
(1,'preferred',1470.00),
(2,'premium',940.00),
(2,'preferred',960.00),
(3,'premium',1240.00),
(3,'preferred',1255.00),
(4,'premium',1300.00),
(4,'preferred',1325.00),
(5,'premium',690.00),
(5,'preferred',705.00),
(8,'premium',790.00),
(8,'preferred',805.00);

-- Dealers
INSERT INTO dealers (id,dealer_code,business_name,owner_name,mobile,email,gstin,pan,agri_licence_no,state,district,address,dealer_type,status,credit_limit,baseline_limit,outstanding,open_order_value,grace_days,overdue_flag,overdue_amount,category,pricing_group,relationship_score,risk_level,data_confidence,points_balance,kyc_status,agreement_version,agreement_accepted_at,created_by) VALUES
(1,'DLR-0001','GreenHarvest Agro Pvt Ltd','Ravi Menon','9000000001','dlr-0001@dealer.test','27ABCDE1234F1Z5','ABCDE1234F','MH-AGRI-1101','Maharashtra','Pune','Pune, Maharashtra','Distributor','active',400000.00,0.00,115500.00,0.00,30,0,0.00,'Premium','premium',90,'green','high',4200,'approved','v1.0','2025-07-01 09:00:00',1),
(2,'DLR-0002','Krishna Agri Centre','Sunil Patil','9000000003','dlr-0002@dealer.test','27KRISH5678G1Z2','KRISH5678G','MH-AGRI-2202','Maharashtra','Nashik','Nashik, Maharashtra','Retailer','active',250000.00,0.00,99750.00,0.00,30,0,0.00,'Growth','growth',66,'green','high',1500,'approved','v1.0','2025-07-01 09:00:00',1),
(3,'DLR-0003','Punjab Farm Solutions','Harpreet Singh','9000000004','dlr-0003@dealer.test','03PUNJ9012H1Z9','PUNJ9012H','PB-AGRI-3303','Punjab','Ludhiana','Ludhiana, Punjab','Distributor','active',500000.00,0.00,241500.00,0.00,30,1,241500.00,'Preferred','preferred',81,'red','high',2600,'approved','v1.0','2025-07-01 09:00:00',1),
(4,'DLR-0004','New Sprout Traders','Mehul Shah','9000000005','dlr-0004@dealer.test','24SPROUT345J1Z1','SPROU345J','GJ-AGRI-4404','Gujarat','Rajkot','Rajkot, Gujarat','Retailer','active',100000.00,100000.00,31500.00,0.00,30,0,0.00,'New','default',22,'green','low',0,'approved','v1.0','2025-07-01 09:00:00',1),
(5,'DLR-0005','Deccan Crop Care','Anita Rao','9000000006','dlr-0005@dealer.test','29DECCAN678K1Z7','DECCA678K','KA-AGRI-5505','Karnataka','Belgaum','Belgaum, Karnataka','Retailer','active',300000.00,0.00,73500.00,0.00,30,0,0.00,'Developing','default',51,'yellow','medium',600,'approved','v1.0','2025-07-01 09:00:00',1);

-- Dealer users (logins)
INSERT INTO dealer_users (dealer_id,name,mobile,email,password_hash,role,must_reset,temp_expires_at,mobile_verified,email_verified,is_active) VALUES
(1,'Ravi Menon','9000000001','dlr-0001@dealer.test','$2b$10$dFEU2mthNJoaIT30n5m/4OWWnkuC/p7R.qiXUoFRl3i6XKHzOdZ/2','owner',0,NULL,1,1,1),
(2,'Sunil Patil','9000000003','dlr-0002@dealer.test','$2b$10$dFEU2mthNJoaIT30n5m/4OWWnkuC/p7R.qiXUoFRl3i6XKHzOdZ/2','owner',0,NULL,1,1,1),
(3,'Harpreet Singh','9000000004','dlr-0003@dealer.test','$2b$10$dFEU2mthNJoaIT30n5m/4OWWnkuC/p7R.qiXUoFRl3i6XKHzOdZ/2','owner',0,NULL,1,1,1),
(4,'Mehul Shah','9000000005','dlr-0004@dealer.test','$2b$10$dFEU2mthNJoaIT30n5m/4OWWnkuC/p7R.qiXUoFRl3i6XKHzOdZ/2','owner',1,'2026-06-30 00:00:00',0,0,1),
(5,'Anita Rao','9000000006','dlr-0005@dealer.test','$2b$10$dFEU2mthNJoaIT30n5m/4OWWnkuC/p7R.qiXUoFRl3i6XKHzOdZ/2','owner',0,NULL,1,1,1),
(1,'Sana Shaikh','9000000002','staff1@dealer.test','$2b$10$dFEU2mthNJoaIT30n5m/4OWWnkuC/p7R.qiXUoFRl3i6XKHzOdZ/2','staff',0,NULL,1,1,1);

-- Invoices (imported)
INSERT INTO invoices (id,invoice_no,order_id,dealer_id,invoice_date,due_date,taxable_value,cgst,sgst,igst,total,amount_paid,status,gstin,place_of_supply,source) VALUES
(1,'INV-IMP-00001',NULL,1,'2025-08-12','2025-09-11',160000.00,4000.00,4000.00,0.00,168000.00,168000.00,'paid','27ABCDE1234F1Z5','Maharashtra','imported'),
(2,'INV-IMP-00002',NULL,1,'2025-10-04','2025-11-03',140000.00,3500.00,3500.00,0.00,147000.00,147000.00,'paid','27ABCDE1234F1Z5','Maharashtra','imported'),
(3,'INV-IMP-00003',NULL,1,'2025-12-10','2026-01-09',200000.00,5000.00,5000.00,0.00,210000.00,210000.00,'paid','27ABCDE1234F1Z5','Maharashtra','imported'),
(4,'INV-IMP-00004',NULL,1,'2026-02-09','2026-03-11',150000.00,3750.00,3750.00,0.00,157500.00,157500.00,'paid','27ABCDE1234F1Z5','Maharashtra','imported'),
(5,'INV-IMP-00005',NULL,1,'2026-04-18','2026-05-18',220000.00,5500.00,5500.00,0.00,231000.00,231000.00,'paid','27ABCDE1234F1Z5','Maharashtra','imported'),
(6,'INV-IMP-00006',NULL,1,'2026-06-02','2026-07-02',110000.00,2750.00,2750.00,0.00,115500.00,0.00,'open','27ABCDE1234F1Z5','Maharashtra','imported'),
(7,'INV-IMP-00007',NULL,2,'2025-09-01','2025-10-01',90000.00,2250.00,2250.00,0.00,94500.00,94500.00,'paid','27KRISH5678G1Z2','Maharashtra','imported'),
(8,'INV-IMP-00008',NULL,2,'2025-11-20','2025-12-20',70000.00,1750.00,1750.00,0.00,73500.00,73500.00,'paid','27KRISH5678G1Z2','Maharashtra','imported'),
(9,'INV-IMP-00009',NULL,2,'2026-01-15','2026-02-14',110000.00,2750.00,2750.00,0.00,115500.00,115500.00,'paid','27KRISH5678G1Z2','Maharashtra','imported'),
(10,'INV-IMP-00010',NULL,2,'2026-03-10','2026-04-09',80000.00,2000.00,2000.00,0.00,84000.00,84000.00,'paid','27KRISH5678G1Z2','Maharashtra','imported'),
(11,'INV-IMP-00011',NULL,2,'2026-05-21','2026-06-20',95000.00,2375.00,2375.00,0.00,99750.00,0.00,'open','27KRISH5678G1Z2','Maharashtra','imported'),
(12,'INV-IMP-00012',NULL,3,'2025-10-01','2025-10-31',200000.00,0.00,0.00,10000.00,210000.00,210000.00,'paid','03PUNJ9012H1Z9','Punjab','imported'),
(13,'INV-IMP-00013',NULL,3,'2025-12-05','2026-01-04',180000.00,0.00,0.00,9000.00,189000.00,189000.00,'paid','03PUNJ9012H1Z9','Punjab','imported'),
(14,'INV-IMP-00014',NULL,3,'2026-02-20','2026-03-22',160000.00,0.00,0.00,8000.00,168000.00,168000.00,'paid','03PUNJ9012H1Z9','Punjab','imported'),
(15,'INV-IMP-00015',NULL,3,'2026-04-10','2026-05-10',90000.00,0.00,0.00,4500.00,94500.00,0.00,'open','03PUNJ9012H1Z9','Punjab','imported'),
(16,'INV-IMP-00016',NULL,3,'2026-04-01','2026-05-01',140000.00,0.00,0.00,7000.00,147000.00,0.00,'open','03PUNJ9012H1Z9','Punjab','imported'),
(17,'INV-IMP-00017',NULL,4,'2026-05-25','2026-06-24',30000.00,0.00,0.00,1500.00,31500.00,0.00,'open','24SPROUT345J1Z1','Gujarat','imported'),
(18,'INV-IMP-00018',NULL,5,'2025-11-10','2025-12-10',60000.00,0.00,0.00,3000.00,63000.00,63000.00,'paid','29DECCAN678K1Z7','Karnataka','imported'),
(19,'INV-IMP-00019',NULL,5,'2026-01-25','2026-02-24',50000.00,0.00,0.00,2500.00,52500.00,52500.00,'paid','29DECCAN678K1Z7','Karnataka','imported'),
(20,'INV-IMP-00020',NULL,5,'2026-05-30','2026-06-29',70000.00,0.00,0.00,3500.00,73500.00,0.00,'open','29DECCAN678K1Z7','Karnataka','imported');

-- Orders (imported history; status processing)
INSERT INTO orders (id,order_no,dealer_id,placed_by,placed_by_admin,status,subtotal,gst_amount,total,notes,approved_by,approved_at,invoiced,created_at) VALUES
(1,'ORD-IMP-00001',1,NULL,NULL,'processing',163333.33,8166.67,171500.00,'Imported order',NULL,NULL,1,'2025-09-15 10:00:00'),
(2,'ORD-IMP-00002',1,NULL,NULL,'processing',163333.33,8166.67,171500.00,'Imported order',NULL,NULL,1,'2025-12-20 10:00:00'),
(3,'ORD-IMP-00003',1,NULL,NULL,'processing',163333.33,8166.67,171500.00,'Imported order',NULL,NULL,1,'2026-03-05 10:00:00'),
(4,'ORD-IMP-00004',1,NULL,NULL,'processing',163333.33,8166.67,171500.00,'Imported order',NULL,NULL,1,'2026-05-20 10:00:00'),
(5,'ORD-IMP-00005',2,NULL,NULL,'processing',89000.00,4450.00,93450.00,'Imported order',NULL,NULL,1,'2025-09-15 10:00:00'),
(6,'ORD-IMP-00006',2,NULL,NULL,'processing',89000.00,4450.00,93450.00,'Imported order',NULL,NULL,1,'2025-12-20 10:00:00'),
(7,'ORD-IMP-00007',2,NULL,NULL,'processing',89000.00,4450.00,93450.00,'Imported order',NULL,NULL,1,'2026-03-05 10:00:00'),
(8,'ORD-IMP-00008',2,NULL,NULL,'processing',89000.00,4450.00,93450.00,'Imported order',NULL,NULL,1,'2026-05-10 10:00:00'),
(9,'ORD-IMP-00009',3,NULL,NULL,'processing',154000.00,7700.00,161700.00,'Imported order',NULL,NULL,1,'2025-09-15 10:00:00'),
(10,'ORD-IMP-00010',3,NULL,NULL,'processing',154000.00,7700.00,161700.00,'Imported order',NULL,NULL,1,'2025-12-20 10:00:00'),
(11,'ORD-IMP-00011',3,NULL,NULL,'processing',154000.00,7700.00,161700.00,'Imported order',NULL,NULL,1,'2026-03-05 10:00:00'),
(12,'ORD-IMP-00012',3,NULL,NULL,'processing',154000.00,7700.00,161700.00,'Imported order',NULL,NULL,1,'2026-04-12 10:00:00'),
(13,'ORD-IMP-00013',4,NULL,NULL,'processing',30000.00,1500.00,31500.00,'Imported order',NULL,NULL,1,'2025-09-15 10:00:00'),
(14,'ORD-IMP-00014',4,NULL,NULL,'processing',30000.00,1500.00,31500.00,'Imported order',NULL,NULL,1,'2025-12-20 10:00:00'),
(15,'ORD-IMP-00015',4,NULL,NULL,'processing',30000.00,1500.00,31500.00,'Imported order',NULL,NULL,1,'2026-03-05 10:00:00'),
(16,'ORD-IMP-00016',4,NULL,NULL,'processing',30000.00,1500.00,31500.00,'Imported order',NULL,NULL,1,'2026-05-25 10:00:00'),
(17,'ORD-IMP-00017',5,NULL,NULL,'processing',60000.00,3000.00,63000.00,'Imported order',NULL,NULL,1,'2025-09-15 10:00:00'),
(18,'ORD-IMP-00018',5,NULL,NULL,'processing',60000.00,3000.00,63000.00,'Imported order',NULL,NULL,1,'2025-12-20 10:00:00'),
(19,'ORD-IMP-00019',5,NULL,NULL,'processing',60000.00,3000.00,63000.00,'Imported order',NULL,NULL,1,'2026-03-05 10:00:00'),
(20,'ORD-IMP-00020',5,NULL,NULL,'processing',60000.00,3000.00,63000.00,'Imported order',NULL,NULL,1,'2026-04-01 10:00:00');

-- Order items (latest order per dealer)
INSERT INTO order_items (id,order_id,product_id,sku,name,qty,unit_price,gst_rate,line_total) VALUES
(1,4,1,'SEED-HYB-501','Hybrid Maize Seed 5kg',8,1440.00,5.00,11520.00),
(2,4,3,'FERT-UREA-50','Urea 50kg Bag',10,1266.00,5.00,12660.00),
(3,8,1,'SEED-HYB-501','Hybrid Maize Seed 5kg',8,1500.00,5.00,12000.00),
(4,8,3,'FERT-UREA-50','Urea 50kg Bag',10,1266.00,5.00,12660.00),
(5,12,1,'SEED-HYB-501','Hybrid Maize Seed 5kg',8,1500.00,5.00,12000.00),
(6,12,3,'FERT-UREA-50','Urea 50kg Bag',10,1266.00,5.00,12660.00),
(7,16,1,'SEED-HYB-501','Hybrid Maize Seed 5kg',8,1500.00,5.00,12000.00),
(8,16,3,'FERT-UREA-50','Urea 50kg Bag',10,1266.00,5.00,12660.00),
(9,20,1,'SEED-HYB-501','Hybrid Maize Seed 5kg',8,1500.00,5.00,12000.00),
(10,20,3,'FERT-UREA-50','Urea 50kg Bag',10,1266.00,5.00,12660.00);

-- Opening ledger (append-only). balance_after == dealers.outstanding.
INSERT INTO ledger_entries (id,dealer_id,entry_date,type,category,amount,ref_type,ref_id,ref_no,narration,balance_after,created_by) VALUES
(1,1,'2025-07-01','debit','opening',115500.00,'manual',NULL,'OPENING','Opening balance (imported history)',115500.00,NULL),
(2,2,'2025-07-01','debit','opening',99750.00,'manual',NULL,'OPENING','Opening balance (imported history)',99750.00,NULL),
(3,3,'2025-07-01','debit','opening',241500.00,'manual',NULL,'OPENING','Opening balance (imported history)',241500.00,NULL),
(4,4,'2025-07-01','debit','opening',31500.00,'manual',NULL,'OPENING','Opening balance (imported history)',31500.00,NULL),
(5,5,'2025-07-01','debit','opening',73500.00,'manual',NULL,'OPENING','Opening balance (imported history)',73500.00,NULL);

-- Reward points ledger
INSERT INTO points_ledger (id,dealer_id,type,points,ref_type,ref_id,narration,earned_on,expires_on,expired,created_by) VALUES
(1,1,'earn',3000,'invoice',NULL,'Earned on past purchases','2026-01-10','2027-01-10',0,NULL),
(2,1,'earn',1200,'invoice',NULL,'Earned (expiring soon)','2025-07-05','2026-07-05',0,NULL),
(3,2,'earn',1500,'invoice',NULL,'Earned on past purchases','2026-02-01','2027-02-01',0,NULL),
(4,3,'earn',2600,'invoice',NULL,'Earned on past purchases','2026-02-01','2027-02-01',0,NULL),
(5,5,'earn',600,'invoice',NULL,'Earned on past purchases','2026-02-01','2027-02-01',0,NULL);

-- Reset AUTO_INCREMENT cursors above the seeded ids
ALTER TABLE invoices AUTO_INCREMENT=21;
ALTER TABLE orders AUTO_INCREMENT=21;
ALTER TABLE order_items AUTO_INCREMENT=11;
ALTER TABLE ledger_entries AUTO_INCREMENT=6;
ALTER TABLE points_ledger AUTO_INCREMENT=6;
-- END seed.sql
