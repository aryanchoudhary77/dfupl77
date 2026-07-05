<?php
/** Dealer profile — upload/replace profile photo. */
declare(strict_types=1);
define('REALM', 'dealer');
require __DIR__ . '/../../app/shared/bootstrap.php';
require SHARED_PATH . '/view.php';

$u = require_dealer();
$d = current_dealer();
$did = (int) $d['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (post('action') === 'photo' && !empty($_FILES['photo']['tmp_name']) && is_uploaded_file($_FILES['photo']['tmp_name'])) {
        $f = $_FILES['photo'];
        $info = @getimagesize($f['tmp_name']);
        $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        if ($f['size'] > 2 * 1024 * 1024) {
            flash_set('error', 'Image must be 2 MB or smaller.');
        } elseif (!$info || !isset($allowed[$info['mime']])) {
            flash_set('error', 'Please upload a JPG, PNG or WebP image.');
        } else {
            $ext = $allowed[$info['mime']];
            $fname = 'dealer_' . $did . '.' . $ext;
            // remove any previous photo with a different extension
            foreach (['jpg', 'png', 'webp'] as $e) {
                if ($e !== $ext) { @unlink(STORAGE_PATH . '/photos/dealer_' . $did . '.' . $e); }
            }
            if (move_uploaded_file($f['tmp_name'], STORAGE_PATH . '/photos/' . $fname)) {
                q('UPDATE dealers SET photo_path = ? WHERE id = ?', [$fname, $did]);
                audit_log('dealer.photo', 'dealer', $did, null, $fname);
                flash_set('success', 'Profile photo updated.');
            } else {
                flash_set('error', 'Could not save the image. Check storage permissions.');
            }
        }
    }
    redirect('profile.php');
}

view_head([
    'title' => 'My profile', 'subtitle' => $d['business_name'] . ' · ' . $d['dealer_code'],
    'realm' => 'dealer', 'user' => $u['name'], 'nav' => dealer_nav(''),
]);
?>
<div class="grid" style="grid-template-columns:1fr 1.6fr">
  <div class="card" style="text-align:center">
    <h3>Profile photo</h3>
    <?= dealer_avatar($did, 'avatar lg') ?>
    <form method="post" enctype="multipart/form-data" style="margin-top:14px">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="photo">
      <label class="fld"><span class="lab">Upload (JPG/PNG/WebP, ≤2MB)</span><input type="file" name="photo" accept="image/png,image/jpeg,image/webp" required></label>
      <button class="btn sm">Save photo</button>
    </form>
    <p class="small muted" style="margin-top:8px">Your photo appears on the monthly leaderboard.</p>
  </div>
  <div class="card">
    <h3>Business details</h3>
    <table class="t"><tbody>
      <tr><td class="muted">Business</td><td><?= e($d['business_name']) ?></td></tr>
      <tr><td class="muted">Owner</td><td><?= e($d['owner_name']) ?></td></tr>
      <tr><td class="muted">Dealer code</td><td><?= e($d['dealer_code']) ?></td></tr>
      <tr><td class="muted">Category</td><td><?= category_pill($d['category']) ?></td></tr>
      <tr><td class="muted">State / District</td><td><?= e($d['state']) ?><?= $d['district'] ? ' · ' . e($d['district']) : '' ?></td></tr>
      <tr><td class="muted">GSTIN</td><td><?= e($d['gstin'] ?: '—') ?></td></tr>
      <tr><td class="muted">Mobile</td><td><?= e($d['mobile']) ?></td></tr>
    </tbody></table>
    <p class="small muted" style="margin-top:10px">To change business details, contact your Dream Field representative.</p>
  </div>
</div>
<?php view_foot();
