<?php
/**
 * shared/invoice_pdf.php — branded GST invoice renderer.
 *
 * Produces a self-contained, print-optimised HTML document (works as PDF via
 * the browser's "Save as PDF"). If the Dompdf library is installed via
 * Composer, maybe_stream_pdf() will stream a true server-side PDF instead.
 * Templates (Standard / Distributor / Dealer) drive branding, header/footer,
 * terms, watermark and accent colour.
 */

declare(strict_types=1);

/** Fetch everything needed to render an invoice; returns null if not found. */
function get_invoice_bundle(int $invoiceId): ?array
{
    $invoice = q_one('SELECT * FROM invoices WHERE id = ?', [$invoiceId]);
    if (!$invoice) {
        return null;
    }
    $dealer = q_one('SELECT * FROM dealers WHERE id = ?', [$invoice['dealer_id']]);
    $items = $invoice['order_id']
        ? q('SELECT * FROM order_items WHERE order_id = ?', [$invoice['order_id']])->fetchAll()
        : [];
    $template = null;
    if (!empty($invoice['template_id'])) {
        $template = q_one('SELECT * FROM invoice_templates WHERE id = ?', [$invoice['template_id']]);
    }
    if (!$template) {
        $template = q_one('SELECT * FROM invoice_templates WHERE is_default = 1 AND active = 1 LIMIT 1')
            ?: ['company_name' => 'Dreafield Agri Solutions', 'header_html' => '', 'footer_html' => '',
                'terms' => '', 'watermark' => null, 'accent_color' => '#1f4d2e', 'logo_path' => null, 'doc_type' => 'standard'];
    }
    return ['invoice' => $invoice, 'dealer' => $dealer, 'items' => $items, 'template' => $template];
}

