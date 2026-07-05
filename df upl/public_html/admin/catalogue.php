<?php
/** Admin — catalogue management. Curate which products are live (active) for dealers. */
declare(strict_types=1);
define('REALM', 'admin');
require __DIR__ . '/../../app/shared/bootstrap.php';
require SHARED_PATH . '/view.php';

$a = require_perm('catalogue.manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');

    if ($action === 'add' || $action === 'edit') {
        $vals = [
            strtoupper(post('sku')), post('name'), post('category') ?: null, post('season') ?: null,
            (float) post('mrp'), (float) post('base_price'), post('hsn_code') ?: null,
            (float) post('gst_rate'), (int) post('pack_size') ?: null, max(1, (int) post('moq')),
            post('active') === '1' ? 1 : 0,
        ];
        if ($action === 'add') {
            if (q_val('SELECT id FROM products WHERE sku = ?', [strtoupper(post('sku'))])) {
                flash_set('error', 'SKU already exists.');
            } else {
                q('INSERT INTO products (sku,name,category,season,mrp,base_price,hsn_code,gst_rate,pack_size,moq,active) VALUES (?,?,?,?,?,?,?,?,?,?,?)', $vals);
                audit_log('product.add', 'product', (int) db()->lastInsertId(), null, post('sku'));
                flash_set('success', 'Product added.');
            }
        } else {
            $vals[] = (int) post('product_id');
            q('UPDATE products SET sku=?,name=?,category=?,season=?,mrp=?,base_price=?,hsn_code=?,gst_rate=?,pack_size=?,moq=?,active=? WHERE id=?', $vals);
            audit_log('product.edit', 'product', (int) post('product_id'));
            flash_set('success', 'Product updated.');
        }
    } elseif ($action === 'toggle') {
        $pid = (int) post('product_id');
        q('UPDATE products SET active = 1 - active WHERE id = ?', [$pid]);
        audit_log('product.toggle', 'product', $pid);
        flash_set('success', 'Product live status changed.');
    } elseif ($action === 'bulk_season') {
        $season = post('season');
        $live = post('live') === '1' ? 1 : 0;
        $n = q('UPDATE products SET active = ? WHERE season = ?', [$live, $season])->rowCount();
        audit_log('product.bulk_season', 'product', null, $season, $live ? 'live' : 'offline');
        flash_set('success', $n . ' "' . $season . '" products set ' . ($live ? 'live' : 'offline') . '.');
    }
    redirect('catalogue.php');
}

$editing = ($eid = (int) get('edit')) ? q_one('SELECT * FROM products WHERE id = ?', [$eid]) : null;
$products = q('SELECT * FROM products ORDER BY category, name', [])->fetchAll();
$seasons = array_values(array_unique(array_filter(array_map(fn($p) => $p['season'], $products))));
$liveCount = (int) q_val('SELECT COUNT(*) FROM products WHERE active = 1');
$cats = ['Seeds', 'Fertilisers', 'Crop Protection', 'Equipment'];

view_head([
    'title' => 'Catalogue', 'subtitle' => $liveCount . ' of ' . count($products) . ' products live for dealers',
    'realm' => 'admin', 'user' => $a['name'], 'nav' => admin_nav('catalogue'),
]);
?>
<div class="alert info small">Dealers only ever see products marked <strong>Live</strong>. Use this to curate the catalogue per season (e.g. take Rabi seeds offline during Kharif).</div>

