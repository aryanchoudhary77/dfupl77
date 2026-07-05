<?php
/**
 * cron_score.php — MONTHLY full recompute (decay + trajectory).
 * Produces RECOMMENDATIONS only; it never silently changes a credit limit.
 *   Cron (hPanel):  0 2 1 * *  php /home/uXXXX/cron/cron_score.php
 */
declare(strict_types=1);
require __DIR__ . '/_cli.php';

$dealers = q('SELECT id FROM dealers')->fetchAll();
$moved = 0;

foreach ($dealers as $d) {
    $id = (int) $d['id'];
    $before = (int) q_val('SELECT relationship_score FROM dealers WHERE id = ?', [$id]);
    $res = apply_relationship_score($id);
    if ($res['score']['score'] !== $before) {
        $moved++;
    }
}
cli_log('Monthly score/risk recompute complete for ' . count($dealers) . " dealers ($moved score changes). Limit recommendations refreshed; no limits auto-changed.");
