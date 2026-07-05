<?php
/**
 * shared/auth.php — authentication for both realms, built by hand.
 *
 *   Admin    : email + password (+ TOTP 2FA for finance/admin roles)
 *   Dealer   : mobile + OTP (primary), mobile/dealer-code + password (secondary)
 *   Accounts : admin-created only. First dealer login forces password reset
 *              + mobile OTP + email verification.
 *
 * Security: password_hash/verify, hashed + expiring OTPs, login throttling
 * with lockout, session fixation prevention, single-use temp passwords.
 */

declare(strict_types=1);

// ---------------------------------------------------------------------
// Password + temp-password helpers
// ---------------------------------------------------------------------

function hash_password(string $plain): string
{
    return password_hash($plain, PASSWORD_DEFAULT);
}

function verify_password(string $plain, string $hash): bool
{
    return password_verify($plain, $hash);
}

/** Human-typeable single-use temp password (admin-created accounts). */
function generate_temp_password(): string
{
    return strtoupper(bin2hex(random_bytes(4)));   // 8 hex chars, e.g. 3F9A1C7D
}

// ---------------------------------------------------------------------
// Login throttling / lockout
// ---------------------------------------------------------------------

function record_login_attempt(string $realm, string $identifier, bool $success): void
{
    q(
        'INSERT INTO login_attempts (realm, identifier, ip, success) VALUES (?,?,?,?)',
        [$realm, $identifier, client_ip(), $success ? 1 : 0]
    );
}

/** Locked out if too many recent failures for this identifier. */
function is_locked_out(string $realm, string $identifier): bool
{
    $fails = (int) q_val(
        'SELECT COUNT(*) FROM login_attempts
          WHERE realm = ? AND identifier = ? AND success = 0
            AND created_at > (NOW() - INTERVAL ? MINUTE)',
        [$realm, $identifier, LOGIN_WINDOW_MINUTES]
    );
    return $fails >= LOGIN_MAX_FAILS;
}

// ---------------------------------------------------------------------
// OTP (hashed, expiring, rate-limited)
// ---------------------------------------------------------------------

/**
 * Create a fresh OTP, invalidating prior unconsumed ones for the same purpose.
 * Returns the plaintext code (to be delivered by SMS/email — never stored raw).
 */
function create_otp(string $subjectType, int $subjectId, string $purpose): string
{
    // Invalidate previous outstanding OTPs.
    q(
        'UPDATE otp_requests SET consumed_at = NOW()
          WHERE subject_type = ? AND subject_id = ? AND purpose = ? AND consumed_at IS NULL',
        [$subjectType, $subjectId, $purpose]
    );

    $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    q(
        'INSERT INTO otp_requests (subject_type, subject_id, purpose, otp_hash, expires_at)
         VALUES (?,?,?,?, (NOW() + INTERVAL ? SECOND))',
        [$subjectType, $subjectId, $purpose, password_hash($code, PASSWORD_DEFAULT), OTP_TTL_SECONDS]
    );
    return $code;
}

/**
 * Verify an OTP. Increments attempt counter; marks consumed on success.
 * Returns true only when valid, unexpired, and under the attempt cap.
 */
function verify_otp(string $subjectType, int $subjectId, string $purpose, string $code): bool
{
    $row = q_one(
        'SELECT * FROM otp_requests
          WHERE subject_type = ? AND subject_id = ? AND purpose = ? AND consumed_at IS NULL
          ORDER BY id DESC LIMIT 1',
        [$subjectType, $subjectId, $purpose]
    );
    if (!$row) {
        return false;
    }
    if ((int) $row['attempts'] >= OTP_MAX_ATTEMPTS || strtotime($row['expires_at']) < time()) {
        q('UPDATE otp_requests SET consumed_at = NOW() WHERE id = ?', [$row['id']]);
        return false;
    }
    q('UPDATE otp_requests SET attempts = attempts + 1 WHERE id = ?', [$row['id']]);

    if (password_verify($code, $row['otp_hash'])) {
        q('UPDATE otp_requests SET consumed_at = NOW() WHERE id = ?', [$row['id']]);
        return true;
    }
    return false;
}

