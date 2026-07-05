<?php
/** Dealer Reward Store — balance, history, browse & redeem. Credits never expire. */
declare(strict_types=1);
define('REALM', 'dealer');
require __DIR__ . '/../../app/shared/bootstrap.php';
require SHARED_PATH . '/view.php';

$u = require_dealer();
$d = current_dealer();
$did = (int) $d['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (post('action') === 'redeem') {
        $res = redeem_reward($did, (int) post('reward_id'), [
            'shipping_name' => post('shipping_name') ?: $d['owner_name'],
            'shipping_addr' => post('shipping_addr') ?: $d['address'],
        ]);
        flash_set($res['ok'] ? 'success' : 'error',
            $res['ok'] ? ('Redeemed! Request ' . $res['redemption_no'] . ' is being processed.') : $res['reason']);
        redirect('rewards.php');
    }
}

$rewards = q('SELECT * FROM rewards WHERE active = 1 ORDER BY category, credit_cost', [])->fetchAll();
$history = q('SELECT * FROM redemptions WHERE dealer_id = ? ORDER BY id DESC LIMIT 20', [$did])->fetchAll();
$ledger  = q('SELECT * FROM points_ledger WHERE dealer_id = ? ORDER BY id DESC LIMIT 30', [$did])->fetchAll();
$earned   = (int) q_val("SELECT COALESCE(SUM(points),0) FROM points_ledger WHERE dealer_id = ? AND points > 0", [$did]);
$redeemed = (int) q_val("SELECT COALESCE(-SUM(points),0) FROM points_ledger WHERE dealer_id = ? AND points < 0", [$did]);

$byCat = [];
foreach ($rewards as $r) { $byCat[$r['category']][] = $r; }

view_head([
    'title' => 'Reward Store',
    'subtitle' => $d['category'] . ' dealer · reward credits never expire',
    'realm' => 'dealer', 'user' => $u['name'], 'nav' => dealer_nav('rewards'),
]);

$bal = (int) $d['points_balance'];
$rank = CATEGORY_RANK[$d['category']] ?? 1;
?>
<div class="grid c3">
  <div class="card stat"><div class="label">Credits earned</div><div class="value mono-num" style="color:var(--ok)"><?= number_format($earned) ?></div><div class="meta">purchases, bonuses, schemes</div></div>
  <div class="card stat"><div class="label">Credits redeemed</div><div class="value mono-num"><?= number_format($redeemed) ?></div><div class="meta">vouchers, rewards</div></div>
  <div class="card stat accent"><div class="label">Current balance</div><div class="value mono-num"><?= number_format($bal) ?></div><div class="meta">available to redeem</div></div>
</div>

<?php foreach ($byCat as $cat => $items): ?>
  <h3 style="margin:20px 0 10px"><?= e($cat) ?></h3>
  <div class="grid c3">
    <?php foreach ($items as $r):
      $cost = (int) $r['credit_cost'];
      $locked = !empty($r['min_category']) && $rank < (CATEGORY_RANK[$r['min_category']] ?? 1);
      $oos = (int) $r['inventory'] === 0;
      $afford = $bal >= $cost;
    ?>
      <div class="card">
        <div class="row-between"><strong><?= e($r['name']) ?></strong><span class="pill gold mono-num"><?= number_format($cost) ?></span></div>
        <?php if ($r['description']): ?><p class="small muted" style="margin:8px 0"><?= e($r['description']) ?></p><?php endif; ?>
        <p class="small muted">
          <?php if ($r['min_category']): ?><span class="pill muted"><?= e($r['min_category']) ?>+ only</span> <?php endif; ?>
          <?php if ((int)$r['inventory'] >= 0): ?><?= (int)$r['inventory'] ?> in stock<?php else: ?>Available<?php endif; ?>
        </p>
        <?php if ($locked): ?>
          <button class="btn ghost sm" disabled>Locked (<?= e($r['min_category']) ?>+)</button>
        <?php elseif ($oos): ?>
          <button class="btn ghost sm" disabled>Out of stock</button>
        <?php else: ?>
          <details>
            <summary class="btn <?= $afford ? '' : 'ghost' ?> sm" style="list-style:none"><?= $afford ? 'Redeem' : 'Not enough credits' ?></summary>
            <?php if ($afford): ?>
            <form method="post" style="margin-top:10px">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="redeem">
              <input type="hidden" name="reward_id" value="<?= (int)$r['id'] ?>">
              <label class="fld" style="margin:6px 0"><span class="lab">Ship to (name)</span><input name="shipping_name" value="<?= e($d['owner_name']) ?>"></label>
              <label class="fld" style="margin:6px 0"><span class="lab">Address</span><input name="shipping_addr" value="<?= e($d['address']) ?>"></label>
              <button class="btn sm">Confirm redemption (<?= number_format($cost) ?> credits)</button>
            </form>
            <?php endif; ?>
          </details>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  </div>
<?php endforeach; ?>

<div class="spacer"></div>
<div class="grid" style="grid-template-columns:1fr 1fr">
  <div class="card table-scroll">
    <h3>Credit history</h3>
    <table class="t">
      <thead><tr><th>Date</th><th>Detail</th><th class="num">Credits</th></tr></thead>
      <tbody>
      <?php if (!$ledger): ?><tr><td colspan="3" class="muted">No credit activity yet.</td></tr>
      <?php else: foreach ($ledger as $l): $pos = (int)$l['points'] >= 0; ?>
        <tr><td class="small muted"><?= e(date('d M Y', strtotime($l['created_at']))) ?></td>
          <td class="small"><?= e($l['narration'] ?: ucfirst($l['type'])) ?></td>
          <td class="num mono-num <?= $pos ? 'credit' : 'debit' ?>"><?= ($pos ? '+' : '') . number_format((int)$l['points']) ?></td></tr>
      <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
  <div class="card table-scroll">
    <h3>My redemptions</h3>
    <table class="t">
      <thead><tr><th>Ref</th><th>Reward</th><th>Status</th><th>Voucher / Tracking</th></tr></thead>
      <tbody>
      <?php if (!$history): ?><tr><td colspan="4" class="muted">No redemptions yet.</td></tr>
      <?php else: foreach ($history as $h): ?>
        <tr><td><strong><?= e($h['redemption_no']) ?></strong></td>
          <td><?= e($h['reward_name']) ?></td>
          <td><?= status_pill($h['status']==='requested'?'pending':($h['status']==='issued'?'verified':$h['status'])) ?></td>
          <td class="small muted"><?= e($h['voucher_code'] ?: ($h['tracking_no'] ?: '—')) ?></td></tr>
      <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php view_foot();
