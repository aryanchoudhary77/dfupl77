<?php
/**
 * shared/points.php — Reward Credits (loyalty). NOT money. Never call it "credit limit".
 *
 * Per the latest spec, reward credits NEVER EXPIRE. They are earned via:
 *   - product purchases (on invoice creation)
 *   - timely payments (invoice cleared within POINTS_TIMELY_DAYS)
 *   - promotional campaigns / admin bonus credits
 * and redeemed in the Reward Store (see rewards.php).
 */

declare(strict_types=1);

/** Category multiplier on base earning. */
const POINTS_CATEGORY_MULT = [
    'New'        => 1.00,
    'Developing' => 1.00,
    'Growth'     => 1.10,
    'Preferred'  => 1.25,
    'Premium'    => 1.50,
];

function points_category_mult(string $category): float
{
    return POINTS_CATEGORY_MULT[$category] ?? 1.0;
}

/**
 * Award points for a purchase (on invoice). Runs inside the caller's
 * transaction. Credits never expire (expires_on stays NULL).
 * Returns the integer points credited.
 */
function earn_points(PDO $pdo, int $dealerId, float $taxableValue, string $refType, ?int $refId = null, ?string $refNo = null): int
{
    $stmt = $pdo->prepare('SELECT category FROM dealers WHERE id = ?');
    $stmt->execute([$dealerId]);
    $category = (string) ($stmt->fetchColumn() ?: 'New');
    $mult = points_category_mult($category);

    $points = (int) floor($taxableValue * POINTS_PER_RUPEE_BASE * $mult);
    if ($points <= 0) {
        return 0;
    }
    $pdo->prepare(
        'INSERT INTO points_ledger (dealer_id, type, points, ref_type, ref_id, narration, earned_on, expires_on)
         VALUES (?,?,?,?,?,?,?,NULL)'
    )->execute([
        $dealerId, 'earn', $points, $refType, $refId,
        'Earned on ' . ($refNo ?? $refType) . ' (x' . $mult . ' ' . $category . ')', date('Y-m-d'),
    ]);
    $pdo->prepare('UPDATE dealers SET points_balance = points_balance + ? WHERE id = ?')->execute([$points, $dealerId]);
    return $points;
}

/**
 * Generic bonus-credit grant (admin bonus, promotional campaign, opening
 * credits). type is recorded as 'bonus'. Runs inside the caller's transaction.
 */
function award_bonus_points(PDO $pdo, int $dealerId, int $points, string $narration, string $refType = 'manual', ?int $refId = null): int
{
    if ($points <= 0) {
        return 0;
    }
    $pdo->prepare(
        'INSERT INTO points_ledger (dealer_id, type, points, ref_type, ref_id, narration, earned_on, expires_on)
         VALUES (?, ?, ?, ?, ?, ?, ?, NULL)'
    )->execute([$dealerId, 'bonus', $points, $refType, $refId, $narration, date('Y-m-d')]);
    $pdo->prepare('UPDATE dealers SET points_balance = points_balance + ? WHERE id = ?')->execute([$points, $dealerId]);
    return $points;
}

/**
 * Timely-payment bonus: when an invoice is cleared within POINTS_TIMELY_DAYS
 * of its invoice date, award extra credits. Runs inside the caller's tx.
 */
function award_timely_payment_bonus(PDO $pdo, int $dealerId, int $invoiceId, float $taxableValue, string $invoiceDate): int
{
    $days = (int) floor((time() - strtotime($invoiceDate)) / 86400);
    if ($days > POINTS_TIMELY_DAYS) {
        return 0;
    }
    $cat = (string) ($pdo->query('SELECT category FROM dealers WHERE id = ' . (int) $dealerId)->fetchColumn() ?: 'New');
    $bonus = (int) floor($taxableValue * POINTS_TIMELY_BONUS_PER_RUPEE * points_category_mult($cat));
    if ($bonus <= 0) {
        return 0;
    }
    return award_bonus_points($pdo, $dealerId, $bonus, 'Timely-payment bonus (paid in ' . $days . ' days)', 'invoice', $invoiceId);
}

/**
 * No-op retained for cron compatibility — reward credits never expire.
 * Returns 0 always.
 */
function expire_points(): int
{
    return 0;
}

/** Credits never expire, so nothing is ever "expiring soon". */
function points_expiring_soon(int $dealerId, int $days = 30): int
{
    return 0;
}