// ---------------------------------------------------------------------
// TOTP (RFC 6238) — 2FA for privileged accounts
// ---------------------------------------------------------------------

function base32_decode(string $b32): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $b32 = strtoupper(preg_replace('/[^A-Z2-7]/', '', $b32));
    $buffer = 0;
    $bitsLeft = 0;
    $out = '';
    for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
        $buffer = ($buffer << 5) | strpos($alphabet, $b32[$i]);
        $bitsLeft += 5;
        if ($bitsLeft >= 8) {
            $bitsLeft -= 8;
            $out .= chr(($buffer >> $bitsLeft) & 0xFF);
        }
    }
    return $out;
}

/** Current 6-digit TOTP for a base32 secret (30s step). */
function totp_code(string $secret, ?int $time = null): string
{
    $time = $time ?? time();
    $counter = (int) floor($time / 30);
    $binCounter = pack('N*', 0) . pack('N*', $counter);
    $hash = hash_hmac('sha1', $binCounter, base32_decode($secret), true);
    $offset = ord($hash[19]) & 0xF;
    $value = ((ord($hash[$offset]) & 0x7F) << 24)
        | ((ord($hash[$offset + 1]) & 0xFF) << 16)
        | ((ord($hash[$offset + 2]) & 0xFF) << 8)
        | (ord($hash[$offset + 3]) & 0xFF);
    return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
}

/** Verify a TOTP code allowing +/- $window steps for clock drift. */
function totp_verify(string $secret, string $code, int $window = 1): bool
{
    $code = preg_replace('/\s+/', '', $code);
    for ($i = -$window; $i <= $window; $i++) {
        if (hash_equals(totp_code($secret, time() + $i * 30), $code)) {
            return true;
        }
    }
    return false;
}

// ---------------------------------------------------------------------
// Delivery (SMS / email). Falls back to a log file when keys are blank,
// so OTPs/temp passwords are visible during local/staging testing.
// ---------------------------------------------------------------------

function send_sms(string $mobile, string $message): void
{
    if (SMS_API_KEY === '') {
        @file_put_contents(
            STORAGE_PATH . '/notifications.log',
            sprintf("[%s] SMS to %s: %s\n", date('c'), $mobile, $message),
            FILE_APPEND
        );
        return;
    }
    // TODO: integrate your SMS provider (e.g. MSG91/Gupshup) here.
}

function send_email(string $to, string $subject, string $body): void
{
    if (APP_ENV === 'local') {
        @file_put_contents(
            STORAGE_PATH . '/notifications.log',
            sprintf("[%s] MAIL to %s | %s | %s\n", date('c'), $to, $subject, $body),
            FILE_APPEND
        );
        return;
    }
    @mail($to, $subject, $body, 'From: ' . MAIL_FROM);
}

// ---------------------------------------------------------------------
// ADMIN login
// ---------------------------------------------------------------------

/**
 * Step 1: validate email + password.
 * Returns ['ok'=>bool, 'reason'=>?, 'admin'=>?, 'twofa_required'=>bool].
 * Does NOT set the session — call admin_complete_login() after any 2FA.
 */
function admin_attempt_login(string $email, string $password): array
{
    $email = strtolower(trim($email));
    if (is_locked_out('admin', $email)) {
        return ['ok' => false, 'reason' => 'Too many attempts. Try again later.'];
    }
    $admin = q_one('SELECT * FROM admin_users WHERE email = ? AND is_active = 1', [$email]);
    if (!$admin || !verify_password($password, $admin['password_hash'])) {
        record_login_attempt('admin', $email, false);
        return ['ok' => false, 'reason' => 'Invalid credentials.'];
    }
    $needs2fa = (int) $admin['twofa_enabled'] === 1
        || in_array($admin['role'], TWOFA_REQUIRED_ROLES, true);
    return ['ok' => true, 'admin' => $admin, 'twofa_required' => $needs2fa];
}

