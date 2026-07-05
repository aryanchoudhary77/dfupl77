<?php
/** Admin HQ analytics dashboard. */
declare(strict_types=1);
define('REALM', 'admin');
require __DIR__ . '/../../app/shared/bootstrap.php';
require SHARED_PATH . '/charts.php';
require SHARED_PATH . '/view.php';

$a = require_perm('reports.view');

function hqa_month_buckets(int $count): array
{
    $m = [];
    for ($i = $count - 1; $i >= 0; $i--) {
        $t = strtotime("first day of -$i month");
        $m[] = ['key' => date('Y-m', $t), 'label' => date('M', $t)];
    }
    return $m;
}

function hqa_align(array $buckets, array $map): array
{
    return array_map(fn($b) => (float) ($map[$b['key']] ?? 0), $buckets);
}

function hqa_query_scope(?int $selectedHq): array
{
    $adminHq = admin_hq_id();
    if ($adminHq !== null) {
        return ['d.headquarter_id = ?', [$adminHq], $adminHq];
    }
    if ($selectedHq > 0) {
        return ['d.headquarter_id = ?', [$selectedHq], $selectedHq];
    }
    return ['1=1', [], null];
}

$hqs = q('SELECT id, hq_code, name, region, state FROM headquarters ORDER BY hq_code')->fetchAll();
$selectedHq = admin_hq_id() ?? (int) get('hq_id');
[$scopeSql, $scopeArgs, $effectiveHq] = hqa_query_scope($selectedHq);
$hqTitle = 'All headquarters';
if ($effectiveHq !== null) {
    foreach ($hqs as $h) {
        if ((int) $h['id'] === $effectiveHq) {
            $hqTitle = $h['hq_code'] . ' - ' . $h['name'];
            break;
        }
    }
}

$months = hqa_month_buckets(12);
$start = $months[0]['key'] . '-01';
$labels = array_map(fn($b) => $b['label'], $months);
$fyStart = (date('n') >= 4 ? date('Y') : date('Y') - 1) . '-04-01';

$kpi = q(
    "SELECT
        COUNT(*) dealers,
        SUM(d.status='active') active,
        COALESCE(SUM(d.credit_limit),0) credit_limit,
        COALESCE(SUM(d.outstanding),0) outstanding,
        COALESCE(SUM(d.overdue_amount),0) overdue,
        COALESCE(SUM(d.open_order_value),0) open_orders,
        COALESCE(AVG(d.relationship_score),0) avg_score,
        COALESCE(SUM(d.points_balance),0) reward_balance
     FROM dealers d
     WHERE $scopeSql",
    $scopeArgs
)->fetch();

$fyRevenue = (float) q_val(
    "SELECT COALESCE(SUM(i.total),0)
       FROM invoices i JOIN dealers d ON d.id=i.dealer_id
      WHERE i.status<>'cancelled' AND i.invoice_date>=? AND $scopeSql",
    array_merge([$fyStart], $scopeArgs)
);
$verifiedCollections = (float) q_val(
    "SELECT COALESCE(SUM(p.amount),0)
       FROM payments p JOIN dealers d ON d.id=p.dealer_id
      WHERE p.status='verified' AND $scopeSql",
    $scopeArgs
);
$pendingPayments = (int) q_val(
    "SELECT COUNT(*)
       FROM payments p JOIN dealers d ON d.id=p.dealer_id
      WHERE p.status='pending' AND $scopeSql",
    $scopeArgs
);
$pendingOrders = (int) q_val(
    "SELECT COUNT(*)
       FROM orders o JOIN dealers d ON d.id=o.dealer_id
      WHERE o.status='pending' AND $scopeSql",
    $scopeArgs
);

$rev = [];
foreach (q(
    "SELECT DATE_FORMAT(i.invoice_date,'%Y-%m') ym, SUM(i.total) t
       FROM invoices i JOIN dealers d ON d.id=i.dealer_id
      WHERE i.status<>'cancelled' AND i.invoice_date>=? AND $scopeSql
      GROUP BY ym",
    array_merge([$start], $scopeArgs)
)->fetchAll() as $r) {
    $rev[$r['ym']] = $r['t'];
}

$pay = [];
foreach (q(
    "SELECT DATE_FORMAT(p.paid_at,'%Y-%m') ym, SUM(p.amount) t
       FROM payments p JOIN dealers d ON d.id=p.dealer_id
      WHERE p.status='verified' AND p.paid_at>=? AND $scopeSql
      GROUP BY ym",
    array_merge([$start], $scopeArgs)
)->fetchAll() as $r) {
    $pay[$r['ym']] = $r['t'];
}

