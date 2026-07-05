<?php
/** Dealer — refer another dealer and earn bonus credits on approval. */
declare(strict_types=1);
define('REALM', 'dealer');
require __DIR__ . '/../../app/shared/bootstrap.php';
require SHARED_PATH . '/view.php';

$u = require_dealer();
$did = (int) current_dealer()['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $r = referral_create($did, post('name'), post('mobile'), post('business'), post('notes'));
    flash_set($r['ok'] ? 'success' : 'error', $r['ok'] ? 'Referral submitted! You earn credits once it is approved.' : $r['reason']);
    redirect('referrals.php');
}

$bonus = (int) setting_get('referral_bonus_credits', '500');
$mine = q('SELECT * FROM referrals WHERE referrer_dealer_id = ? ORDER BY id DESC', [$did])->fetchAll();
$earned = (int) q_val("SELECT COALESCE(SUM(bonus_credits),0) FROM referrals WHERE referrer_dealer_id = ? AND status='approved'", [$did]);

view_head([
    'title' => 'Refer & Earn', 'subtitle' => 'Earn ' . number_format($bonus) . ' reward credits per approved dealer',
    'realm' => 'dealer', 'user' => $u['name'], 'nav' => dealer_nav('refer'),
]);
?>
<div class="grid" style="grid-template-columns:1fr 1.5fr">
  <div class="card">
    <h3>Refer a dealer</h3>
    <p class="small muted">Know a shop that should join Dream Field? Refer them — when our team approves and onboards them, you earn <strong><?= number_format($bonus) ?> credits</strong>.</p>
    <form method="post">
      <?= csrf_field() ?>
      <label class="fld"><span class="lab">Dealer name *</span><input name="name" required></label>
      <label class="fld"><span class="lab">Business name</span><input name="business"></label>
      <label class="fld"><span class="lab">Mobile *</span><input name="mobile" inputmode="numeric" required></label>
      <label class="fld"><span class="lab">Notes</span><input name="notes" maxlength="300"></label>
      <button class="btn">Submit referral</button>
    </form>
  </div>
  <div class="card table-scroll">
    <div class="row-between"><h3 style="margin:0">My referrals</h3><span class="pill gold"><?= number_format($earned) ?> credits earned</span></div>
    <table class="t" style="margin-top:10px">
      <thead><tr><th>Referred</th><th>Mobile</th><th>Status</th><th class="num">Bonus</th><th>Date</th></tr></thead>
      <tbody>
      <?php if (!$mine): ?><tr><td colspan="5" class="muted">No referrals yet.</td></tr>
      <?php else: foreach ($mine as $r): ?>
        <tr><td><strong><?= e($r['referred_name']) ?></strong><div class="small muted"><?= e($r['referred_business'] ?: '') ?></div></td>
          <td class="small muted"><?= e($r['referred_mobile']) ?></td>
          <td><?= status_pill($r['status']) ?></td>
          <td class="num mono-num"><?= $r['status']==='approved' ? number_format((int)$r['bonus_credits']) : '—' ?></td>
          <td class="small muted"><?= e(date('d M Y', strtotime($r['created_at']))) ?></td></tr>
      <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php view_foot();
