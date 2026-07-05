<?php
/**
 * cron_leaderboard.php — MONTHLY (run on the 1st).
 * Awards the previous month's #1 dealer the configured reward credits (once).
 *   Cron (hPanel):  0 3 1 * *  php /home/uXXXX/cron/cron_leaderboard.php
 */
declare(strict_types=1);
require __DIR__ . '/_cli.php';
require SHARED_PATH . '/community.php';

$period = date('Y-m', strtotime('first day of last month'));
$winner = award_leaderboard($period);
if ($winner) {
    cli_log("Leaderboard {$period}: awarded {$winner['credits']} credits to {$winner['business_name']} (#{$winner['dealer_id']}).");
} else {
    cli_log("Leaderboard {$period}: no sales — no award.");
}
