<?php
/**
 * shared/rbac.php — server-side role & scope enforcement.
 *
 * Two separate realms, two separate session keys:
 *   admin realm   -> $_SESSION['admin_id']      + $_SESSION['admin_role']
 *   dealer realm  -> $_SESSION['dealer_user_id'] + $_SESSION['dealer_id'] + ['dealer_role']
 *
 * A logged-in dealer can NEVER satisfy an admin check and vice-versa.
 * Every protected endpoint calls one of the require_* gates BEFORE work.
 *
 * The permission matrix lives here (one place to tune) per the design doc's
 * "keep a permission matrix in config so roles can be tuned without code".
 */

declare(strict_types=1);

/**
 * action  =>  list of admin roles allowed to perform it.
 * Add/relax here instead of scattering role checks through the code.
 */
const PERMISSIONS = [
    'dealer.view'          => ['admin', 'finance', 'sales_rep', 'regional_manager', 'support_agent', 'hq_manager'],
    'dealer.create'        => ['admin', 'finance'],
    'dealer.edit'          => ['admin', 'finance', 'hq_manager'],
    'credit_limit.update'  => ['admin', 'finance'],
    'credit_limit.approve' => ['admin', 'finance', 'regional_manager'],
    'order.view'           => ['admin', 'finance', 'sales_rep', 'regional_manager', 'hq_manager'],
    'order.approve'        => ['admin', 'finance', 'regional_manager', 'hq_manager'],
    'order.create'         => ['admin', 'sales_rep', 'regional_manager', 'hq_manager'],
    'invoice.create'       => ['admin', 'finance'],
    'payment.record'       => ['admin', 'finance', 'hq_manager'],
    'payment.verify'       => ['admin', 'finance', 'hq_manager'],
    'ledger.view'          => ['admin', 'finance', 'hq_manager'],
    'catalogue.manage'     => ['admin', 'catalogue_manager'],
    'scheme.manage'        => ['admin', 'catalogue_manager'],
    'target.set'           => ['admin', 'finance', 'regional_manager', 'hq_manager'],
    'reward.manage'        => ['admin', 'catalogue_manager'],
    'reward.fulfil'        => ['admin', 'catalogue_manager', 'support_agent'],
    'referral.view'        => ['admin', 'finance', 'regional_manager'],
    'audit.view'           => ['admin', 'finance'],
    'reports.view'         => ['admin', 'finance', 'regional_manager', 'hq_manager'],
    'headquarter.manage'   => ['admin'],
];

/** Roles that handle money/ledger and therefore must use 2FA. */
const TWOFA_REQUIRED_ROLES = ['admin', 'finance', 'hq_manager'];

// ---- ADMIN REALM --------------------------------------------------------

function current_admin(): ?array
{
    if (empty($_SESSION['admin_id'])) {
        return null;
    }
    static $cache = null;
    if ($cache === null) {
        $cache = q_one('SELECT * FROM admin_users WHERE id = ? AND is_active = 1', [$_SESSION['admin_id']]);
    }
    return $cache ?: null;
}

function require_admin(): array
{
    $a = current_admin();
    if (!$a) {
        redirect(ADMIN_BASE_URL . '/login.php');
    }
    return $a;
}

/** Coarse role gate (build-guide style), kept for simple pages. */
function require_role(array $allowed): array
{
    $a = require_admin();
    if (!in_array($a['role'], $allowed, true)) {
        http_response_code(403);
        exit('Forbidden');
    }
    return $a;
}

/** Permission gate driven by the matrix above. */
function require_perm(string $action): array
{
    $a = require_admin();
    $allowed = PERMISSIONS[$action] ?? [];
    if (!in_array($a['role'], $allowed, true)) {
        http_response_code(403);
        exit('Forbidden: missing permission "' . e($action) . '"');
    }
    return $a;
}

/** Non-fatal check for conditionally showing UI. */
function admin_can(string $action): bool
{
    $a = current_admin();
    if (!$a) {
        return false;
    }
    return in_array($a['role'], PERMISSIONS[$action] ?? [], true);
}

// ---- DEALER REALM -------------------------------------------------------

function current_dealer_user(): ?array
{
    if (empty($_SESSION['dealer_user_id'])) {
        return null;
    }
    static $cache = null;
    if ($cache === null) {
        $cache = q_one('SELECT * FROM dealer_users WHERE id = ? AND is_active = 1', [$_SESSION['dealer_user_id']]);
    }
    return $cache ?: null;
}

function current_dealer(): ?array
{
    if (empty($_SESSION['dealer_id'])) {
        return null;
    }
    static $cache = null;
    if ($cache === null) {
        $cache = q_one('SELECT * FROM dealers WHERE id = ?', [$_SESSION['dealer_id']]);
    }
    return $cache ?: null;
}

/** Require a logged-in, fully-verified dealer user. */
function require_dealer(): array
{
    $u = current_dealer_user();
    if (!$u) {
        redirect(DEALER_BASE_URL . '/login.php');
    }
    if ((int) $u['must_reset'] === 1) {
        redirect(DEALER_BASE_URL . '/reset-password.php');
    }
    return $u;
}

/** Gate dealer sub-roles (owner/staff/accountant). */
function require_dealer_role(array $allowed): array
{
    $u = require_dealer();
    if (!in_array($u['role'], $allowed, true)) {
        http_response_code(403);
        exit('Forbidden');
    }
    return $u;
}
