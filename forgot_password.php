<?php
require __DIR__ . '/lib.php';
settings();

if (!empty($_SESSION['user_id'])) redirect(is_dealer_session() ? 'customers.php' : 'index.php');
check_csrf();

$error = '';
$notice = '';
$verifiedRequestId = (int)($_SESSION['password_reset_verified_id'] ?? 0);
$showPasswordForm = false;
if ($verifiedRequestId > 0) {
    $verifiedRequest = one(
        "SELECT id FROM password_reset_otps
         WHERE id = ? AND email_hash = ? AND code_hash IS NOT NULL AND used_at IS NULL AND expires_at >= NOW()",
        [$verifiedRequestId, (string)($_SESSION['password_reset_email_hash'] ?? '')]
    );
    if ($verifiedRequest) {
        $showPasswordForm = true;
    } else {
        unset($_SESSION['password_reset_verified_id']);
    }
}
$showCodeForm = !$showPasswordForm && !empty($_SESSION['password_reset_email_hash']);
$emailInput = (string)($_SESSION['password_reset_email'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (post('action') === 'start_over') {
        unset(
            $_SESSION['password_reset_email'],
            $_SESSION['password_reset_email_hash'],
            $_SESSION['password_reset_verified_id']
        );
        redirect('forgot_password.php');
    } elseif (in_array(post('action'), ['request_code', 'resend_code'], true)) {
        $email = post('action') === 'resend_code'
            ? (string)($_SESSION['password_reset_email'] ?? '')
            : strtolower(trim(post('email')));
        if (!valid_user_email($email)) {
            $error = 'Enter a valid email address.';
            $emailInput = $email;
        } else {
            $emailHash = hash('sha256', $email);
            $_SESSION['password_reset_email'] = $email;
            $_SESSION['password_reset_email_hash'] = $emailHash;
            unset($_SESSION['password_reset_verified_id']);
            $ipHash = hash('sha256', client_ip());
            q("DELETE FROM password_reset_otps WHERE created_at < DATE_SUB(NOW(), INTERVAL 1 DAY)");

            $ipRequests = (int)val(
                "SELECT COUNT(*) FROM password_reset_otps WHERE ip_hash = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)",
                [$ipHash]
            );
            $emailRequests = (int)val(
                "SELECT COUNT(*) FROM password_reset_otps WHERE email_hash = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)",
                [$emailHash]
            );
            $recentRequest = (bool)one(
                "SELECT id FROM password_reset_otps WHERE email_hash = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 60 SECOND) LIMIT 1",
                [$emailHash]
            );
            $limited = $ipRequests >= 5 || $emailRequests >= 5 || $recentRequest;

            $user = one("SELECT id, email FROM users WHERE email = ? LIMIT 1", [$email]);
            $dealer = one("SELECT id, email FROM dealers WHERE email = ? LIMIT 1", [$email]);
            $accountType = null;
            $accountId = null;
            $code = null;
            if (!$limited && (bool)$user !== (bool)$dealer) {
                $accountType = $user ? 'user' : 'dealer';
                $accountId = (int)($user['id'] ?? $dealer['id']);
                $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            }

            $insert = q(
                "INSERT INTO password_reset_otps
                    (account_type, account_id, email_hash, ip_hash, code_hash, expires_at)
                 VALUES (?, ?, ?, ?, ?, " . ($code === null ? "NULL" : "DATE_ADD(NOW(), INTERVAL 10 MINUTE)") . ")",
                [$accountType, $accountId, $emailHash, $ipHash, $code === null ? null : password_hash($code, PASSWORD_DEFAULT)]
            );
            $newRequestId = (int)db()->lastInsertId();
            $showCodeForm = true;
            $notice = $limited
                ? 'Please wait before requesting another reset code.'
                : 'If an account uses this email, a reset code has been sent. Enter the code below; it expires in 10 minutes.';

            if ($code !== null) {
                $mailSent = false;
                try {
                    send_password_reset_code($email, $code);
                    $mailSent = true;
                } catch (PHPMailer\PHPMailer\Exception | RuntimeException $e) {
                    q("UPDATE password_reset_otps SET used_at = NOW() WHERE id = ?", [$newRequestId]);
                    error_log('Password reset email delivery failed: ' . $e->getMessage());
                    $notice = '';
                    $error = 'The email service could not send the reset code. Please try again later or contact your administrator.';
                }
                if ($mailSent) {
                    q(
                        "UPDATE password_reset_otps SET used_at = NOW()
                         WHERE account_type = ? AND account_id = ? AND id <> ? AND used_at IS NULL",
                        [$accountType, $accountId, $newRequestId]
                    );
                }
            }
            $showCodeForm = true;
            $showPasswordForm = false;
        }
    } elseif (post('action') === 'verify_code') {
        $code = post('code');
        if (!preg_match('/^\d{6}$/', $code)) {
            $error = 'Enter the 6-digit code from your email.';
        } else {
            $emailHash = (string)($_SESSION['password_reset_email_hash'] ?? '');
            $pdo = db();
            $pdo->beginTransaction();
            try {
                $request = $emailHash !== ''
                    ? one(
                        "SELECT * FROM password_reset_otps
                         WHERE email_hash = ? AND code_hash IS NOT NULL AND used_at IS NULL AND expires_at >= NOW()
                         ORDER BY id DESC LIMIT 1 FOR UPDATE",
                        [$emailHash]
                    )
                    : null;
                if (!$request || (int)$request['attempts'] >= 5) {
                    $error = 'This code is invalid or expired. Request a new one.';
                    $pdo->commit();
                } elseif (!password_verify($code, $request['code_hash'])) {
                    $attempts = (int)$request['attempts'] + 1;
                    q(
                        "UPDATE password_reset_otps SET attempts = ?, used_at = IF(? >= 5, NOW(), used_at) WHERE id = ?",
                        [$attempts, $attempts, (int)$request['id']]
                    );
                    $error = $attempts >= 5
                        ? 'Too many incorrect attempts. Request a new code.'
                        : 'This code is incorrect. Check your email and try again.';
                    $pdo->commit();
                } else {
                    if (!in_array($request['account_type'], ['user', 'dealer'], true)) {
                        $account = false;
                        $table = '';
                    } else {
                        $table = $request['account_type'] === 'user' ? 'users' : 'dealers';
                        $account = one("SELECT email FROM {$table} WHERE id = ?", [(int)$request['account_id']]);
                    }
                    if (!$account || !hash_equals($request['email_hash'], hash('sha256', strtolower(trim((string)$account['email']))))) {
                        q("UPDATE password_reset_otps SET used_at = NOW() WHERE id = ?", [(int)$request['id']]);
                        $error = 'This code is invalid or expired. Request a new one.';
                        $pdo->commit();
                    } else {
                        $pdo->commit();
                        $_SESSION['password_reset_verified_id'] = (int)$request['id'];
                        $showCodeForm = false;
                        $showPasswordForm = true;
                        $notice = 'Code verified. Set your new password below.';
                    }
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
        }
        $showCodeForm = !$showPasswordForm && !empty($_SESSION['password_reset_email_hash']);
    } elseif (post('action') === 'save_password') {
        $password = (string)($_POST['password'] ?? '');
        $confirm = (string)($_POST['confirm_password'] ?? '');
        if (strlen($password) < 8) {
            $error = 'Password must be at least 8 characters.';
        } elseif ($password !== $confirm) {
            $error = 'The passwords do not match.';
        } else {
            $verifiedId = (int)($_SESSION['password_reset_verified_id'] ?? 0);
            $emailHash = (string)($_SESSION['password_reset_email_hash'] ?? '');
            $pdo = db();
            $pdo->beginTransaction();
            try {
                $request = $verifiedId > 0 && $emailHash !== ''
                    ? one(
                        "SELECT * FROM password_reset_otps
                         WHERE id = ? AND email_hash = ? AND code_hash IS NOT NULL
                           AND used_at IS NULL AND expires_at >= NOW()
                         LIMIT 1 FOR UPDATE",
                        [$verifiedId, $emailHash]
                    )
                    : null;
                if (!$request || (int)$request['attempts'] >= 5 ||
                    !in_array($request['account_type'], ['user', 'dealer'], true)) {
                    $error = 'Code verification expired. Request a new reset code.';
                    $pdo->commit();
                    unset($_SESSION['password_reset_verified_id']);
                    $showPasswordForm = false;
                    $showCodeForm = !empty($_SESSION['password_reset_email_hash']);
                } else {
                    $table = $request['account_type'] === 'user' ? 'users' : 'dealers';
                    $account = one("SELECT email FROM {$table} WHERE id = ?", [(int)$request['account_id']]);
                    if (!$account || !hash_equals($request['email_hash'], hash('sha256', strtolower(trim((string)$account['email']))))) {
                        q("UPDATE password_reset_otps SET used_at = NOW() WHERE id = ?", [(int)$request['id']]);
                        $error = 'Code verification expired. Request a new reset code.';
                        $pdo->commit();
                        unset($_SESSION['password_reset_verified_id']);
                        $showPasswordForm = false;
                        $showCodeForm = !empty($_SESSION['password_reset_email_hash']);
                    } else {
                        if ($table === 'users') {
                            q("UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?",
                              [password_hash($password, PASSWORD_DEFAULT), (int)$request['account_id']]);
                        } else {
                            q("UPDATE dealers SET password_hash = ? WHERE id = ?",
                              [password_hash($password, PASSWORD_DEFAULT), (int)$request['account_id']]);
                        }
                        q("UPDATE password_reset_otps SET used_at = NOW() WHERE id = ?", [(int)$request['id']]);
                        q(
                            "UPDATE password_reset_otps SET used_at = NOW()
                             WHERE account_type = ? AND account_id = ? AND id <> ? AND used_at IS NULL",
                            [$request['account_type'], (int)$request['account_id'], (int)$request['id']]
                        );
                        $pdo->commit();
                        unset(
                            $_SESSION['password_reset_email_hash'],
                            $_SESSION['password_reset_email'],
                            $_SESSION['password_reset_verified_id']
                        );
                        $_SESSION['login_msg'] = 'Password reset successfully. Log in with your new password.';
                        redirect('login.php');
                    }
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
        }
    }
}
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow"><title>Forgot password · ISP Billing</title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap">
<link rel="stylesheet" href="assets/style.css?v=10"><link rel="stylesheet" href="assets/theme.css?v=27"></head>
<body class="lg-body">
<main class="lg">
  <section class="lg-brand">
    <div class="lg-orb a"></div><div class="lg-orb b"></div>
    <div class="lg-top"><img class="lg-brand-logo" src="assets/brand/my-internet-services-horizontal-light.svg?v=2" alt="My Internet Services"></div>
    <div class="lg-hero"><h1>Account recovery</h1><p>Reset your password securely using the email address saved on your account.</p></div>
    <div class="lg-foot"><?= icon('check') ?> One-time code · expires in 10 minutes</div>
  </section>
  <section class="lg-form">
    <div class="lg-card">
      <div class="lg-mhead"><img class="lg-brand-logo" src="assets/brand/my-internet-services-horizontal.svg?v=2" alt="My Internet Services"></div>
      <h2>Reset password</h2>
      <p class="muted"><?= $showPasswordForm ? 'Your code is verified. Choose a new password.' : ($showCodeForm ? 'Enter the 6-digit code sent to your account email.' : 'Enter the email address saved on your account to receive a one-time code.') ?></p>
      <?php if ($error !== ''): ?><div class="flash error"><?= e($error) ?></div><?php endif; ?>
      <?php if ($notice !== ''): ?><div class="flash success"><?= e($notice) ?></div><?php endif; ?>
      <?php if (!$showCodeForm && !$showPasswordForm): ?>
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="request_code">
        <div class="field"><label for="reset_email">Account email</label><input id="reset_email" type="email" name="email" maxlength="254" autocomplete="email" value="<?= e($emailInput) ?>" required></div>
        <button class="btn primary block lg-btn">Send reset code</button>
      </form>
      <?php elseif ($showCodeForm): ?>
      <form method="post" style="margin-top:22px">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="verify_code">
        <div class="field"><label for="reset_code">6-digit email code</label><input id="reset_code" type="text" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required></div>
        <button class="btn primary block lg-btn">Verify code</button>
      </form>
      <form method="post" style="margin-top:10px">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="resend_code">
        <button class="btn block lg-btn">Send another code</button>
      </form>
      <form method="post" style="margin-top:10px">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="start_over">
        <button class="btn block lg-btn">Use a different email</button>
      </form>
      <?php elseif ($showPasswordForm): ?>
      <form method="post" style="margin-top:22px">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_password">
        <div class="field"><label for="reset_password">New password</label><input id="reset_password" type="password" name="password" minlength="8" autocomplete="new-password" required></div>
        <div class="field"><label for="reset_confirm">Confirm new password</label><input id="reset_confirm" type="password" name="confirm_password" minlength="8" autocomplete="new-password" required></div>
        <button class="btn primary block lg-btn">Change password</button>
      </form>
      <?php endif; ?>
      <p class="small muted lg-note"><a href="login.php">Back to login</a></p>
    </div>
  </section>
</main></body></html>
