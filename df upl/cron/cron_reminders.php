<?php
/**
 * cron_reminders.php — DAILY.
 * Sends payment due-date reminders for invoices coming due in the next 3 days.
 *   Cron (hPanel):  0 9 * * *  php /home/uXXXX/cron/cron_reminders.php
 */
declare(strict_types=1);
require __DIR__ . '/_cli.php';

$due = q(
    "SELECT i.invoice_no, i.due_date, (i.total - i.amount_paid) bal, d.mobile, d.business_name
       FROM invoices i JOIN dealers d ON d.id = i.dealer_id
      WHERE i.status <> 'paid'
        AND i.due_date BETWEEN CURDATE() AND (CURDATE() + INTERVAL 3 DAY)
        AND (i.total - i.amount_paid) > 0"
)->fetchAll();

foreach ($due as $r) {
    send_sms($r['mobile'], 'Dreafield: invoice ' . $r['invoice_no'] . ' (' . money($r['bal']) . ') is due on ' . date('d M', strtotime($r['due_date'])) . '.');
}
cli_log('Sent ' . count($due) . ' upcoming-due reminders.');
