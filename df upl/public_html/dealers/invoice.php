<?php
/** Dealer — view / print / download an invoice (own invoices only). */
declare(strict_types=1);
define('REALM', 'dealer');
require __DIR__ . '/../../app/shared/bootstrap.php';

$u = require_dealer();
$did = (int) current_dealer()['id'];
$bundle = get_invoice_bundle((int) get('id'));

if (!$bundle || (int) $bundle['invoice']['dealer_id'] !== $did) {
    http_response_code(404);
    exit('Invoice not found.');
}

$html = render_invoice_document($bundle, ['back_url' => 'orders.php']);
if (get('pdf') && maybe_stream_pdf($html, $bundle['invoice']['invoice_no'] . '.pdf')) {
    exit;
}
echo $html;
