<?php
/** Admin — Reward catalogue management + redemption fulfilment. */
declare(strict_types=1);
define('REALM', 'admin');
require __DIR__ . '/../../app/shared/bootstrap.php';
require SHARED_PATH . '/view.php';

$a = require_admin();
$tab = get('tab') === 'redemptions' ? 'redemptions' : 'catalogue';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');

    if (in_array($action, ['add', 'edit', 'toggle', 'delete'], true)) {
        require_perm('reward.manage');
        if ($action === 'add' || $action === 'edit') {
            $fields = [
                post('name'), post('category'), post('description'), post('image'),
                max(0, (int) post('credit_cost')), (int) post('inventory'),
                post('min_category') ?: null, post('redemption_rules'), post('active') === '1' ? 1 : 0,
            ];
            if ($action === 'add') {
                q('INSERT INTO rewards (name,category,description,image,credit_cost,inventory,min_category,redemption_rules,active) VALUES (?,?,?,?,?,?,?,?,?)', $fields);
                audit_log('reward.add', 'reward', (int) db()->lastInsertId(), null, post('name'));
                flash_set('success', 'Reward added.');
            } else {
                $rid = (int) post('reward_id');
                $fields[] = $rid;
                q('UPDATE rewards SET name=?,category=?,description=?,image=?,credit_cost=?,inventory=?,min_category=?,redemption_rules=?,active=? WHERE id=?', $fields);
                audit_log('reward.edit', 'reward', $rid, null, post('name'));
                flash_set('success', 'Reward updated.');
            }
        } elseif ($action === 'toggle') {
            $rid = (int) post('reward_id');
            q('UPDATE rewards SET active = 1 - active WHERE id = ?', [$rid]);
            audit_log('reward.toggle', 'reward', $rid);
            flash_set('success', 'Reward visibility toggled.');
        } elseif ($action === 'delete') {
            $rid = (int) post('reward_id');
            if (q_val('SELECT id FROM redemptions WHERE reward_id = ? LIMIT 1', [$rid])) {
                flash_set('error', 'Reward has redemptions — disable it instead of deleting.');
            } else {
                q('DELETE FROM rewards WHERE id = ?', [$rid]);
                audit_log('reward.delete', 'reward', $rid);
                flash_set('info', 'Reward deleted.');
            }
        }
        redirect('rewards.php?tab=catalogue');
    }

    if ($action === 'process') {
        require_perm('reward.fulfil');
        $res = process_redemption((int) post('redemption_id'), post('status'), (int) $a['id'], [
            'voucher_code' => post('voucher_code') ?: null, 'tracking_no' => post('tracking_no') ?: null,
        ]);
        flash_set($res['ok'] ? 'success' : 'error', $res['ok'] ? 'Redemption updated.' : $res['reason']);
        redirect('rewards.php?tab=redemptions');
    }
}

$editing = ($eid = (int) get('edit')) ? q_one('SELECT * FROM rewards WHERE id = ?', [$eid]) : null;
$rewards = q('SELECT * FROM rewards ORDER BY category, credit_cost', [])->fetchAll();
$redemptions = q(
    'SELECT r.*, d.business_name, d.dealer_code FROM redemptions r JOIN dealers d ON d.id = r.dealer_id ORDER BY r.id DESC LIMIT 100',
    []
)->fetchAll();
$cats = ['Vouchers', 'Electronics', 'Appliances', 'Merchandise', 'Fuel', 'Tours', 'Gifts', 'Company Benefits'];

view_head([
    'title' => 'Rewards', 'subtitle' => 'Catalogue and redemption fulfilment',
    'realm' => 'admin', 'user' => $a['name'], 'nav' => admin_nav('rewards'),
]);
?>
<div style="display:flex;gap:8px;margin-bottom:14px">
  <a class="pill <?= $tab==='catalogue'?'gold':'muted' ?>" href="rewards.php?tab=catalogue">Catalogue</a>
  <a class="pill <?= $tab==='redemptions'?'gold':'muted' ?>" href="rewards.php?tab=redemptions">Redemptions</a>
</div>

