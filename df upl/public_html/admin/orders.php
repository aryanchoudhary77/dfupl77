<?php
/** Admin order queue — approve, mark processing, mark completed, cancel.
 *  Invoices are auto-generated at placement. */
declare(strict_types=1);
define('REALM', 'admin');
require __DIR__ . '/../../app/shared/bootstrap.php';
require SHARED_PATH . '/view.php';

$a = require_perm('order.view');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $oid = (int) post('order_id');
    $action = post('action');
    if ($action === 'approve') {
        require_perm('order.approve');
        $r = set_order_status($oid, 'approved', (int) $a['id']);
        flash_set($r['ok'] ? 'success' : 'error', $r['ok'] ? 'Order approved.' : $r['reason']);
    } elseif ($action === 'processing') {
        require_perm('order.approve');
        $r = set_order_status($oid, 'processing', (int) $a['id']);
        flash_set($r['ok'] ? 'success' : 'error', $r['ok'] ? 'Order moved to processing.' : $r['reason']);
    } elseif ($action === 'complete') {
        require_perm('order.approve');
        $r = set_order_status($oid, 'completed', (int) $a['id']);
        flash_set($r['ok'] ? 'success' : 'error', $r['ok'] ? 'Order marked completed.' : $r['reason']);
    } elseif ($action === 'cancel') {
        require_perm('order.approve');
        $r = cancel_order($oid, (int) $a['id'], post('reason', 'cancelled by admin'));
        flash_set($r['ok'] ? 'success' : 'error', $r['ok'] ? 'Order cancelled and invoice reversed.' : $r['reason']);
    }
    redirect('orders.php' . (get('status') ? '?status=' . urlencode(get('status')) : ''));
}

$filter = get('status') ?: 'pending';
[$scopeSql, $scopeArgs] = hq_scope('d');
$orders = q(
    'SELECT o.*, d.business_name, d.dealer_code,
            (SELECT i.id FROM invoices i WHERE i.order_id = o.id AND i.status <> "cancelled" LIMIT 1) invoice_id
       FROM orders o JOIN dealers d ON d.id = o.dealer_id
      WHERE o.status = ? AND ' . $scopeSql . ' ORDER BY o.id DESC LIMIT 200',
    array_merge([$filter], $scopeArgs)
)->fetchAll();

$tabs = ['pending' => 'Pending', 'approved' => 'Approved', 'processing' => 'Processing', 'completed' => 'Completed', 'cancelled' => 'Cancelled'];

view_head([
    'title' => 'Orders', 'subtitle' => 'Approve, progress and complete dealer orders',
    'realm' => 'admin', 'user' => $a['name'], 'nav' => admin_nav('orders'),
]);
?>
<div class="row-between" style="margin-bottom:14px;flex-wrap:wrap;gap:8px">
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <?php foreach ($tabs as $k => $label): ?>
      <a class="pill <?= $filter===$k?'gold':'muted' ?>" href="orders.php?status=<?= $k ?>"><?= $label ?></a>
    <?php endforeach; ?>
  </div>
  <div style="display:flex;gap:10px">
    <?php if (admin_can('order.create')): ?><a class="small" href="order-new.php">+ New order for dealer</a><?php endif; ?>
    <?php if (admin_can('catalogue.manage')): ?><a class="small" href="invoice-templates.php">Invoice templates →</a><?php endif; ?>
  </div>
</div>
<div class="card table-scroll">
  <table class="t">
    <thead><tr><th>Order</th><th>Dealer</th><th>Date</th><th class="num">Total</th><th>Invoice</th><th>Action</th></tr></thead>
    <tbody>
    <?php if (!$orders): ?><tr><td colspan="6" class="muted">No <?= e($filter) ?> orders.</td></tr>
    <?php else: foreach ($orders as $o): ?>
      <tr>
        <td><strong><?= e($o['order_no']) ?></strong></td>
        <td><a href="dealer.php?id=<?= (int)$o['dealer_id'] ?>"><?= e($o['business_name']) ?></a><div class="small muted"><?= e($o['dealer_code']) ?></div></td>
        <td class="muted"><?= e(date('d M Y', strtotime($o['created_at']))) ?></td>
        <td class="num mono-num"><?= e(money($o['total'])) ?></td>
        <td><?php if ($o['invoice_id']): ?><a class="small" href="invoice.php?id=<?= (int)$o['invoice_id'] ?>" target="_blank">View</a><?php else: ?><span class="muted small">—</span><?php endif; ?></td>
        <td style="display:flex;gap:6px;flex-wrap:wrap">
          <?php if ($o['status']==='pending' && admin_can('order.approve')): ?>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="approve"><input type="hidden" name="order_id" value="<?= (int)$o['id'] ?>"><button class="btn sm">Approve</button></form>
          <?php elseif ($o['status']==='approved' && admin_can('order.approve')): ?>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="processing"><input type="hidden" name="order_id" value="<?= (int)$o['id'] ?>"><button class="btn sm gold">Mark processing</button></form>
          <?php elseif ($o['status']==='processing' && admin_can('order.approve')): ?>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="complete"><input type="hidden" name="order_id" value="<?= (int)$o['id'] ?>"><button class="btn sm">Mark completed</button></form>
          <?php endif; ?>
          <?php if (!in_array($o['status'],['cancelled','completed'],true) && admin_can('order.approve')): ?>
            <form method="post" onsubmit="return confirm('Cancel this order and reverse its invoice?')"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="order_id" value="<?= (int)$o['id'] ?>"><button class="btn sm ghost">Cancel</button></form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; endif; ?>
    </tbody>
  </table>
</div>
<?php view_foot();
