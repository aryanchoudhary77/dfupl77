<?php
/** Dealer orders — list + line-item detail. */
declare(strict_types=1);
define('REALM', 'dealer');
require __DIR__ . '/../../app/shared/bootstrap.php';
require SHARED_PATH . '/view.php';

$u = require_dealer();
$did = (int) current_dealer()['id'];

$detailId = (int) get('id');
$detail = null; $lines = [];
if ($detailId > 0) {
    $detail = q_one('SELECT * FROM orders WHERE id = ? AND dealer_id = ?', [$detailId, $did]);
    if ($detail) {
        $lines = q('SELECT * FROM order_items WHERE order_id = ?', [$detailId])->fetchAll();
    }
}

$orders = q(
    'SELECT o.*, (SELECT i.id FROM invoices i WHERE i.order_id = o.id AND i.status <> "cancelled" LIMIT 1) invoice_id
       FROM orders o WHERE o.dealer_id = ? ORDER BY o.id DESC LIMIT 100',
    [$did]
)->fetchAll();
$detailInvoiceId = $detail ? q_val('SELECT id FROM invoices WHERE order_id = ? AND status <> "cancelled" LIMIT 1', [$detailId]) : null;

view_head([
    'title' => 'Orders', 'subtitle' => 'Track current and past orders',
    'realm' => 'dealer', 'user' => $u['name'], 'nav' => dealer_nav('orders'),
]);

if ($detail): ?>
  <a class="small" href="orders.php">← All orders</a>
  <div class="card" style="margin-top:12px">
    <div class="row-between">
      <div><h3 style="margin:0"><?= e($detail['order_no']) ?></h3>
        <div class="small muted"><?= e(date('d M Y, H:i', strtotime($detail['created_at']))) ?></div></div>
      <div><?= status_pill($detail['status']) ?></div>
    </div>
    <div class="table-scroll" style="margin-top:14px">
    <table class="t">
      <thead><tr><th>Item</th><th class="num">Qty</th><th class="num">Unit</th><th class="num">GST</th><th class="num">Line total</th></tr></thead>
      <tbody>
      <?php foreach ($lines as $l): ?>
        <tr><td><?= e($l['name']) ?><div class="small muted"><?= e($l['sku']) ?></div></td>
          <td class="num"><?= (int)$l['qty'] ?></td>
          <td class="num mono-num"><?= e(money($l['unit_price'])) ?></td>
          <td class="num muted"><?= rtrim(rtrim(number_format((float)$l['gst_rate'],2),'0'),'.') ?>%</td>
          <td class="num mono-num"><?= e(money($l['line_total'])) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <hr class="sep">
    <div class="row-between small"><span class="muted">Taxable</span><span class="mono-num"><?= e(money($detail['subtotal'])) ?></span></div>
    <div class="row-between small"><span class="muted">GST</span><span class="mono-num"><?= e(money($detail['gst_amount'])) ?></span></div>
    <div class="row-between" style="margin-top:6px"><strong>Total</strong><strong class="mono-num"><?= e(money($detail['total'])) ?></strong></div>
    <div style="margin-top:14px;display:flex;gap:8px;flex-wrap:wrap">
      <a class="btn ghost sm" href="catalogue.php?reorder=<?= (int)$detail['id'] ?>">Reorder these items</a>
      <?php if ($detailInvoiceId): ?><a class="btn sm" href="invoice.php?id=<?= (int)$detailInvoiceId ?>" target="_blank">View / download invoice</a><?php endif; ?>
    </div>
  </div>
<?php else: ?>
  <div class="card table-scroll">
    <table class="t">
      <thead><tr><th>Order</th><th>Date</th><th>Status</th><th class="num">Total</th><th>Invoice</th><th></th></tr></thead>
      <tbody>
      <?php if (!$orders): ?>
        <tr><td colspan="6" class="muted">No orders yet. <a href="catalogue.php">Place your first order</a>.</td></tr>
      <?php else: foreach ($orders as $o): ?>
        <tr>
          <td><strong><?= e($o['order_no']) ?></strong></td>
          <td class="muted"><?= e(date('d M Y', strtotime($o['created_at']))) ?></td>
          <td><?= status_pill($o['status']) ?></td>
          <td class="num mono-num"><?= e(money($o['total'])) ?></td>
          <td><?php if ($o['invoice_id']): ?><a class="small" href="invoice.php?id=<?= (int)$o['invoice_id'] ?>" target="_blank">PDF</a><?php else: ?><span class="muted">—</span><?php endif; ?></td>
          <td class="num"><a class="small" href="orders.php?id=<?= (int)$o['id'] ?>">View</a></td>
        </tr>
      <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
<?php endif;
view_foot();
