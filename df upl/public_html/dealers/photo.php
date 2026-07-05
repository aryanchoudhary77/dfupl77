<?php
declare(strict_types=1);
define('REALM', 'dealer');
require __DIR__ . '/../../app/shared/bootstrap.php';
require_dealer();
stream_dealer_photo((int) get('dealer_id'));
