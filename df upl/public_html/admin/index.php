<?php
/** Admin intelligence dashboard. */
declare(strict_types=1);
define('REALM', 'admin');
require __DIR__ . '/../../app/shared/bootstrap.php';
require SHARED_PATH . '/view.php';

$a = require_admin();
[$scopeSql, $scopeArgs] = hq_scope('d');

$net = q(
    "SELECT
        COUNT(*) dealers,
        SUM(status='active') active,
        COALESCE(SUM(outstanding),0) outstanding,
        COALESCE(SUM(outstanding+open_order_value),0) exposure,
        COALESCE(SUM(credit_limit),0) limits,
        COALESCE(SUM(overdue_amount),0) overdue,
        COALESCE(AVG(points_balance),0) avg_points
     FROM dealers d WHERE $scopeSql", $scopeArgs
)->fetch();

$pendingOrders   = (int) q_val("SELECT COUNT(*) FROM orders o JOIN dealers d ON d.id=o.dealer_id WHERE o.status='pending' AND $scopeSql", $scopeArgs);
$pendingPayments = (int) q_val("SELECT COUNT(*) FROM payments p JOIN dealers d ON d.id=p.dealer_id WHERE p.status='pending' AND $scopeSql", $scopeArgs);
$pendingLimits   = (int) q_val("SELECT COUNT(*) FROM credit_limit_changes WHERE status='pending'");
$pendingReferral = (int) q_val("SELECT COUNT(*) FROM referrals WHERE status='pending'");

$risky = q(
    "SELECT id, dealer_code, business_name, risk_level, outstanding, overdue_amount, credit_limit
       FROM dealers d WHERE risk_level IN('red','yellow') AND $scopeSql ORDER BY FIELD(risk_level,'red','yellow'), overdue_amount DESC LIMIT 8", $scopeArgs
)->fetchAll();

$nearLimit = q(
    "SELECT id, dealer_code, business_name, credit_limit, outstanding, open_order_value
       FROM dealers d
      WHERE credit_limit > 0 AND (outstanding+open_order_value)/credit_limit >= 0.8 AND $scopeSql
      ORDER BY (outstanding+open_order_value)/credit_limit DESC LIMIT 8", $scopeArgs
)->fetchAll();

$period = date('Y-m');
$board = leaderboard($period, 5, admin_hq_id());

view_head([
    'title' => 'Network overview',
    'subtitle' => 'Signed in as ' . $a['name'] . ' · ' . ucfirst(str_replace('_', ' ', $a['role'])),
    'realm' => 'admin', 'user' => $a['name'], 'nav' => admin_nav('dashboard'),
]);

if ($pendingOrders + $pendingPayments + $pendingLimits + $pendingReferral > 0):
    echo '<div class="alert info">Awaiting you: '
        . '<a href="orders.php">' . $pendingOrders . ' orders</a>, '
        . '<a href="payments.php">' . $pendingPayments . ' payments</a>, '
        . $pendingLimits . ' credit approvals, '
        . '<a href="referrals.php">' . $pendingReferral . ' referrals</a>.</div>';
endif;
?>
<div class="grid c4">
  <div class="card stat accent"><div class="label">Network outstanding</div><div class="value mono-num"><?= e(money($net['outstanding'])) ?></div><div class="meta">exposure <?= e(money($net['exposure'])) ?></div></div>
  <div class="card stat"><div class="label">Overdue (network)</div><div class="value mono-num"><?= e(money($net['overdue'])) ?></div><div class="meta">across all dealers</div></div>
  <div class="card stat"><div class="label">Active dealers</div><div class="value mono-num"><?= (int)$net['active'] ?> / <?= (int)$net['dealers'] ?></div><div class="meta">credit granted <?= e(money($net['limits'])) ?></div></div>
  <div class="card stat"><div class="label">Avg reward credits</div><div class="value mono-num"><?= number_format((float)$net['avg_points'], 0) ?></div><div class="meta">average across all dealers</div></div>
</div>

<div class="spacer"></div>
<div class="card">
  <div class="row-between"><h3 style="margin:0">🏆 Top sellers · <?= e(date('F Y', strtotime($period . '-01'))) ?></h3>
    <a class="small" href="settings.php">Reward settings →</a></div>
  <?php if (!$board): ?>
    <p class="muted small" style="margin-top:8px">No sales recorded this month yet.</p>
  <?php else: $top = $board[0]; ?>
    <div class="row-between" style="margin-top:12px;gap:16px;flex-wrap:wrap">
      <div style="display:flex;align-items:center;gap:14px">
        <?= dealer_avatar((int)$top['id'], 'avatar lg') ?>
        <div>
          <div class="small muted">#1 this month</div>
          <div class="serif" style="font-size:22px"><a href="dealer.php?id=<?= (int)$top['id'] ?>"><?= e($top['business_name']) ?></a></div>
          <div class="small muted"><?= e($top['state']) ?> · <?= category_pill($top['category']) ?></div>
        </div>
      </div>
      <div style="text-align:right"><div class="value mono-num" style="font-size:26px"><?= e(money($top['sales'])) ?></div>
        <div class="small muted">wins <?= number_format((int)setting_get('leaderboard_reward_credits','350')) ?> credits</div></div>
    </div>
    <table class="t" style="margin-top:14px">
      <tbody>
      <?php foreach (array_slice($board, 1) as $i => $r): ?>
        <tr><td style="width:40px">#<?= $i + 2 ?></td>
          <td><a href="dealer.php?id=<?= (int)$r['id'] ?>"><?= e($r['business_name']) ?></a></td>
          <td class="num mono-num"><?= e(money($r['sales'])) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<div class="spacer"></div>
<div class="grid" style="grid-template-columns:1fr 1fr">
  <div class="card table-scroll">
    <h3>Risk watchlist</h3>
    <table class="t">
      <thead><tr><th>Dealer</th><th>Risk</th><th class="num">Overdue</th><th class="num">Outstanding</th></tr></thead>
      <tbody>
      <?php if (!$risky): ?><tr><td colspan="4" class="muted">No elevated-risk dealers.</td></tr>
      <?php else: foreach ($risky as $r): ?>
        <tr><td><a href="dealer.php?id=<?= (int)$r['id'] ?>"><?= e($r['business_name']) ?></a><div class="small muted"><?= e($r['dealer_code']) ?></div></td>
          <td><?= risk_pill($r['risk_level']) ?></td>
          <td class="num mono-num debit"><?= e(money($r['overdue_amount'])) ?></td>
          <td class="num mono-num"><?= e(money($r['outstanding'])) ?></td></tr>
      <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
  <div class="card table-scroll">
    <h3>Near credit limit (≥80%)</h3>
    <table class="t">
      <thead><tr><th>Dealer</th><th class="num">Used</th><th class="num">Limit</th></tr></thead>
      <tbody>
      <?php if (!$nearLimit): ?><tr><td colspan="3" class="muted">None near their limit.</td></tr>
      <?php else: foreach ($nearLimit as $r): $used=(float)$r['outstanding']+(float)$r['open_order_value']; $pct=round($used/max(1,(float)$r['credit_limit'])*100); ?>
        <tr><td><a href="dealer.php?id=<?= (int)$r['id'] ?>"><?= e($r['business_name']) ?></a><div class="small muted"><?= e($r['dealer_code']) ?> · <?= $pct ?>%</div></td>
          <td class="num mono-num"><?= e(money($used)) ?></td>
          <td class="num mono-num"><?= e(money($r['credit_limit'])) ?></td></tr>
      <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php view_foot();
