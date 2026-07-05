<?php
/** Admin — schemes / trade promotions (create, track, ROI). */
declare(strict_types=1);
define('REALM', 'admin');
require __DIR__ . '/../../app/shared/bootstrap.php';
require SHARED_PATH . '/view.php';

$a = require_perm('scheme.manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');
    if (in_array($action, ['add', 'edit'], true)) {
        $type = post('scheme_type') === 'value' ? 'value' : 'units';
        $vals = [
            post('name'), post('description'), $type,
            $type === 'units' ? max(1, (int) post('target_units')) : null,
            $type === 'value' ? (float) post('target_value') : null,
            max(0, (int) post('reward_credits')),
            post('product_id') ? (int) post('product_id') : null,
            post('category') ?: null,
            post('scope_category') ?: null,
            post('start_date'), post('end_date'), post('active') === '1' ? 1 : 0,
        ];
        if ($action === 'add') {
            q('INSERT INTO schemes (name,description,scheme_type,target_units,target_value,reward_credits,product_id,category,scope_category,start_date,end_date,active) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)', $vals);
            audit_log('scheme.add', 'scheme', (int) db()->lastInsertId(), null, post('name'));
            flash_set('success', 'Scheme created.');
        } else {
            $vals[] = (int) post('scheme_id');
            q('UPDATE schemes SET name=?,description=?,scheme_type=?,target_units=?,target_value=?,reward_credits=?,product_id=?,category=?,scope_category=?,start_date=?,end_date=?,active=? WHERE id=?', $vals);
            audit_log('scheme.edit', 'scheme', (int) post('scheme_id'));
            flash_set('success', 'Scheme updated.');
        }
    } elseif ($action === 'toggle') {
        q('UPDATE schemes SET active = 1 - active WHERE id = ?', [(int) post('scheme_id')]);
        flash_set('success', 'Scheme visibility toggled.');
    } elseif ($action === 'delete') {
        $sid = (int) post('scheme_id');
        if (q_val('SELECT id FROM scheme_awards WHERE scheme_id = ? LIMIT 1', [$sid])) {
            flash_set('error', 'Scheme has awards — disable it instead of deleting.');
        } else {
            q('DELETE FROM schemes WHERE id = ?', [$sid]);
            audit_log('scheme.delete', 'scheme', $sid);
            flash_set('info', 'Scheme deleted.');
        }
    }
    redirect('schemes.php');
}

