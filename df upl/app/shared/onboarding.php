<?php
/**
 * shared/onboarding.php — admin-side dealer lifecycle.
 * Create / reset-password / freeze / temporary-limit / delete.
 * All accounts are admin-created (no public self-registration).
 */

declare(strict_types=1);

/** Next sequential dealer code, e.g. DLR-0006. */
function next_dealer_code(): string
{
    $max = (int) q_val("SELECT COALESCE(MAX(CAST(SUBSTRING(dealer_code,5) AS UNSIGNED)),0) FROM dealers WHERE dealer_code LIKE 'DLR-%'");
    return 'DLR-' . str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
}

/**
 * Create a dealer + its owner login (temp password). Returns the generated
 * code and the one-time temp password (caller shows it / sends via SMS+email).
 *
 * @param array $d business_name, owner_name, mobile, email, gstin, pan,
 *                 agri_licence_no, state, territory, district, pincode, address,
 *                 dealer_type, credit_limit, baseline_limit, opening_credits,
 *                 category, pricing_group, relationship_score
 */
function create_dealer(array $d, int $adminId): array
{
    $mobile = normalise_mobile($d['mobile'] ?? '');
    if (($d['business_name'] ?? '') === '' || ($d['owner_name'] ?? '') === '') {
        return ['ok' => false, 'reason' => 'Business name and owner name are required.'];
    }
    if (!valid_mobile($mobile)) {
        return ['ok' => false, 'reason' => 'A valid 10-digit mobile number is required.'];
    }
    if (($d['gstin'] ?? '') !== '' && !valid_gstin($d['gstin'])) {
        return ['ok' => false, 'reason' => 'GSTIN format looks invalid.'];
    }
    if (q_val('SELECT id FROM dealer_users WHERE mobile = ?', [$mobile])) {
        return ['ok' => false, 'reason' => 'A user with this mobile already exists.'];
    }

    $temp = generate_temp_password();
    $code = next_dealer_code();
    $category = in_array($d['category'] ?? '', ['New','Developing','Growth','Preferred','Premium'], true) ? $d['category'] : 'New';

    $result = tx(function (PDO $pdo) use ($d, $mobile, $temp, $code, $category, $adminId) {
        $pdo->prepare(
            'INSERT INTO dealers
                (dealer_code, business_name, owner_name, mobile, email, gstin, pan, agri_licence_no,
                 state, territory, district, pincode, address, dealer_type, status,
                 credit_limit, baseline_limit, category, pricing_group, relationship_score, headquarter_id, created_by)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $code, $d['business_name'], $d['owner_name'], $mobile, $d['email'] ?? null,
            $d['gstin'] ?? null, $d['pan'] ?? null, $d['agri_licence_no'] ?? null,
            $d['state'] ?? '', $d['territory'] ?? null, $d['district'] ?? null, $d['pincode'] ?? null,
            $d['address'] ?? null, $d['dealer_type'] ?? null, 'pending',
            (float) ($d['credit_limit'] ?? 0), (float) ($d['baseline_limit'] ?? 0),
            $category, $d['pricing_group'] ?? 'default', (int) ($d['relationship_score'] ?? 0),
            !empty($d['headquarter_id']) ? (int) $d['headquarter_id'] : null, $adminId,
        ]);
        $dealerId = (int) $pdo->lastInsertId();

        $pdo->prepare(
            'INSERT INTO dealer_users
                (dealer_id, name, mobile, email, password_hash, role, must_reset, temp_expires_at)
             VALUES (?,?,?,?,?,?,1, (NOW() + INTERVAL ? HOUR))'
        )->execute([
            $dealerId, $d['owner_name'], $mobile, $d['email'] ?? null,
            hash_password($temp), 'owner', TEMP_PASSWORD_TTL_HOURS,
        ]);
        $ownerId = (int) $pdo->lastInsertId();

        $opening = (int) ($d['opening_credits'] ?? 0);
        if ($opening > 0) {
            award_bonus_points($pdo, $dealerId, $opening, 'Opening reward credits (onboarding)', 'manual');
        }
        if (!empty($d['outstanding']) && (float) $d['outstanding'] > 0) {
            post_ledger($pdo, $dealerId, 'debit', 'opening', (float) $d['outstanding'], [
                'ref_type' => 'manual', 'narration' => 'Opening outstanding (onboarding)', 'created_by' => $adminId,
            ]);
        }

        audit_log('dealer.create', 'dealer', $dealerId, null, ['code' => $code, 'business' => $d['business_name']]);
        return ['dealer_id' => $dealerId, 'owner_id' => $ownerId];
    });

    // Deliver credentials (logged locally; SMS/email in production).
    send_sms($mobile, "Dreafield: account $code created. Temp password: $temp (valid " . TEMP_PASSWORD_TTL_HOURS . "h). Login at " . DEALER_BASE_URL . " and reset it.");
    if (!empty($d['email'])) {
        send_email($d['email'], 'Your Dreafield dealer account', "Dealer code: $code\nTemp password: $temp\nLogin: " . DEALER_BASE_URL);
    }

    return ['ok' => true, 'dealer_id' => $result['dealer_id'], 'dealer_code' => $code, 'temp_password' => $temp, 'mobile' => $mobile];
}

