<?php
/**
 * shared/helpers.php — output escaping, formatting, small utilities.
 */

declare(strict_types=1);

/** Escape EVERYTHING echoed into HTML. Use: <?= e($x) ?> */
function e($s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Format a rupee amount for display (Indian grouping). */
function money($amount): string
{
    $amount = (float) $amount;
    $neg = $amount < 0;
    $n = number_format(abs($amount), 2, '.', '');
    [$int, $dec] = explode('.', $n);
    // Indian digit grouping: last 3, then pairs.
    $last3 = substr($int, -3);
    $rest  = substr($int, 0, -3);
    if ($rest !== '') {
        $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
        $int  = $rest . ',' . $last3;
    } else {
        $int = $last3;
    }
    return ($neg ? '-₹' : '₹') . $int . '.' . $dec;
}

/** Send JSON and stop. */
function json_out($data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/** Redirect and stop. */
function redirect(string $url): void
{
    header('Location: ' . $url);
    exit;
}

/** Read a POST field as a trimmed string. */
function post(string $key, string $default = ''): string
{
    return isset($_POST[$key]) ? trim((string) $_POST[$key]) : $default;
}

/** Read a GET field as a trimmed string. */
function get(string $key, string $default = ''): string
{
    return isset($_GET[$key]) ? trim((string) $_GET[$key]) : $default;
}

/** Best-effort client IP (for audit/throttle; not security-critical). */
function client_ip(): string
{
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

/** One-shot flash message stored in session. */
function flash_set(string $type, string $msg): void
{
    $_SESSION['_flash'][] = ['type' => $type, 'msg' => $msg];
}

function flash_take(): array
{
    $f = $_SESSION['_flash'] ?? [];
    unset($_SESSION['_flash']);
    return $f;
}

/** Validate Indian GSTIN format (15 chars). Returns bool. */
function valid_gstin(string $g): bool
{
    return (bool) preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/', $g);
}

/** Validate Indian mobile (10 digits, optional +91). */
function valid_mobile(string $m): bool
{
    $m = preg_replace('/[^0-9]/', '', $m);
    return (bool) preg_match('/^(91)?[6-9][0-9]{9}$/', $m);
}

/** Normalise a 10-digit mobile (strip +91 / spaces). */
function normalise_mobile(string $m): string
{
    $m = preg_replace('/[^0-9]/', '', $m);
    if (strlen($m) === 12 && str_starts_with($m, '91')) {
        $m = substr($m, 2);
    }
    return $m;
}