/** Finalise an admin session after credential (+2FA) success. */
function admin_complete_login(array $admin): void
{
    session_regenerate_id(true);
    $_SESSION['admin_id']   = (int) $admin['id'];
    $_SESSION['admin_role'] = $admin['role'];
    $_SESSION['admin_name'] = $admin['name'];
    record_login_attempt('admin', strtolower($admin['email']), true);
    q('UPDATE admin_users SET last_login_at = NOW() WHERE id = ?', [$admin['id']]);
}

function admin_logout(): void
{
    $_SESSION = [];
    session_destroy();
}

// ---------------------------------------------------------------------
// DEALER login (mobile + OTP primary)
// ---------------------------------------------------------------------

function dealer_find_by_mobile(string $mobile): ?array
{
    return q_one('SELECT * FROM dealer_users WHERE mobile = ? AND is_active = 1', [normalise_mobile($mobile)]);
}

/** Find a dealer login by mobile number or dealer_code login id. */
function dealer_find_by_identifier(string $identifier): ?array
{
    $identifier = trim($identifier);
    if ($identifier === '') {
        return null;
    }
    $mobile = normalise_mobile($identifier);
    if ($mobile !== '') {
        $user = dealer_find_by_mobile($mobile);
        if ($user) {
            return $user;
        }
    }
    return q_one(
        "SELECT du.*
           FROM dealer_users du
           JOIN dealers d ON d.id = du.dealer_id
          WHERE UPPER(d.dealer_code) = UPPER(?) AND du.role = 'owner' AND du.is_active = 1
          ORDER BY du.id ASC LIMIT 1",
        [$identifier]
    );
}

/**
 * Begin OTP login: create + send an OTP if the mobile is known.
 * Always returns true to the caller (don't reveal whether a number exists).
 */
function dealer_start_login_otp(string $mobile): bool
{
    $mobile = normalise_mobile($mobile);
    if (is_locked_out('dealer', $mobile)) {
        return false;
    }
    $user = dealer_find_by_mobile($mobile);
    if ($user) {
        $code = create_otp('dealer', (int) $user['id'], 'login');
        send_sms($mobile, "Dreafield login OTP: $code (valid " . (OTP_TTL_SECONDS / 60) . " min). Do not share.");
    }
    return true;
}

/**
 * Verify the login OTP. On success returns the user row WITHOUT yet setting
 * the session (caller routes to reset/2FA as needed via dealer_complete_login).
 */
function dealer_verify_login_otp(string $mobile, string $code): ?array
{
    $mobile = normalise_mobile($mobile);
    $user = dealer_find_by_mobile($mobile);
    if (!$user) {
        record_login_attempt('dealer', $mobile, false);
        return null;
    }
    if (verify_otp('dealer', (int) $user['id'], 'login', $code)) {
        record_login_attempt('dealer', $mobile, true);
        return $user;
    }
    record_login_attempt('dealer', $mobile, false);
    return null;
}

/** Secondary path: mobile/dealer-code + password. First-login users are routed to reset after login. */
function dealer_password_login(string $identifier, string $password): ?array
{
    $identifier = trim($identifier);
    if (is_locked_out('dealer', $identifier)) {
        return null;
    }
    $user = dealer_find_by_identifier($identifier);
    if (!$user || !verify_password($password, $user['password_hash'])) {
        record_login_attempt('dealer', $identifier, false);
        return null;
    }
    record_login_attempt('dealer', $identifier, true);
    return $user;
}

/** Finalise a dealer session. */
function dealer_complete_login(array $user): void
{
    session_regenerate_id(true);
    $_SESSION['dealer_user_id']   = (int) $user['id'];
    $_SESSION['dealer_id']        = (int) $user['dealer_id'];
    $_SESSION['dealer_role']      = $user['role'];
    $_SESSION['dealer_user_name'] = $user['name'];
    q('UPDATE dealer_users SET last_login_at = NOW() WHERE id = ?', [$user['id']]);
}

function dealer_logout(): void
{
    $_SESSION = [];
    session_destroy();
}
