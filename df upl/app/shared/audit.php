<?php
/**
 * shared/audit.php — append-only audit trail.
 *
 * Call audit_log() on EVERY privileged change (credit limits, payments,
 * point grants, role changes, overrides). Never UPDATE/DELETE these rows.
 */

declare(strict_types=1);

/**
 * @param string      $action     e.g. 'credit_limit.update'
 * @param string|null $entityType e.g. 'dealer'
 * @param mixed       $entityId
 * @param mixed       $old        old value (scalar or array; arrays are JSON-encoded)
 * @param mixed       $new        new value
 * @param string|null $reason     mandatory for overrides
 */
function audit_log(
    string $action,
    ?string $entityType = null,
    $entityId = null,
    $old = null,
    $new = null,
    ?string $reason = null
): void {
    // Identify the actor from whichever realm is active.
    $actorType = 'system';
    $actorId   = null;
    $actorName = 'system';

    if (!empty($_SESSION['admin_id'])) {
        $actorType = 'admin';
        $actorId   = (int) $_SESSION['admin_id'];
        $actorName = $_SESSION['admin_name'] ?? ('admin#' . $actorId);
    } elseif (!empty($_SESSION['dealer_user_id'])) {
        $actorType = 'dealer';
        $actorId   = (int) $_SESSION['dealer_user_id'];
        $actorName = $_SESSION['dealer_user_name'] ?? ('dealer_user#' . $actorId);
    }

    $enc = static function ($v): ?string {
        if ($v === null) {
            return null;
        }
        return is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE);
    };

    q(
        'INSERT INTO audit_log
            (actor_type, actor_id, actor_name, action, entity_type, entity_id,
             old_value, new_value, reason, ip)
         VALUES (?,?,?,?,?,?,?,?,?,?)',
        [
            $actorType,
            $actorId,
            $actorName,
            $action,
            $entityType,
            $entityId === null ? null : (string) $entityId,
            $enc($old),
            $enc($new),
            $reason,
            function_exists('client_ip') ? client_ip() : ($_SERVER['REMOTE_ADDR'] ?? null),
        ]
    );
}
