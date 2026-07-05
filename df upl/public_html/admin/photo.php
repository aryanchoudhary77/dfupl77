<?php
declare(strict_types=1);
define('REALM', 'admin');
require __DIR__ . '/../../app/shared/bootstrap.php';
require_admin();
stream_dealer_photo((int) get('dealer_id'));
