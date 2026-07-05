<?php
/**
 * shared/credit.php — credit gating, atomic order placement, invoicing, payments.
 *
 * The single most important invariant in the system:
 *     Available Credit = credit_limit - outstanding - open_order_value
 *
 * place_order() runs the check-and-hold inside ONE transaction with the
 * dealer row locked (SELECT ... FOR UPDATE) so two concurrent orders can
 * never both pass and blow the limit.
 *
 * Money flow:
 *   place_order   : auto-invoices at placement (ledger debit, outstanding up)
 *   record_payment: reduces outstanding (ledger credit)
 *   cancel_order  : reverses the invoice (credit note) + reverses points
 */

declare(strict_types=1);

// Company's home state — drives CGST+SGST (intra) vs IGST (inter-state).
if (!defined('COMPANY_STATE')) {
    define('COMPANY_STATE', 'Maharashtra');
}

/**
 * Effective credit limit = an active temporary limit (if set and unexpired),
 * otherwise the standing credit limit.
 */
function effective_credit_limit(array $dealer): float
{
    if (!empty($dealer['temp_limit']) && !empty($dealer['temp_limit_expires'])
        && strtotime($dealer['temp_limit_expires']) >= strtotime('today')) {
        return (float) $dealer['temp_limit'];
    }
    return (float) $dealer['credit_limit'];
}

/** Available credit for UI (non-locking read). */
function available_credit(int $dealerId): float
{
    $d = q_one('SELECT credit_limit, temp_limit, temp_limit_expires, outstanding, open_order_value FROM dealers WHERE id = ?', [$dealerId]);
    if (!$d) {
        return 0.0;
    }
    return round(effective_credit_limit($d) - (float) $d['outstanding'] - (float) $d['open_order_value'], 2);
}

