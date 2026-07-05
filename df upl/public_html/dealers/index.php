<?php
/** Dealer dashboard — finance snapshot + usage meter + leaderboard + targets/schemes. */
declare(strict_types=1);
define('REALM', 'dealer');
require __DIR__ . '/../../app/shared/bootstrap.php';
require SHARED_PATH . '/view.php';
require SHARED_PATH . '/charts.php';

$u = require_dealer();
$d = current_dealer();
$did = (int) $d['id'];

$available  = available_credit($did);
$limit      = effective_credit_limit($d);
$used       = (float) $d['outstanding'] + (float) $d['open_order_value'];
$util       = $limit > 0 ? min(100, round($used / $limit * 100)) : 0;
$ageing     = ledger_ageing($did);

$fyStart = (date('n') >= 4 ? date('Y') : date('Y') - 1) . '-04-01';
$lifetime = (float) q_val('SELECT COALESCE(SUM(total),0) FROM invoices WHERE dealer_id = ?', [$did]);
$fyToDate = (float) q_val('SELECT COALESCE(SUM(total),0) FROM invoices WHERE dealer_id = ? AND invoice_date >= ?', [$did, $fyStart]);

$counts = q(
    "SELECT SUM(status='pending') pending, SUM(status='approved') approved,
            SUM(status='processing') processing, SUM(status='completed') completed
     FROM orders WHERE dealer_id = ?",
    [$did]
)->fetch();

$recent  = q('SELECT * FROM orders WHERE dealer_id = ? ORDER BY id DESC LIMIT 6', [$did])->fetchAll();
$tp      = target_progress($did);
$schemes = active_schemes_for($d);
$period  = date('Y-m');
$hqId    = !empty($d['headquarter_id']) ? (int) $d['headquarter_id'] : null;
$board   = leaderboard($period, 5, $hqId);
$myRank  = dealer_month_rank($did, $period, $hqId);
$terr    = territory_rank($did);
$lbReward = (int) setting_get('leaderboard_reward_credits', '350');

view_head([
    'title' => 'Welcome, ' . $d['business_name'],
    'subtitle' => 'Account ' . $d['dealer_code'] . ' · ' . $d['category'] . ' dealer',
    'realm' => 'dealer', 'user' => $u['name'], 'nav' => dealer_nav('dashboard'),
]);
echo chart_styles();

$alerts = [];
if ((int) $d['overdue_flag'] === 1) {
    $alerts[] = ['error', 'Payment overdue: ' . money($d['overdue_amount']) . '. New orders are blocked until dues are cleared.'];
}
if ($limit > 0 && $util >= 85) {
    $alerts[] = ['warn', 'You have used ' . $util . '% of your credit limit. Available: ' . money($available) . '.'];
}
foreach ($alerts as [$t, $m]) {
    echo '<div class="alert ' . $t . '">' . e($m) . '</div>';
}
?>

<div class="grid c4">
  <div class="card stat accent"><div class="label">Available Credit</div><div class="value mono-num"><?= e(money($available)) ?></div><div class="meta">Limit <?= e(money($limit)) ?> · used <?= $util ?>%</div></div>
  <div class="card stat"><div class="label">Outstanding</div><div class="value mono-num"><?= e(money($d['outstanding'])) ?></div><div class="meta"><?php if ((float)$d['overdue_amount'] > 0): ?><span class="pill bad">Overdue <?= e(money($d['overdue_amount'])) ?></span><?php else: ?>No overdue dues<?php endif; ?></div></div>
  <div class="card stat"><div class="label">Purchases (FY)</div><div class="value mono-num"><?= e(money($fyToDate)) ?></div><div class="meta">Lifetime <?= e(money($lifetime)) ?></div></div>
  <div class="card stat"><div class="label">Reward Credits</div><div class="value mono-num"><?= number_format((int)$d['points_balance']) ?></div><div class="meta"><a href="rewards.php">Redeem →</a> · never expire</div></div>
</div>

