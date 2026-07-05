<?php
/** Admin — place an order on a dealer's behalf, with a bulk-history-import shortcut. */
declare(strict_types=1);
define('REALM', 'admin');
require __DIR__ . '/../../app/shared/bootstrap.php';
require SHARED_PATH . '/view.php';

$a = require_perm('order.create');
$dealerId = (int) (get('dealer_id') ?: post('dealer_id'));
$dealer = $dealerId ? q_one('SELECT * FROM dealers WHERE id = ?', [$dealerId]) : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'place' && $dealer) {
    csrf_check();
    $items = [];
    foreach ((array) ($_POST['qty'] ?? []) as $pid => $qty) {
        $qty = (int) $qty;
        if ($qty > 0) { $items[] = ['product_id' => (int) $pid, 'qty' => $qty]; }
    }
    if (!$items) {
        flash_set('error', 'Enter a quantity for at least one product.');
    } else {
        $res = place_order($dealerId, null, $items, ['placed_by_admin' => (int) $a['id'], 'created_by' => (int) $a['id'], 'notes' => 'Placed by ' . $a['name']]);
        flash_set($res['ok'] ? 'success' : 'error',
            $res['ok'] ? ('Order ' . $res['order_no'] . ' placed (' . money($res['total']) . '), invoice ' . $res['invoice_no'] . '.') : $res['reason']);
    }
    redirect('order-new.php?dealer_id=' . $dealerId);
}

view_head(['title' => 'New order', 'subtitle' => 'Place an order on a dealer\'s behalf',
    'realm' => 'admin', 'user' => $a['name'], 'nav' => admin_nav('orders')]);

if (!$dealer):
    $dealers = q("SELECT id, dealer_code, business_name, state FROM dealers WHERE status='active' ORDER BY business_name LIMIT 300")->fetchAll();
    ?>
    <div class="card">
      <h3>Choose a dealer</h3>
      <form method="get" class="row-between" style="gap:8px;align-items:flex-end">
        <label class="fld" style="margin:0;flex:1"><span class="lab">Dealer</span>
          <select name="dealer_id"><?php foreach ($dealers as $dd): ?><option value="<?= (int)$dd['id'] ?>"><?= e($dd['dealer_code'] . ' · ' . $dd['business_name'] . ' (' . $dd['state'] . ')') ?></option><?php endforeach; ?></select></label>
        <button class="btn">Continue</button>
      </form>
    </div>
    <?php view_foot(); return;
endif;

$group = $dealer['pricing_group'];
$products = q('SELECT p.*, COALESCE(dp.net_price, p.base_price) AS net_price FROM products p
               LEFT JOIN dealer_pricing dp ON dp.product_id = p.id AND dp.pricing_group = ?
               WHERE p.active = 1 ORDER BY p.category, p.name', [$group])->fetchAll();
$avail = available_credit($dealerId);
?>
<p><a class="small" href="order-new.php">← Choose another dealer</a></p>
<div class="alert info small">
  <strong><?= e($dealer['business_name']) ?></strong> (<?= e($dealer['dealer_code']) ?>) · available credit <?= e(money($avail)) ?>.
  <a href="import.php?dealer_id=<?= $dealerId ?>">Bulk-import this dealer's past orders (CSV) →</a>
</div>
<form method="post">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="place">
  <input type="hidden" name="dealer_id" value="<?= $dealerId ?>">
  <div class="card table-scroll">
    <table class="t">
      <thead><tr><th>Product</th><th>Category</th><th class="num">Net price</th><th class="num">GST</th><th>Qty</th></tr></thead>
      <tbody>
      <?php foreach ($products as $p): ?>
        <tr>
          <td><strong><?= e($p['name']) ?></strong><div class="small muted"><?= e($p['sku']) ?> · MOQ <?= (int)$p['moq'] ?><?= $p['pack_size'] ? ' · pack ' . (int)$p['pack_size'] : '' ?></div></td>
          <td class="small muted"><?= e($p['category']) ?></td>
          <td class="num mono-num"><?= e(money($p['net_price'])) ?></td>
          <td class="num muted"><?= rtrim(rtrim(number_format((float)$p['gst_rate'],2),'0'),'.') ?>%</td>
          <td><input name="qty[<?= (int)$p['id'] ?>]" inputmode="numeric" style="width:80px;padding:7px" placeholder="0"></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <div style="margin-top:12px"><button class="btn">Place order</button></div>
  </div>
</form>
<?php view_foot();
