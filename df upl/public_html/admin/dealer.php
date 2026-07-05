<?php
/** Admin dealer detail — credit governance, scoring, status, targets, ledger. */
declare(strict_types=1);
define('REALM', 'admin');
require __DIR__ . '/../../app/shared/bootstrap.php';
require SHARED_PATH . '/view.php';

$a = require_perm('dealer.view');
$id = (int) get('id');
$d = q_one('SELECT * FROM dealers WHERE id = ?', [$id]);
if (!$d) {
    http_response_code(404);
    exit('Dealer not found');
}
if (!dealer_in_scope($id)) {
    http_response_code(403);
    exit('This dealer is outside your headquarters.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');

    if ($action === 'credit_change') {
        require_perm('credit_limit.update');
        $res = request_credit_limit_change($id, (float) post('new_limit'), post('reason_code', 'manual'), post('reason'), (int) $a['id']);
        flash_set($res['ok'] ? 'success' : 'error',
            $res['ok'] ? ($res['applied'] ? 'Credit limit updated.' : 'Change submitted for approval.') : $res['reason']);
    } elseif ($action === 'approve_change') {
        require_perm('credit_limit.approve');
        $res = approve_credit_limit_change((int) post('change_id'), (int) $a['id']);
        flash_set($res['ok'] ? 'success' : 'error', $res['ok'] ? 'Credit-limit change approved.' : $res['reason']);
    } elseif ($action === 'reject_change') {
        require_perm('credit_limit.approve');
        reject_credit_limit_change((int) post('change_id'), (int) $a['id'], post('reason', 'rejected'));
        flash_set('info', 'Change rejected.');
    } elseif ($action === 'recompute') {
        require_perm('dealer.edit');
        apply_relationship_score($id);
        flash_set('success', 'Score, category and risk recomputed.');
    } elseif ($action === 'status') {
        require_perm('dealer.edit');
        $new = post('new_status');
        if (in_array($new, ['active', 'inactive', 'suspended', 'blocked', 'pending'], true)) {
            q('UPDATE dealers SET status = ? WHERE id = ?', [$new, $id]);
            audit_log('dealer.status', 'dealer', $id, $d['status'], $new, post('reason'));
            flash_set('success', 'Status updated to ' . $new . '.');
        }
    } elseif ($action === 'override_category') {
        require_perm('dealer.edit');
        $cat = post('category');
        if (in_array($cat, ['New', 'Developing', 'Growth', 'Preferred', 'Premium'], true)) {
            q('UPDATE dealers SET category = ? WHERE id = ?', [$cat, $id]);
            audit_log('dealer.category_override', 'dealer', $id, $d['category'], $cat, post('reason'));
            flash_set('success', 'Category overridden to ' . $cat . ' (logged).');
        }
    } elseif ($action === 'edit_profile') {
        require_perm('dealer.edit');
        $before = ['business_name' => $d['business_name'], 'mobile' => $d['mobile'], 'email' => $d['email']];
        q('UPDATE dealers SET business_name=?, owner_name=?, mobile=?, email=?, gstin=?, pan=?, agri_licence_no=?,
                  dealer_type=?, state=?, territory=?, district=?, pincode=?, address=?, headquarter_id=? WHERE id=?',
            [post('business_name'), post('owner_name'), normalise_mobile(post('mobile')), post('email'),
             strtoupper(post('gstin')), strtoupper(post('pan')), post('agri_licence_no'), post('dealer_type'),
             post('state'), post('territory'), post('district'), post('pincode'), post('address'),
             post('headquarter_id') !== '' ? (int) post('headquarter_id') : null, $id]);
        audit_log('dealer.edit', 'dealer', $id, $before, ['business_name' => post('business_name')]);
        flash_set('success', 'Profile updated.');
    } elseif ($action === 'reset_password') {
        require_perm('dealer.edit');
        $res = reset_dealer_password($id, (int) $a['id']);
        flash_set($res['ok'] ? 'success' : 'error',
            $res['ok'] ? ('Temp password for ' . $res['mobile'] . ': ' . $res['temp_password'] . ' (also sent by SMS).') : $res['reason']);
    } elseif ($action === 'freeze') {
        require_perm('credit_limit.update');
        set_credit_frozen($id, (int) $a['id'], post('freeze') === '1', post('reason'));
        flash_set('success', post('freeze') === '1' ? 'Credit frozen.' : 'Credit unfrozen.');
    } elseif ($action === 'temp_limit') {
        require_perm('credit_limit.update');
        $res = set_temporary_limit($id, (int) $a['id'], (float) post('amount'), post('expires'), post('reason'));
        flash_set($res['ok'] ? 'success' : 'error', $res['ok'] ? 'Temporary limit assigned.' : $res['reason']);
    } elseif ($action === 'clear_temp_limit') {
        require_perm('credit_limit.update');
        clear_temporary_limit($id, (int) $a['id']);
        flash_set('info', 'Temporary limit cleared.');
    } elseif ($action === 'set_target') {
        require_perm('target.set');
        set_target($id, post('period') ?: current_period(), (float) post('target_amount'), (int) $a['id']);
        flash_set('success', 'Monthly target set.');
    } elseif ($action === 'delete') {
        require_perm('dealer.create');
        $res = delete_dealer($id, (int) $a['id']);
        if ($res['ok']) { flash_set('success', 'Dealer deleted.'); redirect('dealers.php'); }
        flash_set('error', $res['reason']);
    }
    redirect('dealer.php?id=' . $id);
}