$detail = ($sid = (int) get('id')) ? q_one('SELECT * FROM schemes WHERE id = ?', [$sid]) : null;
$editing = ($eid = (int) get('edit')) ? q_one('SELECT * FROM schemes WHERE id = ?', [$eid]) : null;
$schemes = q('SELECT s.*, (SELECT COUNT(*) FROM scheme_awards w WHERE w.scheme_id=s.id) awarded,
              (SELECT COALESCE(SUM(credits),0) FROM scheme_awards w WHERE w.scheme_id=s.id) credits_paid
              FROM schemes s ORDER BY s.active DESC, s.end_date DESC')->fetchAll();
$products = q('SELECT id, name FROM products ORDER BY name')->fetchAll();
$cats = ['Seeds', 'Fertilisers', 'Crop Protection', 'Equipment'];

view_head([
    'title' => 'Schemes', 'subtitle' => 'Trade promotions, progress tracking & ROI',
    'realm' => 'admin', 'user' => $a['name'], 'nav' => admin_nav('schemes'),
]);

// Scheme detail (ROI + awards)
if ($detail):
    $awards = q('SELECT w.*, d.business_name, d.dealer_code FROM scheme_awards w JOIN dealers d ON d.id=w.dealer_id WHERE w.scheme_id=? ORDER BY w.awarded_at DESC', [$sid])->fetchAll();
    $roi = q_val('SELECT COALESCE(SUM(credits),0) FROM scheme_awards WHERE scheme_id=?', [$sid]);
    ?>
    <p><a class="small" href="schemes.php">← All schemes</a></p>
    <div class="card">
      <div class="row-between"><h3 style="margin:0"><?= e($detail['name']) ?></h3>
        <?= (int)$detail['active']===1 ? '<span class="pill ok">Active</span>' : '<span class="pill muted">Inactive</span>' ?></div>
      <p class="muted small"><?= e($detail['description']) ?></p>
      <p class="small">Window <?= e(date('d M Y', strtotime($detail['start_date']))) ?> – <?= e(date('d M Y', strtotime($detail['end_date']))) ?>
        · Reward <strong><?= (int)$detail['reward_credits'] ?> credits</strong>
        · <?= $detail['scheme_type']==='units' ? ((int)$detail['target_units'].' units') : money($detail['target_value']) ?> target
        <?php if ($detail['scope_category']): ?> · <?= e($detail['scope_category']) ?>+ only<?php endif; ?></p>
      <div class="alert info small">ROI so far: <strong><?= number_format((int)$roi) ?> credits</strong> awarded to <?= count($awards) ?> dealers.</div>
      <table class="t">
        <thead><tr><th>Dealer</th><th class="num">Credits</th><th>Awarded</th></tr></thead>
        <tbody>
        <?php if (!$awards): ?><tr><td colspan="3" class="muted">No dealers have completed this scheme yet.</td></tr>
        <?php else: foreach ($awards as $w): ?>
          <tr><td><a href="dealer.php?id=<?= (int)$w['dealer_id'] ?>"><?= e($w['business_name']) ?></a></td>
            <td class="num mono-num"><?= number_format((int)$w['credits']) ?></td>
            <td class="muted small"><?= e(date('d M Y', strtotime($w['awarded_at']))) ?></td></tr>
        <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
    <?php view_foot(); return;
endif;
?>
<div class="grid" style="grid-template-columns:1fr 1.3fr">
  <div class="card">
    <h3><?= $editing ? 'Edit scheme' : 'Create scheme' ?></h3>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="<?= $editing ? 'edit' : 'add' ?>">
      <?php if ($editing): ?><input type="hidden" name="scheme_id" value="<?= (int)$editing['id'] ?>"><?php endif; ?>
      <label class="fld"><span class="lab">Name</span><input name="name" value="<?= e($editing['name'] ?? '') ?>" required></label>
      <label class="fld"><span class="lab">Description (shown to dealers)</span><input name="description" value="<?= e($editing['description'] ?? '') ?>"></label>
      <div class="grid c2">
        <label class="fld"><span class="lab">Type</span>
          <select name="scheme_type"><option value="units" <?= ($editing['scheme_type'] ?? '')==='units'?'selected':'' ?>>Units bought</option><option value="value" <?= ($editing['scheme_type'] ?? '')==='value'?'selected':'' ?>>Purchase value</option></select></label>
        <label class="fld"><span class="lab">Reward credits</span><input name="reward_credits" inputmode="numeric" value="<?= e($editing['reward_credits'] ?? '') ?>" required></label>
        <label class="fld"><span class="lab">Target units</span><input name="target_units" inputmode="numeric" value="<?= e($editing['target_units'] ?? '') ?>"></label>
        <label class="fld"><span class="lab">Target value (₹)</span><input name="target_value" inputmode="decimal" value="<?= e($editing['target_value'] ?? '') ?>"></label>
        <label class="fld"><span class="lab">Specific product (units)</span>
          <select name="product_id"><option value="">Any</option><?php foreach ($products as $p): ?><option value="<?= (int)$p['id'] ?>" <?= (int)($editing['product_id'] ?? 0)===(int)$p['id']?'selected':'' ?>><?= e($p['name']) ?></option><?php endforeach; ?></select></label>
        <label class="fld"><span class="lab">Category filter</span>
          <select name="category"><option value="">Any</option><?php foreach ($cats as $c): ?><option <?= ($editing['category'] ?? '')===$c?'selected':'' ?>><?= $c ?></option><?php endforeach; ?></select></label>
        <label class="fld"><span class="lab">Eligibility (min tier)</span>
          <select name="scope_category"><option value="">All dealers</option><?php foreach (['Developing','Growth','Preferred','Premium'] as $c): ?><option <?= ($editing['scope_category'] ?? '')===$c?'selected':'' ?>><?= $c ?></option><?php endforeach; ?></select></label>
        <label class="fld"><span class="lab">Active</span><select name="active"><option value="1" <?= (!$editing || (int)$editing['active']===1)?'selected':'' ?>>Yes</option><option value="0" <?= ($editing && (int)$editing['active']===0)?'selected':'' ?>>No</option></select></label>
        <label class="fld"><span class="lab">Start date</span><input type="date" name="start_date" value="<?= e($editing['start_date'] ?? date('Y-m-01')) ?>" required></label>
        <label class="fld"><span class="lab">End date</span><input type="date" name="end_date" value="<?= e($editing['end_date'] ?? date('Y-m-t')) ?>" required></label>
      </div>
      <button class="btn"><?= $editing ? 'Save scheme' : 'Create scheme' ?></button>
      <?php if ($editing): ?> <a class="btn ghost" href="schemes.php">Cancel</a><?php endif; ?>
    </form>
  </div>

  <div class="card table-scroll">
    <table class="t">
      <thead><tr><th>Scheme</th><th>Window</th><th class="num">Reward</th><th class="num">Awarded</th><th></th></tr></thead>
      <tbody>
      <?php if (!$schemes): ?><tr><td colspan="5" class="muted">No schemes yet.</td></tr>
      <?php else: foreach ($schemes as $s): ?>
        <tr>
          <td><a href="schemes.php?id=<?= (int)$s['id'] ?>"><strong><?= e($s['name']) ?></strong></a>
            <div class="small muted"><?= $s['scheme_type']==='units' ? ((int)$s['target_units'].' units') : money($s['target_value']) ?><?= (int)$s['active']===1?'':' · hidden' ?></div></td>
          <td class="small muted"><?= e(date('d M', strtotime($s['start_date']))) ?>–<?= e(date('d M', strtotime($s['end_date']))) ?></td>
          <td class="num mono-num"><?= (int)$s['reward_credits'] ?></td>
          <td class="num"><?= (int)$s['awarded'] ?> · <?= number_format((int)$s['credits_paid']) ?>cr</td>
          <td style="display:flex;gap:6px">
            <a class="btn sm ghost" href="schemes.php?edit=<?= (int)$s['id'] ?>">Edit</a>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="scheme_id" value="<?= (int)$s['id'] ?>"><button class="btn sm ghost"><?= (int)$s['active']===1?'Hide':'Show' ?></button></form>
          </td>
        </tr>
      <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php view_foot();
