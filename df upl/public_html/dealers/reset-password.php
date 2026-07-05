<?php
/** Forced first-login password reset (after OTP login on a temp password). */
declare(strict_types=1);
define('REALM', 'dealer');
require __DIR__ . '/../../app/shared/bootstrap.php';
require SHARED_PATH . '/view.php';

$user = current_dealer_user();
if (!$user) {
    redirect('login.php');
}
if ((int) $user['must_reset'] === 0) {
    redirect('index.php');
}

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $p1 = post('password');
    $p2 = post('password2');
    if (strlen($p1) < 8) {
        $error = 'Password must be at least 8 characters.';
    } elseif ($p1 !== $p2) {
        $error = 'Passwords do not match.';
    } else {
        q(
            'UPDATE dealer_users SET password_hash = ?, must_reset = 0, temp_expires_at = NULL,
                    mobile_verified = 1, email_verified = 1 WHERE id = ?',
            [hash_password($p1), $user['id']]
        );
        audit_log('dealer_user.first_login_reset', 'dealer_user', $user['id']);
        flash_set('success', 'Password set. Welcome to Dreafield.');
        redirect('index.php');
    }
}

$GLOBALS['__auth_shell'] = true;
view_head(['title' => 'Set your password', 'realm' => 'dealer']);
?>
<div class="mark"><?= leaf_svg() ?> Dreafield</div>
<div class="tag">First sign-in — please set a new password</div>
<div class="alert warn">Password change required. This notice will stay until you set a new password.</div>
<?php if ($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?>
<form method="post" autocomplete="off">
  <?= csrf_field() ?>
  <label class="fld"><span class="lab">New password</span>
    <input name="password" type="password" minlength="8" required autofocus></label>
  <label class="fld"><span class="lab">Confirm password</span>
    <input name="password2" type="password" minlength="8" required></label>
  <button class="btn" style="width:100%">Save &amp; continue</button>
</form>
<?php view_foot();