// Fresh reads after any action.
$d = q_one('SELECT * FROM dealers WHERE id = ?', [$id]);
$available = available_credit($id);
$rec = recommend_credit_limit($id);
$risk = compute_risk($id);
$pending = q("SELECT * FROM credit_limit_changes WHERE dealer_id = ? AND status='pending' ORDER BY id DESC", [$id])->fetchAll();
$ledger = q('SELECT * FROM ledger_entries WHERE dealer_id = ? ORDER BY id DESC LIMIT 8', [$id])->fetchAll();
$used = (float) $d['outstanding'] + (float) $d['open_order_value'];
$tp = target_progress($id);
$hqs = q('SELECT id, hq_code, name FROM headquarters ORDER BY hq_code')->fetchAll();

view_head([
    'title' => $d['business_name'],
    'subtitle' => $d['dealer_code'] . ' · ' . $d['state'] . ($d['gstin'] ? ' · GSTIN ' . $d['gstin'] : ''),
    'realm' => 'admin', 'user' => $a['name'], 'nav' => admin_nav('dealers'),
]);
?>
<p><a class="small" href="dealers.php">← All dealers</a></p>

<div class="grid c4">
  <div class="card stat"><div class="label">Credit limit</div><div class="value mono-num"><?= e(money($d['credit_limit'])) ?></div><div class="meta">available <?= e(money($available)) ?></div></div>
  <div class="card stat"><div class="label">Outstanding</div><div class="value mono-num"><?= e(money($d['outstanding'])) ?></div><div class="meta">open orders <?= e(money($d['open_order_value'])) ?></div></div>
  <div class="card stat"><div class="label">Score / Category</div><div class="value mono-num"><?= (int)$d['relationship_score'] ?></div><div class="meta"><?= category_pill($d['category']) ?> · <?= e($d['data_confidence']) ?> conf.</div></div>
  <div class="card stat"><div class="label">Risk (current)</div><div class="value" style="font-size:20px;margin-top:10px"><?= risk_pill($risk['level']) ?></div><div class="meta"><?= e($risk['reason']) ?></div></div>
</div>

