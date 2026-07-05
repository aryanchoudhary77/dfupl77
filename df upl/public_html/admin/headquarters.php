<?php
/** Admin (super) — manage headquarters: dealers, manager, per-HQ UPI/QR. */
declare(strict_types=1);
define('REALM', 'admin');
require __DIR__ . '/../../app/shared/bootstrap.php';
require SHARED_PATH . '/view.php';

$a = require_perm('headquarter.manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');
    if ($action === 'add' || $action === 'edit') {
        $vals = [strtoupper(post('hq_code')), post('name'), post('region'), post('state'), post('address'), post('upi_id') ?: null,
                 post('manager_admin_id') ? (int) post('manager_admin_id') : null];
        if ($action === 'add') {
            q('INSERT INTO headquarters (hq_code,name,region,state,address,upi_id,manager_admin_id,created_by) VALUES (?,?,?,?,?,?,?,?)',
                array_merge($vals, [(int) $a['id']]));
            $hqId = (int) db()->lastInsertId();
            audit_log('hq.create', 'headquarter', $hqId, null, post('name'));
        } else {
            $hqId = (int) post('hq_id');
            q('UPDATE headquarters SET hq_code=?,name=?,region=?,state=?,address=?,upi_id=?,manager_admin_id=? WHERE id=?',
                array_merge($vals, [$hqId]));
            audit_log('hq.edit', 'headquarter', $hqId);
        }
        // keep the manager's scope in sync
        if (post('manager_admin_id')) {
            q('UPDATE admin_users SET headquarter_id=? WHERE id=?', [$hqId, (int) post('manager_admin_id')]);
        }
        flash_set('success', 'Headquarter saved.');
    } elseif ($action === 'upload_qr') {
        $hqId = (int) post('hq_id');
        if (!empty($_FILES['qr']['tmp_name']) && is_uploaded_file($_FILES['qr']['tmp_name'])) {
            $info = @getimagesize($_FILES['qr']['tmp_name']);
            $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
            if ($info && isset($allowed[$info['mime']]) && $_FILES['qr']['size'] <= 2 * 1024 * 1024) {
                $fname = 'hq_' . $hqId . '.' . $allowed[$info['mime']];
                move_uploaded_file($_FILES['qr']['tmp_name'], STORAGE_PATH . '/qr/' . $fname);
                q('UPDATE headquarters SET qr_path=? WHERE id=?', [$fname, $hqId]);
                audit_log('hq.qr', 'headquarter', $hqId);
                flash_set('success', 'HQ QR updated.');
            } else {
                flash_set('error', 'Upload a JPG/PNG/WebP under 2 MB.');
            }
        }
    }
    redirect('headquarters.php');
}

$editing = ($eid = (int) get('edit')) ? q_one('SELECT * FROM headquarters WHERE id = ?', [$eid]) : null;
$hqs = q('SELECT h.*, (SELECT COUNT(*) FROM dealers d WHERE d.headquarter_id=h.id) dealers,
          (SELECT name FROM admin_users m WHERE m.id=h.manager_admin_id) manager_name
          FROM headquarters h ORDER BY h.hq_code')->fetchAll();
$managers = q("SELECT id, name, email FROM admin_users WHERE role='hq_manager' AND is_active=1 ORDER BY name")->fetchAll();

view_head(['title' => 'Headquarters', 'subtitle' => count($hqs) . ' headquarters · each dealer belongs to one HQ',
    'realm' => 'admin', 'user' => $a['name'], 'nav' => admin_nav('headquarters')]);
?>
<div class="grid" style="grid-template-columns:1fr 1.4fr">
  <div class="card">
    <h3><?= $editing ? 'Edit headquarter' : 'Add headquarter' ?></h3>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="<?= $editing ? 'edit' : 'add' ?>">
      <?php if ($editing): ?><input type="hidden" name="hq_id" value="<?= (int)$editing['id'] ?>"><?php endif; ?>
      <div class="grid c2">
        <label class="fld"><span class="lab">HQ code</span><input name="hq_code" value="<?= e($editing['hq_code'] ?? '') ?>" required></label>
        <label class="fld"><span class="lab">Name</span><input name="name" value="<?= e($editing['name'] ?? '') ?>" required></label>
        <label class="fld"><span class="lab">Region</span><input name="region" value="<?= e($editing['region'] ?? '') ?>"></label>
        <label class="fld"><span class="lab">State</span><input name="state" value="<?= e($editing['state'] ?? '') ?>"></label>
      </div>
      <label class="fld"><span class="lab">Address</span><input name="address" value="<?= e($editing['address'] ?? '') ?>"></label>
      <label class="fld"><span class="lab">HQ manager</span>
        <select name="manager_admin_id"><option value="">— none —</option>
          <?php foreach ($managers as $m): ?><option value="<?= (int)$m['id'] ?>" <?= (int)($editing['manager_admin_id'] ?? 0)===(int)$m['id']?'selected':'' ?>><?= e($m['name'] . ' (' . $m['email'] . ')') ?></option><?php endforeach; ?>
        </select></label>
      <label class="fld"><span class="lab">UPI ID for collections (optional override)</span><input name="upi_id" value="<?= e($editing['upi_id'] ?? '') ?>" placeholder="hqwest@upi"></label>
      <button class="btn"><?= $editing ? 'Save' : 'Add headquarter' ?></button>
      <?php if ($editing): ?> <a class="btn ghost" href="headquarters.php">Cancel</a><?php endif; ?>
    </form>
    <?php if ($editing): ?>
      <hr class="sep">
      <h3>Payment QR</h3>
      <div style="display:flex;gap:14px;align-items:center">
        <img src="qr.php?hq_id=<?= (int)$editing['id'] ?>" alt="HQ QR" style="width:120px;height:120px;border:1px solid var(--line);border-radius:8px;object-fit:contain;background:#fff">
        <form method="post" enctype="multipart/form-data">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="upload_qr">
          <input type="hidden" name="hq_id" value="<?= (int)$editing['id'] ?>">
          <label class="fld" style="margin:0"><span class="lab">Upload UPI QR (PNG/JPG)</span><input type="file" name="qr" accept="image/png,image/jpeg,image/webp" required></label>
          <button class="btn sm" style="margin-top:8px">Upload QR</button>
        </form>
      </div>
    <?php endif; ?>
  </div>
  <div class="card table-scroll">
    <h3>Headquarters</h3>
    <table class="t">
      <thead><tr><th>HQ</th><th>Region</th><th>Manager</th><th class="num">Dealers</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($hqs as $h): ?>
        <tr>
          <td><strong><?= e($h['name']) ?></strong><div class="small muted"><?= e($h['hq_code']) ?><?= $h['upi_id'] ? ' · ' . e($h['upi_id']) : '' ?></div></td>
          <td class="small muted"><?= e($h['region'] ?: '—') ?><?= $h['state'] ? ' · ' . e($h['state']) : '' ?></td>
          <td class="small"><?= e($h['manager_name'] ?: '—') ?></td>
          <td class="num"><?= (int)$h['dealers'] ?></td>
          <td><a class="btn sm ghost" href="headquarters.php?edit=<?= (int)$h['id'] ?>">Edit</a></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$hqs): ?><tr><td colspan="5" class="muted">No headquarters yet.</td></tr><?php endif; ?>
      </tbody>
    </table>
    <p class="small muted" style="margin-top:10px">Assign a dealer to an HQ from the dealer's profile. HQ managers only see their own HQ's dealers, orders and payments.</p>
  </div>
</div>
<?php view_foot();