<div class="grid" style="grid-template-columns:1fr 1.4fr">
  <div class="card">
    <h3><?= $editing ? 'Edit product' : 'Add product' ?></h3>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="<?= $editing ? 'edit' : 'add' ?>">
      <?php if ($editing): ?><input type="hidden" name="product_id" value="<?= (int)$editing['id'] ?>"><?php endif; ?>
      <div class="grid c2">
        <label class="fld"><span class="lab">SKU</span><input name="sku" value="<?= e($editing['sku'] ?? '') ?>" required></label>
        <label class="fld"><span class="lab">Name</span><input name="name" value="<?= e($editing['name'] ?? '') ?>" required></label>
        <label class="fld"><span class="lab">Category</span>
          <select name="category"><?php foreach ($cats as $c): ?><option <?= ($editing['category'] ?? '')===$c?'selected':'' ?>><?= $c ?></option><?php endforeach; ?></select></label>
        <label class="fld"><span class="lab">Season</span><input name="season" value="<?= e($editing['season'] ?? '') ?>" placeholder="Kharif / Rabi / Year-round"></label>
        <label class="fld"><span class="lab">MRP (₹)</span><input name="mrp" inputmode="decimal" value="<?= e($editing['mrp'] ?? '') ?>"></label>
        <label class="fld"><span class="lab">Dealer base price (₹)</span><input name="base_price" inputmode="decimal" value="<?= e($editing['base_price'] ?? '') ?>"></label>
        <label class="fld"><span class="lab">HSN</span><input name="hsn_code" value="<?= e($editing['hsn_code'] ?? '') ?>"></label>
        <label class="fld"><span class="lab">GST %</span><input name="gst_rate" inputmode="decimal" value="<?= e($editing['gst_rate'] ?? '') ?>"></label>
        <label class="fld"><span class="lab">Pack size</span><input name="pack_size" inputmode="numeric" value="<?= e($editing['pack_size'] ?? '') ?>"></label>
        <label class="fld"><span class="lab">MOQ</span><input name="moq" inputmode="numeric" value="<?= e($editing['moq'] ?? '1') ?>"></label>
      </div>
      <label class="fld"><span class="lab">Live for dealers?</span><select name="active"><option value="1" <?= (!$editing || (int)$editing['active']===1)?'selected':'' ?>>Yes — live</option><option value="0" <?= ($editing && (int)$editing['active']===0)?'selected':'' ?>>No — offline</option></select></label>
      <button class="btn"><?= $editing ? 'Save product' : 'Add product' ?></button>
      <?php if ($editing): ?> <a class="btn ghost" href="catalogue.php">Cancel</a><?php endif; ?>
    </form>

    <?php if ($seasons): ?>
    <hr class="sep">
    <h3>Bulk season control</h3>
    <form method="post" class="row-between" style="gap:8px;align-items:flex-end">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="bulk_season">
      <label class="fld" style="margin:0;flex:1"><span class="lab">Season</span>
        <select name="season"><?php foreach ($seasons as $s): ?><option><?= e($s) ?></option><?php endforeach; ?></select></label>
      <button class="btn sm" name="live" value="1">Set live</button>
      <button class="btn sm ghost" name="live" value="0">Take offline</button>
    </form>
    <?php endif; ?>
  </div>

  <div class="card table-scroll">
    <table class="t">
      <thead><tr><th>Product</th><th>Category</th><th>Season</th><th class="num">Price</th><th>Live</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($products as $p): ?>
        <tr>
          <td><strong><?= e($p['name']) ?></strong><div class="small muted"><?= e($p['sku']) ?> · MOQ <?= (int)$p['moq'] ?></div></td>
          <td class="small muted"><?= e($p['category']) ?></td>
          <td class="small"><?= $p['season'] ? '<span class="pill muted">' . e($p['season']) . '</span>' : '—' ?></td>
          <td class="num mono-num"><?= e(money($p['base_price'])) ?></td>
          <td><?= (int)$p['active']===1 ? '<span class="pill ok">Live</span>' : '<span class="pill muted">Offline</span>' ?></td>
          <td style="display:flex;gap:6px">
            <a class="btn sm ghost" href="catalogue.php?edit=<?= (int)$p['id'] ?>">Edit</a>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="product_id" value="<?= (int)$p['id'] ?>"><button class="btn sm <?= (int)$p['active']===1?'ghost':'' ?>"><?= (int)$p['active']===1?'Take offline':'Set live' ?></button></form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php view_foot();