<div class="spacer"></div>
<div class="grid" style="grid-template-columns:1fr 1fr">
  <div class="card">
    <h3>Credit limit</h3>
    <div class="alert info small">
      <strong>Recommended: <?= e(money($rec['recommended'])) ?></strong> (×<?= e((string)$rec['multiplier']) ?> cover).<br>
      <?= e($rec['basis']) ?>
    </div>
    <?php if (admin_can('credit_limit.update')): ?>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="credit_change">
      <label class="fld"><span class="lab">New limit (₹)</span><input name="new_limit" inputmode="decimal" value="<?= e(number_format((float)$rec['recommended'],2,'.','')) ?>" required></label>
      <label class="fld"><span class="lab">Reason code</span>
        <select name="reason_code"><option value="seasonal_scheme">Seasonal / scheme</option><option value="payment_history">Payment history</option><option value="risk_reduction">Risk reduction</option><option value="onboarding">Onboarding baseline</option><option value="manual">Manual</option></select></label>
      <label class="fld"><span class="lab">Reason (mandatory, audited)</span><input name="reason" maxlength="300" required></label>
      <button class="btn">Submit change</button>
      <p class="small muted" style="margin-top:8px">Small increases (≤ <?= e(money(CREDIT_AUTO_INCREASE_ABS)) ?> &amp; ≤ <?= (int)CREDIT_AUTO_INCREASE_PCT ?>%) auto-apply. Larger increases and all reductions go to a logged approval step.</p>
    </form>
    <?php else: ?><p class="muted small">You don't have permission to change credit limits.</p><?php endif; ?>

    <?php if ($pending): ?>
      <hr class="sep"><h3>Pending approvals</h3>
      <?php foreach ($pending as $c): ?>
        <div class="alert warn small">
          <?= e(money($c['old_limit'])) ?> → <strong><?= e(money($c['new_limit'])) ?></strong> · <?= e($c['reason']) ?>
          <div class="small muted">requested by admin #<?= (int)$c['requested_by'] ?></div>
          <?php if (admin_can('credit_limit.approve')): ?>
          <div style="display:flex;gap:8px;margin-top:8px">
            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="approve_change"><input type="hidden" name="change_id" value="<?= (int)$c['id'] ?>"><button class="btn sm">Approve</button></form>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="reject_change"><input type="hidden" name="change_id" value="<?= (int)$c['id'] ?>"><input type="hidden" name="reason" value="rejected"><button class="btn sm ghost">Reject</button></form>
          </div>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>

  <div class="card">
    <h3>Account controls</h3>
    <?php if (admin_can('dealer.edit')): ?>
    <form method="post" style="margin-bottom:14px">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="recompute">
      <button class="btn ghost sm">Recompute score &amp; risk</button>
    </form>
    <?php endif; ?>
    <?php if (admin_can('target.set')): ?>
    <div class="small muted" style="margin-bottom:4px">Monthly target (<?= e(date('M Y', strtotime($tp['period'] . '-01'))) ?>): achieved <?= e(money($tp['achieved'])) ?><?= $tp['has_target'] ? ' / ' . e(money($tp['target'])) . ' · ' . $tp['pct'] . '%' : '' ?></div>
    <?php if ($tp['has_target']): ?><div class="bar" style="margin-bottom:8px"><span style="width:<?= $tp['pct'] ?>%"></span></div><?php endif; ?>
    <form method="post" class="row-between" style="gap:8px;align-items:flex-end;margin-bottom:14px">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="set_target">
      <input type="hidden" name="period" value="<?= e($tp['period']) ?>">
      <label class="fld" style="margin:0;flex:1"><span class="lab">Set target (₹)</span><input name="target_amount" inputmode="decimal" value="<?= e(number_format((float)$tp['target'], 0, '.', '')) ?>"></label>
      <button class="btn sm">Set target</button>
    </form>
    <?php endif; ?>
    <?php if (admin_can('dealer.edit')): ?>
    <form method="post" class="row-between" style="gap:8px;align-items:flex-end">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="status">
      <label class="fld" style="margin:0;flex:1"><span class="lab">Status</span>
        <select name="new_status">
          <?php foreach (['active','pending','inactive','suspended','blocked'] as $s): ?>
            <option value="<?= $s ?>" <?= $d['status']===$s?'selected':'' ?>><?= ucfirst($s) ?></option>
          <?php endforeach; ?>
        </select></label>
      <input name="reason" placeholder="Reason" style="flex:1.4">
      <button class="btn sm">Update</button>
    </form>
    <form method="post" class="row-between" style="gap:8px;align-items:flex-end;margin-top:12px">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="override_category">
      <label class="fld" style="margin:0;flex:1"><span class="lab">Override category</span>
        <select name="category">
          <?php foreach (['New','Developing','Growth','Preferred','Premium'] as $c): ?>
            <option value="<?= $c ?>" <?= $d['category']===$c?'selected':'' ?>><?= $c ?></option>
          <?php endforeach; ?>
        </select></label>
      <input name="reason" placeholder="Reason" style="flex:1.4">
      <button class="btn sm">Set</button>
    </form>
    <?php endif; ?>

    <?php if (admin_can('credit_limit.update')): ?>
    <hr class="sep">
    <h3>Credit controls</h3>
    <?php if (!empty($d['temp_limit']) && strtotime($d['temp_limit_expires']) >= strtotime('today')): ?>
      <div class="alert info small">Temporary limit <?= e(money($d['temp_limit'])) ?> active until <?= e(date('d M Y', strtotime($d['temp_limit_expires']))) ?>.
        <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="clear_temp_limit"><button class="small" style="background:none;border:none;color:var(--clay);cursor:pointer">Clear</button></form>
      </div>
    <?php endif; ?>
    <form method="post" class="row-between" style="gap:8px;align-items:flex-end">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="freeze">
      <input type="hidden" name="freeze" value="<?= (int)$d['credit_frozen']===1 ? '0' : '1' ?>">
      <span class="small">Credit is <strong><?= (int)$d['credit_frozen']===1 ? 'FROZEN' : 'active' ?></strong></span>
      <input name="reason" placeholder="Reason" style="flex:1">
      <button class="btn sm <?= (int)$d['credit_frozen']===1 ? '' : 'ghost' ?>"><?= (int)$d['credit_frozen']===1 ? 'Unfreeze' : 'Freeze' ?></button>
    </form>
    <form method="post" style="margin-top:12px">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="temp_limit">
      <div class="row-between" style="gap:8px;align-items:flex-end">
        <label class="fld" style="margin:0;flex:1"><span class="lab">Temporary limit (₹)</span><input name="amount" inputmode="decimal"></label>
        <label class="fld" style="margin:0;flex:1"><span class="lab">Expires</span><input name="expires" type="date"></label>
      </div>
      <input name="reason" placeholder="Reason" style="margin-top:8px">
      <button class="btn sm" style="margin-top:8px">Assign temporary limit</button>
    </form>
    <?php endif; ?>

    <hr class="sep">
    <h3>Recent ledger</h3>
    <table class="t"><tbody>
    <?php foreach ($ledger as $l): ?>
      <tr><td class="small muted"><?= e(date('d M', strtotime($l['entry_date']))) ?></td>
        <td class="small"><?= e($l['narration'] ?: $l['category']) ?></td>
        <td class="num mono-num <?= $l['type']==='debit'?'debit':'credit' ?>"><?= ($l['type']==='debit'?'+':'−').e(money($l['amount'])) ?></td>
        <td class="num mono-num small"><?= e(money($l['balance_after'])) ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$ledger): ?><tr><td colspan="4" class="muted small">No ledger activity.</td></tr><?php endif; ?>
    </tbody></table>
  </div>
