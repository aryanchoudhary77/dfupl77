<?php
/** Admin — invoice template / branding configuration. */
declare(strict_types=1);
define('REALM', 'admin');
require __DIR__ . '/../../app/shared/bootstrap.php';
require SHARED_PATH . '/view.php';

$a = require_perm('catalogue.manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');
    $fields = [
        post('name'), post('doc_type'), post('company_name'), post('logo_path') ?: null,
        post('header_html'), post('footer_html'), post('terms'), post('watermark') ?: null,
        post('accent_color') ?: '#1f4d2e', post('active') === '1' ? 1 : 0,
    ];
    if ($action === 'add') {
        q('INSERT INTO invoice_templates (name,doc_type,company_name,logo_path,header_html,footer_html,terms,watermark,accent_color,active) VALUES (?,?,?,?,?,?,?,?,?,?)', $fields);
        audit_log('invoice_template.add', 'invoice_template', (int) db()->lastInsertId(), null, post('name'));
        flash_set('success', 'Template added.');
    } elseif ($action === 'edit') {
        $fields[] = (int) post('template_id');
        q('UPDATE invoice_templates SET name=?,doc_type=?,company_name=?,logo_path=?,header_html=?,footer_html=?,terms=?,watermark=?,accent_color=?,active=? WHERE id=?', $fields);
        audit_log('invoice_template.edit', 'invoice_template', (int) post('template_id'));
        flash_set('success', 'Template updated.');
    } elseif ($action === 'set_default') {
        $tid = (int) post('template_id');
        q('UPDATE invoice_templates SET is_default = 0', []);
        q('UPDATE invoice_templates SET is_default = 1, active = 1 WHERE id = ?', [$tid]);
        audit_log('invoice_template.default', 'invoice_template', $tid);
        flash_set('success', 'Default template set.');
    }
    redirect('invoice-templates.php');
}

$editing = ($eid = (int) get('edit')) ? q_one('SELECT * FROM invoice_templates WHERE id = ?', [$eid]) : null;
$templates = q('SELECT * FROM invoice_templates ORDER BY id', [])->fetchAll();

view_head([
    'title' => 'Invoice templates', 'subtitle' => 'Branding, layout, GST header, terms, watermark',
    'realm' => 'admin', 'user' => $a['name'], 'nav' => admin_nav('orders'),
]);
?>
<p><a class="small" href="orders.php">← Orders</a></p>
<div class="grid" style="grid-template-columns:1fr 1fr">
  <div class="card">
    <h3><?= $editing ? 'Edit template' : 'Add template' ?></h3>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="<?= $editing ? 'edit' : 'add' ?>">
      <?php if ($editing): ?><input type="hidden" name="template_id" value="<?= (int)$editing['id'] ?>"><?php endif; ?>
      <div class="grid c2">
        <label class="fld"><span class="lab">Template name</span><input name="name" value="<?= e($editing['name'] ?? '') ?>" required></label>
        <label class="fld"><span class="lab">Doc type</span>
          <select name="doc_type"><?php foreach (['standard','distributor','dealer'] as $t): ?><option <?= ($editing['doc_type'] ?? '')===$t?'selected':'' ?>><?= $t ?></option><?php endforeach; ?></select></label>
        <label class="fld"><span class="lab">Company name</span><input name="company_name" value="<?= e($editing['company_name'] ?? 'Dreafield Agri Solutions') ?>"></label>
        <label class="fld"><span class="lab">Logo URL</span><input name="logo_path" value="<?= e($editing['logo_path'] ?? '') ?>"></label>
        <label class="fld"><span class="lab">Accent colour</span><input name="accent_color" value="<?= e($editing['accent_color'] ?? '#1f4d2e') ?>"></label>
        <label class="fld"><span class="lab">Watermark</span><input name="watermark" value="<?= e($editing['watermark'] ?? '') ?>"></label>
      </div>
      <label class="fld"><span class="lab">Header (GSTIN / licence line)</span><input name="header_html" value="<?= e($editing['header_html'] ?? '') ?>"></label>
      <label class="fld"><span class="lab">Footer</span><input name="footer_html" value="<?= e($editing['footer_html'] ?? '') ?>"></label>
      <label class="fld"><span class="lab">Terms &amp; conditions</span><textarea name="terms" rows="4"><?= e($editing['terms'] ?? '') ?></textarea></label>
      <label class="fld"><span class="lab">Active</span><select name="active"><option value="1" <?= (!$editing || (int)$editing['active']===1)?'selected':'' ?>>Yes</option><option value="0" <?= ($editing && (int)$editing['active']===0)?'selected':'' ?>>No</option></select></label>
      <button class="btn"><?= $editing ? 'Save' : 'Add' ?></button>
      <?php if ($editing): ?> <a class="btn ghost" href="invoice-templates.php">Cancel</a><?php endif; ?>
    </form>
  </div>
  <div class="card table-scroll">
    <h3>Templates</h3>
    <table class="t">
      <thead><tr><th>Name</th><th>Type</th><th>Default</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($templates as $t): ?>
        <tr>
          <td><strong><?= e($t['name']) ?></strong><div class="small muted"><?= e($t['company_name']) ?></div></td>
          <td class="small muted"><?= e($t['doc_type']) ?></td>
          <td><?= (int)$t['is_default']===1 ? '<span class="pill ok">Default</span>' : '' ?></td>
          <td style="display:flex;gap:6px">
            <a class="btn sm ghost" href="invoice-templates.php?edit=<?= (int)$t['id'] ?>">Edit</a>
            <?php if ((int)$t['is_default']!==1): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="set_default"><input type="hidden" name="template_id" value="<?= (int)$t['id'] ?>"><button class="btn sm">Make default</button></form><?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php view_foot();
