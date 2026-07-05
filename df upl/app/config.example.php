<?php
/**
 * DREAFIELD — central configuration.
 *
 * Copy this file to  config.php  and fill in real values.
 * KEEP config.php OUTSIDE public_html (it holds DB creds + secrets) and
 * NEVER commit it. See .gitignore.
 *
 * On Hostinger the recommended location is the account root:
 *   /home/uXXXXXX/app/config.php
 */

declare(strict_types=1);

// ---- Environment --------------------------------------------------------
define('APP_ENV',   'production');           // 'production' | 'staging' | 'local'
define('APP_DEBUG', false);                  // NEVER true in production
date_default_timezone_set('Asia/Kolkata');

// ---- Database (MySQL / MariaDB) ----------------------------------------
define('DB_HOST', 'localhost');
define('DB_NAME', 'dreafield');
define('DB_USER', 'dreafield_app');
define('DB_PASS', 'CHANGE_ME');

// ---- URLs (used for links in SMS/email and cross-app redirects) ---------
define('DEALER_BASE_URL', 'https://dealers.dreafieldagrisolution.com');
define('ADMIN_BASE_URL',  'https://dreafieldagrisolution.com/admin');

// ---- Paths (absolute, server-side) -------------------------------------
//  __DIR__ here is the /app directory.
define('APP_PATH',     __DIR__);
define('STORAGE_PATH', __DIR__ . '/storage');           // private files (KYC, invoices)
define('SHARED_PATH',  __DIR__ . '/shared');

// ---- Security knobs -----------------------------------------------------
define('TEMP_PASSWORD_TTL_HOURS', 72);       // single-use temp password lifetime
define('OTP_TTL_SECONDS',         300);      // 5 minutes
define('OTP_MAX_ATTEMPTS',        5);
define('LOGIN_MAX_FAILS',         5);        // per identifier within the window
define('LOGIN_WINDOW_MINUTES',    15);
define('LOGIN_LOCKOUT_MINUTES',   15);
define('SESSION_IDLE_MINUTES',    60);

// ---- Credit / finance policy -------------------------------------------
define('COMPANY_STATE', 'Maharashtra');         // home state: CGST+SGST (intra) vs IGST (inter)
// Auto-apply a credit-limit INCREASE without a second approver only when it
// is small. Anything above this delta (absolute or %) needs maker-checker.
define('CREDIT_AUTO_INCREASE_ABS', 50000.00);   // ₹
define('CREDIT_AUTO_INCREASE_PCT', 10.0);       // %
define('CREDIT_ABSOLUTE_CAP',      5000000.00); // ₹ ceiling per dealer

// ---- Reward points policy ----------------------------------------------
define('POINTS_PER_RUPEE_BASE',        0.01);   // ₹1,000 purchase = 10 credits
define('POINTS_EXPIRY_MONTHS',         0);      // 0 = credits NEVER expire (per spec)
define('POINTS_TIMELY_DAYS',           75);     // pay within N days -> bonus credits
define('POINTS_TIMELY_BONUS_PER_RUPEE', 0.005); // ₹1,000 paid on time = 5 bonus credits

// ---- Integrations (fill when wiring Phase 1 SMS + payments) -------------
define('SMS_API_KEY',      '');              // OTP + temp-password delivery
define('SMS_SENDER_ID',    'DRFLD');
define('RAZORPAY_KEY_ID',  '');
define('RAZORPAY_KEY_SECRET', '');
define('MAIL_FROM', 'no-reply@dreafieldagrisolution.com');

// ---- App-wide secret (sign download URLs, CSRF salt fallback) ----------
// Generate once:  php -r "echo bin2hex(random_bytes(32));"
define('APP_SECRET', 'CHANGE_ME_32_BYTE_RANDOM_HEX');