/** Resolve a dealer's net price for a product (overlay, else base price). */
function resolve_net_price(PDO $pdo, int $productId, string $pricingGroup): ?array
{
    $stmt = $pdo->prepare(
        'SELECT p.id, p.sku, p.name, p.active, p.moq, p.pack_size, p.gst_rate, p.base_price,
                COALESCE(dp.net_price, p.base_price) AS net_price
           FROM products p
           LEFT JOIN dealer_pricing dp ON dp.product_id = p.id AND dp.pricing_group = ?
          WHERE p.id = ?'
    );
    $stmt->execute([$pricingGroup, $productId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Lightweight pre-check for UI hints (NOT authoritative — place_order is).
 * @return array{ok:bool, reason:?string, available:float}
 */
function can_place_order(int $dealerId, float $value): array
{
    $d = q_one('SELECT status, overdue_flag, credit_frozen, credit_limit, temp_limit, temp_limit_expires, outstanding, open_order_value FROM dealers WHERE id = ?', [$dealerId]);
    if (!$d) {
        return ['ok' => false, 'reason' => 'Dealer not found.', 'available' => 0.0];
    }
    if ($d['status'] !== 'active') {
        return ['ok' => false, 'reason' => 'Account is not active (' . $d['status'] . ').', 'available' => 0.0];
    }
    $available = round(effective_credit_limit($d) - (float) $d['outstanding'] - (float) $d['open_order_value'], 2);
    if ((int) $d['credit_frozen'] === 1) {
        return ['ok' => false, 'reason' => 'Credit is frozen on this account. Contact your finance manager.', 'available' => $available];
    }
    if ((int) $d['overdue_flag'] === 1) {
        return ['ok' => false, 'reason' => 'A payment is overdue. Clear dues to place new orders.', 'available' => $available];
    }
    if ($value > $available) {
        return ['ok' => false, 'reason' => 'Order exceeds available credit (' . money($available) . ').', 'available' => $available];
    }
    return ['ok' => true, 'reason' => null, 'available' => $available];
}

/**
 * Atomic order placement (auto-invoices on success).
 *
 * @param array $items  [['product_id'=>int, 'qty'=>int], ...]
 */
function place_order(int $dealerId, ?int $placedByUserId, array $items, array $opts = []): array
{
    if (!$items) {
        return ['ok' => false, 'reason' => 'Cart is empty.'];
    }

    $result = tx(function (PDO $pdo) use ($dealerId, $placedByUserId, $items, $opts) {
        // 1) Lock the dealer row for the duration of the transaction.
        $stmt = $pdo->prepare('SELECT * FROM dealers WHERE id = ? FOR UPDATE');
        $stmt->execute([$dealerId]);
        $d = $stmt->fetch();
        if (!$d) {
            return ['ok' => false, 'reason' => 'Dealer not found.'];
        }
        if ($d['status'] !== 'active') {
            return ['ok' => false, 'reason' => 'Account is not active (' . $d['status'] . ').'];
        }
        if ((int) $d['credit_frozen'] === 1) {
            return ['ok' => false, 'reason' => 'Credit is frozen on this account.'];
        }
        if ((int) $d['overdue_flag'] === 1) {
            return ['ok' => false, 'reason' => 'A payment is overdue. Clear dues to place new orders.'];
        }

        // 2) Price + validate every line server-side (never trust client prices).
        $subtotal = 0.0;
        $gst = 0.0;
        $lines = [];
        foreach ($items as $it) {
            $pid = (int) ($it['product_id'] ?? 0);
            $qty = (int) ($it['qty'] ?? 0);
            if ($pid <= 0 || $qty <= 0) {
                return ['ok' => false, 'reason' => 'Invalid line item.'];
            }
            $p = resolve_net_price($pdo, $pid, $d['pricing_group']);
            if (!$p || (int) $p['active'] !== 1) {
                return ['ok' => false, 'reason' => 'Product unavailable (#' . $pid . ').'];
            }
            $moq = max(1, (int) $p['moq']);
            if ($qty < $moq) {
                return ['ok' => false, 'reason' => $p['name'] . ': minimum order quantity is ' . $moq . '.'];
            }
            $pack = (int) ($p['pack_size'] ?? 0);
            if ($pack > 0 && $qty % $pack !== 0) {
                return ['ok' => false, 'reason' => $p['name'] . ': order in multiples of ' . $pack . '.'];
            }
            $unit = (float) $p['net_price'];
            $lineTotal = round($unit * $qty, 2);
            $lineGst = round($lineTotal * (float) $p['gst_rate'] / 100, 2);
            $subtotal += $lineTotal;
            $gst += $lineGst;
            $lines[] = [
                'product_id' => $pid, 'sku' => $p['sku'], 'name' => $p['name'],
                'qty' => $qty, 'unit_price' => $unit, 'gst_rate' => (float) $p['gst_rate'],
                'line_total' => $lineTotal,
            ];
        }
        $subtotal = round($subtotal, 2);
        $gst = round($gst, 2);
        $total = round($subtotal + $gst, 2);

        // 3) The credit gate (honours an active temporary limit).
        $available = round(effective_credit_limit($d) - (float) $d['outstanding'] - (float) $d['open_order_value'], 2);
        if ($total > $available) {
            return [
                'ok' => false,
                'reason' => 'Order ' . money($total) . ' exceeds available credit ' . money($available) . '.',
            ];
        }

        // 4) Persist the order (status 'pending').
        $tmpNo = 'TMP-' . bin2hex(random_bytes(6));
        $pdo->prepare(
            'INSERT INTO orders (order_no, dealer_id, placed_by, placed_by_admin, status, subtotal, gst_amount, total, notes)
             VALUES (?,?,?,?,?,?,?,?,?)'
        )->execute([
            $tmpNo, $dealerId, $placedByUserId, $opts['placed_by_admin'] ?? null,
            'pending', $subtotal, $gst, $total, $opts['notes'] ?? null,
        ]);
        $orderId = (int) $pdo->lastInsertId();
        $orderNo = 'ORD-' . str_pad((string) $orderId, 6, '0', STR_PAD_LEFT);
        $pdo->prepare('UPDATE orders SET order_no = ? WHERE id = ?')->execute([$orderNo, $orderId]);

        $oi = $pdo->prepare(
            'INSERT INTO order_items (order_id, product_id, sku, name, qty, unit_price, gst_rate, line_total)
             VALUES (?,?,?,?,?,?,?,?)'
        );
        foreach ($lines as $l) {
            $oi->execute([$orderId, $l['product_id'], $l['sku'], $l['name'], $l['qty'], $l['unit_price'], $l['gst_rate'], $l['line_total']]);
        }

        // 5) Auto-generate the GST invoice immediately.
        $inv = _create_invoice_for_order($pdo, $orderId, $opts['created_by'] ?? null);

        audit_log('order.create', 'order', $orderId, null, ['order_no' => $orderNo, 'total' => $total, 'invoice_no' => $inv['invoice_no']]);

        return [
            'ok' => true, 'order_id' => $orderId, 'order_no' => $orderNo,
            'invoice_id' => $inv['invoice_id'], 'invoice_no' => $inv['invoice_no'],
            'subtotal' => $subtotal, 'gst' => $gst, 'total' => $total,
            'available_after' => round($available - $total, 2),
        ];
    });

    // After a successful order, evaluate trade schemes (award credits once).
    if (!empty($result['ok']) && function_exists('evaluate_schemes')) {
        try {
            evaluate_schemes($dealerId);
        } catch (Throwable $e) {
            error_log('scheme evaluation failed: ' . $e->getMessage());
        }
    }
    return $result;
}

/** Split a total GST figure into CGST/SGST (intra) or IGST (inter-state). */
function split_gst(float $gstAmount, string $dealerState): array
{
    if (trim($dealerState) === COMPANY_STATE) {
        $half = round($gstAmount / 2, 2);
        return ['cgst' => $half, 'sgst' => round($gstAmount - $half, 2), 'igst' => 0.0];
    }
    return ['cgst' => 0.0, 'sgst' => 0.0, 'igst' => round($gstAmount, 2)];
}

/**
 * Internal: create the GST invoice for an order, post the ledger debit and
 * award reward points. Runs inside the caller's transaction.
 */
function _create_invoice_for_order(PDO $pdo, int $orderId, ?int $createdBy = null): array
{
    $o = $pdo->prepare('SELECT * FROM orders WHERE id = ?');
    $o->execute([$orderId]);
    $order = $o->fetch();

    $dstmt = $pdo->prepare('SELECT * FROM dealers WHERE id = ?');
    $dstmt->execute([$order['dealer_id']]);
    $dealer = $dstmt->fetch();

    $taxable = (float) $order['subtotal'];
    $gst = (float) $order['gst_amount'];
    $total = (float) $order['total'];
    $parts = split_gst($gst, $dealer['state']);

    $invDate = date('Y-m-d');
    $dueDate = date('Y-m-d', strtotime('+' . (int) $dealer['grace_days'] . ' days'));
    $tplId = (int) (q_val("SELECT id FROM invoice_templates WHERE is_default = 1 AND active = 1 LIMIT 1") ?? 0) ?: null;

    $pdo->prepare(
        'INSERT INTO invoices
            (invoice_no, order_id, dealer_id, invoice_date, due_date, taxable_value,
             cgst, sgst, igst, total, status, gstin, place_of_supply, source, template_id)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
    )->execute([
        'TMPINV-' . bin2hex(random_bytes(5)), $orderId, $order['dealer_id'], $invDate, $dueDate,
        $taxable, $parts['cgst'], $parts['sgst'], $parts['igst'], $total,
        'open', $dealer['gstin'], $dealer['state'], 'live', $tplId,
    ]);
    $invoiceId = (int) $pdo->lastInsertId();
    $invoiceNo = 'INV-' . date('Y') . '-' . str_pad((string) $invoiceId, 6, '0', STR_PAD_LEFT);
    $pdo->prepare('UPDATE invoices SET invoice_no = ? WHERE id = ?')->execute([$invoiceNo, $invoiceId]);

    post_ledger($pdo, (int) $order['dealer_id'], 'debit', 'invoice', $total, [
        'ref_type' => 'invoice', 'ref_id' => $invoiceId, 'ref_no' => $invoiceNo,
        'narration' => 'Invoice ' . $invoiceNo . ' for order ' . $order['order_no'],
        'created_by' => $createdBy,
    ]);

    $pdo->prepare('UPDATE orders SET invoiced = 1 WHERE id = ?')->execute([$orderId]);

    // Reward points on the taxable value (loyalty, not money). Never expire.
    earn_points($pdo, (int) $order['dealer_id'], $taxable, 'invoice', $invoiceId, $invoiceNo);

    audit_log('invoice.create', 'invoice', $invoiceId, null, ['invoice_no' => $invoiceNo, 'total' => $total]);
    return ['invoice_id' => $invoiceId, 'invoice_no' => $invoiceNo];
}

/** Move an order along the workflow: pending -> approved -> processing. */
function set_order_status(int $orderId, string $newStatus, int $adminId): array
{
    $allowed = ['approved', 'processing', 'completed'];
    if (!in_array($newStatus, $allowed, true)) {
        return ['ok' => false, 'reason' => 'Invalid status.'];
    }
    $order = q_one('SELECT status FROM orders WHERE id = ?', [$orderId]);
    if (!$order || $order['status'] === 'cancelled') {
        return ['ok' => false, 'reason' => 'Order not found or cancelled.'];
    }
    q('UPDATE orders SET status = ?, approved_by = COALESCE(approved_by, ?), approved_at = COALESCE(approved_at, NOW()) WHERE id = ?',
        [$newStatus, $adminId, $orderId]);
    audit_log('order.status', 'order', $orderId, $order['status'], $newStatus);
    return ['ok' => true];
}

/** Backwards-compatible alias for the approve action. */
function approve_order(int $orderId, int $adminId): array
{
    return set_order_status($orderId, 'approved', $adminId);
}

/**
 * Cancel an order: void its invoice, post a reversing credit note, reverse the
 * reward points earned on it, recompute overdue. The ledger stays append-only.
 */
function cancel_order(int $orderId, int $adminId, string $reason = ''): array
{
    return tx(function (PDO $pdo) use ($orderId, $adminId, $reason) {
        $o = $pdo->prepare('SELECT * FROM orders WHERE id = ? FOR UPDATE');
        $o->execute([$orderId]);
        $order = $o->fetch();
        if (!$order) {
            return ['ok' => false, 'reason' => 'Order not found.'];
        }
        if ($order['status'] === 'cancelled') {
            return ['ok' => false, 'reason' => 'Order already cancelled.'];
        }
        $dealerId = (int) $order['dealer_id'];
        $pdo->prepare('SELECT id FROM dealers WHERE id = ? FOR UPDATE')->execute([$dealerId]);

        $inv = $pdo->prepare("SELECT * FROM invoices WHERE order_id = ? AND status <> 'cancelled'");
        $inv->execute([$orderId]);
        $invoice = $inv->fetch();
        if ($invoice) {
            $reverse = (float) $invoice['total'] - (float) $invoice['amount_paid'];
            if ($reverse > 0) {
                post_ledger($pdo, $dealerId, 'credit', 'credit_note', $reverse, [
                    'ref_type' => 'invoice', 'ref_id' => $invoice['id'], 'ref_no' => $invoice['invoice_no'],
                    'narration' => 'Credit note — order ' . $order['order_no'] . ' cancelled',
                    'created_by' => $adminId,
                ]);
            }
            $pdo->prepare("UPDATE invoices SET status='cancelled' WHERE id=?")->execute([$invoice['id']]);
            $earned = (int) ($pdo->query('SELECT COALESCE(SUM(points),0) FROM points_ledger WHERE ref_type=\'invoice\' AND ref_id=' . (int) $invoice['id'] . ' AND points > 0')->fetchColumn());
            if ($earned > 0) {
                $bal = (int) $pdo->query('SELECT points_balance FROM dealers WHERE id=' . $dealerId)->fetchColumn();
                $deduct = min($bal, $earned);
                $pdo->prepare("INSERT INTO points_ledger (dealer_id,type,points,ref_type,ref_id,narration) VALUES (?, 'adjust', ?, 'invoice', ?, 'Reversed on order cancellation')")
                    ->execute([$dealerId, -$deduct, $invoice['id']]);
                $pdo->prepare('UPDATE dealers SET points_balance = points_balance - ? WHERE id = ?')->execute([$deduct, $dealerId]);
            }
        }
        $pdo->prepare("UPDATE orders SET status='cancelled' WHERE id=?")->execute([$orderId]);
        recompute_overdue($pdo, $dealerId);
        audit_log('order.cancel', 'order', $orderId, $order['status'], 'cancelled', $reason);
        return ['ok' => true];
    });
}

/** Recompute overdue flag/amount from open invoices past their grace window. */
function recompute_overdue(PDO $pdo, int $dealerId): void
{
    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(total - amount_paid),0) AS overdue
           FROM invoices
          WHERE dealer_id = ? AND status <> 'paid' AND status <> 'cancelled' AND due_date < CURDATE()"
    );
    $stmt->execute([$dealerId]);
    $overdue = (float) $stmt->fetchColumn();
    $pdo->prepare('UPDATE dealers SET overdue_flag = ?, overdue_amount = ? WHERE id = ?')
        ->execute([$overdue > 0 ? 1 : 0, round($overdue, 2), $dealerId]);
}

/** Allocate an amount across open invoices (explicit map, else oldest-due first). */
function _allocate_to_invoices(PDO $pdo, int $dealerId, int $paymentId, float $amount, array $allocations = []): float
{
    $remaining = round($amount, 2);
    if (!$allocations) {
        $open = $pdo->prepare(
            "SELECT id, (total - amount_paid) AS bal FROM invoices
              WHERE dealer_id = ? AND status <> 'paid' AND status <> 'cancelled' AND (total - amount_paid) > 0
              ORDER BY due_date ASC, id ASC"
        );
        $open->execute([$dealerId]);
        foreach ($open->fetchAll() as $inv) {
            if ($remaining <= 0) break;
            $allocations[(int) $inv['id']] = min($remaining, (float) $inv['bal']);
            $remaining = round($remaining - $allocations[(int) $inv['id']], 2);
        }
    }
    foreach ($allocations as $invoiceId => $allocAmt) {
        $allocAmt = round((float) $allocAmt, 2);
        if ($allocAmt <= 0) continue;
        $invoiceId = (int) $invoiceId;

        $r = $pdo->prepare('SELECT amount_paid, total, status, invoice_date, taxable_value FROM invoices WHERE id = ?');
        $r->execute([$invoiceId]);
        $invoice = $r->fetch();
        if (!$invoice) continue;

        $wasPaid = $invoice['status'] === 'paid';
        $newPaid = round((float) $invoice['amount_paid'] + $allocAmt, 2);
        $newStatus = $newPaid >= (float) $invoice['total'] ? 'paid' : ($newPaid > 0 ? 'partial' : $invoice['status']);

        $pdo->prepare('INSERT INTO payment_allocations (payment_id, invoice_id, amount) VALUES (?,?,?)')
            ->execute([$paymentId, $invoiceId, $allocAmt]);
        $pdo->prepare('UPDATE invoices SET amount_paid = ?, status = ? WHERE id = ?')
            ->execute([$newPaid, $newStatus, $invoiceId]);

        if (!$wasPaid && $newStatus === 'paid') {
            award_timely_payment_bonus($pdo, $dealerId, $invoiceId, (float) $invoice['taxable_value'], $invoice['invoice_date']);
        }
    }
    return max(0.0, $remaining);
}

/**
 * Dealer-submitted (or gateway) payment that is NOT yet trusted.
 * Inserts a 'pending' row only — it does NOT touch the ledger until verified.
 */
function create_pending_payment(int $dealerId, float $amount, array $opts = []): array
{
    if ($amount <= 0) {
        return ['ok' => false, 'reason' => 'Amount must be positive.'];
    }
    $pid = tx(function (PDO $pdo) use ($dealerId, $amount, $opts) {
        $pdo->prepare(
            'INSERT INTO payments (dealer_id, amount, mode, reference_no, utr, screenshot_path, status, is_online, recorded_by)
             VALUES (?,?,?,?,?,?,?,?,?)'
        )->execute([
            $dealerId, round($amount, 2), $opts['mode'] ?? 'neft', $opts['reference_no'] ?? ($opts['utr'] ?? null),
            $opts['utr'] ?? null, $opts['screenshot_path'] ?? null,
            'pending', !empty($opts['is_online']) ? 1 : 0, $opts['recorded_by'] ?? null,
        ]);
        $id = (int) $pdo->lastInsertId();
        audit_log('payment.submit', 'payment', $id, null, ['dealer_id' => $dealerId, 'amount' => $amount]);
        return $id;
    });
    return ['ok' => true, 'payment_id' => $pid];
}

/**
 * Finance verifies a pending payment: posts the ledger credit, allocates to
 * invoices, recomputes overdue. This is the ONLY place a payment hits the ledger.
 */
function verify_payment(int $paymentId, int $adminId, array $allocations = []): array
{
    return tx(function (PDO $pdo) use ($paymentId, $adminId, $allocations) {
        $p = $pdo->prepare('SELECT * FROM payments WHERE id = ? FOR UPDATE');
        $p->execute([$paymentId]);
        $pay = $p->fetch();
        if (!$pay || $pay['status'] !== 'pending') {
            return ['ok' => false, 'reason' => 'Payment not pending.'];
        }
        $dealerId = (int) $pay['dealer_id'];
        $amount = (float) $pay['amount'];

        $pdo->prepare('SELECT id FROM dealers WHERE id = ? FOR UPDATE')->execute([$dealerId]);

        post_ledger($pdo, $dealerId, 'credit', 'payment', $amount, [
            'ref_type' => 'payment', 'ref_id' => $paymentId,
            'ref_no' => $pay['reference_no'] ?: ('PAY-' . $paymentId),
            'narration' => 'Payment received (' . $pay['mode'] . ')',
            'created_by' => $adminId,
        ]);
        $unalloc = _allocate_to_invoices($pdo, $dealerId, $paymentId, $amount, $allocations);

        $pdo->prepare('UPDATE payments SET status = ?, verified_by = ?, paid_at = NOW() WHERE id = ?')
            ->execute(['verified', $adminId, $paymentId]);
        recompute_overdue($pdo, $dealerId);

        audit_log('payment.verify', 'payment', $paymentId, 'pending', 'verified');
        return ['ok' => true, 'payment_id' => $paymentId, 'unallocated' => $unalloc];
    });
}

/** Finance rejects a pending payment (never touched the ledger). */
function reject_payment(int $paymentId, int $adminId, string $reason): array
{
    q('UPDATE payments SET status = ?, verified_by = ? WHERE id = ? AND status = ?',
        ['rejected', $adminId, $paymentId, 'pending']);
    audit_log('payment.reject', 'payment', $paymentId, 'pending', 'rejected', $reason);
    return ['ok' => true];
}

/**
 * Admin one-step "record & verify" for confirmed offline receipts.
 * @param array $opts ['mode','reference_no','recorded_by','is_online','allocations']
 */
function record_payment(int $dealerId, float $amount, array $opts = []): array
{
    $created = create_pending_payment($dealerId, $amount, $opts);
    if (!$created['ok']) {
        return $created;
    }
    $adminId = (int) ($opts['recorded_by'] ?? ($_SESSION['admin_id'] ?? 0));
    return verify_payment((int) $created['payment_id'], $adminId, $opts['allocations'] ?? []);
}

// =====================================================================
//  Credit-limit governance — approval workflow + override audit
// =====================================================================

function _apply_credit_limit(PDO $pdo, int $dealerId, float $newLimit, string $reasonCode, string $reason, int $makerId, ?int $checkerId, string $status): int
{
    $old = (float) $pdo->query('SELECT credit_limit FROM dealers WHERE id = ' . (int) $dealerId)->fetchColumn();
    if ($status === 'applied' || $status === 'approved') {
        $pdo->prepare('UPDATE dealers SET credit_limit = ? WHERE id = ?')->execute([$newLimit, $dealerId]);
    }
    $pdo->prepare(
        'INSERT INTO credit_limit_changes
            (dealer_id, old_limit, new_limit, reason_code, reason, requested_by, status, approved_by, decided_at)
         VALUES (?,?,?,?,?,?,?,?, ' . ($checkerId ? 'NOW()' : 'NULL') . ')'
    )->execute([$dealerId, $old, $newLimit, $reasonCode, $reason, $makerId, $status, $checkerId]);
    return (int) $pdo->lastInsertId();
}

/**
 * Request a credit-limit change.
 *  - Small INCREASES auto-apply.
 *  - Larger increases AND all REDUCTIONS go to a logged approval step.
 */
function request_credit_limit_change(int $dealerId, float $newLimit, string $reasonCode, string $reason, int $makerId): array
{
    if (trim($reason) === '') {
        return ['ok' => false, 'reason' => 'A reason is mandatory for any credit-limit change.'];
    }
    if ($newLimit < 0) {
        return ['ok' => false, 'reason' => 'Limit cannot be negative.'];
    }
    if ($newLimit > CREDIT_ABSOLUTE_CAP) {
        return ['ok' => false, 'reason' => 'Limit exceeds the absolute cap (' . money(CREDIT_ABSOLUTE_CAP) . ').'];
    }

    return tx(function (PDO $pdo) use ($dealerId, $newLimit, $reasonCode, $reason, $makerId) {
        $d = $pdo->prepare('SELECT credit_limit FROM dealers WHERE id = ? FOR UPDATE');
        $d->execute([$dealerId]);
        $row = $d->fetch();
        if (!$row) {
            return ['ok' => false, 'reason' => 'Dealer not found.'];
        }
        $old = (float) $row['credit_limit'];
        $delta = $newLimit - $old;
        if (abs($delta) < 0.01) {
            return ['ok' => false, 'reason' => 'No change in limit.'];
        }
        $isIncrease = $delta > 0;
        $pct = $old > 0 ? ($delta / $old) * 100 : 100.0;
        $autoOk = $isIncrease && $delta <= CREDIT_AUTO_INCREASE_ABS && $pct <= CREDIT_AUTO_INCREASE_PCT;

        if ($autoOk) {
            _apply_credit_limit($pdo, $dealerId, $newLimit, $reasonCode, $reason, $makerId, $makerId, 'applied');
            audit_log('credit_limit.update', 'dealer', $dealerId, $old, $newLimit, $reason . ' [auto-applied small increase]');
            return ['ok' => true, 'applied' => true, 'status' => 'applied'];
        }

        _apply_credit_limit($pdo, $dealerId, $newLimit, $reasonCode, $reason, $makerId, null, 'pending');
        $why = $isIncrease ? 'large increase' : 'reduction';
        audit_log('credit_limit.change_requested', 'dealer', $dealerId, $old, $newLimit, $reason . ' [' . $why . ' — needs approval]');
        return ['ok' => true, 'applied' => false, 'status' => 'pending'];
    });
}

/** Approve a pending change (self-approval allowed). */
function approve_credit_limit_change(int $changeId, int $checkerId): array
{
    return tx(function (PDO $pdo) use ($changeId, $checkerId) {
        $c = $pdo->prepare('SELECT * FROM credit_limit_changes WHERE id = ? FOR UPDATE');
        $c->execute([$changeId]);
        $chg = $c->fetch();
        if (!$chg || $chg['status'] !== 'pending') {
            return ['ok' => false, 'reason' => 'Request not pending.'];
        }
        // Self-approval is allowed (segregation-of-duties requirement removed).
        $old = (float) $pdo->query('SELECT credit_limit FROM dealers WHERE id = ' . (int) $chg['dealer_id'])->fetchColumn();
        $pdo->prepare('UPDATE dealers SET credit_limit = ? WHERE id = ?')->execute([$chg['new_limit'], $chg['dealer_id']]);
        $pdo->prepare('UPDATE credit_limit_changes SET status = ?, approved_by = ?, decided_at = NOW() WHERE id = ?')
            ->execute(['approved', $checkerId, $changeId]);
        audit_log('credit_limit.update', 'dealer', (int) $chg['dealer_id'], $old, $chg['new_limit'], $chg['reason'] . ' [approved]');
        return ['ok' => true];
    });
}

function reject_credit_limit_change(int $changeId, int $checkerId, string $reason): array
{
    q('UPDATE credit_limit_changes SET status=?, approved_by=?, decided_at=NOW() WHERE id=? AND status=?',
        ['rejected', $checkerId, $changeId, 'pending']);
    audit_log('credit_limit.change_rejected', 'credit_limit_change', $changeId, 'pending', 'rejected', $reason);
    return ['ok' => true];
}