<?php if ($tab === 'catalogue'): ?>
  <?php if (admin_can('reward.manage')): ?>
  <div class="card">
    <h3><?= $editing ? 'Edit reward' : 'Add reward' ?></h3>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="<?= $editing ? 'edit' : 'add' ?>">
      <?php if ($editing): ?><input type="hidden" name="reward_id" value="<?= (int)$editing['id'] ?>"><?php endif; ?>
      <div class="grid c3">
        <label class="fld"><span class="lab">Name</span><input name="name" value="<?= e($editing['name'] ?? '') ?>" required></label>
        <label class="fld"><span class="lab">Category</span>
          <select name="category"><?php foreach ($cats as $c): ?><option <?= ($editing['category'] ?? '')===$c?'selected':'' ?>><?= $c ?></option><?php endforeach; ?></select></label>
        <label class="fld"><span class="lab">Credit cost</span><input name="credit_cost" inputmode="numeric" value="<?= e($editing['credit_cost'] ?? '') ?>" required></label>
        <label class="fld"><span class="lab">Inventory (-1 = unlimited)</span><input name="inventory" inputmode="numeric" value="<?= e($editing['inventory'] ?? '-1') ?>"></label>
        <label class="fld"><span class="lab">Min category (tier gate)</span>
          <select name="min_category"><option value="">Any</option><?php foreach (['Developing','Growth','Preferred','Premium'] as $c): ?><option <?= ($editing['min_category'] ?? '')===$c?'selected':'' ?>><?= $c ?></option><?php endforeach; ?></select></label>
        <label class="fld"><span class="lab">Image URL</span><input name="image" value="<?= e($editing['image'] ?? '') ?>"></label>
      </div>
      <label class="fld"><span class="lab">Description</span><input name="description" value="<?= e($editing['description'] ?? '') ?>"></label>
      <label class="fld"><span class="lab">Redemption rules</span><input name="redemption_rules" value="<?= e($editing['redemption_rules'] ?? '') ?>"></label>
      <label class="fld"><span class="lab">Active</span><select name="active"><option value="1" <?= (!$editing || (int)$editing['active']===1)?'selected':'' ?>>Yes</option><option value="0" <?= ($editing && (int)$editing['active']===0)?'selected':'' ?>>No</option></select></label>
      <button class="btn"><?= $editing ? 'Save reward' : 'Add reward' ?></button>
      <?php if ($editing): ?> <a class="btn ghost" href="rewards.php?tab=catalogue">Cancel</a><?php endif; ?>
    </form>
  </div>
  <div class="spacer"></div>
  <?php endif; ?>

  <div class="card table-scroll">
    <table class="t">
      <thead><tr><th>Reward</th><th>Category</th><th class="num">Cost</th><th class="num">Stock</th><th>Gate</th><th>Status</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($rewards as $r): ?>
        <tr>
          <td><strong><?= e($r['name']) ?></strong></td>
          <td class="small muted"><?= e($r['category']) ?></td>
          <td class="num mono-num"><?= number_format((int)$r['credit_cost']) ?></td>
          <td class="num"><?= (int)$r['inventory'] < 0 ? '∞' : (int)$r['inventory'] ?></td>
          <td class="small muted"><?= e($r['min_category'] ?: '—') ?></td>
          <td><?= (int)$r['active']===1 ? '<span class="pill ok">Active</span>' : '<span class="pill muted">Hidden</span>' ?></td>
          <td style="display:flex;gap:6px">
            <?php if (admin_can('reward.manage')): ?>
            <a class="btn sm ghost" href="rewards.php?tab=catalogue&edit=<?= (int)$r['id'] ?>">Edit</a>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="reward_id" value="<?= (int)$r['id'] ?>"><button class="btn sm ghost"><?= (int)$r['active']===1?'Hide':'Show' ?></button></form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>

<?php else: ?>
  <div class="card table-scroll">
    <table class="t">
      <thead><tr><th>Ref</th><th>Dealer</th><th>Reward</th><th class="num">Credits</th><th>Status</th><th>Fulfil</th></tr></thead>
      <tbody>
      <?php if (!$redemptions): ?><tr><td colspan="6" class="muted">No redemptions.</td></tr>
      <?php else: foreach ($redemptions as $r): ?>
        <tr>
          <td><strong><?= e($r['redemption_no']) ?></strong><div class="small muted"><?= e(date('d M', strtotime($r['created_at']))) ?></div></td>
          <td><a href="dealer.php?id=<?= (int)$r['dealer_id'] ?>"><?= e($r['business_name']) ?></a>
            <?php if ($r['shipping_addr']): ?><div class="small muted"><?= e($r['shipping_name']) ?> · <?= e($r['shipping_addr']) ?></div><?php endif; ?></td>
          <td><?= e($r['reward_name']) ?></td>
          <td class="num mono-num"><?= number_format((int)$r['credit_cost']) ?></td>
          <td><?= status_pill($r['status']==='requested'?'pending':($r['status']==='issued'?'verified':$r['status'])) ?></td>
          <td>
            <?php if (!in_array($r['status'],['issued','cancelled'],true) && admin_can('reward.fulfil')): ?>
            <form method="post" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="process">
              <input type="hidden" name="redemption_id" value="<?= (int)$r['id'] ?>">
              <select name="status" style="width:auto;padding:6px">
                <option value="approved">Approve</option>
                <option value="processing">Processing</option>
                <option value="issued">Issue / Ship</option>
                <option value="cancelled">Cancel (refund)</option>
              </select>
              <input name="voucher_code" placeholder="Voucher" style="width:110px;padding:6px">
              <input name="tracking_no" placeholder="Tracking" style="width:110px;padding:6px">
              <button class="btn sm">Apply</button>
            </form>
            <?php else: ?><span class="small muted"><?= e($r['voucher_code'] ?: ($r['tracking_no'] ?: '—')) ?></span><?php endif; ?>
          </td>
        </tr>
      <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
<?php endif;
view_foot();