<div class="spacer"></div>
<div class="grid c3">
  <div class="card" style="text-align:center">
    <h3>Credit limit usage</h3>
    <?= chart_progress((float)$util, money($used) . ' used') ?>
    <div class="small muted" style="margin-top:6px">
      Limit <strong><?= e(money($limit)) ?></strong> · Available <strong style="color:var(--ok)"><?= e(money($available)) ?></strong>
    </div>
  </div>
  <div class="card">
    <h3>Outstanding ageing</h3>
    <table class="t"><tbody>
      <tr><td>0–30 days</td><td class="num mono-num"><?= e(money($ageing['0-30'])) ?></td></tr>
      <tr><td>31–60 days</td><td class="num mono-num"><?= e(money($ageing['31-60'])) ?></td></tr>
      <tr><td>61–90 days</td><td class="num mono-num"><?= e(money($ageing['61-90'])) ?></td></tr>
      <tr><td>90+ days</td><td class="num mono-num debit"><?= e(money($ageing['90+'])) ?></td></tr>
    </tbody></table>
  </div>
  <div class="card">
    <h3>Orders</h3>
    <table class="t"><tbody>
      <tr><td>Pending</td><td class="num mono-num"><?= (int)($counts['pending'] ?? 0) ?></td></tr>
      <tr><td>Processing</td><td class="num mono-num"><?= (int)($counts['processing'] ?? 0) ?></td></tr>
      <tr><td>Completed</td><td class="num mono-num"><?= (int)($counts['completed'] ?? 0) ?></td></tr>
    </tbody></table>
    <a class="btn gold sm" style="margin-top:12px" href="catalogue.php">Place an order</a>
  </div>
</div>

<div class="spacer"></div>
<div class="grid" style="grid-template-columns:1.3fr 1fr">
  <div class="card">
    <div class="row-between"><h3 style="margin:0">🏆 Top sellers · <?= e(date('M Y', strtotime($period . '-01'))) ?></h3>
      <span class="pill gold">#1 wins <?= number_format($lbReward) ?> credits</span></div>
    <?php if (!$board): ?>
      <p class="muted small" style="margin-top:10px">Be the first to sell this month and top the board!</p>
    <?php else: $top = $board[0]; ?>
      <div style="display:flex;align-items:center;gap:14px;margin-top:12px">
        <?= dealer_avatar((int)$top['id'], 'avatar lg') ?>
        <div><div class="small muted">Leading this month</div>
          <div class="serif" style="font-size:20px"><?= e($top['business_name']) ?></div>
          <div class="small muted"><?= e(money($top['sales'])) ?> in sales</div></div>
      </div>
      <table class="t" style="margin-top:12px"><tbody>
      <?php foreach ($board as $i => $r): ?>
        <tr<?= (int)$r['id']===$did ? ' style="background:var(--green-50)"' : '' ?>>
          <td style="width:34px">#<?= $i + 1 ?></td>
          <td><?= e($r['business_name']) ?><?= (int)$r['id']===$did ? ' <span class="pill ok">You</span>' : '' ?></td>
          <td class="num mono-num"><?= e(money($r['sales'])) ?></td></tr>
      <?php endforeach; ?>
      </tbody></table>
    <?php endif; ?>
    <p class="small" style="margin-top:8px">
      <?php if ($myRank['rank'] > 0): ?>
        Your rank this month: <strong>#<?= $myRank['rank'] ?></strong> with <?= e(money($myRank['sales'])) ?>. Keep selling to climb! 🚀
      <?php else: ?>
        You haven't sold yet this month — place an order to enter the leaderboard.
      <?php endif; ?>
    </p>
  </div>
  <div class="card">
    <h3>Your standing</h3>
    <?php if ($terr['state']): ?>
      <div class="stat" style="padding:0">
        <div class="label">Territory rank · <?= e($terr['state']) ?></div>
        <div class="value mono-num">#<?= (int)$terr['rank'] ?> <span class="small muted" style="font-size:14px">of <?= (int)$terr['total'] ?></span></div>
        <div class="meta">by 12-month sales (<?= e(money($terr['sales'] ?? 0)) ?>)</div>
      </div>
      <hr class="sep">
    <?php endif; ?>
    <div class="row-between"><span class="muted small">Dealer category</span><?= category_pill($d['category']) ?></div>
    <div class="row-between" style="margin-top:8px"><span class="muted small">Reward credits</span><strong class="mono-num"><?= number_format((int)$d['points_balance']) ?></strong></div>
    <a class="btn ghost sm" style="margin-top:14px" href="referrals.php">Refer a dealer, earn credits →</a>
  </div>
