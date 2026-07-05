<?php
/**
 * shared/schemes.php — Dealer Target System + Scheme Tracker.
 *
 * Targets: admin sets a monthly purchase target per dealer; the dealer sees
 * achieved vs target with a progress bar.
 *
 * Schemes: time-bound trade promotions (units or value based, optionally
 * product/category-specific and tier-gated). Progress is computed from the
 * dealer's in-window purchases; when a dealer crosses the threshold the reward
 * credits are awarded exactly ONCE (tracked in scheme_awards for ROI / 194R).
 */

declare(strict_types=1);

// ---- Targets ---------------------------------------------------------

function current_period(): string
{
    return date('Y-m');
}

function set_target(int $dealerId, string $period, float $amount, int $adminId): array
{
    if ($amount < 0 || !preg_match('/^\d{4}-\d{2}$/', $period)) {
        return ['ok' => false, 'reason' => 'Invalid target.'];
    }
    q('INSERT INTO dealer_targets (dealer_id, period_key, target_amount, created_by)
       VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE target_amount = VALUES(target_amount), created_by = VALUES(created_by)',
        [$dealerId, $period, $amount, $adminId]);
    audit_log('target.set', 'dealer', $dealerId, null, ['period' => $period, 'amount' => $amount]);
    return ['ok' => true];
}

/** Achieved vs target for a dealer in a YYYY-MM period. */
function target_progress(int $dealerId, ?string $period = null): array
{
    $period = $period ?: current_period();
    $target = (float) (q_val('SELECT target_amount FROM dealer_targets WHERE dealer_id = ? AND period_key = ?', [$dealerId, $period]) ?? 0);
    $achieved = (float) q_val(
        "SELECT COALESCE(SUM(total),0) FROM invoices WHERE dealer_id = ? AND status <> 'cancelled' AND DATE_FORMAT(invoice_date,'%Y-%m') = ?",
        [$dealerId, $period]
    );
    $pct = $target > 0 ? min(100, round($achieved / $target * 100)) : 0;
    return ['period' => $period, 'target' => $target, 'achieved' => round($achieved, 2), 'pct' => $pct, 'has_target' => $target > 0];
}

// ---- Schemes ---------------------------------------------------------

function scheme_eligible(array $scheme, array $dealer): bool
{
    if (empty($scheme['scope_category'])) {
        return true;
    }
    return category_rank($dealer['category']) >= category_rank($scheme['scope_category']);
}

/** How much a dealer has achieved toward a scheme (units or value) in-window. */
function scheme_achieved(array $scheme, int $dealerId): float
{
    $args = [$dealerId, $scheme['start_date'], $scheme['end_date']];
    $where = "o.dealer_id = ? AND o.status <> 'cancelled' AND DATE(o.created_at) BETWEEN ? AND ?";

    if ($scheme['scheme_type'] === 'units') {
        $sql = "SELECT COALESCE(SUM(oi.qty),0) FROM order_items oi
                  JOIN orders o ON o.id = oi.order_id
                  LEFT JOIN products p ON p.id = oi.product_id
                 WHERE $where";
        if (!empty($scheme['product_id'])) { $sql .= ' AND oi.product_id = ?'; $args[] = (int) $scheme['product_id']; }
        elseif (!empty($scheme['category'])) { $sql .= ' AND p.category = ?'; $args[] = $scheme['category']; }
        return (float) q_val($sql, $args);
    }

    // value scheme
    if (!empty($scheme['category'])) {
        $sql = "SELECT COALESCE(SUM(oi.line_total),0) FROM order_items oi
                  JOIN orders o ON o.id = oi.order_id
                  LEFT JOIN products p ON p.id = oi.product_id
                 WHERE $where AND p.category = ?";
        $args[] = $scheme['category'];
        return (float) q_val($sql, $args);
    }
    return (float) q_val("SELECT COALESCE(SUM(o.total),0) FROM orders o WHERE $where", $args);
}

/** Full progress view of a scheme for a dealer. */
function scheme_progress(array $scheme, int $dealerId): array
{
    $isUnits = $scheme['scheme_type'] === 'units';
    $target = (float) ($isUnits ? $scheme['target_units'] : $scheme['target_value']);
    $achieved = scheme_achieved($scheme, $dealerId);
    $pct = $target > 0 ? min(100, round($achieved / $target * 100)) : 0;
    $awarded = (bool) q_val('SELECT id FROM scheme_awards WHERE scheme_id = ? AND dealer_id = ?', [$scheme['id'], $dealerId]);
    return [
        'is_units' => $isUnits, 'target' => $target, 'achieved' => $achieved,
        'pct' => $pct, 'completed' => $achieved >= $target && $target > 0, 'awarded' => $awarded,
        'remaining' => max(0, $target - $achieved),
    ];
}

/** Active, in-window schemes a dealer is eligible for (with progress). */
function active_schemes_for(array $dealer): array
{
    $rows = q("SELECT * FROM schemes WHERE active = 1 AND CURDATE() BETWEEN start_date AND end_date ORDER BY end_date")->fetchAll();
    $out = [];
    foreach ($rows as $s) {
        if (!scheme_eligible($s, $dealer)) {
            continue;
        }
        $out[] = ['scheme' => $s, 'progress' => scheme_progress($s, (int) $dealer['id'])];
    }
    return $out;
}

/**
 * Evaluate every active scheme for a dealer and award reward credits for any
 * newly-completed ones (exactly once). Called after each order is placed.
 */
function evaluate_schemes(int $dealerId): int
{
    $dealer = q_one('SELECT * FROM dealers WHERE id = ?', [$dealerId]);
    if (!$dealer) {
        return 0;
    }
    $awardedTotal = 0;
    $schemes = q("SELECT * FROM schemes WHERE active = 1 AND CURDATE() BETWEEN start_date AND end_date")->fetchAll();
    foreach ($schemes as $s) {
        if (!scheme_eligible($s, $dealer)) {
            continue;
        }
        $p = scheme_progress($s, $dealerId);
        if (!$p['completed'] || $p['awarded']) {
            continue;
        }
        $awardedTotal += tx(function (PDO $pdo) use ($s, $dealerId) {
            // Guard against a double award (unique key also protects us).
            $exists = $pdo->prepare('SELECT id FROM scheme_awards WHERE scheme_id = ? AND dealer_id = ?');
            $exists->execute([$s['id'], $dealerId]);
            if ($exists->fetch()) {
                return 0;
            }
            $pdo->prepare('INSERT INTO scheme_awards (scheme_id, dealer_id, credits) VALUES (?,?,?)')
                ->execute([$s['id'], $dealerId, (int) $s['reward_credits']]);
            award_bonus_points($pdo, $dealerId, (int) $s['reward_credits'], 'Scheme reward: ' . $s['name'], 'scheme', (int) $s['id']);
            audit_log('scheme.award', 'scheme', (int) $s['id'], null, ['dealer_id' => $dealerId, 'credits' => $s['reward_credits']]);
            return (int) $s['reward_credits'];
        });
    }
    return $awardedTotal;
}
