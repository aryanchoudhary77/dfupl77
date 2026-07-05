<?php
/** Admin — stream a payment screenshot (scoped to the admin's HQ). */
declare(strict_types=1);
define('REALM', 'admin');
require __DIR__ . '/../../app/shared/bootstrap.php';
require_perm('payment.verify');
$pid = (int) get('id');
$dealerId = (int) (q_val('SELECT dealer_id FROM payments WHERE id = ?', [$pid]) ?? 0);
if (!$dealerId || !dealer_in_scope($dealerId)) {
    http_response_code(404); exit('Not found');
}
stream_payment_screenshot($pid);
