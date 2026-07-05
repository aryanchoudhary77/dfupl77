<?php
/**
 * cron_points_expiry.php — retained for scheduling compatibility.
 * Reward credits NEVER EXPIRE under the current policy, so this job is a no-op.
 * Kept so an existing cron entry doesn't error; remove the cron line if unused.
 */
declare(strict_types=1);
require __DIR__ . '/_cli.php';

$n = expire_points();   // always 0 — credits do not expire
cli_log("Points-expiry job ran (no-op): reward credits never expire. Expired=$n.");
