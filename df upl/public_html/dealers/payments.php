<?php
/** Dealer payments — pay via UPI QR (UTR + screenshot) or record offline; track status. */
declare(strict_types=1);
define('REALM', 'dealer');
require __DIR__ . '/../../app/shared/bootstrap.php';
require SHARED_PATH . '/view.php';

$u = require_dealer_role(['owner', 'accountant']);
$d = current_dealer();
$did = (int) $d['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');
    $amount = (float) post('amount');
    if ($amount <= 0) {
        flash_set('error', 'Enter a valid amount.');
    } elseif ($action === 'upi') {
        $utr = trim(post('utr'));
        if ($utr === '') {
            flash_set('error', 'Enter the UPI reference / UTR number from your payment app.');
            redirect('payments.php');
        }
        $shot = null;
        if (!empty($_FILES['screenshot']['tmp_name']) && is_uploaded_file($_FILES['screenshot']['tmp_name'])) {
            $info = @getimagesize($_FILES['screenshot']['tmp_name']);
            $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
            if ($info && isset($allowed[$info['mime']]) && $_FILES['screenshot']['size'] <= 4 * 1024 * 1024) {
                $shot = 'pay_' . $did . '_' . time() . '.' . $allowed[$info['mime']];
                move_uploaded_file($_FILES['screenshot']['tmp_name'], STORAGE_PATH . '/payments/' . $shot);
            } else {
                flash_set('error', 'Screenshot must be a JPG/PNG/WebP under 4 MB.');
                redirect('payments.php');
            }
        }
        create_pending_payment($did, $amount, ['mode' => 'upi_qr', 'reference_no' => $utr, 'utr' => $utr, 'screenshot_path' => $shot]);
        flash_set('success', 'Payment of ' . money($amount) . ' submitted with UTR ' . $utr . '. Finance will verify and post it.');
    } elseif ($action === 'offline') {
        create_pending_payment($did, $amount, ['mode' => post('mode', 'neft'), 'reference_no' => post('reference_no')]);
        flash_set('success', 'Payment of ' . money($amount) . ' submitted for verification.');
    }
    redirect('payments.php');
}

$pt = payment_target_for_dealer($did);
$invoices = q("SELECT * FROM invoices WHERE dealer_id = ? AND status NOT IN('paid','cancelled') ORDER BY due_date ASC", [$did])->fetchAll();
$history = q('SELECT * FROM payments WHERE dealer_id = ? ORDER BY id DESC LIMIT 30', [$did])->fetchAll();

view_head([
    'title' => 'Payments',
    'subtitle' => 'Outstanding ' . money($d['outstanding']) . ($d['overdue_amount'] > 0 ? ' · overdue ' . money($d['overdue_amount']) : ''),
    'realm' => 'dealer', 'user' => $u['name'], 'nav' => dealer_nav('payments'),
]);
?>
<div class="grid" style="grid-template-columns:1fr 1.4fr">
  <div>
    <div class="card" style="text-align:center">
      <h3>Pay via UPI</h3>
      <img src="qr.php" alt="UPI QR" style="width:200px;height:200px;border:1px solid var(--line);border-radius:12px;object-fit:contain;background:#fff">
      <p class="small muted" style="margin-top:10px">Scan with any UPI app<br>UPI ID: <strong><?= e($pt['upi_id'] ?: '—') ?></strong></p>
    </div>
    <div class="spacer"></div>
    <div class="card">
      <h3>Submit payment proof</h3>
      <p class="small muted">After paying, enter the UTR / reference number and attach a screenshot. Finance verifies it and your ledger updates.</p>
      <form method="post" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="upi">
        <label class="fld"><span class="lab">Amount paid (₹)</span><input name="amount" inputmode="decimal" required></label>
        <label class="fld"><span class="lab">UTR / UPI reference no.</span><input name="utr" maxlength="40" required></label>
        <label class="fld"><span class="lab">Payment screenshot</span><input type="file" name="screenshot" accept="image/png,image/jpeg,image/webp"></label>
        <button class="btn" style="width:100%">Submit for verification</button>
      </form>
      <hr class="sep">
      <details>
        <summary class="muted small" style="cursor:pointer">Paid by NEFT/RTGS/cheque instead?</summary>
        <form method="post" style="margin-top:10px">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="offline">
          <label class="fld"><span class="lab">Amount (₹)</span><input name="amount" inputmode="decimal" required></label>
          <label class="fld"><span class="lab">Mode</span><select name="mode"><option value="neft">NEFT</option><option value="rtgs">RTGS</option><option value="cheque">Cheque</option></select></label>
          <label class="fld"><span class="lab">Reference</span><input name="reference_no" maxlength="60"></label>
          <button class="btn ghost" style="width:100%">Submit</button>
        </form>
      </details>
    </div>
  </div>

  <div>
    <div class="card table-scroll">
      <h3>Open invoices</h3>
      <table class="t">
        <thead><tr><th>Invoice</th><th>Date</th><th>Due</th><th>Status</th><th class="num">Balance</th></tr></thead>
        <tbody>
        <?php if (!$invoices): ?><tr><td colspan="5" class="muted">No open invoices. You're all settled.</td></tr>
        <?php else: foreach ($invoices as $inv): $bal=(float)$inv['total']-(float)$inv['amount_paid']; $overdue=strtotime($inv['due_date'])<time(); ?>
          <tr><td><strong><?= e($inv['invoice_no']) ?></strong></td>
            <td class="muted"><?= e(date('d M Y', strtotime($inv['invoice_date']))) ?></td>
            <td class="<?= $overdue?'debit':'muted' ?>"><?= e(date('d M Y', strtotime($inv['due_date']))) ?></td>
            <td><?= status_pill($overdue && $inv['status']!=='paid' ? 'overdue' : $inv['status']) ?></td>
            <td class="num mono-num"><?= e(money($bal)) ?></td></tr>
        <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
    <div class="spacer"></div>
    <div class="card table-scroll">
      <h3>Payment history</h3>
      <table class="t">
        <thead><tr><th>Date</th><th>Mode</th><th>UTR / Ref</th><th>Status</th><th class="num">Amount</th></tr></thead>
        <tbody>
        <?php if (!$history): ?><tr><td colspan="5" class="muted">No payments yet.</td></tr>
        <?php else: foreach ($history as $p): ?>
          <tr><td class="muted"><?= e(date('d M Y', strtotime($p['created_at']))) ?></td>
            <td><?= e(strtoupper($p['mode'])) ?></td>
            <td class="small muted"><?= e($p['utr'] ?: ($p['reference_no'] ?: '—')) ?></td>
            <td><?= status_pill($p['status']) ?></td>
            <td class="num mono-num"><?= e(money($p['amount'])) ?></td></tr>
        <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
<?php view_foot();
