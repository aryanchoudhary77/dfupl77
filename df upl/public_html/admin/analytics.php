<?php
/** Admin analytics dashboard — network-wide visuals. */
declare(strict_types=1);
define('REALM', 'admin');
require __DIR__ . '/../../app/shared/bootstrap.php';
require SHARED_PATH . '/charts.php';
require SHARED_PATH . '/view.php';

$a = require_perm('reports.view');

/** Build the last N month buckets: [['key'=>'2026-06','label'=>'Jun'], ...]. */
function month_buckets(int $count): array
{
    $m = [];
    for ($i = $count - 1; $i >= 0; $i--) {
        $t = strtotime("first day of -$i month");
        $m[] = ['key' => date('Y-m', $t), 'label' => date('M', $t)];
    }
    return $m;
}
/** Align a [ym => value] map onto bucket order. */
function align(array $buckets, array $map): array
{
    return array_map(fn($b) => (float) ($map[$b['key']] ?? 0), $buckets);
}

$months = month_buckets(12);
$start = $months[0]['key'] . '-01';
$labels = array_map(fn($b) => $b['label'], $months);

// KPIs
$fyStart = (date('n') >= 4 ? date('Y') : date('Y') - 1) . '-04-01';
$kpi = q("SELECT
    (SELECT COALESCE(SUM(total),0) FROM invoices WHERE status<>'cancelled' AND invoice_date>=?) fy_rev,
    (SELECT COUNT(*) FROM dealers WHERE status='active') active,
    (SELECT COALESCE(SUM(outstanding),0) FROM dealers) outstanding,
    (SELECT COALESCE(SUM(overdue_amount),0) FROM dealers) overdue,
    (SELECT COALESCE(-SUM(points),0) FROM points_ledger WHERE type='redeem') redeemed
", [$fyStart])->fetch();

// Sales/revenue trend
$rev = [];
foreach (q("SELECT DATE_FORMAT(invoice_date,'%Y-%m') ym, SUM(total) t FROM invoices WHERE status<>'cancelled' AND invoice_date>=? GROUP BY ym", [$start])->fetchAll() as $r) {
    $rev[$r['ym']] = $r['t'];
}
// Collections (payments) trend
$pay = [];
foreach (q("SELECT DATE_FORMAT(paid_at,'%Y-%m') ym, SUM(amount) t FROM payments WHERE status='verified' AND paid_at>=? GROUP BY ym", [$start])->fetchAll() as $r) {
    $pay[$r['ym']] = $r['t'];
}

// Dealer growth (cumulative)
$newByMonth = [];
foreach (q("SELECT DATE_FORMAT(created_at,'%Y-%m') ym, COUNT(*) c FROM dealers WHERE created_at>=? GROUP BY ym", [$start])->fetchAll() as $r) {
    $newByMonth[$r['ym']] = $r['c'];
}
$baseDealers = (int) q_val("SELECT COUNT(*) FROM dealers WHERE created_at < ?", [$start]);
$cum = []; $run = $baseDealers;
foreach ($months as $b) { $run += (int) ($newByMonth[$b['key']] ?? 0); $cum[] = $run; }

// Category distribution
$catSlices = [];
foreach (q("SELECT category, COUNT(*) c FROM dealers GROUP BY category ORDER BY c DESC")->fetchAll() as $r) {
    $catSlices[] = ['label' => $r['category'], 'value' => (int) $r['c']];
}

// Network ageing (Optimized: aggregated in SQL to avoid fetching/looping thousands of rows)
$ageRes = q("SELECT
    SUM(CASE WHEN DATEDIFF(CURDATE(), due_date) <= 30 THEN total - amount_paid ELSE 0 END) AS b1,
    SUM(CASE WHEN DATEDIFF(CURDATE(), due_date) BETWEEN 31 AND 60 THEN total - amount_paid ELSE 0 END) AS b2,
    SUM(CASE WHEN DATEDIFF(CURDATE(), due_date) BETWEEN 61 AND 90 THEN total - amount_paid ELSE 0 END) AS b3,
    SUM(CASE WHEN DATEDIFF(CURDATE(), due_date) > 90 THEN total - amount_paid ELSE 0 END) AS b4
    FROM invoices WHERE status NOT IN('paid','cancelled') AND (total - amount_paid) > 0")->fetch();

$ageing = [
    '0–30'  => (float) ($ageRes['b1'] ?? 0),
    '31–60' => (float) ($ageRes['b2'] ?? 0),
    '61–90' => (float) ($ageRes['b3'] ?? 0),
    '90+'   => (float) ($ageRes['b4'] ?? 0)
];
$ageSlices = [];
$ageColors = ['0–30' => '#2f7d46', '31–60' => '#c98a2b', '61–90' => '#b8801f', '90+' => '#b03a2e'];
foreach ($ageing as $k => $v) { $ageSlices[] = ['label' => $k . ' days', 'value' => round($v, 2), 'color' => $ageColors[$k]]; }

// Redemptions per month (credits)
$redByMonth = [];
foreach (q("SELECT DATE_FORMAT(created_at,'%Y-%m') ym, SUM(credit_cost) c FROM redemptions WHERE status<>'cancelled' AND created_at>=? GROUP BY ym", [$start])->fetchAll() as $r) {
    $redByMonth[$r['ym']] = $r['c'];
}

// Top dealers by sales
$topItems = [];
foreach (q("SELECT d.business_name b, SUM(i.total) t FROM invoices i JOIN dealers d ON d.id=i.dealer_id WHERE i.status<>'cancelled' GROUP BY d.id ORDER BY t DESC LIMIT 7")->fetchAll() as $r) {
    $topItems[] = ['label' => mb_substr($r['b'], 0, 10), 'value' => (float) $r['t']];
}

// Heatmap: sales by category × last 6 months
$m6 = month_buckets(6); $start6 = $m6[0]['key'] . '-01';
$hmRaw = q("SELECT COALESCE(p.category,'Other') cat, DATE_FORMAT(o.created_at,'%Y-%m') ym, SUM(oi.line_total) t
            FROM order_items oi JOIN orders o ON o.id=oi.order_id LEFT JOIN products p ON p.id=oi.product_id
            WHERE o.status<>'cancelled' AND o.created_at>=? GROUP BY cat, ym", [$start6])->fetchAll();
$cats = []; $hm = [];
foreach ($hmRaw as $r) { $cats[$r['cat']] = true; }
$catList = array_keys($cats) ?: ['Seeds'];
foreach ($catList as $ri => $cat) {
    foreach ($m6 as $ci => $b) {
        $val = 0.0;
        foreach ($hmRaw as $r) { if ($r['cat'] === $cat && $r['ym'] === $b['key']) { $val = (float) $r['t']; } }
        $hm[$ri][$ci] = $val;
    }
}

view_head([
    'title' => 'Analytics', 'subtitle' => 'Network performance · last 12 months',
    'realm' => 'admin', 'user' => $a['name'], 'nav' => admin_nav('analytics'),
]);
echo chart_styles();
?>
<div class="grid c4">
  <div class="card stat accent"><div class="label">Revenue (FY)</div><div class="value mono-num"><?= e(money($kpi['fy_rev'])) ?></div><div class="meta">since <?= e(date('d M Y', strtotime($fyStart))) ?></div></div>
  <div class="card stat"><div class="label">Active dealers</div><div class="value mono-num"><?= (int)$kpi['active'] ?></div><div class="meta"><?= number_format((int)end($cum)) ?> total</div></div>
  <div class="card stat"><div class="label">Outstanding</div><div class="value mono-num"><?= e(money($kpi['outstanding'])) ?></div><div class="meta">overdue <?= e(money($kpi['overdue'])) ?></div></div>
  <div class="card stat"><div class="label">Credits redeemed</div><div class="value mono-num"><?= number_format((int)$kpi['redeemed']) ?></div><div class="meta">lifetime</div></div>
</div>

<div class="spacer"></div>
<div class="card">
  <h3>Revenue vs collections</h3>
  <?= chart_line($labels, [
        ['name' => 'Invoiced', 'values' => align($months, $rev), 'area' => true, 'color' => '#1f4d2e'],
        ['name' => 'Collected', 'values' => align($months, $pay), 'color' => '#c98a2b'],
      ], ['money' => true]) ?>
</div>

<div class="spacer"></div>
<div class="grid" style="grid-template-columns:1fr 1fr">
  <div class="card"><h3>Dealer growth (cumulative)</h3>
    <?= chart_line($labels, [['name' => 'Dealers', 'values' => $cum, 'area' => true, 'color' => '#2f5a73']], ['money' => false]) ?>
  </div>
  <div class="card"><h3>Dealer categories</h3>
    <?= chart_pie($catSlices, ['donut' => true, 'fmt' => fn($v) => (string) (int) $v]) ?>
  </div>
</div>

<div class="spacer"></div>
<div class="grid" style="grid-template-columns:1fr 1fr">
  <div class="card"><h3>Outstanding ageing</h3>
    <?= chart_pie($ageSlices, ['donut' => true, 'fmt' => 'chart_inr']) ?>
  </div>
  <div class="card"><h3>Reward credits redeemed / month</h3>
    <?= chart_bar(array_map(fn($b, $i) => ['label' => $b['label'], 'value' => (float) ($redByMonth[$b['key']] ?? 0)], $months, array_keys($months)), ['money' => false, 'color' => '#c98a2b']) ?>
  </div>
</div>

<div class="spacer"></div>
<div class="card"><h3>Top dealers by sales</h3>
  <?= $topItems ? chart_bar($topItems, ['money' => true, 'value_labels' => true]) : '<p class="muted">No sales yet.</p>' ?>
</div>

<div class="spacer"></div>
<div class="card"><h3>Sales by category × month (last 6)</h3>
  <?= chart_heatmap($catList, array_map(fn($b) => $b['label'], $m6), $hm) ?>
</div>
<?php view_foot();
