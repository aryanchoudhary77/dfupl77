<?php
/**
 * shared/imports.php — historical data import (orders/invoices + payments).
 *
 * Robustness (per design §21): template download, row-level validation, error
 * report, duplicate detection (within file + against DB), dry-run preview,
 * idempotent commit (tagged with an import_batch_id), and rollback.
 *
 * Ledger integrity: a committed batch posts ONE reconciling ledger adjustment
 * (its signed net effect is stored in import_batches.net_delta). Rollback posts
 * the reverse adjustment and removes the imported documents. The ledger itself
 * is never edited — only appended.
 */

declare(strict_types=1);

const IMPORT_COLUMNS = [
    'orders'   => ['order_no', 'order_date', 'product', 'quantity', 'amount', 'gst_amount', 'invoice_no', 'due_date', 'status'],
    'payments' => ['payment_date', 'amount', 'mode', 'reference_no'],
];

/** CSV template (header row) for a given import type. */
function import_template(string $type): string
{
    $cols = IMPORT_COLUMNS[$type] ?? [];
    $example = $type === 'orders'
        ? ['ORD-1001', '2025-09-15', 'Urea 50kg', '20', '25000', '1250', 'INV-1001', '2025-10-15', 'paid']
        : ['2025-10-10', '25000', 'neft', 'UTR12345'];
    return implode(',', $cols) . "\n" . implode(',', $example) . "\n";
}

/** Parse an uploaded CSV file into header-keyed rows. */
function parse_csv(string $path): array
{
    $rows = [];
    if (($h = fopen($path, 'r')) === false) {
        return $rows;
    }
    $header = null;
    while (($data = fgetcsv($h)) !== false) {
        if ($header === null) {
            $header = array_map(fn($c) => strtolower(trim($c)), $data);
            continue;
        }
        if (count(array_filter($data, fn($v) => trim((string) $v) !== '')) === 0) {
            continue; // skip blank lines
        }
        $row = [];
        foreach ($header as $i => $col) {
            $row[$col] = isset($data[$i]) ? trim((string) $data[$i]) : '';
        }
        $rows[] = $row;
    }
    fclose($h);
    return $rows;
}

/**
 * Validate rows. Returns ['valid'=>[...], 'errors'=>[['row'=>n,'msg'=>...]]].
 * Detects bad data, duplicates within the file, and duplicates already in the DB.
 */
function validate_import(string $type, int $dealerId, array $rows): array
{
    $valid = [];
    $errors = [];
    $seen = [];
    foreach ($rows as $i => $r) {
        $n = $i + 2; // human row number (1 = header)
        if ($type === 'orders') {
            $inv = trim($r['invoice_no'] ?? '');
            $amount = (float) ($r['amount'] ?? 0);
            $date = $r['order_date'] ?? '';
            if ($inv === '') { $errors[] = ['row' => $n, 'msg' => 'invoice_no is required']; continue; }
            if ($amount <= 0) { $errors[] = ['row' => $n, 'msg' => 'amount must be > 0']; continue; }
            if (strtotime($date) === false) { $errors[] = ['row' => $n, 'msg' => 'order_date invalid']; continue; }
            if (isset($seen[$inv])) { $errors[] = ['row' => $n, 'msg' => "duplicate invoice_no '$inv' in file"]; continue; }
            if (q_val('SELECT id FROM invoices WHERE invoice_no = ?', [$inv])) {
                $errors[] = ['row' => $n, 'msg' => "invoice_no '$inv' already exists"]; continue;
            }
            $seen[$inv] = true;
            $r['_status'] = in_array(strtolower($r['status'] ?? ''), ['paid', 'open', 'partial'], true) ? strtolower($r['status']) : 'open';
            $valid[] = $r;
        } else { // payments
            $amount = (float) ($r['amount'] ?? 0);
            $date = $r['payment_date'] ?? '';
            $ref = trim($r['reference_no'] ?? '');
            if ($amount <= 0) { $errors[] = ['row' => $n, 'msg' => 'amount must be > 0']; continue; }
            if (strtotime($date) === false) { $errors[] = ['row' => $n, 'msg' => 'payment_date invalid']; continue; }
            if ($ref !== '') {
                if (isset($seen[$ref])) { $errors[] = ['row' => $n, 'msg' => "duplicate reference '$ref' in file"]; continue; }
                if (q_val('SELECT id FROM payments WHERE reference_no = ? AND dealer_id = ?', [$ref, $dealerId])) {
                    $errors[] = ['row' => $n, 'msg' => "reference '$ref' already imported"]; continue;
                }
                $seen[$ref] = true;
            }
            $valid[] = $r;
        }
    }
    return ['valid' => $valid, 'errors' => $errors];
}

