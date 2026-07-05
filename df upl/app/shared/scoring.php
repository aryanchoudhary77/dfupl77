<?php
/**
 * shared/scoring.php — Relationship Score, Category, Risk, and the
 * Credit-Limit RECOMMENDATION engine.
 *
 * Key principles from the onboarding design doc:
 *   - Score (0-100) is HISTORICAL and recency-weighted (decay).
 *   - Risk (green/yellow/red) is CURRENT and rule-based + explainable.
 *   - The credit-limit value is a RECOMMENDATION only; admin applies it.
 *   - The recommendation guards the four failure modes: zero history,
 *     seasonality, no cap, and ignoring current debt.
 *   - Score & Risk are admin-only; the dealer only ever sees Category.
 */

declare(strict_types=1);

const SCORE_WEIGHTS = ['A' => 30, 'B' => 30, 'C' => 20, 'D' => 10, 'E' => 10];

/** Map a 0-100 score to the single unified category ladder. */
function score_to_category(int $score): string
{
    if ($score >= 90) return 'Premium';
    if ($score >= 80) return 'Preferred';
    if ($score >= 60) return 'Growth';
    if ($score >= 40) return 'Developing';
    return 'New';
}

/** Absolute credit ceiling per category (₹). */
function category_credit_ceiling(string $category): float
{
    return [
        'New'        => 100000.0,
        'Developing' => 300000.0,
        'Growth'     => 700000.0,
        'Preferred'  => 1500000.0,
        'Premium'    => CREDIT_ABSOLUTE_CAP,
    ][$category] ?? 100000.0;
}

/** Gather the raw history signals the score and recommendation need. */
function dealer_history_stats(int $dealerId): array
{
    $lifetime = (float) q_val('SELECT COALESCE(SUM(total),0) FROM invoices WHERE dealer_id = ?', [$dealerId]);

    // Monthly totals for the last 12 months.
    $months = q(
        "SELECT DATE_FORMAT(invoice_date,'%Y-%m') ym, SUM(total) t
           FROM invoices
          WHERE dealer_id = ? AND invoice_date >= (CURDATE() - INTERVAL 12 MONTH)
          GROUP BY ym",
        [$dealerId]
    )->fetchAll();
    $total12 = 0.0;
    $peak = 0.0;
    foreach ($months as $m) {
        $total12 += (float) $m['t'];
        $peak = max($peak, (float) $m['t']);
    }
    $activeMonths12 = count($months);

    $orderCount12 = (int) q_val(
        'SELECT COUNT(*) FROM orders WHERE dealer_id = ? AND created_at >= (CURDATE() - INTERVAL 12 MONTH)',
        [$dealerId]
    );

    $firstInv = q_val('SELECT MIN(invoice_date) FROM invoices WHERE dealer_id = ?', [$dealerId]);
    $monthsSinceFirst = $firstInv ? max(0, (int) floor((time() - strtotime($firstInv)) / (30 * 86400))) : 0;

    // Payment discipline: days late on paid invoices.
    $paidRows = q(
        "SELECT i.due_date, MAX(p.paid_at) last_paid
           FROM invoices i
           JOIN payment_allocations pa ON pa.invoice_id = i.id
           JOIN payments p ON p.id = pa.payment_id
          WHERE i.dealer_id = ? AND i.status = 'paid'
          GROUP BY i.id, i.due_date",
        [$dealerId]
    )->fetchAll();
    $paidCount = count($paidRows);
    $lateCount = 0;
    $sumDaysLate = 0;
    $maxDpd = 0;
    foreach ($paidRows as $r) {
        if (!$r['last_paid']) continue;
        $late = (int) floor((strtotime($r['last_paid']) - strtotime($r['due_date'])) / 86400);
        if ($late > 0) {
            $lateCount++;
            $sumDaysLate += $late;
            $maxDpd = max($maxDpd, $late);
        }
    }
    $avgDaysLate = $lateCount > 0 ? $sumDaysLate / $lateCount : 0.0;

    $openOverdue = (float) q_val(
        "SELECT COALESCE(SUM(total - amount_paid),0) FROM invoices
          WHERE dealer_id = ? AND status <> 'paid' AND due_date < CURDATE()",
        [$dealerId]
    );
    // Current max days-past-due on open invoices.
    $openMaxDpd = (int) q_val(
        "SELECT COALESCE(MAX(DATEDIFF(CURDATE(), due_date)),0) FROM invoices
          WHERE dealer_id = ? AND status <> 'paid' AND due_date < CURDATE()",
        [$dealerId]
    );

    $lastOrder = q_val('SELECT MAX(created_at) FROM orders WHERE dealer_id = ?', [$dealerId]);
    $daysSinceOrder = $lastOrder ? (int) floor((time() - strtotime($lastOrder)) / 86400) : 99999;

    return compact(
        'lifetime', 'total12', 'peak', 'activeMonths12', 'orderCount12',
        'monthsSinceFirst', 'paidCount', 'lateCount', 'avgDaysLate', 'maxDpd',
        'openOverdue', 'openMaxDpd', 'daysSinceOrder'
    );
}

