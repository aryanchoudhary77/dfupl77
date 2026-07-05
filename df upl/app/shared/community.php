<?php
/**
 * shared/community.php — engagement features: editable settings, the monthly
 * sales leaderboard (+ top-seller reward), territory ranking, and the dealer
 * referral program. Reward credits flow through award_bonus_points (points.php).
 */

declare(strict_types=1);

// ---- Settings (admin-editable key/values) ----------------------------

function setting_get(string $key, string $default = ''): string
{
    $v = q_val('SELECT svalue FROM app_settings WHERE skey = ?', [$key]);
    return $v === null ? $default : (string) $v;
}

function setting_set(string $key, string $value, int $adminId): void
{
    q('INSERT INTO app_settings (skey, svalue, updated_by) VALUES (?,?,?)
       ON DUPLICATE KEY UPDATE svalue = VALUES(svalue), updated_by = VALUES(updated_by)',
        [$key, $value, $adminId]);
    audit_log('setting.update', 'setting', $key, null, $value);
}

// ---- Monthly sales leaderboard ---------------------------------------

/** Top dealers by sales in a YYYY-MM period. */
function leaderboard(?string $period = null, int $limit = 10, ?int $hqId = null): array
{
    $period = $period ?: date('Y-m');
    $sql = "SELECT d.id, d.business_name, d.dealer_code, d.photo_path, d.category, d.state,
                   COALESCE(SUM(i.total),0) AS sales
              FROM dealers d
              JOIN invoices i ON i.dealer_id = d.id AND i.status <> 'cancelled'
                             AND DATE_FORMAT(i.invoice_date,'%Y-%m') = ?
             WHERE 1=1";
    $args = [$period];
    if ($hqId !== null) { $sql .= " AND d.headquarter_id = ?"; $args[] = $hqId; }
    $sql .= " GROUP BY d.id HAVING sales > 0 ORDER BY sales DESC LIMIT " . (int) $limit;
    return q($sql, $args)->fetchAll();
}

/** A dealer's own rank + sales for a period (rank 0 if no sales). */
function dealer_month_rank(int $dealerId, ?string $period = null, ?int $hqId = null): array
{
    $period = $period ?: date('Y-m');
    $mine = (float) q_val(
        "SELECT COALESCE(SUM(total),0) FROM invoices WHERE dealer_id = ? AND status <> 'cancelled' AND DATE_FORMAT(invoice_date,'%Y-%m') = ?",
        [$dealerId, $period]
    );
    if ($mine <= 0) {
        return ['rank' => 0, 'sales' => 0.0];
    }
    $sql = "SELECT COUNT(*) FROM (
                SELECT i.dealer_id, SUM(i.total) s FROM invoices i JOIN dealers d ON d.id = i.dealer_id
                 WHERE i.status <> 'cancelled' AND DATE_FORMAT(i.invoice_date,'%Y-%m') = ?";
    $args = [$period];
    if ($hqId !== null) { $sql .= " AND d.headquarter_id = ?"; $args[] = $hqId; }
    $sql .= " GROUP BY i.dealer_id HAVING s > ?) t";
    $args[] = $mine;
    $ahead = (int) q_val($sql, $args);
    return ['rank' => $ahead + 1, 'sales' => $mine];
}

/**
 * Award the configured reward credits to the #1 dealer for a period — once.
 * Returns the winner row (with credits) or null.
 */
function award_leaderboard(?string $period = null): ?array
{
    $period = $period ?: date('Y-m', strtotime('first day of last month'));
    $existing = q_one('SELECT la.*, d.business_name FROM leaderboard_awards la JOIN dealers d ON d.id = la.dealer_id WHERE la.period_key = ?', [$period]);
    if ($existing) {
        return $existing;
    }
    $top = leaderboard($period, 1);
    if (!$top) {
        return null;
    }
    $winner = $top[0];
    $credits = max(0, (int) setting_get('leaderboard_reward_credits', '350'));

    return tx(function (PDO $pdo) use ($winner, $period, $credits) {
        // Unique key on period_key guarantees a single winner reward per month.
        $pdo->prepare('INSERT INTO leaderboard_awards (period_key, dealer_id, credits, sales_value) VALUES (?,?,?,?)')
            ->execute([$period, $winner['id'], $credits, $winner['sales']]);
        if ($credits > 0) {
            award_bonus_points($pdo, (int) $winner['id'], $credits, 'Monthly top-seller award (' . $period . ')', 'leaderboard');
        }
        audit_log('leaderboard.award', 'dealer', (int) $winner['id'], null, ['period' => $period, 'credits' => $credits]);
        return ['dealer_id' => (int) $winner['id'], 'business_name' => $winner['business_name'], 'credits' => $credits, 'period_key' => $period];
    });
}

// ---- Territory ranking -----------------------------------------------

