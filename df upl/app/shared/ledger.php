<?php
/**
 * shared/ledger.php — the append-only statement of account.
 *
 * The ledger is the financial source of truth. Rules:
 *   - APPEND ONLY. Never UPDATE/DELETE a posted entry.
 *   - `type` is 'debit' (dealer owes more) or 'credit' (owes less).
 *   - `amount` is always stored positive; the sign comes from `type`.
 *   - balance_after = running outstanding, computed at insert time.
 *   - dealers.outstanding mirrors the latest balance_after for fast,
 *     lock-safe order gating.
 *
 * post_ledger() MUST run inside a transaction in which the dealer row has
 * already been locked (SELECT ... FOR UPDATE). credit.php does this.
 */

declare(strict_types=1);

function post_ledger(PDO $pdo, int $dealerId, string $type, string $category, float $amount, array $opts = []): int
{
    if (!$pdo->inTransaction()) {
        throw new RuntimeException('post_ledger must run inside a transaction (dealer row must be locked).');
    }
    if (!in_array($type, ['debit', 'credit'], true)) {
        throw new InvalidArgumentException('Ledger type must be debit or credit.');
    }
    if ($amount <= 0) {
        throw new InvalidArgumentException('Ledger amount must be positive.');
    }

    // Previous running balance for this dealer (0 if none).
    $stmt = $pdo->prepare('SELECT balance_after FROM ledger_entries WHERE dealer_id = ? ORDER BY id DESC LIMIT 1');
    $stmt->execute([$dealerId]);
    $prev = (float) ($stmt->fetchColumn() ?: 0.0);

    $balanceAfter = $type === 'debit' ? $prev + $amount : $prev - $amount;
    // Round to paise to avoid float drift.
    $balanceAfter = round($balanceAfter, 2);

    $ins = $pdo->prepare(
        'INSERT INTO ledger_entries
            (dealer_id, entry_date, type, category, amount, ref_type, ref_id, ref_no, narration, balance_after, created_by)
         VALUES (?,?,?,?,?,?,?,?,?,?,?)'
    );
    $ins->execute([
        $dealerId,
        $opts['entry_date'] ?? date('Y-m-d'),
        $type,
        $category,
        round($amount, 2),
        $opts['ref_type'] ?? null,
        $opts['ref_id'] ?? null,
        $opts['ref_no'] ?? null,
        $opts['narration'] ?? null,
        $balanceAfter,
        $opts['created_by'] ?? ($_SESSION['admin_id'] ?? null),
    ]);

    // Keep the dealer's outstanding counter in lock-step with the ledger.
    $pdo->prepare('UPDATE dealers SET outstanding = ? WHERE id = ?')->execute([$balanceAfter, $dealerId]);

    return (int) $pdo->lastInsertId();
}

/** Latest running outstanding for a dealer (from the ledger). */
function ledger_outstanding(int $dealerId): float
{
    $v = q_val('SELECT balance_after FROM ledger_entries WHERE dealer_id = ? ORDER BY id DESC LIMIT 1', [$dealerId]);
    return (float) ($v ?? 0.0);
}

/** Statement rows for a date range (inclusive). */
function ledger_statement(int $dealerId, ?string $from = null, ?string $to = null): array
{
    $sql = 'SELECT * FROM ledger_entries WHERE dealer_id = ?';
    $args = [$dealerId];
    if ($from) {
        $sql .= ' AND entry_date >= ?';
        $args[] = $from;
    }
    if ($to) {
        $sql .= ' AND entry_date <= ?';
        $args[] = $to;
    }
    $sql .= ' ORDER BY id ASC';
    return q($sql, $args)->fetchAll();
}

/**
 * Invoice-wise outstanding ageing. Buckets by days since due date.
 * Returns ['0-30'=>x, '31-60'=>x, '61-90'=>x, '90+'=>x, 'total'=>x].
 */
function ledger_ageing(int $dealerId): array
{
    $rows = q(
        "SELECT due_date, (total - amount_paid) AS bal
           FROM invoices
          WHERE dealer_id = ? AND status <> 'paid' AND (total - amount_paid) > 0",
        [$dealerId]
    )->fetchAll();

    $b = ['0-30' => 0.0, '31-60' => 0.0, '61-90' => 0.0, '90+' => 0.0, 'total' => 0.0];
    $today = new DateTimeImmutable('today');
    foreach ($rows as $r) {
        $bal = (float) $r['bal'];
        $due = new DateTimeImmutable($r['due_date']);
        $days = (int) $today->diff($due)->format('%r%a'); // negative if overdue
        $overdue = $days < 0 ? -$days : 0;
        if ($overdue <= 30)      $b['0-30']  += $bal;
        elseif ($overdue <= 60)  $b['31-60'] += $bal;
        elseif ($overdue <= 90)  $b['61-90'] += $bal;
        else                     $b['90+']   += $bal;
        $b['total'] += $bal;
    }
    foreach ($b as $k => $v) {
        $b[$k] = round($v, 2);
    }
    return $b;
}
