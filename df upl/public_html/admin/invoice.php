<?php
/** Admin — view / print / download any invoice. */
declare(strict_types=1);
define('REALM', 'admin');
require __DIR__ . '/../../app/shared/bootstrap.php';

require_perm('order.view');
$bundle = get_invoice_bundle((int) get('id'));
if (!$bundle) {
    http_response_code(404);
    exit('Invoice not found.');
}

$html = render_invoice_document($bundle, ['back_url' => 'dealer.php?id=' . (int) $bundle['invoice']['dealer_id']]);
if (get('pdf') && maybe_stream_pdf($html, $bundle['invoice']['invoice_no'] . '.pdf')) {
    exit;
}
echo $html;
