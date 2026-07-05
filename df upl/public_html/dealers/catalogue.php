<?php
/** Catalogue + cart + order placement (credit-gated). */
declare(strict_types=1);
define('REALM', 'dealer');
require __DIR__ . '/../../app/shared/bootstrap.php';
require SHARED_PATH . '/view.php';

$u = require_dealer();
$d = current_dealer();
$did = (int) $d['id'];
$group = $d['pricing_group'];

if (!isset($_SESSION['cart']) || !is_array($_SESSION['cart'])) {
    $_SESSION['cart'] = [];
}

// Reorder: prefill the cart from a previous order, then redirect (no resubmit).
if (($rid = (int) get('reorder')) > 0) {
    $items = q('SELECT oi.product_id, oi.qty FROM order_items oi
                JOIN orders o ON o.id = oi.order_id
                WHERE o.id = ? AND o.dealer_id = ?', [$rid, $did])->fetchAll();
    foreach ($items as $it) {
        $_SESSION['cart'][(int) $it['product_id']] = (int) $it['qty'];
    }
    flash_set('info', 'Previous order loaded into your cart. Review and place.');
    redirect('catalogue.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');
    if ($action === 'add' || $action === 'update') {
        $pid = (int) post('product_id');
        $qty = max(0, (int) post('qty'));
        if ($pid > 0) {
            if ($qty === 0) unset($_SESSION['cart'][$pid]);
            else $_SESSION['cart'][$pid] = $qty;
        }
        redirect('catalogue.php');
    } elseif ($action === 'clear') {
        $_SESSION['cart'] = [];
        redirect('catalogue.php');
    } elseif ($action === 'place') {
        $items = [];
        foreach ($_SESSION['cart'] as $pid => $qty) {
            $items[] = ['product_id' => (int) $pid, 'qty' => (int) $qty];
        }
        $res = place_order($did, (int) $u['id'], $items, ['notes' => post('notes')]);
        if ($res['ok']) {
            $_SESSION['cart'] = [];
            flash_set('success', 'Order ' . $res['order_no'] . ' placed for ' . money($res['total']) . '. Invoice ' . $res['invoice_no'] . ' generated — download it from Orders.');
            redirect('orders.php');
        } else {
            flash_set('error', $res['reason']);
            redirect('catalogue.php');
        }
    }
}

$products = q(
    'SELECT p.*, COALESCE(dp.net_price, p.base_price) AS net_price
       FROM products p
       LEFT JOIN dealer_pricing dp ON dp.product_id = p.id AND dp.pricing_group = ?
      WHERE p.active = 1
      ORDER BY p.category, p.name',
    [$group]
)->fetchAll();

// Build cart lines for the summary.
$cartLines = [];
$cartSub = 0.0; $cartGst = 0.0;
foreach ($products as $p) {
    $pid = (int) $p['id'];
    if (isset($_SESSION['cart'][$pid])) {
        $qty = (int) $_SESSION['cart'][$pid];
        $lt = round((float) $p['net_price'] * $qty, 2);
        $gt = round($lt * (float) $p['gst_rate'] / 100, 2);
        $cartSub += $lt; $cartGst += $gt;
        $cartLines[] = ['p' => $p, 'qty' => $qty, 'lt' => $lt];
    }
}
$cartTotal = round($cartSub + $cartGst, 2);
$available = available_credit($did);
$blocked = (int) $d['overdue_flag'] === 1 || $d['status'] !== 'active';

view_head([
    'title' => 'Catalogue',
    'subtitle' => 'Your net pricing (group: ' . $group . ') · available credit ' . money($available),
    'realm' => 'dealer', 'user' => $u['name'], 'nav' => dealer_nav('catalogue'),
]);
?>
<div class="grid" style="grid-template-columns:1.7fr 1fr">
  <div>
    <div class="table-scroll card">
      <table class="t">
        <thead><tr><th>Product</th><th>Category</th><th class="num">MRP</th><th class="num">Your price</th><th class="num">GST</th><th>Order</th></tr></thead>
        <tbody>
        <?php foreach ($products as $p): $pid=(int)$p['id']; $inCart=$_SESSION['cart'][$pid]??''; ?>
          <tr>
            <td><strong><?= e($p['name']) ?></strong><div class="small muted"><?= e($p['sku']) ?> · MOQ <?= (int)$p['moq'] ?><?= $p['pack_size'] ? ' · pack '.(int)$p['pack_size'] : '' ?></div></td>
            <td class="muted small"><?= e($p['category']) ?></td>
            <td class="num muted mono-num"><?= e(money($p['mrp'])) ?></td>
            <td class="num mono-num"><?= e(money($p['net_price'])) ?></td>
            <td class="num muted"><?= rtrim(rtrim(number_format((float)$p['gst_rate'],2),'0'),'.') ?>%</td>
            <td>
              <form method="post" style="display:flex;gap:6px;align-items:center">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add">
                <input type="hidden" name="product_id" value="<?= $pid ?>">
                <input name="qty" inputmode="numeric" style="width:74px;padding:7px" value="<?= e((string)$inCart) ?>" placeholder="<?= (int)$p['moq'] ?>">
                <button class="btn sm ghost">Add</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div>
    <div class="card" style="position:sticky;top:84px">
      <div class="row-between"><h3 style="margin:0">Your cart</h3>
        <?php if ($cartLines): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="clear"><button class="small" style="background:none;border:none;color:var(--clay);cursor:pointer">Clear</button></form><?php endif; ?>
      </div>
      <?php if (!$cartLines): ?>
        <p class="muted small" style="margin-top:10px">Cart is empty. Add products to build an order.</p>
      <?php else: ?>
        <table class="t" style="margin-top:8px"><tbody>
        <?php foreach ($cartLines as $cl): $p=$cl['p']; ?>
          <tr>
            <td><?= e($p['name']) ?><div class="small muted"><?= $cl['qty'] ?> × <?= e(money($p['net_price'])) ?></div></td>
            <td class="num mono-num"><?= e(money($cl['lt'])) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody></table>
        <hr class="sep">
        <div class="row-between small"><span class="muted">Taxable</span><span class="mono-num"><?= e(money($cartSub)) ?></span></div>
        <div class="row-between small"><span class="muted">GST</span><span class="mono-num"><?= e(money($cartGst)) ?></span></div>
        <div class="row-between" style="margin-top:6px"><strong>Total</strong><strong class="mono-num"><?= e(money($cartTotal)) ?></strong></div>

        <?php if ($blocked): ?>
          <div class="alert error small" style="margin-top:12px">Ordering is blocked: <?= (int)$d['overdue_flag']===1 ? 'payment overdue.' : 'account '.e($d['status']).'.' ?></div>
        <?php elseif ($cartTotal > $available): ?>
          <div class="alert warn small" style="margin-top:12px">Total exceeds available credit (<?= e(money($available)) ?>).</div>
        <?php endif; ?>

        <form method="post" style="margin-top:12px">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="place">
          <label class="fld"><span class="lab">Note (optional)</span><input name="notes" maxlength="200"></label>
          <button class="btn" style="width:100%" <?= ($blocked || $cartTotal > $available) ? 'disabled' : '' ?>>Place order</button>
        </form>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php view_foot();
