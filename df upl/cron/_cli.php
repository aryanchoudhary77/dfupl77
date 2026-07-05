<?php
/**
 * cron/_cli.php — shared bootstrap for scheduled CLI jobs.
 * Loads config + business logic WITHOUT starting a web session.
 * Guarded so it can never run over HTTP.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/../app/config.php';
require SHARED_PATH . '/db.php';
require SHARED_PATH . '/helpers.php';
require SHARED_PATH . '/audit.php';
require SHARED_PATH . '/ledger.php';
require SHARED_PATH . '/credit.php';
require SHARED_PATH . '/points.php';
require SHARED_PATH . '/scoring.php';
require SHARED_PATH . '/auth.php';   // send_sms / send_email

function cli_log(string $msg): void
{
    echo '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
}