/** Render the full invoice document (HTML string). */
function render_invoice_document(array $b, array $opts = []): string
{
    $inv = $b['invoice'];
    $d = $b['dealer'];
    $tpl = $b['template'];
    $items = $b['items'];
    $accent = $tpl['accent_color'] ?: '#1f4d2e';
    $intra = (float) $inv['cgst'] > 0 || (float) $inv['sgst'] > 0;
    $showToolbar = $opts['show_toolbar'] ?? true;
    $back = $opts['back_url'] ?? null;

    ob_start(); ?>
<!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($inv['invoice_no']) ?> · <?= e($tpl['company_name']) ?></title>
<style>
  :root{ --accent: <?= e($accent) ?>; }
  *{box-sizing:border-box}
  body{font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;color:#1c271f;margin:0;background:#eee}
  .sheet{max-width:820px;margin:18px auto;background:#fff;padding:34px 38px;position:relative;box-shadow:0 6px 30px -12px rgba(0,0,0,.3)}
  .wm{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;font-size:120px;font-weight:800;color:rgba(0,0,0,.05);transform:rotate(-25deg);pointer-events:none;letter-spacing:6px}
  .head{display:flex;justify-content:space-between;align-items:flex-start;border-bottom:3px solid var(--accent);padding-bottom:16px}
  .co{font-size:22px;font-weight:800;color:var(--accent)}
  .co .logo{max-height:54px;margin-bottom:6px;display:block}
  .muted{color:#667}
  .title{text-align:right}
  .title h1{margin:0;font-size:26px;color:var(--accent);letter-spacing:1px}
  .meta{display:flex;justify-content:space-between;margin-top:20px;gap:24px;font-size:13.5px}
  .meta .box{flex:1}
  .meta h4{margin:0 0 6px;font-size:11px;text-transform:uppercase;letter-spacing:.08em;color:#889}
  table.items{width:100%;border-collapse:collapse;margin-top:22px;font-size:13.5px}
  table.items th{background:var(--accent);color:#fff;text-align:left;padding:9px 10px;font-size:11.5px;text-transform:uppercase;letter-spacing:.05em}
  table.items td{padding:9px 10px;border-bottom:1px solid #eee}
  .num{text-align:right;font-variant-numeric:tabular-nums}
  .totals{margin-top:16px;margin-left:auto;width:300px;font-size:14px}
  .totals .r{display:flex;justify-content:space-between;padding:5px 0}
  .totals .grand{border-top:2px solid var(--accent);margin-top:6px;padding-top:8px;font-weight:800;font-size:16px;color:var(--accent)}
  .terms{margin-top:26px;font-size:11.5px;color:#556;white-space:pre-line;border-top:1px solid #eee;padding-top:12px}
  .foot{margin-top:14px;font-size:11.5px;color:#778;text-align:center}
  .toolbar{max-width:820px;margin:14px auto 0;display:flex;gap:8px;justify-content:flex-end}
  .btn{padding:9px 16px;border-radius:8px;border:1px solid var(--accent);background:var(--accent);color:#fff;font-weight:700;cursor:pointer;text-decoration:none;font-size:13px}
  .btn.ghost{background:#fff;color:var(--accent)}
  @media print{ body{background:#fff} .toolbar{display:none} .sheet{box-shadow:none;margin:0;max-width:none} }
</style>
</head><body>
<?php if ($showToolbar): ?>
<div class="toolbar">
  <?php if ($back): ?><a class="btn ghost" href="<?= e($back) ?>">← Back</a><?php endif; ?>
  <a class="btn ghost" href="?id=<?= (int)$inv['id'] ?>&pdf=1">Download PDF</a>
  <button class="btn" onclick="window.print()">Print</button>
</div>
<?php endif; ?>
<div class="sheet">
  <?php if (!empty($tpl['watermark'])): ?><div class="wm"><?= e($tpl['watermark']) ?></div><?php endif; ?>
  <div class="head">
    <div>
      <?php if (!empty($tpl['logo_path'])): ?><img class="logo" src="<?= e($tpl['logo_path']) ?>" alt="logo"><?php endif; ?>
      <div class="co"><?= e($tpl['company_name']) ?></div>
      <div class="muted" style="font-size:12px;margin-top:4px"><?= nl2br(e($tpl['header_html'] ?? '')) ?></div>
    </div>
    <div class="title">
      <h1>TAX INVOICE</h1>
      <div class="muted"><?= e($inv['invoice_no']) ?></div>
      <div class="muted">Date: <?= e(date('d M Y', strtotime($inv['invoice_date']))) ?></div>
      <div class="muted">Due: <?= e(date('d M Y', strtotime($inv['due_date']))) ?></div>
    </div>
  </div>

  <div class="meta">
    <div class="box">
      <h4>Billed to</h4>
      <strong><?= e($d['business_name']) ?></strong> (<?= e($d['dealer_code']) ?>)<br>
      <?= e($d['address'] ?: ($d['district'] . ', ' . $d['state'])) ?><br>
      <?php if ($d['gstin']): ?>GSTIN: <?= e($d['gstin']) ?><br><?php endif; ?>
      <?php if ($d['pan']): ?>PAN: <?= e($d['pan']) ?><?php endif; ?>
    </div>
    <div class="box" style="text-align:right">
      <h4>Place of supply</h4>
      <?= e($inv['place_of_supply'] ?: $d['state']) ?><br>
      <?php if ($inv['ewaybill_no']): ?>E-way: <?= e($inv['ewaybill_no']) ?><br><?php endif; ?>
      <?php if ($inv['irn']): ?>IRN: <?= e($inv['irn']) ?><?php endif; ?>
    </div>
  </div>

  <table class="items">
    <thead><tr><th>#</th><th>Description</th><th class="num">Qty</th><th class="num">Rate</th><th class="num">GST%</th><th class="num">Amount</th></tr></thead>
    <tbody>
    <?php if ($items): $i = 0; foreach ($items as $it): $i++; ?>
      <tr><td><?= $i ?></td><td><?= e($it['name']) ?><div class="muted" style="font-size:11px"><?= e($it['sku']) ?></div></td>
        <td class="num"><?= (int)$it['qty'] ?></td>
        <td class="num"><?= e(money($it['unit_price'])) ?></td>
        <td class="num"><?= rtrim(rtrim(number_format((float)$it['gst_rate'],2),'0'),'.') ?></td>
        <td class="num"><?= e(money($it['line_total'])) ?></td></tr>
    <?php endforeach; else: ?>
      <tr><td>1</td><td>As per invoice</td><td class="num">—</td><td class="num">—</td><td class="num">—</td><td class="num"><?= e(money($inv['taxable_value'])) ?></td></tr>
    <?php endif; ?>
    </tbody>
  </table>

  <div class="totals">
    <div class="r"><span>Taxable value</span><span class="num"><?= e(money($inv['taxable_value'])) ?></span></div>
    <?php if ($intra): ?>
      <div class="r"><span>CGST</span><span class="num"><?= e(money($inv['cgst'])) ?></span></div>
      <div class="r"><span>SGST</span><span class="num"><?= e(money($inv['sgst'])) ?></span></div>
    <?php else: ?>
      <div class="r"><span>IGST</span><span class="num"><?= e(money($inv['igst'])) ?></span></div>
    <?php endif; ?>
    <div class="r grand"><span>Total</span><span class="num"><?= e(money($inv['total'])) ?></span></div>
    <?php if ((float)$inv['amount_paid'] > 0): ?><div class="r"><span>Paid</span><span class="num"><?= e(money($inv['amount_paid'])) ?></span></div>
    <div class="r"><span>Balance</span><span class="num"><?= e(money((float)$inv['total'] - (float)$inv['amount_paid'])) ?></span></div><?php endif; ?>
  </div>

  <?php if (!empty($tpl['terms'])): ?><div class="terms"><strong>Terms &amp; Conditions</strong><br><?= e($tpl['terms']) ?></div><?php endif; ?>
  <div class="foot"><?= nl2br(e($tpl['footer_html'] ?? '')) ?></div>
</div>
</body></html>
<?php
    return ob_get_clean();
}

/**
 * If Dompdf is installed (composer require dompdf/dompdf), stream a real PDF.
 * Returns true if it streamed (and exits), false if the caller should echo HTML.
 */
function maybe_stream_pdf(string $html, string $filename): bool
{
    if (!class_exists('Dompdf\\Dompdf')) {
        return false;
    }
    $cls = 'Dompdf\\Dompdf';
    $dompdf = new $cls();
    $dompdf->loadHtml($html);
    $dompdf->setPaper('A4');
    $dompdf->render();
    $dompdf->stream($filename, ['Attachment' => true]);
    return true;
}