$catSlices = [];
foreach (q(
    "SELECT COALESCE(d.category,'Uncategorised') category, COUNT(*) c
       FROM dealers d
      WHERE $scopeSql
      GROUP BY category ORDER BY c DESC",
    $scopeArgs
)->fetchAll() as $r) {
    $catSlices[] = ['label' => $r['category'], 'value' => (int) $r['c']];
}

$riskSlices = [];
foreach (q(
    "SELECT COALESCE(d.risk_level,'green') risk_level, COUNT(*) c
       FROM dealers d
      WHERE $scopeSql
      GROUP BY risk_level",
    $scopeArgs
)->fetchAll() as $r) {
    $risk = $r['risk_level'];
    $riskSlices[] = [
        'label' => ucfirst($risk),
        'value' => (int) $r['c'],
        'color' => ['green' => '#2f7d46', 'yellow' => '#b8801f', 'red' => '#b03a2e'][$risk] ?? '#79896f',
    ];
}

$ageing = ['0-30' => 0.0, '31-60' => 0.0, '61-90' => 0.0, '90+' => 0.0];
$today = new DateTimeImmutable('today');
foreach (q(
    "SELECT i.due_date, (i.total-i.amount_paid) bal
       FROM invoices i JOIN dealers d ON d.id=i.dealer_id
      WHERE i.status NOT IN('paid','cancelled') AND (i.total-i.amount_paid)>0 AND $scopeSql",
    $scopeArgs
)->fetchAll() as $r) {
    $od = (int) $today->diff(new DateTimeImmutable($r['due_date']))->format('%r%a');
    $od = $od < 0 ? -$od : 0;
    $bucket = $od <= 30 ? '0-30' : ($od <= 60 ? '31-60' : ($od <= 90 ? '61-90' : '90+'));
    $ageing[$bucket] += (float) $r['bal'];
}
$ageSlices = [];
foreach ($ageing as $k => $v) {
    $ageSlices[] = ['label' => $k . ' days', 'value' => round($v, 2), 'color' => ['0-30' => '#2f7d46', '31-60' => '#c98a2b', '61-90' => '#b8801f', '90+' => '#b03a2e'][$k]];
}

$topDealers = [];
foreach (q(
    "SELECT d.id, d.dealer_code, d.business_name, d.category, d.risk_level, COALESCE(SUM(i.total),0) sales,
            d.outstanding, d.overdue_amount
      FROM dealers d
       LEFT JOIN invoices i ON i.dealer_id=d.id AND i.status<>'cancelled'
      WHERE $scopeSql
      GROUP BY d.id, d.dealer_code, d.business_name, d.category, d.risk_level, d.outstanding, d.overdue_amount
      ORDER BY sales DESC, d.outstanding DESC
      LIMIT 8",
    $scopeArgs
)->fetchAll() as $r) {
    $topDealers[] = $r;
}

$hqRows = [];
if (admin_hq_id() === null) {
    $hqRows = q(
        "SELECT COALESCE(h.name,'Unassigned') hq_name, COALESCE(h.hq_code,'-') hq_code,
                COUNT(d.id) dealers,
                COALESCE(SUM(d.outstanding),0) outstanding,
                COALESCE(SUM(d.overdue_amount),0) overdue,
                COALESCE((
                    SELECT SUM(i.total)
                      FROM invoices i
                      JOIN dealers di ON di.id=i.dealer_id
                     WHERE i.status<>'cancelled'
                       AND i.invoice_date>=?
                       AND ((di.headquarter_id = d.headquarter_id) OR (di.headquarter_id IS NULL AND d.headquarter_id IS NULL))
                ),0) revenue
           FROM dealers d
           LEFT JOIN headquarters h ON h.id=d.headquarter_id
          GROUP BY d.headquarter_id, h.name, h.hq_code
          ORDER BY revenue DESC, outstanding DESC",
        [$fyStart]
    )->fetchAll();
}

