<?php
/** Admin — review dealer referrals; approval awards the referrer bonus credits. */
declare(strict_types=1);
define('REALM', 'admin');
require __DIR__ . '/../../app/shared/bootstrap.php';
require SHARED_PATH . '/view.php';

$a = require_perm('referral.view');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $r = referral_decide((int) post('referral_id'), post('action') === 'approve', (int) $a['id']);
    flash_set($r['ok'] ? 'success' : 'error',
        $r['ok'] ? (($r['approved'] ?? false) ? ('Approved — ' . number_format($r['bonus']) . ' credits awarded.') : 'Referral rejected.') : $r['reason']);
    redirect('referrals.php');
}

$pending = q("SELECT r.*, d.business_name, d.dealer_code FROM referrals r JOIN dealers d ON d.id=r.referrer_dealer_id WHERE r.status='pending' ORDER BY r.id", [])->fetchAll();
$recent  = q("SELECT r.*, d.business_name FROM referrals r JOIN dealers d ON d.id=r.referrer_dealer_id WHERE r.status<>'pending' ORDER BY r.id DESC LIMIT 25", [])->fetchAll();
$bonus = (int) setting_get('referral_bonus_credits', '500');

view_head([
    'title' => 'Referrals', 'subtitle' => count($pending) . ' pending · ' . number_format($bonus) . ' credits per approval',
    'realm' => 'admin', 'user' => $a['name'], 'nav' => admin_nav('referrals'),
]);
?>
<div class="card table-scroll">
  <h3>Pending referrals</h3>
  <table class="t">
    <thead><tr><th>Referred dealer</th><th>Mobile</th><th>Referred by</th><th>Action</th></tr></thead>
    <tbody>
    <?php if (!$pending): ?><tr><td colspan="4" class="muted">Nothing pending.</td></tr>
    <?php else: foreach ($pending as $r): ?>
      <tr>
        <td><strong><?= e($r['referred_name']) ?></strong><div class="small muted"><?= e($r['referred_business'] ?: '') ?><?= $r['notes'] ? ' · ' . e($r['notes']) : '' ?></div></td>
        <td class="small muted"><?= e($r['referred_mobile']) ?></td>
        <td><a href="dealer.php?id=<?= (int)$r['referrer_dealer_id'] ?>"><?= e($r['business_name']) ?></a><div class="small muted"><?= e($r['dealer_code']) ?></div></td>
        <td style="display:flex;gap:6px">
          <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="approve"><input type="hidden" name="referral_id" value="<?= (int)$r['id'] ?>"><button class="btn sm">Approve</button></form>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="reject"><input type="hidden" name="referral_id" value="<?= (int)$r['id'] ?>"><button class="btn sm ghost">Reject</button></form>
        </td>
      </tr>
    <?php endforeach; endif; ?>
    </tbody>
  </table>
</div>
<div class="spacer"></div>
<div class="card table-scroll">
  <h3>Decided</h3>
  <table class="t">
    <thead><tr><th>Referred</th><th>By</th><th>Status</th><th class="num">Bonus</th></tr></thead>
    <tbody>
    <?php foreach ($recent as $r): ?>
      <tr><td><?= e($r['referred_name']) ?></td><td><?= e($r['business_name']) ?></td><td><?= status_pill($r['status']) ?></td>
        <td class="num mono-num"><?= $r['status']==='approved' ? number_format((int)$r['bonus_credits']) : '—' ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$recent): ?><tr><td colspan="4" class="muted">No history.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div>
<?php view_foot();
