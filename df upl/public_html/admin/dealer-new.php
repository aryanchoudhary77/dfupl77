<?php
/** Admin — create a new dealer (auto code + temp password). */
declare(strict_types=1);
define('REALM', 'admin');
require __DIR__ . '/../../app/shared/bootstrap.php';
require SHARED_PATH . '/view.php';

$a = require_perm('dealer.create');
$hqs = q('SELECT id, hq_code, name FROM headquarters ORDER BY hq_code')->fetchAll();
$created = null;
$error = null;
$old = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $old = $_POST;
    $res = create_dealer([
        'business_name' => post('business_name'), 'owner_name' => post('owner_name'),
        'mobile' => post('mobile'), 'email' => post('email'),
        'gstin' => strtoupper(post('gstin')), 'pan' => strtoupper(post('pan')),
        'agri_licence_no' => post('agri_licence_no'), 'dealer_type' => post('dealer_type'),
        'state' => post('state'), 'territory' => post('territory'), 'district' => post('district'),
        'pincode' => post('pincode'), 'address' => post('address'),
        'category' => post('category'), 'pricing_group' => post('pricing_group') ?: 'default',
        'headquarter_id' => post('headquarter_id'),
        'credit_limit' => (float) post('credit_limit'), 'baseline_limit' => (float) post('baseline_limit'),
        'opening_credits' => (int) post('opening_credits'), 'relationship_score' => (int) post('relationship_score'),
        'outstanding' => (float) post('outstanding'),
    ], (int) $a['id']);
    if ($res['ok']) {
        $created = $res;
    } else {
        $error = $res['reason'];
    }
}

$o = static fn(string $k) => e($old[$k] ?? '');

view_head([
    'title' => 'New dealer', 'subtitle' => 'Create a dealer account and owner login',
    'realm' => 'admin', 'user' => $a['name'], 'nav' => admin_nav('dealers'),
]);

if ($created): ?>
  <div class="alert success">
    Dealer <strong><?= e($created['dealer_code']) ?></strong> created.
    Owner login mobile <strong><?= e($created['mobile']) ?></strong>, one-time temp password
    <strong style="font-family:monospace"><?= e($created['temp_password']) ?></strong>
    (also sent by SMS/email). The dealer must reset it on first login.
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <a class="btn" href="dealer.php?id=<?= (int)$created['dealer_id'] ?>">Open dealer profile</a>
    <a class="btn gold" href="import.php?dealer_id=<?= (int)$created['dealer_id'] ?>">Import order/payment history</a>
    <a class="btn ghost" href="dealer-new.php">Create another</a>
  </div>
<?php else: ?>
  <?php if ($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?>
  <form method="post" class="card">
    <?= csrf_field() ?>
    <div class="grid c2">
      <label class="fld"><span class="lab">Business name *</span><input name="business_name" value="<?= $o('business_name') ?>" required></label>
      <label class="fld"><span class="lab">Owner name *</span><input name="owner_name" value="<?= $o('owner_name') ?>" required></label>
      <label class="fld"><span class="lab">Mobile * (login)</span><input name="mobile" value="<?= $o('mobile') ?>" required></label>
      <label class="fld"><span class="lab">Email</span><input name="email" type="email" value="<?= $o('email') ?>"></label>
      <label class="fld"><span class="lab">GSTIN</span><input name="gstin" value="<?= $o('gstin') ?>"></label>
      <label class="fld"><span class="lab">PAN</span><input name="pan" value="<?= $o('pan') ?>"></label>
      <label class="fld"><span class="lab">Agri-input licence no.</span><input name="agri_licence_no" value="<?= $o('agri_licence_no') ?>"></label>
      <label class="fld"><span class="lab">Dealer type</span><input name="dealer_type" placeholder="Distributor / Retailer" value="<?= $o('dealer_type') ?>"></label>
      <label class="fld"><span class="lab">State *</span><input name="state" value="<?= $o('state') ?>" required></label>
      <label class="fld"><span class="lab">Territory</span><input name="territory" value="<?= $o('territory') ?>"></label>
      <label class="fld"><span class="lab">District</span><input name="district" value="<?= $o('district') ?>"></label>
      <label class="fld"><span class="lab">Pincode</span><input name="pincode" value="<?= $o('pincode') ?>"></label>
    </div>
    <label class="fld"><span class="lab">Address</span><input name="address" value="<?= $o('address') ?>"></label>
    <div class="grid c3">
      <label class="fld"><span class="lab">Headquarter</span>
        <select name="headquarter_id"><option value="">— unassigned —</option><?php foreach ($hqs as $h): ?><option value="<?= (int)$h['id'] ?>" <?= ($old['headquarter_id']??'')==$h['id']?'selected':'' ?>><?= e($h['hq_code'].' · '.$h['name']) ?></option><?php endforeach; ?></select></label>
      <label class="fld"><span class="lab">Category</span>
        <select name="category"><?php foreach (['New','Developing','Growth','Preferred','Premium'] as $c): ?><option <?= ($old['category']??'')===$c?'selected':'' ?>><?= $c ?></option><?php endforeach; ?></select></label>
      <label class="fld"><span class="lab">Pricing group</span>
        <select name="pricing_group"><?php foreach (['default','growth','preferred','premium'] as $g): ?><option <?= ($old['pricing_group']??'')===$g?'selected':'' ?>><?= $g ?></option><?php endforeach; ?></select></label>
      <label class="fld"><span class="lab">Credit limit (₹)</span><input name="credit_limit" inputmode="decimal" value="<?= $o('credit_limit') ?>"></label>
      <label class="fld"><span class="lab">Baseline limit (₹) — thin history</span><input name="baseline_limit" inputmode="decimal" value="<?= $o('baseline_limit') ?>"></label>
      <label class="fld"><span class="lab">Opening reward credits</span><input name="opening_credits" inputmode="numeric" value="<?= $o('opening_credits') ?>"></label>
      <label class="fld"><span class="lab">Opening outstanding (₹)</span><input name="outstanding" inputmode="decimal" value="<?= $o('outstanding') ?>"></label>
    </div>
    <p class="small muted">Relationship score, category and risk are recomputed automatically once you import history. You can override them on the dealer profile.</p>
    <button class="btn">Create dealer</button>
  </form>
<?php endif;
view_foot();
