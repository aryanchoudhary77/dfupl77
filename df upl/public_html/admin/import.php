<?php
/** Admin — CSV historical import wizard (validate → preview → commit / rollback). */
declare(strict_types=1);
define('REALM', 'admin');
require __DIR__ . '/../../app/shared/bootstrap.php';

$a = require_perm('dealer.edit');

// Template download (before any HTML).
if (($t = get('template')) && isset(IMPORT_COLUMNS[$t])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="dreafield_' . $t . '_template.csv"');
    echo import_template($t);
    exit;
}

require SHARED_PATH . '/view.php';

$dealerId = (int) (get('dealer_id') ?: post('dealer_id'));
$dealer = $dealerId ? q_one('SELECT * FROM dealers WHERE id = ?', [$dealerId]) : null;
$preview = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');

    if ($action === 'preview' && $dealer) {
        $type = post('type') === 'payments' ? 'payments' : 'orders';
        if (!empty($_FILES['file']['tmp_name']) && is_uploaded_file($_FILES['file']['tmp_name'])) {
            $rows = parse_csv($_FILES['file']['tmp_name']);
            $res = validate_import($type, $dealerId, $rows);
            $_SESSION['import_preview'] = [
                'dealer_id' => $dealerId, 'type' => $type,
                'valid' => $res['valid'], 'errors' => $res['errors'],
                'filename' => $_FILES['file']['name'] ?? 'upload.csv',
            ];
            redirect('import.php?dealer_id=' . $dealerId);
        }
        flash_set('error', 'Please choose a CSV file.');
        redirect('import.php?dealer_id=' . $dealerId);
    }

    if ($action === 'commit') {
        $p = $_SESSION['import_preview'] ?? null;
        if ($p && (int) $p['dealer_id'] === $dealerId && $p['valid']) {
            $res = commit_import($dealerId, $p['type'], $p['valid'], (int) $a['id'], $p['filename']);
            if ($res['ok']) {
                apply_relationship_score($dealerId);
                unset($_SESSION['import_preview']);
                flash_set('success', 'Imported ' . $res['inserted'] . ' rows (batch #' . $res['batch_id'] . '). Score recomputed.');
            } else {
                flash_set('error', $res['reason']);
            }
        }
        redirect('import.php?dealer_id=' . $dealerId);
    }

    if ($action === 'discard') {
        unset($_SESSION['import_preview']);
        redirect('import.php?dealer_id=' . $dealerId);
    }

    if ($action === 'rollback') {
        $res = rollback_import((int) post('batch_id'), (int) $a['id']);
        flash_set($res['ok'] ? 'success' : 'error', $res['ok'] ? 'Batch rolled back.' : $res['reason']);
        redirect('import.php?dealer_id=' . $dealerId);
    }
}

if (isset($_SESSION['import_preview']) && (int) $_SESSION['import_preview']['dealer_id'] === $dealerId) {
    $preview = $_SESSION['import_preview'];
}
$batches = $dealer ? q('SELECT * FROM import_batches WHERE dealer_id = ? ORDER BY id DESC LIMIT 10', [$dealerId])->fetchAll() : [];

view_head([
    'title' => 'Bulk Transactions',
    'subtitle' => $dealer ? ($dealer['dealer_code'] . ' · ' . $dealer['business_name']) : 'Select a dealer',
    'realm' => 'admin', 'user' => $a['name'], 'nav' => admin_nav('dealers'),
]);

if (!$dealer): ?>
  <div class="card"><p class="muted">Open a dealer and choose <strong>Bulk transactions</strong>, or append <code>?dealer_id=</code>.</p>
  <a class="btn ghost sm" href="dealers.php">Browse dealers</a></div>
<?php view_foot(); return; endif; ?>

<p><a class="small" href="dealer.php?id=<?= $dealerId ?>">← Back to <?= e($dealer['business_name']) ?></a></p>

<?php if ($preview): ?>
  <div class="card">
    <h3>Preview — <?= e(ucfirst($preview['type'])) ?> · <?= e($preview['filename']) ?></h3>
    <p class="small">
      <span class="pill ok"><?= count($preview['valid']) ?> valid</span>
      <?php if ($preview['errors']): ?><span class="pill bad"><?= count($preview['errors']) ?> errors</span><?php endif; ?>
    </p>
    <?php if ($preview['errors']): ?>
      <div class="alert error small"><strong>Rows skipped:</strong>
        <ul style="margin:6px 0 0;padding-left:18px">
          <?php foreach (array_slice($preview['errors'], 0, 30) as $er): ?><li>Row <?= (int)$er['row'] ?>: <?= e($er['msg']) ?></li><?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>
    <div class="table-scroll" style="margin-top:10px">
      <table class="t">
        <thead><tr><?php foreach (IMPORT_COLUMNS[$preview['type']] as $c): ?><th><?= e($c) ?></th><?php endforeach; ?></tr></thead>
        <tbody>
          <?php foreach (array_slice($preview['valid'], 0, 50) as $r): ?>
            <tr><?php foreach (IMPORT_COLUMNS[$preview['type']] as $c): ?><td class="small"><?= e($r[$c] ?? '') ?></td><?php endforeach; ?></tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div style="display:flex;gap:8px;margin-top:14px">
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="commit"><input type="hidden" name="dealer_id" value="<?= $dealerId ?>"><button class="btn" <?= $preview['valid'] ? '' : 'disabled' ?>>Commit <?= count($preview['valid']) ?> rows</button></form>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="discard"><input type="hidden" name="dealer_id" value="<?= $dealerId ?>"><button class="btn ghost">Discard</button></form>
    </div>
  </div>
<?php else: ?>
  <div class="grid" style="grid-template-columns:1fr 1fr">
    <div class="card">
      <h3>Upload a CSV</h3>
      <form method="post" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="preview">
        <input type="hidden" name="dealer_id" value="<?= $dealerId ?>">
        <label class="fld"><span class="lab">Data type</span>
          <select name="type"><option value="orders">Previous orders / invoices</option><option value="payments">Previous payments</option></select></label>
        <label class="fld"><span class="lab">CSV file</span><input type="file" name="file" accept=".csv" required></label>
        <button class="btn">Validate &amp; preview</button>
      </form>
      <hr class="sep">
      <p class="small muted">Download a template:
        <a href="import.php?template=orders">orders</a> · <a href="import.php?template=payments">payments</a></p>
    </div>
    <div class="card">
      <h3>Bulk past transactions</h3>
      <table class="t">
        <thead><tr><th>Batch</th><th>Type</th><th class="num">Rows</th><th>Status</th><th></th></tr></thead>
        <tbody>
        <?php if (!$batches): ?><tr><td colspan="5" class="muted">No imports yet.</td></tr>
        <?php else: foreach ($batches as $b): ?>
          <tr>
            <td>#<?= (int)$b['id'] ?><div class="small muted"><?= e(date('d M Y', strtotime($b['created_at']))) ?></div></td>
            <td class="small"><?= e($b['import_type']) ?></td>
            <td class="num"><?= (int)$b['inserted'] ?></td>
            <td><?= status_pill($b['status']==='committed'?'verified':'cancelled') ?></td>
            <td><?php if ($b['status']==='committed'): ?>
              <form method="post" onsubmit="return confirm('Roll back this import?')"><?= csrf_field() ?><input type="hidden" name="action" value="rollback"><input type="hidden" name="dealer_id" value="<?= $dealerId ?>"><input type="hidden" name="batch_id" value="<?= (int)$b['id'] ?>"><button class="btn sm ghost">Rollback</button></form>
            <?php endif; ?></td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>
<?php endif;
view_foot();