/** A dealer's rank within their own state (rolling 12 months). */
function territory_rank(int $dealerId): array
{
    $d = q_one('SELECT state FROM dealers WHERE id = ?', [$dealerId]);
    if (!$d || !$d['state']) {
        return ['state' => null, 'rank' => 0, 'total' => 0];
    }
    $state = $d['state'];
    $total = (int) q_val('SELECT COUNT(*) FROM dealers WHERE state = ?', [$state]);
    $mine = (float) q_val(
        "SELECT COALESCE(SUM(total),0) FROM invoices WHERE dealer_id = ? AND status <> 'cancelled' AND invoice_date >= (CURDATE() - INTERVAL 12 MONTH)",
        [$dealerId]
    );
    $ahead = (int) q_val(
        "SELECT COUNT(*) FROM (
            SELECT d.id, COALESCE(SUM(i.total),0) s
              FROM dealers d
              LEFT JOIN invoices i ON i.dealer_id = d.id AND i.status <> 'cancelled' AND i.invoice_date >= (CURDATE() - INTERVAL 12 MONTH)
             WHERE d.state = ?
             GROUP BY d.id HAVING s > ?
         ) t",
        [$state, $mine]
    );
    return ['state' => $state, 'rank' => $ahead + 1, 'total' => $total, 'sales' => $mine];
}

// ---- Dealer referral program -----------------------------------------

function referral_create(int $dealerId, string $name, string $mobile, string $business, string $notes = ''): array
{
    if (trim($name) === '' || !valid_mobile($mobile)) {
        return ['ok' => false, 'reason' => 'Provide the referred dealer name and a valid mobile.'];
    }
    q('INSERT INTO referrals (referrer_dealer_id, referred_name, referred_business, referred_mobile, notes) VALUES (?,?,?,?,?)',
        [$dealerId, $name, $business, normalise_mobile($mobile), $notes]);
    audit_log('referral.create', 'referral', (int) db()->lastInsertId(), null, ['by' => $dealerId]);
    return ['ok' => true];
}

/** Approve/reject a referral; approval awards the referrer the configured bonus. */
function referral_decide(int $referralId, bool $approve, int $adminId): array
{
    return tx(function (PDO $pdo) use ($referralId, $approve, $adminId) {
        $r = $pdo->prepare('SELECT * FROM referrals WHERE id = ? FOR UPDATE');
        $r->execute([$referralId]);
        $ref = $r->fetch();
        if (!$ref || $ref['status'] !== 'pending') {
            return ['ok' => false, 'reason' => 'Referral not pending.'];
        }
        if (!$approve) {
            $pdo->prepare("UPDATE referrals SET status='rejected', decided_by=?, decided_at=NOW() WHERE id=?")->execute([$adminId, $referralId]);
            audit_log('referral.reject', 'referral', $referralId, 'pending', 'rejected');
            return ['ok' => true, 'approved' => false];
        }
        $bonus = max(0, (int) setting_get('referral_bonus_credits', '500'));
        $pdo->prepare("UPDATE referrals SET status='approved', bonus_credits=?, decided_by=?, decided_at=NOW() WHERE id=?")
            ->execute([$bonus, $adminId, $referralId]);
        if ($bonus > 0) {
            award_bonus_points($pdo, (int) $ref['referrer_dealer_id'], $bonus, 'Referral bonus — ' . $ref['referred_name'], 'referral', $referralId);
        }
        audit_log('referral.approve', 'referral', $referralId, 'pending', 'approved');
        return ['ok' => true, 'approved' => true, 'bonus' => $bonus];
    });
}

/** Stream a dealer's profile photo (same-origin) or a generated initials avatar. */
function stream_dealer_photo(int $dealerId): void
{
    $path = q_val('SELECT photo_path FROM dealers WHERE id = ?', [$dealerId]);
    if ($path) {
        $file = STORAGE_PATH . '/photos/' . basename((string) $path);
        if (is_file($file)) {
            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            $ct = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][$ext] ?? 'application/octet-stream';
            header('Content-Type: ' . $ct);
            header('Cache-Control: private, max-age=300');
            readfile($file);
            return;
        }
    }
    $name = (string) (q_val('SELECT business_name FROM dealers WHERE id = ?', [$dealerId]) ?? '?');
    $initials = strtoupper(mb_substr(trim($name), 0, 1));
    if (preg_match('/\s(\S)/u', $name, $m)) {
        $initials .= strtoupper($m[1]);
    }
    $colors = ['#1f4d2e', '#234b63', '#b15334', '#c98a2b', '#5a8f4f'];
    $bg = $colors[$dealerId % count($colors)];
    header('Content-Type: image/svg+xml');
    echo '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100"><rect width="100" height="100" rx="50" fill="' . $bg . '"/>'
       . '<text x="50" y="63" font-family="Georgia,serif" font-size="38" fill="#fff" text-anchor="middle">' . htmlspecialchars($initials, ENT_QUOTES) . '</text></svg>';
}
