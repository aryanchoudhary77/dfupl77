<?php
/** Dealer login — mobile + OTP (primary), mobile + password (secondary). */
declare(strict_types=1);
define('REALM', 'dealer');
require __DIR__ . '/../../app/shared/bootstrap.php';
require SHARED_PATH . '/view.php';

if (current_dealer_user()) {
    redirect('index.php');
}

$step = 'request';
$mobile = '';
$identifier = '';
$devOtp = null;
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');
    $mobile = normalise_mobile(post('mobile'));

    if ($action === 'password') {
        // Secondary path
        $identifier = trim(post('identifier'));
        $user = dealer_password_login($identifier, post('password'));
        if ($user) {
            dealer_complete_login($user);
            redirect('index.php');
        }
        $error = 'Invalid login ID or password.';
    } elseif ($action === 'send_otp') {
        if (!valid_mobile($mobile)) {
            $error = 'Enter a valid 10-digit mobile number.';
        } elseif (is_locked_out('dealer', $mobile)) {
            $error = 'Too many attempts. Please try again in a few minutes.';
        } else {
            dealer_start_login_otp($mobile);
            $step = 'verify';
            if (APP_DEBUG) { // local convenience only
                $line = @file(STORAGE_PATH . '/notifications.log');
                if ($line && preg_match('/OTP: (\d{6})/', end($line), $m)) { $devOtp = $m[1]; }
            }
        }
    } elseif ($action === 'verify_otp') {
        $user = dealer_verify_login_otp($mobile, post('otp'));
        if ($user) {
            dealer_complete_login($user);
            redirect('index.php');
        }
        $error = 'Incorrect or expired OTP.';
        $step = 'verify';
    }
}

$GLOBALS['__auth_shell'] = true;
view_head(['title' => 'Sign in', 'realm' => 'dealer']);
?>
<div class="mark"><?= leaf_svg() ?> Dreafield</div>
<div class="tag">Dealer Portal · sign in to your account</div>
<?php if ($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?>

<?php if ($step === 'request'): ?>
  <form method="post" autocomplete="off">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="send_otp">
    <label class="fld"><span class="lab">Registered mobile number</span>
      <input name="mobile" inputmode="numeric" maxlength="13" placeholder="9876543210" value="<?= e($mobile) ?>" required>
    </label>
    <button class="btn" style="width:100%">Send OTP</button>
  </form>
  <hr class="sep">
  <details>
    <summary class="muted small" style="cursor:pointer">Sign in with a password instead</summary>
    <form method="post" autocomplete="off" style="margin-top:10px">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="password">
      <label class="fld"><span class="lab">Login ID</span>
        <input name="identifier" placeholder="Dealer code or mobile" value="<?= e($identifier ?: $mobile) ?>" required></label>
      <label class="fld"><span class="lab">Password</span>
        <input name="password" type="password" required></label>
      <button class="btn ghost" style="width:100%">Sign in</button>
    </form>
  </details>
<?php else: ?>
  <form method="post" autocomplete="off">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="verify_otp">
    <input type="hidden" name="mobile" value="<?= e($mobile) ?>">
    <p class="muted small">We sent a 6-digit code to <strong><?= e($mobile) ?></strong> (valid <?= (int)(OTP_TTL_SECONDS/60) ?> min).</p>
    <?php if ($devOtp): ?>
      <div class="alert warn small">Local demo — OTP is <strong><?= e($devOtp) ?></strong> (in production this only goes by SMS).</div>
    <?php endif; ?>
    <label class="fld"><span class="lab">Enter OTP</span>
      <input name="otp" inputmode="numeric" maxlength="6" placeholder="••••••" required autofocus></label>
    <button class="btn" style="width:100%">Verify &amp; continue</button>
  </form>
  <p class="small" style="margin-top:14px"><a href="login.php">← Use a different number</a></p>
<?php endif; ?>
<?php view_foot();