/** Resolve an HQ reference from bulk upload: accepts id, hq_code, or exact name. */
function resolve_headquarter_ref(string $ref): ?array
{
    $ref = trim($ref);
    if ($ref === '') {
        return null;
    }
    if (ctype_digit($ref)) {
        $hq = q_one('SELECT * FROM headquarters WHERE id = ?', [(int) $ref]);
        if ($hq) return $hq;
    }
    return q_one('SELECT * FROM headquarters WHERE UPPER(hq_code) = UPPER(?) OR UPPER(name) = UPPER(?) LIMIT 1', [$ref, $ref]) ?: null;
}

/** Create a minimal dealer from the bulk-dealer upload. Login id is dealer_code. */
function create_bulk_dealer(array $d, int $adminId): array
{
    $code = strtoupper(trim((string) ($d['dealer_code'] ?? '')));
    $name = trim((string) ($d['dealer_name'] ?? ''));
    $hqRef = trim((string) ($d['headquarter'] ?? ''));
    if ($code === '' || $name === '' || $hqRef === '') {
        return ['ok' => false, 'reason' => 'dealer_code, dealer_name and headquarter are required.'];
    }
    if (q_val('SELECT id FROM dealers WHERE dealer_code = ?', [$code])) {
        return ['ok' => false, 'reason' => "Dealer code '$code' already exists."];
    }
    if (q_val('SELECT id FROM dealer_users WHERE mobile = ?', [$code])) {
        return ['ok' => false, 'reason' => "Login ID '$code' already exists."];
    }
    $hq = resolve_headquarter_ref($hqRef);
    if (!$hq) {
        return ['ok' => false, 'reason' => "Headquarter '$hqRef' was not found."];
    }

    $password = 'Dealer@12345';
    $result = tx(function (PDO $pdo) use ($code, $name, $hq, $password, $adminId) {
        $pdo->prepare(
            'INSERT INTO dealers
                (dealer_code, business_name, owner_name, mobile, state, dealer_type, status,
                 credit_limit, baseline_limit, category, pricing_group, relationship_score,
                 risk_level, data_confidence, headquarter_id, created_by)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $code, $name, $name, $code, $hq['state'] ?? '', 'Retailer', 'active',
            0, 0, 'New', 'default', 0, 'green', 'low', (int) $hq['id'], $adminId,
        ]);
        $dealerId = (int) $pdo->lastInsertId();

        $pdo->prepare(
            'INSERT INTO dealer_users
                (dealer_id, name, mobile, email, password_hash, role, must_reset, temp_expires_at, is_active)
             VALUES (?,?,?,?,?,?,1,NULL,1)'
        )->execute([$dealerId, $name, $code, null, hash_password($password), 'owner']);

        audit_log('dealer.bulk_create', 'dealer', $dealerId, null, ['code' => $code, 'business' => $name, 'hq' => $hq['hq_code']]);
        return ['dealer_id' => $dealerId];
    });

    return [
        'ok' => true,
        'dealer_id' => $result['dealer_id'],
        'dealer_code' => $code,
        'dealer_name' => $name,
        'headquarter' => $hq['hq_code'],
        'login_id' => $code,
        'password' => $password,
    ];
}