/** Commit validated rows as an import batch. */
function commit_import(int $dealerId, string $type, array $validRows, int $adminId, string $filename): array
{
    if (!$validRows) {
        return ['ok' => false, 'reason' => 'Nothing valid to import.'];
    }
    return tx(function (PDO $pdo) use ($dealerId, $type, $validRows, $adminId, $filename) {
        $dealer = (function () use ($pdo, $dealerId) {
            $s = $pdo->prepare('SELECT * FROM dealers WHERE id = ? FOR UPDATE');
            $s->execute([$dealerId]);
            return $s->fetch();
        })();

        $pdo->prepare('INSERT INTO import_batches (dealer_id, import_type, filename, total_rows, created_by) VALUES (?,?,?,?,?)')
            ->execute([$dealerId, $type, $filename, count($validRows), $adminId]);
        $batchId = (int) $pdo->lastInsertId();

        $inserted = 0;
        $delta = 0.0;

        if ($type === 'orders') {
            foreach ($validRows as $r) {
                $taxable = (float) $r['amount'];
                $gst = (float) ($r['gst_amount'] ?? 0);
                $total = round($taxable + $gst, 2);
                $status = $r['_status'];
                $paid = $status === 'paid' ? $total : 0.0;
                $idate = date('Y-m-d', strtotime($r['order_date']));
                $due = !empty($r['due_date']) && strtotime($r['due_date']) ? date('Y-m-d', strtotime($r['due_date'])) : date('Y-m-d', strtotime($idate . ' +' . (int) $dealer['grace_days'] . ' days'));
                $parts = split_gst($gst, $dealer['state']);

                // lightweight order for display
                $pdo->prepare('INSERT INTO orders (order_no, dealer_id, status, subtotal, gst_amount, total, invoiced, created_at, import_batch_id) VALUES (?,?,?,?,?,?,1,?,?)')
                    ->execute([($r['order_no'] ?: 'IMP-' . $batchId . '-' . ($inserted + 1)), $dealerId, 'processing', $taxable, $gst, $total, $idate . ' 00:00:00', $batchId]);
                $orderId = (int) $pdo->lastInsertId();
                if (!empty($r['product'])) {
                    $qty = max(1, (int) ($r['quantity'] ?? 1));
                    $product = $pdo->prepare('SELECT id, sku FROM products WHERE sku = ? OR name = ? LIMIT 1');
                    $product->execute([$r['product'], $r['product']]);
                    $p = $product->fetch();
                    if ($p) {
                        $pdo->prepare('INSERT INTO order_items (order_id, product_id, sku, name, qty, unit_price, gst_rate, line_total) VALUES (?,?,?,?,?,?,?,?)')
                            ->execute([(int) $orderId, (int) $p['id'], $p['sku'], $r['product'], $qty, round($taxable / $qty, 2), $taxable > 0 ? round($gst / $taxable * 100, 2) : 0, $taxable]);
                    }
                }

                $pdo->prepare('INSERT INTO invoices (invoice_no, order_id, dealer_id, invoice_date, due_date, taxable_value, cgst, sgst, igst, total, amount_paid, status, gstin, place_of_supply, source, import_batch_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$r['invoice_no'], $orderId, $dealerId, $idate, $due, $taxable, $parts['cgst'], $parts['sgst'], $parts['igst'], $total, $paid, $status, $dealer['gstin'], $dealer['state'], 'imported', $batchId]);

                $delta += ($total - $paid);   // open balance increases outstanding
                $inserted++;
            }
            $delta = round($delta, 2);
            if ($delta > 0) {
                post_ledger($pdo, $dealerId, 'debit', 'adjustment', $delta, [
                    'ref_type' => 'manual', 'ref_no' => 'IMPORT-' . $batchId,
                    'narration' => 'Imported opening balance (batch #' . $batchId . ')', 'created_by' => $adminId,
                ]);
            }
        } else { // payments
            $sum = 0.0;
            foreach ($validRows as $r) {
                $amt = (float) $r['amount'];
                $pdo->prepare('INSERT INTO payments (dealer_id, amount, mode, reference_no, status, is_online, recorded_by, verified_by, paid_at, import_batch_id) VALUES (?,?,?,?,?,0,?,?,?,?)')
                    ->execute([$dealerId, $amt, $r['mode'] ?: 'neft', $r['reference_no'] ?: null, 'verified', $adminId, $adminId, date('Y-m-d H:i:s', strtotime($r['payment_date'])), $batchId]);
                $sum += $amt;
                $inserted++;
            }
            // Reduce outstanding, but never below zero.
            $current = ledger_outstanding($dealerId);
            $credit = round(min($sum, max(0.0, $current)), 2);
            if ($credit > 0) {
                post_ledger($pdo, $dealerId, 'credit', 'adjustment', $credit, [
                    'ref_type' => 'manual', 'ref_no' => 'IMPORT-' . $batchId,
                    'narration' => 'Imported payments (batch #' . $batchId . ')', 'created_by' => $adminId,
                ]);
            }
            $delta = -$credit;
        }

        $pdo->prepare('UPDATE import_batches SET inserted = ?, net_delta = ? WHERE id = ?')->execute([$inserted, $delta, $batchId]);
        recompute_overdue($pdo, $dealerId);
        audit_log('import.commit', 'import_batch', $batchId, null, ['type' => $type, 'rows' => $inserted, 'net_delta' => $delta]);

        return ['ok' => true, 'batch_id' => $batchId, 'inserted' => $inserted, 'net_delta' => $delta];
    });
}

/** Roll back a committed batch: remove its documents and reverse its ledger effect. */
function rollback_import(int $batchId, int $adminId): array
{
    return tx(function (PDO $pdo) use ($batchId, $adminId) {
        $b = $pdo->prepare('SELECT * FROM import_batches WHERE id = ? FOR UPDATE');
        $b->execute([$batchId]);
        $batch = $b->fetch();
        if (!$batch || $batch['status'] !== 'committed') {
            return ['ok' => false, 'reason' => 'Batch not found or already rolled back.'];
        }
        $dealerId = (int) $batch['dealer_id'];
        $pdo->prepare('SELECT id FROM dealers WHERE id = ? FOR UPDATE')->execute([$dealerId]);

        // Reverse the net ledger effect (append a new entry; never edit history).
        $delta = (float) $batch['net_delta'];
        if ($delta > 0) {
            post_ledger($pdo, $dealerId, 'credit', 'adjustment', $delta, ['ref_no' => 'IMPORT-RB-' . $batchId, 'narration' => 'Rollback of import batch #' . $batchId, 'created_by' => $adminId]);
        } elseif ($delta < 0) {
            post_ledger($pdo, $dealerId, 'debit', 'adjustment', -$delta, ['ref_no' => 'IMPORT-RB-' . $batchId, 'narration' => 'Rollback of import batch #' . $batchId, 'created_by' => $adminId]);
        }

        // Remove imported documents.
        $pdo->prepare('DELETE oi FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE o.import_batch_id = ?')->execute([$batchId]);
        $pdo->prepare('DELETE FROM invoices WHERE import_batch_id = ?')->execute([$batchId]);
        $pdo->prepare('DELETE FROM orders WHERE import_batch_id = ?')->execute([$batchId]);
        $pdo->prepare('DELETE FROM payments WHERE import_batch_id = ?')->execute([$batchId]);

        $pdo->prepare("UPDATE import_batches SET status = 'rolledback' WHERE id = ?")->execute([$batchId]);
        recompute_overdue($pdo, $dealerId);
        audit_log('import.rollback', 'import_batch', $batchId, 'committed', 'rolledback');
        return ['ok' => true];
    });
}
