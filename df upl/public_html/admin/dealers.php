<?php
/** Admin dealer management — searchable list. */
declare(strict_types=1);
define('REALM', 'admin');
require __DIR__ . '/../../app/shared/bootstrap.php';
require SHARED_PATH . '/view.php';

$a = require_perm('dealer.view');
$search = get('q');

[$scopeSql, $scopeArgs] = hq_scope('d');
$sql = 'SELECT * FROM dealers d WHERE ' . $scopeSql;
$args = $scopeArgs;
if ($search !== '') {
    $sql .= ' AND (d.business_name LIKE ? OR d.dealer_code LIKE ? OR d.gstin LIKE ?)';
    $like = '%' . $search . '%';
    array_push($args, $like, $like, $like);
}
$sql .= ' ORDER BY d.business_name LIMIT 200';
$dealers = q($sql, $args)->fetchAll();

view_head([
    'title' => 'Dealers', 'subtitle' => count($dealers) . ' shown',
    'realm' => 'admin', 'user' => $a['name'], 'nav' => admin_nav('dealers'),
]);
?>
<?php if (admin_can('dealer.create')): ?>
<div class="row-between" style="margin-bottom:14px">
  <span class="muted small">Manage your dealer network</span>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <a class="btn ghost sm" href="dealer-bulk.php">Bulk dealers</a>
    <a class="btn gold sm" href="dealer-new.php">+ New dealer</a>
  </div>
</div>
<?php endif; ?>
<div class="card">
  <form method="get" class="row-between" style="gap:10px">
    <input name="q" placeholder="Search name, code or GSTIN…" value="<?= e($search) ?>">
    <button class="btn ghost sm">Search</button>
  </form>
  <div class="table-scroll" style="margin-top:14px">
  <table class="t">
    <thead><tr><th>Dealer</th><th>Category</th><th>Risk</th><th>Status</th><th class="num">Outstanding</th><th class="num">Available</th></tr></thead>
    <tbody>
    <?php if (!$dealers): ?><tr><td colspan="6" class="muted">No dealers found.</td></tr>
    <?php else: foreach ($dealers as $d): $avail=(float)$d['credit_limit']-(float)$d['outstanding']-(float)$d['open_order_value']; ?>
      <tr>
        <td><a href="dealer.php?id=<?= (int)$d['id'] ?>"><strong><?= e($d['business_name']) ?></strong></a>
          <div class="small muted"><?= e($d['dealer_code']) ?> · <?= e($d['state']) ?></div></td>
        <td><?= category_pill($d['category']) ?></td>
        <td><?= risk_pill($d['risk_level']) ?></td>
        <td><?= status_pill($d['status']) ?></td>
        <td class="num mono-num"><?= e(money($d['outstanding'])) ?><?php if((float)$d['overdue_amount']>0):?><div class="small debit">overdue <?= e(money($d['overdue_amount'])) ?></div><?php endif;?></td>
        <td class="num mono-num"><?= e(money($avail)) ?></td>
      </tr>
    <?php endforeach; endif; ?>
    </tbody>
  </table>
  </div>
</div>
<?php view_foot();