</div>

<?php if (admin_can('dealer.edit')): ?>
<div class="spacer"></div>
<div class="card">
  <div class="row-between"><h3 style="margin:0">Profile</h3>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
      <a class="btn ghost sm" href="import.php?dealer_id=<?= $id ?>">Bulk transactions</a>
      <form method="post" onsubmit="return confirm('Reset the owner password and issue a new temp password?')"><?= csrf_field() ?><input type="hidden" name="action" value="reset_password"><button class="btn ghost sm">Reset password</button></form>
      <?php if (admin_can('dealer.create')): ?>
      <form method="post" onsubmit="return confirm('Delete this dealer? Only allowed if there is no financial history.')"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><button class="btn sm" style="background:var(--clay)">Delete</button></form>
      <?php endif; ?>
    </div>
  </div>
  <form method="post" style="margin-top:12px">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="edit_profile">
    <div class="grid c3">
      <label class="fld"><span class="lab">Business name</span><input name="business_name" value="<?= e($d['business_name']) ?>"></label>
      <label class="fld"><span class="lab">Owner name</span><input name="owner_name" value="<?= e($d['owner_name']) ?>"></label>
      <label class="fld"><span class="lab">Mobile</span><input name="mobile" value="<?= e($d['mobile']) ?>"></label>
      <label class="fld"><span class="lab">Email</span><input name="email" value="<?= e($d['email']) ?>"></label>
      <label class="fld"><span class="lab">GSTIN</span><input name="gstin" value="<?= e($d['gstin']) ?>"></label>
      <label class="fld"><span class="lab">PAN</span><input name="pan" value="<?= e($d['pan']) ?>"></label>
      <label class="fld"><span class="lab">Agri licence</span><input name="agri_licence_no" value="<?= e($d['agri_licence_no']) ?>"></label>
      <label class="fld"><span class="lab">Dealer type</span><input name="dealer_type" value="<?= e($d['dealer_type']) ?>"></label>
      <label class="fld"><span class="lab">State</span><input name="state" value="<?= e($d['state']) ?>"></label>
      <label class="fld"><span class="lab">Territory</span><input name="territory" value="<?= e($d['territory']) ?>"></label>
      <label class="fld"><span class="lab">District</span><input name="district" value="<?= e($d['district']) ?>"></label>
      <label class="fld"><span class="lab">Headquarter</span><select name="headquarter_id"><option value="">— unassigned —</option><?php foreach ($hqs as $h): ?><option value="<?= (int)$h['id'] ?>" <?= (int)($d['headquarter_id']??0)===(int)$h['id']?'selected':'' ?>><?= e($h['hq_code']) ?></option><?php endforeach; ?></select></label>
      <label class="fld"><span class="lab">Pincode</span><input name="pincode" value="<?= e($d['pincode']) ?>"></label>
    </div>
    <label class="fld"><span class="lab">Address</span><input name="address" value="<?= e($d['address']) ?>"></label>
    <button class="btn sm">Save profile</button>
  </form>
</div>
<?php endif; ?>
<?php view_foot();
