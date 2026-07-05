<?php
/**
 * shared/csrf.php — CSRF protection for every state-changing POST.
 *
 * Usage:
 *   In a form:   <?= csrf_field() ?>
 *   In handler:  csrf_check();   // before processing $_POST
 */

declare(strict_types=1);

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

/** Hidden input to drop into any form. */
function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . csrf_token() . '">';
}

/** Verify the token on POST; aborts with 403 on mismatch. Constant-time. */
function csrf_check(): void
{
    $sent = $_POST['csrf'] ?? '';
    if (!is_string($sent) || !hash_equals($_SESSION['csrf'] ?? '', $sent)) {
        http_response_code(403);
        exit('Bad CSRF token');
    }
}
