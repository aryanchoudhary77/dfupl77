<?php
/** Admin — editable engagement settings (leaderboard + referral rewards). */
declare(strict_types=1);
define('REALM', 'admin');
require __DIR__ . '/../../app/shared/bootstrap.php';
require SHARED_PATH . '/view.php';

$a = require_role(['admin']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    setting_set('leaderboard_reward_credits', (string) max(0, (int) post('leaderboard_reward_credits')), (int) $a['id']);
    setting_set('referral_bonus_credits', (string) max(0, (int) post('referral_bonus_credits')), (int) $a['id']);
    flash_set('success', 'Settings saved.');
    redirect('settings.php');
}

$lb = (int) setting_get('leaderboard_reward_credits', '350');
$rf = (int) setting_get('referral_bonus_credits', '500');

view_head(['title' => 'Settings', 'subtitle' => 'Engagement & reward configuration',
    'realm' => 'admin', 'user' => $a['name'], 'nav' => admin_nav('dashboard')]);
?>
<div class="card" style="max-width:520px">
  <form method="post">
    <?= csrf_field() ?>
    <label class="fld"><span class="lab">Monthly top-seller reward (credits)</span><input name="leaderboard_reward_credits" inputmode="numeric" value="<?= $lb ?>"></label>
    <label class="fld"><span class="lab">Referral bonus (credits per approved dealer)</span><input name="referral_bonus_credits" inputmode="numeric" value="<?= $rf ?>"></label>
    <button class="btn">Save settings</button>
  </form>
</div>
<?php view_foot();