/** Reset the owner's password to a new single-use temp password. */
function reset_dealer_password(int $dealerId, int $adminId): array
{
    $owner = q_one("SELECT * FROM dealer_users WHERE dealer_id = ? AND role = 'owner' ORDER BY id ASC LIMIT 1", [$dealerId]);
    if (!$owner) {
        return ['ok' => false, 'reason' => 'No owner login found for this dealer.'];
    }
    $temp = generate_temp_password();
    q('UPDATE dealer_users SET password_hash = ?, must_reset = 1, temp_expires_at = (NOW() + INTERVAL ? HOUR) WHERE id = ?',
        [hash_password($temp), TEMP_PASSWORD_TTL_HOURS, $owner['id']]);
    audit_log('dealer_user.password_reset', 'dealer_user', $owner['id'], null, null, 'Admin reset');
    send_sms($owner['mobile'], "Dreafield: your password was reset. Temp password: $temp (valid " . TEMP_PASSWORD_TTL_HOURS . "h).");
    return ['ok' => true, 'temp_password' => $temp, 'mobile' => $owner['mobile']];
}

/** Freeze / unfreeze credit (blocks new orders without changing the limit). */
function set_credit_frozen(int $dealerId, int $adminId, bool $frozen, string $reason = ''): array
{
    $old = (int) q_val('SELECT credit_frozen FROM dealers WHERE id = ?', [$dealerId]);
    q('UPDATE dealers SET credit_frozen = ? WHERE id = ?', [$frozen ? 1 : 0, $dealerId]);
    audit_log('credit.freeze', 'dealer', $dealerId, $old ? 'frozen' : 'active', $frozen ? 'frozen' : 'active', $reason);
    return ['ok' => true];
}

/** Assign a temporary credit limit with an expiry date. */
function set_temporary_limit(int $dealerId, int $adminId, float $amount, string $expires, string $reason = ''): array
{
    if ($amount <= 0 || strtotime($expires) === false) {
        return ['ok' => false, 'reason' => 'Provide a positive amount and a valid expiry date.'];
    }
    q('UPDATE dealers SET temp_limit = ?, temp_limit_expires = ? WHERE id = ?', [$amount, $expires, $dealerId]);
    audit_log('credit.temp_limit', 'dealer', $dealerId, null, ['amount' => $amount, 'expires' => $expires], $reason);
    return ['ok' => true];
}

function clear_temporary_limit(int $dealerId, int $adminId): array
{
    q('UPDATE dealers SET temp_limit = NULL, temp_limit_expires = NULL WHERE id = ?', [$dealerId]);
    audit_log('credit.temp_limit_clear', 'dealer', $dealerId);
    return ['ok' => true];
}

/**
 * Delete a dealer — only allowed when there is NO financial history.
 * Dealers with orders/invoices/ledger/payments must be suspended instead
 * (you never delete a counterparty with a financial trail).
 */
function delete_dealer(int $dealerId, int $adminId): array
{
    $hasHistory = (int) q_val(
        'SELECT
           (SELECT COUNT(*) FROM orders   WHERE dealer_id = ?) +
           (SELECT COUNT(*) FROM invoices WHERE dealer_id = ?) +
           (SELECT COUNT(*) FROM ledger_entries WHERE dealer_id = ?) +
           (SELECT COUNT(*) FROM payments WHERE dealer_id = ?)',
        [$dealerId, $dealerId, $dealerId, $dealerId]
    );
    if ($hasHistory > 0) {
        return ['ok' => false, 'reason' => 'Dealer has financial history — suspend instead of deleting.'];
    }
    $code = q_val('SELECT dealer_code FROM dealers WHERE id = ?', [$dealerId]);
    tx(function (PDO $pdo) use ($dealerId) {
        $pdo->prepare('DELETE FROM points_ledger WHERE dealer_id = ?')->execute([$dealerId]);
        $pdo->prepare('DELETE FROM dealer_users WHERE dealer_id = ?')->execute([$dealerId]);
        $pdo->prepare('DELETE FROM dealers WHERE id = ?')->execute([$dealerId]);
    });
    audit_log('dealer.delete', 'dealer', $dealerId, $code, null, 'Hard delete (no financial history)');
    return ['ok' => true];
}
