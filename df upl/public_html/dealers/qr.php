<?php
declare(strict_types=1);
define('REALM', 'dealer');
require __DIR__ . '/../../app/shared/bootstrap.php';
require_dealer();
stream_payment_qr((int) current_dealer()['id']);
