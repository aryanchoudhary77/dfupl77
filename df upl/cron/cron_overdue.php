<?php
/**
 * cron_overdue.php — DAILY.
 * Recomputes each dealer's overdue exposure, sets/clears the overdue flag
 * (which auto-blocks new orders), and sends an overdue reminder.
 *   Cron (hPanel):  0 6 * * *  php /home/uXXXX/cron/cron_overdue.php
 */
declare(strict_types=1);
require __DIR__ . '/_cli.php';

$dealers = q('SELECT id, dealer_code, mobile, overdue_flag FROM dealers WHERE status IN("active","blocked")')->fetchAll();
$flagged = 0;

foreach ($dealers as $d) {
    $id = (int) $d['id'];
    tx(function (PDO $pdo) use ($id) {
        $pdo->prepare('SELECT id FROM dealers WHERE id = ? FOR UPDATE')->execute([$id]);
        recompute_overdue($pdo, $id);
    });
    $row = q_one('SELECT overdue_flag, overdue_amount, mobile FROM dealers WHERE id = ?', [$id]);
    if ((int) $row['overdue_flag'] === 1) {
        $flagged++;
        send_sms($row['mobile'], 'Dreafield: ' . money($row['overdue_amount']) . ' is overdue on your account. New orders are paused until cleared.');
    }
}
cli_log("Overdue recompute complete. Dealers flagged overdue: $flagged of " . count($dealers) . '.');
