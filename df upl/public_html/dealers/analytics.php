<?php
/** Dealer analytics / insights dashboard. */
declare(strict_types=1);
define('REALM', 'dealer');
require __DIR__ . '/../../app/shared/bootstrap.php';
require SHARED_PATH . '/charts.php';
require SHARED_PATH . '/view.php';

$u = require_dealer();
$d = current_dealer();
$did = (int) $d['id'];

function month_buckets(int $count): array
{
    $m = [];
    for ($i = $count - 1; $i >= 0; $i--) {
        $t = strtotime("first day of -$i month");
        $m[] = ['key' => date('Y-m', $t), 'label' => date('M', $t)];
    }
    return $m;
}

$months = month_buckets(12);
$labels = array_map(fn($b) => $b['label'], $months);
$start24 = month_buckets(24)[0]['key'] . '-01';

// Purchases per month (24m) for this/prior-year comparison.
$purchaseByYm = [];
foreach (q("SELECT DATE_FORMAT(invoice_date,'%Y-%m') ym, SUM(total) t FROM invoices WHERE dealer_id=? AND status<>'cancelled' AND invoice_date>=? GROUP BY ym", [$did, $start24])->fetchAll() as $r) {
    $purchaseByYm[$r['ym']] = (float) $r['t'];
}
$current = []; $prior = [];
foreach ($months as $b) {
    $current[] = $purchaseByYm[$b['key']] ?? 0;
    $prior[] = $purchaseByYm[date('Y-m', strtotime($b['key'] . '-01 -12 months'))] ?? 0;
}

// Reward credits earned vs redeemed per month.
$earnByYm = []; $redByYm = [];
foreach (q("SELECT DATE_FORMAT(created_at,'%Y-%m') ym, SUM(points) p FROM points_ledger WHERE dealer_id=? AND type IN('earn','bonus') GROUP BY ym", [$did])->fetchAll() as $r) {
    $earnByYm[$r['ym']] = (float) $r['p'];
}
foreach (q("SELECT DATE_FORMAT(created_at,'%Y-%m') ym, -SUM(points) p FROM points_ledger WHERE dealer_id=? AND type='redeem' GROUP BY ym", [$did])->fetchAll() as $r) {
    $redByYm[$r['ym']] = (float) $r['p'];
}
$earned = array_map(fn($b) => $earnByYm[$b['key']] ?? 0, $months);
$redeemed = array_map(fn($b) => $redByYm[$b['key']] ?? 0, $months);

// Product category breakdown.
$catSlices = [];
foreach (q("SELECT COALESCE(p.category,'Other') cat, SUM(oi.line_total) t
            FROM order_items oi JOIN orders o ON o.id=oi.order_id LEFT JOIN products p ON p.id=oi.product_id
            WHERE o.dealer_id=? AND o.status<>'cancelled' GROUP BY cat ORDER BY t DESC", [$did])->fetchAll() as $r) {
    $catSlices[] = ['label' => $r['cat'], 'value' => round((float) $r['t'], 2)];
}

// KPIs + utilisation.
$fyStart = (date('n') >= 4 ? date('Y') : date('Y') - 1) . '-04-01';
$fyBuy = (float) q_val("SELECT COALESCE(SUM(total),0) FROM invoices WHERE dealer_id=? AND status<>'cancelled' AND invoice_date>=?", [$did, $fyStart]);
$lifetime = (float) q_val("SELECT COALESCE(SUM(total),0) FROM invoices WHERE dealer_id=? AND status<>'cancelled'", [$did]);
$eff = effective_credit_limit($d);
$used = (float) $d['outstanding'] + (float) $d['open_order_value'];
$util = $eff > 0 ? min(100, $used / $eff * 100) : 0;
$thisMonth = $current[count($current) - 1];
$lastMonth = $current[count($current) - 2] ?? 0;
$delta = $lastMonth > 0 ? round(($thisMonth - $lastMonth) / $lastMonth * 100) : ($thisMonth > 0 ? 100 : 0);

view_head([
    'title' => 'My insights', 'subtitle' => $d['business_name'] . ' · last 12 months',
    'realm' => 'dealer', 'user' => $u['name'], 'nav' => dealer_nav('insights'),
]);
echo chart_styles();
?>
<div class="grid c4">
  <div class="card stat accent"><div class="label">Purchases (FY)</div><div class="value mono-num"><?= e(money($fyBuy)) ?></div><div class="meta">lifetime <?= e(money($lifetime)) ?></div></div>
  <div class="card stat"><div class="label">This month</div><div class="value mono-num"><?= e(money($thisMonth)) ?></div><div class="meta"><?= $delta >= 0 ? '▲ ' : '▼ ' ?><?= abs($delta) ?>% vs last month</div></div>
  <div class="card stat"><div class="label">Reward credits</div><div class="value mono-num"><?= number_format((int)$d['points_balance']) ?></div><div class="meta">never expire</div></div>
  <div class="card stat"><div class="label">Dealer category</div><div class="value" style="font-size:22px;margin-top:8px"><?= category_pill($d['category']) ?></div><div class="meta">keep buying to level up</div></div>
</div>

<div class="spacer"></div>
<div class="card">
  <h3>Purchase trend</h3>
  <?= chart_line($labels, [['name' => 'Spend', 'values' => $current, 'area' => true, 'color' => '#1f4d2e']], ['money' => true]) ?>
</div>

<div class="spacer"></div>
<div class="grid" style="grid-template-columns:1.4fr 1fr">
  <div class="card"><h3>This year vs last year</h3>
    <?= chart_grouped_bar($labels, [
        ['name' => 'This year', 'values' => $current, 'color' => '#1f4d2e'],
        ['name' => 'Last year', 'values' => $prior, 'color' => '#c98a2b'],
      ], ['money' => true]) ?>
  </div>
  <div class="card" style="text-align:center"><h3>Credit utilisation</h3>
    <?= chart_progress($util, money($used) . ' used') ?>
    <p class="small muted" style="margin-top:8px">Limit <?= e(money($eff)) ?> · available <?= e(money($eff - $used)) ?></p>
  </div>
</div>

<div class="spacer"></div>
<div class="grid" style="grid-template-columns:1fr 1fr">
  <div class="card"><h3>What you buy</h3>
    <?= $catSlices ? chart_pie($catSlices, ['fmt' => 'chart_inr']) : '<p class="muted">No purchases yet.</p>' ?>
  </div>
  <div class="card"><h3>Reward credits — earned vs redeemed</h3>
    <?= chart_line($labels, [
        ['name' => 'Earned', 'values' => $earned, 'color' => '#2f7d46'],
        ['name' => 'Redeemed', 'values' => $redeemed, 'color' => '#b15334'],
      ], ['money' => false]) ?>
  </div>
</div>
<?php view_foot();
