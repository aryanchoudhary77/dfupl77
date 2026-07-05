<?php
/** Admin login — email + password, with TOTP 2FA for finance/admin roles. */
declare(strict_types=1);
define('REALM', 'admin');
require __DIR__ . '/../../app/shared/bootstrap.php';
require SHARED_PATH . '/view.php';

if (current_admin()) {
    redirect('index.php');
}

$step = 'creds';
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (post('action') === 'totp') {
        $adminId = (int) ($_SESSION['pending_admin_id'] ?? 0);
        $admin = $adminId ? q_one('SELECT * FROM admin_users WHERE id = ? AND is_active = 1', [$adminId]) : null;
        if ($admin && $admin['twofa_secret'] && totp_verify($admin['twofa_secret'], post('code'))) {
            unset($_SESSION['pending_admin_id']);
            admin_complete_login($admin);
            redirect('index.php');
        }
        $error = 'Invalid authentication code.';
        $step = 'totp';
    } else {
        $res = admin_attempt_login(post('email'), post('password'));
        if (!$res['ok']) {
            $error = $res['reason'];
        } elseif ($res['twofa_required'] && !empty($res['admin']['twofa_secret'])) {
            $_SESSION['pending_admin_id'] = (int) $res['admin']['id'];
            $step = 'totp';
        } else {
            // No 2FA secret enrolled yet — allow in but nudge to enrol.
            if ($res['twofa_required']) {
                flash_set('warn', '2FA is required for your role. Please enrol an authenticator soon.');
            }
            admin_complete_login($res['admin']);
            redirect('index.php');
        }
    }
}

$devCode = null;
if (APP_DEBUG && $step === 'totp') {
    $a = q_one('SELECT twofa_secret FROM admin_users WHERE id = ?', [(int) ($_SESSION['pending_admin_id'] ?? 0)]);
    if ($a && $a['twofa_secret']) { $devCode = totp_code($a['twofa_secret']); }
}

$GLOBALS['__auth_shell'] = true;
view_head(['title' => 'Admin sign in', 'realm' => 'admin']);
?>
<div class="mark"><?= leaf_svg() ?> Dreafield</div>
<div class="tag">Admin Portal · authorised staff only</div>
<?php render_flash(); ?>
<?php if ($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?>

<?php if ($step === 'creds'): ?>
  <form method="post" autocomplete="off">
    <?= csrf_field() ?>
    <label class="fld"><span class="lab">Work email</span><input name="email" type="email" required autofocus></label>
    <label class="fld"><span class="lab">Password</span><input name="password" type="password" required></label>
    <button class="btn" style="width:100%">Sign in</button>
  </form>
<?php else: ?>
  <form method="post" autocomplete="off">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="totp">
    <p class="muted small">Enter the 6-digit code from your authenticator app.</p>
    <?php if ($devCode): ?><div class="alert warn small">Local demo — current code is <strong><?= e($devCode) ?></strong>.</div><?php endif; ?>
    <label class="fld"><span class="lab">Authentication code</span><input name="code" inputmode="numeric" maxlength="6" required autofocus></label>
    <button class="btn" style="width:100%">Verify</button>
  </form>
<?php endif;
view_foot();
