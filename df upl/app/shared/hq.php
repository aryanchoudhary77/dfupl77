<?php
/**
 * shared/hq.php — Headquarters hierarchy + scoping, and UPI-QR payment helpers.
 *
 * Each dealer belongs to one headquarter. An "hq_manager" admin is scoped to a
 * single HQ and only ever sees that HQ's dealers / orders / payments / board.
 * A super admin (admin_hq_id() === null) sees everything.
 */

declare(strict_types=1);

/** The HQ id the current admin is scoped to, or null for unrestricted (super admin). */
function admin_hq_id(): ?int
{
    $a = current_admin();
    if ($a && $a['role'] === 'hq_manager' && !empty($a['headquarter_id'])) {
        return (int) $a['headquarter_id'];
    }
    return null;
}

/**
 * WHERE fragment scoping a dealers-based query to the current admin's HQ.
 * @return array{0:string,1:array}  e.g. ['d.headquarter_id = ?', [3]] or ['1=1', []]
 */
function hq_scope(string $alias = 'd'): array
{
    $hq = admin_hq_id();
    return $hq === null ? ['1=1', []] : ["$alias.headquarter_id = ?", [$hq]];
}

/** May the current admin access this dealer? (super admin: always.) */
function dealer_in_scope(int $dealerId): bool
{
    $hq = admin_hq_id();
    if ($hq === null) {
        return true;
    }
    return (int) (q_val('SELECT headquarter_id FROM dealers WHERE id = ?', [$dealerId]) ?? 0) === $hq;
}

/** Resolve the UPI id + QR (per-HQ override, else global) for a dealer. */
function payment_target_for_dealer(int $dealerId): array
{
    $d = q_one('SELECT headquarter_id FROM dealers WHERE id = ?', [$dealerId]);
    $upi = setting_get('payment_upi_id', '');
    $qr  = setting_get('payment_qr_path', '');
    if ($d && $d['headquarter_id']) {
        $hq = q_one('SELECT qr_path, upi_id FROM headquarters WHERE id = ?', [$d['headquarter_id']]);
        if ($hq) {
            if (!empty($hq['upi_id'])) $upi = $hq['upi_id'];
            if (!empty($hq['qr_path'])) $qr = $hq['qr_path'];
        }
    }
    return ['upi_id' => $upi, 'qr_path' => $qr];
}

/** Stream the UPI QR image for a dealer (same-origin), or a placeholder. */
function stream_payment_qr(int $dealerId): void
{
    $t = payment_target_for_dealer($dealerId);
    $qr = $t['qr_path'];
    if ($qr) {
        $file = STORAGE_PATH . '/qr/' . basename((string) $qr);
        if (is_file($file)) {
            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            $ct = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'svg' => 'image/svg+xml'][$ext] ?? 'application/octet-stream';
            header('Content-Type: ' . $ct);
            header('Cache-Control: private, max-age=120');
            readfile($file);
            return;
        }
    }
    header('Content-Type: image/svg+xml');
    echo '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 200"><rect width="200" height="200" fill="#efe8d8"/>'
       . '<text x="100" y="96" font-family="Georgia,serif" font-size="13" fill="#889" text-anchor="middle">QR not set</text>'
       . '<text x="100" y="116" font-family="Georgia,serif" font-size="11" fill="#aab" text-anchor="middle">Use the UPI ID below</text></svg>';
}

/** Stream a payment screenshot to an authorised admin. */
function stream_payment_screenshot(int $paymentId): void
{
    $p = q_one('SELECT screenshot_path FROM payments WHERE id = ?', [$paymentId]);
    if ($p && $p['screenshot_path']) {
        $file = STORAGE_PATH . '/payments/' . basename((string) $p['screenshot_path']);
        if (is_file($file)) {
            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            $ct = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][$ext] ?? 'application/octet-stream';
            header('Content-Type: ' . $ct);
            readfile($file);
            return;
        }
    }
    http_response_code(404);
    echo 'No screenshot';
}

/** Stream a specific HQ's QR (admin preview). */
function stream_hq_qr(int $hqId): void
{
    $qr = q_val('SELECT qr_path FROM headquarters WHERE id = ?', [$hqId]);
    if ($qr) {
        $file = STORAGE_PATH . '/qr/' . basename((string) $qr);
        if (is_file($file)) {
            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            $ct = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][$ext] ?? 'application/octet-stream';
            header('Content-Type: ' . $ct);
            readfile($file);
            return;
        }
    }
    header('Content-Type: image/svg+xml');
    echo '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 200"><rect width="200" height="200" fill="#efe8d8"/><text x="100" y="104" font-family="Georgia,serif" font-size="13" fill="#889" text-anchor="middle">No QR uploaded</text></svg>';
}
