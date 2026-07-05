<?php
/**
 * shared/rewards.php — Reward Store redemption + admin fulfilment.
 *
 * Reward credits are spent here. Redemption is atomic: the dealer row is
 * locked, credits are checked and deducted, inventory decremented, and a
 * redemption record created — all in one transaction so a dealer can't
 * double-spend credits.
 */

declare(strict_types=1);

const CATEGORY_RANK = ['New' => 1, 'Developing' => 2, 'Growth' => 3, 'Preferred' => 4, 'Premium' => 5];

function category_rank(string $cat): int
{
    return CATEGORY_RANK[$cat] ?? 1;
}

/**
 * Redeem a reward for a dealer.
 * @return array{ok:bool, reason?:string, redemption_no?:string}
 */
function redeem_reward(int $dealerId, int $rewardId, array $opts = []): array
{
    return tx(function (PDO $pdo) use ($dealerId, $rewardId, $opts) {
        $ds = $pdo->prepare('SELECT points_balance, category FROM dealers WHERE id = ? FOR UPDATE');
        $ds->execute([$dealerId]);
        $dealer = $ds->fetch();
        if (!$dealer) {
            return ['ok' => false, 'reason' => 'Dealer not found.'];
        }

        $rs = $pdo->prepare('SELECT * FROM rewards WHERE id = ? FOR UPDATE');
        $rs->execute([$rewardId]);
        $reward = $rs->fetch();
        if (!$reward || (int) $reward['active'] !== 1) {
            return ['ok' => false, 'reason' => 'Reward unavailable.'];
        }
        if ((int) $reward['inventory'] === 0) {
            return ['ok' => false, 'reason' => 'Out of stock.'];
        }
        if (!empty($reward['min_category']) && category_rank($dealer['category']) < category_rank($reward['min_category'])) {
            return ['ok' => false, 'reason' => 'This reward is for ' . $reward['min_category'] . '+ dealers.'];
        }
        if ((int) $dealer['points_balance'] < (int) $reward['credit_cost']) {
            return ['ok' => false, 'reason' => 'Not enough reward credits.'];
        }

        // Deduct credits.
        $pdo->prepare("INSERT INTO points_ledger (dealer_id, type, points, ref_type, ref_id, narration) VALUES (?, 'redeem', ?, 'redemption', NULL, ?)")
            ->execute([$dealerId, -(int) $reward['credit_cost'], 'Redeemed: ' . $reward['name']]);
        $pdo->prepare('UPDATE dealers SET points_balance = points_balance - ? WHERE id = ?')->execute([(int) $reward['credit_cost'], $dealerId]);

        // Decrement inventory (unless unlimited = -1).
        if ((int) $reward['inventory'] > 0) {
            $pdo->prepare('UPDATE rewards SET inventory = inventory - 1 WHERE id = ?')->execute([$rewardId]);
        }

        $pdo->prepare('INSERT INTO redemptions (redemption_no, dealer_id, reward_id, reward_name, credit_cost, status, shipping_name, shipping_addr) VALUES (?,?,?,?,?,?,?,?)')
            ->execute(['TMP', $dealerId, $rewardId, $reward['name'], (int) $reward['credit_cost'], 'requested', $opts['shipping_name'] ?? null, $opts['shipping_addr'] ?? null]);
        $rid = (int) $pdo->lastInsertId();
        $rno = 'RDM-' . str_pad((string) $rid, 6, '0', STR_PAD_LEFT);
        $pdo->prepare('UPDATE redemptions SET redemption_no = ? WHERE id = ?')->execute([$rno, $rid]);

        // back-fill ref_id on the points entry
        $pdo->prepare("UPDATE points_ledger SET ref_id = ? WHERE dealer_id = ? AND type='redeem' AND ref_id IS NULL ORDER BY id DESC LIMIT 1")
            ->execute([$rid, $dealerId]);

        audit_log('reward.redeem', 'redemption', $rid, null, ['reward' => $reward['name'], 'credits' => $reward['credit_cost']]);
        return ['ok' => true, 'redemption_no' => $rno, 'redemption_id' => $rid];
    });
}

/**
 * Admin moves a redemption along its workflow.
 * requested -> approved -> processing -> issued ; or -> cancelled (refunds).
 */
function process_redemption(int $redemptionId, string $newStatus, int $adminId, array $opts = []): array
{
    $allowed = ['approved', 'processing', 'issued', 'cancelled'];
    if (!in_array($newStatus, $allowed, true)) {
        return ['ok' => false, 'reason' => 'Invalid status.'];
    }
    return tx(function (PDO $pdo) use ($redemptionId, $newStatus, $adminId, $opts) {
        $r = $pdo->prepare('SELECT * FROM redemptions WHERE id = ? FOR UPDATE');
        $r->execute([$redemptionId]);
        $red = $r->fetch();
        if (!$red) {
            return ['ok' => false, 'reason' => 'Redemption not found.'];
        }
        if (in_array($red['status'], ['issued', 'cancelled'], true)) {
            return ['ok' => false, 'reason' => 'Redemption already finalised.'];
        }

        if ($newStatus === 'cancelled') {
            // Refund credits + restore inventory.
            $pdo->prepare('SELECT id FROM dealers WHERE id = ? FOR UPDATE')->execute([$red['dealer_id']]);
            $pdo->prepare("INSERT INTO points_ledger (dealer_id, type, points, ref_type, ref_id, narration) VALUES (?, 'adjust', ?, 'redemption', ?, 'Refund — redemption cancelled')")
                ->execute([$red['dealer_id'], (int) $red['credit_cost'], $redemptionId]);
            $pdo->prepare('UPDATE dealers SET points_balance = points_balance + ? WHERE id = ?')->execute([(int) $red['credit_cost'], $red['dealer_id']]);
            $pdo->prepare('UPDATE rewards SET inventory = inventory + 1 WHERE id = ? AND inventory >= 0')->execute([$red['reward_id']]);
        }

        $pdo->prepare('UPDATE redemptions SET status = ?, voucher_code = COALESCE(?, voucher_code), tracking_no = COALESCE(?, tracking_no), decided_by = ?, decided_at = NOW() WHERE id = ?')
            ->execute([$newStatus, $opts['voucher_code'] ?? null, $opts['tracking_no'] ?? null, $adminId, $redemptionId]);

        audit_log('reward.process', 'redemption', $redemptionId, $red['status'], $newStatus);
        return ['ok' => true];
    });
}
