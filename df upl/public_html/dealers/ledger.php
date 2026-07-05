<?php
/** Dealer statement of account — running ledger, ageing, CSV export. */
declare(strict_types=1);
define('REALM', 'dealer');
require __DIR__ . '/../../app/shared/bootstrap.php';

$u = require_dealer();
$d = current_dealer();
$did = (int) $d['id'];

$from = get('from') ?: date('Y-m-d', strtotime('-90 days'));
$to   = get('to') ?: date('Y-m-d');
$rows = ledger_statement($did, $from, $to);

// Opening balance = last running balance strictly before $from.
$opening = (float) (q_val(
    'SELECT balance_after FROM ledger_entries WHERE dealer_id = ? AND entry_date < ? ORDER BY id DESC LIMIT 1',
    [$did, $from]
) ?? 0.0);
$closing = $rows ? (float) end($rows)['balance_after'] : $opening;

// CSV export (must run before any HTML).
if (get('export') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="statement_' . $d['dealer_code'] . '_' . $from . '_' . $to . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Date', 'Type', 'Category', 'Reference', 'Narration', 'Debit', 'Credit', 'Balance']);
    fputcsv($out, [$from, '', '', '', 'Opening balance', '', '', number_format($opening, 2, '.', '')]);
    foreach ($rows as $r) {
        fputcsv($out, [
            $r['entry_date'], $r['type'], $r['category'], $r['ref_no'], $r['narration'],
            $r['type'] === 'debit' ? number_format($r['amount'], 2, '.', '') : '',
            $r['type'] === 'credit' ? number_format($r['amount'], 2, '.', '') : '',
            number_format($r['balance_after'], 2, '.', ''),
        ]);
    }
    fputcsv($out, [$to, '', '', '', 'Closing balance', '', '', number_format($closing, 2, '.', '')]);
    fclose($out);
    exit;
}

require SHARED_PATH . '/view.php';
$ageing = ledger_ageing($did);

view_head([
    'title' => 'Statement of account',
    'subtitle' => $d['dealer_code'] . ' · ' . $d['business_name'] . ($d['gstin'] ? ' · GSTIN ' . $d['gstin'] : ''),
    'realm' => 'dealer', 'user' => $u['name'], 'nav' => dealer_nav('ledger'),
]);
?>
<div class="grid c4">
  <div class="card stat"><div class="label">Opening</div><div class="value mono-num"><?= e(money($opening)) ?></div><div class="meta">as on <?= e(date('d M Y', strtotime($from))) ?></div></div>
  <div class="card stat accent"><div class="label">Closing outstanding</div><div class="value mono-num"><?= e(money($closing)) ?></div><div class="meta">as on <?= e(date('d M Y', strtotime($to))) ?></div></div>
  <div class="card stat"><div class="label">Overdue</div><div class="value mono-num"><?= e(money($d['overdue_amount'])) ?></div><div class="meta"><?= (float)$d['overdue_amount']>0?'Action needed':'None' ?></div></div>
  <div class="card stat"><div class="label">90+ days</div><div class="value mono-num"><?= e(money($ageing['90+'])) ?></div><div class="meta">of <?= e(money($ageing['total'])) ?> open</div></div>
</div>

<div class="spacer"></div>
<div class="card">
  <form method="get" class="row-between" style="flex-wrap:wrap;gap:10px;align-items:flex-end">
    <label class="fld" style="margin:0"><span class="lab">From</span><input type="date" name="from" value="<?= e($from) ?>"></label>
    <label class="fld" style="margin:0"><span class="lab">To</span><input type="date" name="to" value="<?= e($to) ?>"></label>
    <button class="btn ghost sm">Apply</button>
    <a class="btn gold sm" href="ledger.php?from=<?= e($from) ?>&to=<?= e($to) ?>&export=csv">Download CSV</a>
  </form>
  <div class="table-scroll" style="margin-top:14px">
  <table class="t">
    <thead><tr><th>Date</th><th>Particulars</th><th>Ref</th><th class="num">Debit</th><th class="num">Credit</th><th class="num">Balance</th></tr></thead>
    <tbody>
      <tr><td class="muted"><?= e(date('d M Y', strtotime($from))) ?></td><td class="muted">Opening balance</td><td></td><td class="num"></td><td class="num"></td><td class="num mono-num"><?= e(money($opening)) ?></td></tr>
      <?php foreach ($rows as $r): ?>
      <tr>
        <td class="muted"><?= e(date('d M Y', strtotime($r['entry_date']))) ?></td>
        <td><?= e($r['narration'] ?: ucfirst($r['category'])) ?></td>
        <td class="small muted"><?= e($r['ref_no']) ?></td>
        <td class="num mono-num debit"><?= $r['type']==='debit' ? e(money($r['amount'])) : '' ?></td>
        <td class="num mono-num credit"><?= $r['type']==='credit' ? e(money($r['amount'])) : '' ?></td>
        <td class="num mono-num"><?= e(money($r['balance_after'])) ?></td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$rows): ?><tr><td colspan="6" class="muted">No transactions in this period.</td></tr><?php endif; ?>
    </tbody>
  </table>
  </div>
</div>
<?php view_foot();
