<?php
/** Admin payments — verify UPI (UTR + screenshot) / offline payments; HQ-scoped. */
declare(strict_types=1);
define('REALM', 'admin');
require __DIR__ . '/../../app/shared/bootstrap.php';
require SHARED_PATH . '/view.php';

$a = require_perm('payment.record');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');
    if ($action === 'verify' || $action === 'reject') {
        require_perm('payment.verify');
        $pid = (int) post('payment_id');
        $dealerId = (int) (q_val('SELECT dealer_id FROM payments WHERE id = ?', [$pid]) ?? 0);
        if (!$dealerId || !dealer_in_scope($dealerId)) {
            flash_set('error', 'Payment is outside your scope.');
        } elseif ($action === 'verify') {
            $r = verify_payment($pid, (int) $a['id']);
            flash_set($r['ok'] ? 'success' : 'error', $r['ok'] ? 'Payment verified & posted to the dealer ledger.' : $r['reason']);
        } else {
            reject_payment($pid, (int) $a['id'], post('reason', 'rejected'));
            flash_set('info', 'Payment rejected.');
        }
    } elseif ($action === 'record') {
        $dealer = q_one('SELECT id FROM dealers WHERE dealer_code = ?', [strtoupper(trim(post('dealer_code')))]);
        if (!$dealer || !dealer_in_scope((int) $dealer['id'])) {
            flash_set('error', 'Unknown dealer code or outside your scope.');
        } else {
            $r = record_payment((int) $dealer['id'], (float) post('amount'), [
                'mode' => post('mode', 'neft'), 'reference_no' => post('reference_no'), 'recorded_by' => (int) $a['id'],
            ]);
            flash_set($r['ok'] ? 'success' : 'error', $r['ok'] ? 'Payment recorded & posted.' : $r['reason']);
        }
    } elseif ($action === 'global_qr') {
        require_perm('headquarter.manage');
        setting_set('payment_upi_id', post('upi_id'), (int) $a['id']);
        if (!empty($_FILES['qr']['tmp_name']) && is_uploaded_file($_FILES['qr']['tmp_name'])) {
            $info = @getimagesize($_FILES['qr']['tmp_name']);
            $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
            if ($info && isset($allowed[$info['mime']]) && $_FILES['qr']['size'] <= 2 * 1024 * 1024) {
                $fname = 'global.' . $allowed[$info['mime']];
                move_uploaded_file($_FILES['qr']['tmp_name'], STORAGE_PATH . '/qr/' . $fname);
                setting_set('payment_qr_path', $fname, (int) $a['id']);
            }
        }
        flash_set('success', 'Global UPI settings saved.');
    }
    redirect('payments.php');
}

[$scopeSql, $scopeArgs] = hq_scope('d');
$pending = q(
    "SELECT p.*, d.business_name, d.dealer_code FROM payments p JOIN dealers d ON d.id = p.dealer_id
      WHERE p.status='pending' AND $scopeSql ORDER BY p.id ASC", $scopeArgs
)->fetchAll();
$recent = q(
    "SELECT p.*, d.business_name FROM payments p JOIN dealers d ON d.id = p.dealer_id
      WHERE p.status<>'pending' AND $scopeSql ORDER BY p.id DESC LIMIT 15", $scopeArgs
)->fetchAll();
$isSuper = admin_can('headquarter.manage');

view_head([
    'title' => 'Payments', 'subtitle' => count($pending) . ' awaiting verification' . (admin_hq_id() ? ' · your HQ' : ''),
    'realm' => 'admin', 'user' => $a['name'], 'nav' => admin_nav('payments'),
]);
?>
<div class="grid" style="grid-template-columns:1.7fr 1fr">
  <div>
    <div class="card table-scroll">
      <h3>Pending verification</h3>
      <table class="t">
        <thead><tr><th>Dealer</th><th>Mode</th><th>UTR / Ref</th><th>Proof</th><th class="num">Amount</th><th>Action</th></tr></thead>
        <tbody>
        <?php if (!$pending): ?><tr><td colspan="6" class="muted">Nothing pending.</td></tr>
        <?php else: foreach ($pending as $p): ?>
          <tr>
            <td><a href="dealer.php?id=<?= (int)$p['dealer_id'] ?>"><?= e($p['business_name']) ?></a><div class="small muted"><?= e($p['dealer_code']) ?></div></td>
            <td><?= e(strtoupper($p['mode'])) ?></td>
            <td class="small muted"><?= e($p['utr'] ?: ($p['reference_no'] ?: '—')) ?></td>
            <td><?php if ($p['screenshot_path']): ?><a class="small" href="payment-file.php?id=<?= (int)$p['id'] ?>" target="_blank">View</a><?php else: ?><span class="muted small">—</span><?php endif; ?></td>
            <td class="num mono-num"><?= e(money($p['amount'])) ?></td>
            <td style="display:flex;gap:6px">
              <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="verify"><input type="hidden" name="payment_id" value="<?= (int)$p['id'] ?>"><button class="btn sm">Verify</button></form>
              <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="reject"><input type="hidden" name="payment_id" value="<?= (int)$p['id'] ?>"><input type="hidden" name="reason" value="rejected"><button class="btn sm ghost">Reject</button></form>
            </td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
    <div class="spacer"></div>
    <div class="card table-scroll">
      <h3>Recent verified</h3>
      <table class="t">
        <thead><tr><th>Date</th><th>Dealer</th><th>UTR</th><th>Status</th><th class="num">Amount</th></tr></thead>
        <tbody>
        <?php foreach ($recent as $p): ?>
          <tr><td class="muted"><?= e(date('d M Y', strtotime($p['created_at']))) ?></td>
            <td><?= e($p['business_name']) ?></td><td class="small muted"><?= e($p['utr'] ?: '—') ?></td>
            <td><?= status_pill($p['status']) ?></td><td class="num mono-num"><?= e(money($p['amount'])) ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$recent): ?><tr><td colspan="5" class="muted">No history.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div>
    <div class="card">
      <h3>Record an offline payment</h3>
      <p class="small muted">Confirmed receipt (bank matched). Posts to the dealer's ledger immediately.</p>
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="record">
        <label class="fld"><span class="lab">Dealer code</span><input name="dealer_code" placeholder="DLR-0001" required></label>
        <label class="fld"><span class="lab">Amount (₹)</span><input name="amount" inputmode="decimal" required></label>
        <label class="fld"><span class="lab">Mode</span><select name="mode"><option value="neft">NEFT</option><option value="rtgs">RTGS</option><option value="cheque">Cheque</option><option value="adjustment">Adjustment</option></select></label>
        <label class="fld"><span class="lab">Reference</span><input name="reference_no" maxlength="60"></label>
        <button class="btn">Record &amp; post</button>
      </form>
    </div>
    <?php if ($isSuper): ?>
    <div class="spacer"></div>
    <div class="card" style="text-align:center">
      <h3>Global UPI QR</h3>
      <p class="small muted">Default QR shown to dealers (HQ-specific QR overrides it). Per-HQ QRs are set in <a href="headquarters.php">Headquarters</a>.</p>
      <form method="post" enctype="multipart/form-data" style="text-align:left">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="global_qr">
        <label class="fld"><span class="lab">UPI ID</span><input name="upi_id" value="<?= e(setting_get('payment_upi_id','')) ?>"></label>
        <label class="fld"><span class="lab">Upload QR image</span><input type="file" name="qr" accept="image/png,image/jpeg,image/webp"></label>
        <button class="btn sm">Save UPI settings</button>
      </form>
    </div>
    <?php endif; ?>
  </div>
</div>
<?php view_foot();
