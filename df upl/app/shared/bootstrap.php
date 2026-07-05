<?php
/**
 * shared/bootstrap.php — the common header every page includes.
 *
 * A page's first line is simply:
 *     define('REALM', 'dealer');                       // or 'admin'
 *     require __DIR__ . '/../../app/shared/bootstrap.php';
 *
 * It loads config + the shared library, starts a hardened session scoped to
 * the realm, enforces an idle timeout, and sets baseline security headers.
 * After this, the page calls the appropriate require_* gate.
 */

declare(strict_types=1);

if (!defined('REALM')) {
    define('REALM', 'dealer');   // safe default
}

// 1) Config (DB creds + secrets), one directory up from /shared.
require __DIR__ . '/../config.php';

// 2) Shared library — order matters (helpers/db first).
require SHARED_PATH . '/db.php';
require SHARED_PATH . '/helpers.php';
require SHARED_PATH . '/csrf.php';
require SHARED_PATH . '/rbac.php';
require SHARED_PATH . '/auth.php';
require SHARED_PATH . '/ledger.php';
require SHARED_PATH . '/credit.php';
require SHARED_PATH . '/points.php';
require SHARED_PATH . '/scoring.php';
require SHARED_PATH . '/audit.php';
require SHARED_PATH . '/onboarding.php';
require SHARED_PATH . '/rewards.php';
require SHARED_PATH . '/imports.php';
require SHARED_PATH . '/invoice_pdf.php';
require SHARED_PATH . '/schemes.php';
require SHARED_PATH . '/community.php';
require SHARED_PATH . '/hq.php';

// 3) Baseline security headers.
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; "
    . "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; "
    . "font-src 'self' https://fonts.gstatic.com; script-src 'self'; frame-ancestors 'none'");
if (APP_ENV !== 'local') {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

// 4) Hardened, realm-scoped session.
session_name(REALM === 'admin' ? 'DRFLD_ADMIN' : 'DRFLD_DEALER');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => (APP_ENV !== 'local'),
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

// 5) Idle timeout — log out abandoned sessions.
$now = time();
if (isset($_SESSION['last_activity']) && ($now - $_SESSION['last_activity']) > SESSION_IDLE_MINUTES * 60) {
    $_SESSION = [];
    session_destroy();
    session_start();
}
$_SESSION['last_activity'] = $now;

// 6) Error visibility depends on env (never leak in production).
if (APP_DEBUG) {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
}