/**
 * Compute the relationship score with an explainable A..E breakdown.
 * @return array{score:int, category:string, confidence:string, components:array}
 */
function compute_relationship_score(int $dealerId): array
{
    $s = dealer_history_stats($dealerId);

    // A. Total Historical Business (30) — banded on trailing-12m business.
    if ($s['total12'] >= 1000000)      $A = 30;
    elseif ($s['total12'] >= 100000)   $A = 18 + (int) round(12 * min(1, ($s['total12'] - 100000) / 900000));
    elseif ($s['total12'] > 0)         $A = (int) round(18 * ($s['total12'] / 100000));
    else                               $A = 0;

    // B. Payment Discipline (30) — start full, penalise late % and current DPD.
    $B = 30;
    if ($s['paidCount'] > 0) {
        $latePct = $s['lateCount'] / $s['paidCount'];
        $B -= (int) round(15 * $latePct);            // up to -15 for chronic lateness
        if ($s['avgDaysLate'] > 30)      $B -= 8;
        elseif ($s['avgDaysLate'] > 15)  $B -= 4;
    } else {
        $B = 18; // no payment track record yet -> neutral-ish
    }
    if ($s['openMaxDpd'] > 30)      $B -= 10;
    elseif ($s['openMaxDpd'] > 15)  $B -= 6;
    elseif ($s['openMaxDpd'] > 0)   $B -= 3;
    $B = max(0, min(30, $B));

    // C. Purchase Frequency (20) — active months in the last year.
    if ($s['activeMonths12'] >= 9)      $C = 20;
    elseif ($s['activeMonths12'] >= 4)  $C = 13;
    elseif ($s['activeMonths12'] >= 1)  $C = 7;
    else                                $C = 0;

    // D. Relationship Duration (10).
    if ($s['monthsSinceFirst'] >= 60)      $D = 10;
    elseif ($s['monthsSinceFirst'] >= 36)  $D = 8;
    elseif ($s['monthsSinceFirst'] >= 12)  $D = 6;
    elseif ($s['monthsSinceFirst'] >= 1)   $D = 3;
    else                                   $D = 0;

    // E. Engagement (10) — recency of ordering as a proxy.
    if ($s['daysSinceOrder'] <= 30)       $E = 10;
    elseif ($s['daysSinceOrder'] <= 60)   $E = 7;
    elseif ($s['daysSinceOrder'] <= 90)   $E = 4;
    else                                  $E = 1;

    $score = max(0, min(100, $A + $B + $C + $D + $E));
    $category = score_to_category($score);

    // Data confidence — thin history must not be over-trusted.
    if ($s['activeMonths12'] >= 6 || $s['paidCount'] >= 6)      $confidence = 'high';
    elseif ($s['activeMonths12'] >= 3 || $s['paidCount'] >= 3)  $confidence = 'medium';
    else                                                        $confidence = 'low';

    return [
        'score' => $score,
        'category' => $category,
        'confidence' => $confidence,
        'components' => ['A' => $A, 'B' => $B, 'C' => $C, 'D' => $D, 'E' => $E, 'stats' => $s],
    ];
}

/**
 * Current risk flag (rule-based + explainable). Distinct from score.
 * @return array{level:string, reason:string}
 */