view_head([
    'title' => 'HQ Analytics',
    'subtitle' => $hqTitle . ' - performance, risk and collections',
    'realm' => 'admin',
    'user' => $a['name'],
    'nav' => admin_nav('hq_analytics'),
]);
echo chart_styles();
?>
<?php if (admin_hq_id() === null): ?>
<form method="get" class="card" style="margin-bottom:14px">
  <div class="grid c3" style="align-items:end">
    <label class="fld" style="margin:0"><span class="lab">Headquarter</span>
      <select name="hq_id">
        <option value="0">All headquarters</option>
        <?php foreach ($hqs as $h): ?>
          <option value="<?= (int)$h['id'] ?>" <?= $effectiveHq === (int)$h['id'] ? 'selected' : '' ?>><?= e($h['hq_code'] . ' - ' . $h['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <button class="btn">Apply</button>
    <a class="btn ghost" href="hq-analytics.php">Reset</a>
  </div>
</form>
<?php endif; ?>

<div class="grid c4">
  <div class="card stat accent"><div class="label">FY revenue</div><div class="value mono-num"><?= e(money($fyRevenue)) ?></div><div class="meta">since <?= e(date('d M Y', strtotime($fyStart))) ?></div></div>
  <div class="card stat"><div class="label">Dealers</div><div class="value mono-num"><?= (int)$kpi['active'] ?> / <?= (int)$kpi['dealers'] ?></div><div class="meta">active / total</div></div>
  <div class="card stat"><div class="label">Outstanding</div><div class="value mono-num"><?= e(money($kpi['outstanding'])) ?></div><div class="meta">overdue <?= e(money($kpi['overdue'])) ?></div></div>
  <div class="card stat"><div class="label">Collections</div><div class="value mono-num"><?= e(money($verifiedCollections)) ?></div><div class="meta"><?= $pendingPayments ?> pending payments</div></div>
</div>

<div class="spacer"></div>
<div class="grid" style="grid-template-columns:1.35fr .65fr">
  <div class="card">
    <h3>Revenue vs collections</h3>
    <?= chart_line($labels, [
        ['name' => 'Invoiced', 'values' => hqa_align($months, $rev), 'area' => true, 'color' => '#234b63'],
        ['name' => 'Collected', 'values' => hqa_align($months, $pay), 'color' => '#c98a2b'],
    ], ['money' => true]) ?>
  </div>
  <div class="card">
    <h3>HQ health</h3>
    <table class="t">
      <tbody>
        <tr><td>Credit limit</td><td class="num mono-num"><?= e(money($kpi['credit_limit'])) ?></td></tr>
        <tr><td>Open orders</td><td class="num mono-num"><?= e(money($kpi['open_orders'])) ?></td></tr>
        <tr><td>Avg score</td><td class="num mono-num"><?= number_format((float)$kpi['avg_score'], 1) ?></td></tr>
        <tr><td>Reward balance</td><td class="num mono-num"><?= number_format((float)$kpi['reward_balance'], 0) ?></td></tr>
        <tr><td>Pending orders</td><td class="num mono-num"><?= $pendingOrders ?></td></tr>
      </tbody>
    </table>
  </div>
</div>

<div class="spacer"></div>
<div class="grid" style="grid-template-columns:1fr 1fr 1fr">
  <div class="card"><h3>Dealer categories</h3><?= $catSlices ? chart_pie($catSlices, ['donut' => true, 'fmt' => fn($v) => (string)(int)$v]) : '<p class="muted">No dealers yet.</p>' ?></div>
  <div class="card"><h3>Risk mix</h3><?= $riskSlices ? chart_pie($riskSlices, ['donut' => true, 'fmt' => fn($v) => (string)(int)$v]) : '<p class="muted">No risk data yet.</p>' ?></div>
  <div class="card"><h3>Outstanding ageing</h3><?= chart_pie($ageSlices, ['donut' => true, 'fmt' => 'chart_inr']) ?></div>
</div>

<div class="spacer"></div>
<div class="card table-scroll">
  <h3>Top dealers</h3>
  <table class="t">
    <thead><tr><th>Dealer</th><th>Category</th><th>Risk</th><th class="num">Sales</th><th class="num">Outstanding</th><th class="num">Overdue</th></tr></thead>
    <tbody>
    <?php foreach ($topDealers as $r): ?>
      <tr>
        <td><a href="dealer.php?id=<?= (int)$r['id'] ?>"><?= e($r['business_name']) ?></a><div class="small muted"><?= e($r['dealer_code']) ?></div></td>
        <td><?= category_pill($r['category']) ?></td>
        <td><?= risk_pill($r['risk_level']) ?></td>
        <td class="num mono-num"><?= e(money($r['sales'])) ?></td>
        <td class="num mono-num"><?= e(money($r['outstanding'])) ?></td>
        <td class="num mono-num debit"><?= e(money($r['overdue_amount'])) ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$topDealers): ?><tr><td colspan="6" class="muted">No dealer data yet.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div>

<?php if ($hqRows): ?>
<div class="spacer"></div>
<div class="card table-scroll">
  <h3>Headquarter comparison</h3>
  <table class="t">
    <thead><tr><th>HQ</th><th class="num">Dealers</th><th class="num">FY revenue</th><th class="num">Outstanding</th><th class="num">Overdue</th></tr></thead>
    <tbody>
    <?php foreach ($hqRows as $r): ?>
      <tr>
        <td><strong><?= e($r['hq_name']) ?></strong><div class="small muted"><?= e($r['hq_code']) ?></div></td>
        <td class="num"><?= (int)$r['dealers'] ?></td>
        <td class="num mono-num"><?= e(money($r['revenue'])) ?></td>
        <td class="num mono-num"><?= e(money($r['outstanding'])) ?></td>
        <td class="num mono-num debit"><?= e(money($r['overdue'])) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
<?php view_foot();
