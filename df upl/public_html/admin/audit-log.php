<?php
/** Admin audit log viewer (read-only; the table is append-only). */
declare(strict_types=1);
define('REALM', 'admin');
require __DIR__ . '/../../app/shared/bootstrap.php';
require SHARED_PATH . '/view.php';

$a = require_perm('audit.view');
$q = get('q');

$sql = 'SELECT * FROM audit_log';
$args = [];
if ($q !== '') {
    $sql .= ' WHERE action LIKE ? OR actor_name LIKE ? OR entity_type LIKE ? OR reason LIKE ?';
    $like = '%' . $q . '%';
    $args = [$like, $like, $like, $like];
}
$sql .= ' ORDER BY id DESC LIMIT 200';
$rows = q($sql, $args)->fetchAll();

view_head([
    'title' => 'Audit log', 'subtitle' => 'Immutable record of privileged actions',
    'realm' => 'admin', 'user' => $a['name'], 'nav' => admin_nav('audit'),
]);
?>
<div class="card">
  <form method="get"><input name="q" placeholder="Filter by action, actor, entity, reason…" value="<?= e($q) ?>"></form>
  <div class="table-scroll" style="margin-top:14px">
  <table class="t">
    <thead><tr><th>When</th><th>Actor</th><th>Action</th><th>Entity</th><th>Change</th><th>Reason</th></tr></thead>
    <tbody>
    <?php if (!$rows): ?><tr><td colspan="6" class="muted">No matching entries.</td></tr>
    <?php else: foreach ($rows as $r): ?>
      <tr>
        <td class="small muted"><?= e(date('d M Y H:i', strtotime($r['created_at']))) ?></td>
        <td class="small"><?= e($r['actor_name']) ?><div class="small muted"><?= e($r['actor_type']) ?></div></td>
        <td><span class="pill muted"><?= e($r['action']) ?></span></td>
        <td class="small muted"><?= e($r['entity_type']) ?> <?= e($r['entity_id']) ?></td>
        <td class="small"><?php if ($r['old_value']!==null || $r['new_value']!==null): ?><span class="muted"><?= e($r['old_value'] ?? '∅') ?></span> → <strong><?= e($r['new_value'] ?? '∅') ?></strong><?php else: ?>—<?php endif; ?></td>
        <td class="small muted"><?= e($r['reason'] ?: '') ?></td>
      </tr>
    <?php endforeach; endif; ?>
    </tbody>
  </table>
  </div>
</div>
<?php view_foot();