function compute_risk(int $dealerId): array
{
    $d = q_one('SELECT credit_limit, outstanding, open_order_value, overdue_amount FROM dealers WHERE id = ?', [$dealerId]);
    $s = dealer_history_stats($dealerId);
    $limit = max(1.0, (float) $d['credit_limit']);
    $util = ((float) $d['outstanding'] + (float) $d['open_order_value']) / $limit;

    if ($s['openMaxDpd'] > 15 || $util > 0.90 || $s['daysSinceOrder'] > 90) {
        $why = $s['openMaxDpd'] > 15 ? 'overdue ' . $s['openMaxDpd'] . ' days'
            : ($util > 0.90 ? 'credit utilisation ' . round($util * 100) . '%'
            : 'no order in ' . $s['daysSinceOrder'] . ' days');
        return ['level' => 'red', 'reason' => $why];
    }
    if (($s['openMaxDpd'] >= 1) || $util >= 0.70 || $s['daysSinceOrder'] > 60) {
        $why = $s['openMaxDpd'] >= 1 ? 'overdue ' . $s['openMaxDpd'] . ' days'
            : ($util >= 0.70 ? 'credit utilisation ' . round($util * 100) . '%'
            : 'no order in ' . $s['daysSinceOrder'] . ' days');
        return ['level' => 'yellow', 'reason' => $why];
    }
    return ['level' => 'green', 'reason' => 'No overdue; utilisation ' . round($util * 100) . '%'];
}

/**
 * Credit-limit RECOMMENDATION (never auto-applied). Guards all four
 * failure modes from the design doc.
 * @return array{recommended:float, multiplier:float, basis:string,
 *               avg_month:float, peak_month:float, confidence:string}
 */
function recommend_credit_limit(int $dealerId): array
{
    $d = q_one('SELECT baseline_limit, credit_limit, overdue_amount FROM dealers WHERE id = ?', [$dealerId]);
    $sc = compute_relationship_score($dealerId);
    $s = $sc['components']['stats'];

    $avgMonth = $s['total12'] / 12.0;                 // smooths seasonal gaps
    $peakMonth = (float) $s['peak'];

    // Multiplier framed as "cycles of cover".
    $multiplier = $sc['score'] >= 80 ? 3.0 : ($sc['score'] >= 50 ? 2.0 : 1.0);

    // (1) Zero / thin history -> fall back to the admin baseline.
    if ($avgMonth <= 0 || $sc['confidence'] === 'low') {
        $recommended = (float) $d['baseline_limit'];
        $basis = 'Thin/zero history — using admin baseline (confidence: ' . $sc['confidence'] . ').';
    } else {
        $raw = $avgMonth * $multiplier;
        // (2) Seasonality — ensure at least one peak month is covered.
        $raw = max($raw, $peakMonth);
        $recommended = $raw;
        $basis = 'avg ₹' . number_format($avgMonth, 0) . '/mo × ' . $multiplier
            . ' cycles, floored at peak month ₹' . number_format($peakMonth, 0) . '.';
    }

    // (3) Caps — per-category ceiling and absolute ceiling.
    $ceiling = min(category_credit_ceiling($sc['category']), CREDIT_ABSOLUTE_CAP);
    if ($recommended > $ceiling) {
        $recommended = $ceiling;
        $basis .= ' Capped at ' . $sc['category'] . ' ceiling.';
    }

    // (4) Current debt — do not recommend an INCREASE for a dealer in arrears.
    if ((float) $d['overdue_amount'] > 0 && $recommended > (float) $d['credit_limit']) {
        $recommended = (float) $d['credit_limit'];
        $basis .= ' Held at current limit (dealer has overdue dues).';
    }

    return [
        'recommended' => round($recommended, 2),
        'multiplier' => $multiplier,
        'basis' => $basis,
        'avg_month' => round($avgMonth, 2),
        'peak_month' => round($peakMonth, 2),
        'confidence' => $sc['confidence'],
    ];
}

/**
 * Recompute score + category + risk and PERSIST (with score_history audit).
 * Category change does not silently change pricing; admin can review.
 */
function apply_relationship_score(int $dealerId): array
{
    $sc = compute_relationship_score($dealerId);
    $risk = compute_risk($dealerId);

    $old = q_one('SELECT relationship_score, category, risk_level FROM dealers WHERE id = ?', [$dealerId]);

    q(
        'UPDATE dealers SET relationship_score = ?, category = ?, risk_level = ?, data_confidence = ? WHERE id = ?',
        [$sc['score'], $sc['category'], $risk['level'], $sc['confidence'], $dealerId]
    );

    if (!$old || (int) $old['relationship_score'] !== $sc['score'] || $old['category'] !== $sc['category']) {
        q(
            'INSERT INTO score_history (dealer_id, old_score, new_score, old_category, new_category, components_json, reason)
             VALUES (?,?,?,?,?,?,?)',
            [
                $dealerId,
                $old ? $old['relationship_score'] : null,
                $sc['score'],
                $old ? $old['category'] : null,
                $sc['category'],
                json_encode($sc['components']['stats']),
                'Scheduled/triggered recompute',
            ]
        );
    }
    return ['score' => $sc, 'risk' => $risk];
}
