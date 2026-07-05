<?php
/**
 * LOCAL / STAGING config — ready to edit for a quick demo run.
 * For production, copy config.example.php and harden these values.
 * This file is in .gitignore and must stay OUTSIDE public_html.
 */

declare(strict_types=1);

define('APP_ENV',   'local');
define('APP_DEBUG', true);
date_default_timezone_set('Asia/Kolkata');

// ---- Database -----------------------------------------------------------
define('DB_HOST', '127.0.0.1');
define('DB_NAME', 'dreafield');
define('DB_USER', 'root');
define('DB_PASS', '');

// ---- URLs ---------------------------------------------------------------
define('DEALER_BASE_URL', 'http://localhost:8080');
define('ADMIN_BASE_URL',  'http://localhost:8081');

// ---- Paths --------------------------------------------------------------
define('APP_PATH',     __DIR__);
define('STORAGE_PATH', __DIR__ . '/storage');
define('SHARED_PATH',  __DIR__ . '/shared');

// ---- Security knobs -----------------------------------------------------
define('TEMP_PASSWORD_TTL_HOURS', 72);
define('OTP_TTL_SECONDS',         300);
define('OTP_MAX_ATTEMPTS',        5);
define('LOGIN_MAX_FAILS',         5);
define('LOGIN_WINDOW_MINUTES',    15);
define('LOGIN_LOCKOUT_MINUTES',   15);
define('SESSION_IDLE_MINUTES',    60);

// ---- Credit / finance policy -------------------------------------------
define('COMPANY_STATE',            'Maharashtra'); // home state for CGST+SGST vs IGST
define('CREDIT_AUTO_INCREASE_ABS', 50000.00);
define('CREDIT_AUTO_INCREASE_PCT', 10.0);
define('CREDIT_ABSOLUTE_CAP',      5000000.00);

// ---- Reward points policy ----------------------------------------------
define('POINTS_PER_RUPEE_BASE',        0.01);   // ₹1,000 purchase = 10 credits
define('POINTS_EXPIRY_MONTHS',         0);      // 0 = credits NEVER expire
define('POINTS_TIMELY_DAYS',           75);     // pay within N days -> bonus
define('POINTS_TIMELY_BONUS_PER_RUPEE', 0.005); // ₹1,000 paid on time = 5 bonus credits

// ---- Integrations (left blank for local demo; OTPs are logged instead) --
define('SMS_API_KEY',      '');
define('SMS_SENDER_ID',    'DRFLD');
define('RAZORPAY_KEY_ID',  '');
define('RAZORPAY_KEY_SECRET', '');
define('MAIL_FROM', 'no-reply@dreafieldagrisolution.com');

// Local-only app secret (regenerate for production).
define('APP_SECRET', 'da0db90cae5454a0bfa3534bd074110f20de93c3d5625e8b36de1086b68787e4');