</div>

<div class="spacer"></div>
<div class="grid" style="grid-template-columns:1fr 1.4fr">
  <div class="card">
    <h3>Monthly target · <?= e(date('M Y', strtotime($tp['period'] . '-01'))) ?></h3>
    <?php if ($tp['has_target']): ?>
      <div class="row-between" style="align-items:flex-end">
        <div><div class="value mono-num" style="font-size:26px"><?= e(money($tp['achieved'])) ?></div>
          <div class="small muted">of <?= e(money($tp['target'])) ?> target</div></div>
        <div class="mono-num" style="font-size:24px;color:var(--green)"><?= $tp['pct'] ?>%</div>
      </div>
      <div class="bar" style="margin-top:10px"><span style="width:<?= $tp['pct'] ?>%"></span></div>
      <?php if ($tp['pct'] >= 100): ?><p class="small" style="color:var(--ok);margin-top:8px">🎯 Target achieved — great month!</p>
      <?php else: ?><p class="small muted" style="margin-top:8px"><?= e(money($tp['target'] - $tp['achieved'])) ?> to go.</p><?php endif; ?>
    <?php else: ?>
      <p class="muted small">No target set for this month yet.</p>
    <?php endif; ?>
  </div>
  <div class="card">
    <h3>Active schemes</h3>
    <?php if (!$schemes): ?>
      <p class="muted small">No schemes running right now. Check back next season.</p>
    <?php else: foreach ($schemes as $row): $s = $row['scheme']; $p = $row['progress']; ?>
      <div style="margin-bottom:14px">
        <div class="row-between"><strong><?= e($s['name']) ?></strong><span class="pill gold"><?= (int)$s['reward_credits'] ?> credits</span></div>
        <div class="small muted" style="margin:3px 0 6px"><?= e($s['description']) ?></div>
        <div class="bar"><span style="width:<?= $p['pct'] ?>%"></span></div>
        <div class="small muted" style="margin-top:5px">
          <?php if ($p['is_units']): ?><?= number_format($p['achieved']) ?> / <?= number_format($p['target']) ?> units<?php else: ?><?= e(money($p['achieved'])) ?> / <?= e(money($p['target'])) ?><?php endif; ?>
          · <?= $p['pct'] ?>%
          <?php if ($p['awarded']): ?><span class="pill ok">Earned ✓</span><?php elseif ($p['completed']): ?><span class="pill ok">Completing…</span><?php endif; ?>
        </div>
      </div>
    <?php endforeach; endif; ?>
  </div>
</div>

<div class="spacer"></div>
<div class="card">
  <div class="row-between"><h3 style="margin:0">Recent orders</h3><a class="small" href="orders.php">View all →</a></div>
  <div class="table-scroll" style="margin-top:10px">
  <table class="t">
    <thead><tr><th>Order</th><th>Date</th><th>Status</th><th class="num">Amount</th><th></th></tr></thead>
    <tbody>
    <?php if (!$recent): ?>
      <tr><td colspan="5" class="muted">No orders yet. <a href="catalogue.php">Browse the catalogue</a>.</td></tr>
    <?php else: foreach ($recent as $o): ?>
      <tr>
        <td><strong><?= e($o['order_no']) ?></strong></td>
        <td class="muted"><?= e(date('d M Y', strtotime($o['created_at']))) ?></td>
        <td><?= status_pill($o['status']) ?></td>
        <td class="num mono-num"><?= e(money($o['total'])) ?></td>
        <td class="num"><a class="small" href="catalogue.php?reorder=<?= (int)$o['id'] ?>">Reorder</a></td>
      </tr>
    <?php endforeach; endif; ?>
    </tbody>
  </table>
  </div>
</div>
<?php view_foot();
