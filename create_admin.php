<?php
require __DIR__ . '/lib.php';
require_login();
require_super_admin();
check_csrf();

$formError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    once_check('create_admin.php');
    $fullName = trim(post('full_name'));
    $username = strtolower(trim(post('username')));
    $email = strtolower(trim(post('email')));
    $password = (string)($_POST['password'] ?? '');

    if ($fullName === '' || mb_strlen($fullName, 'UTF-8') > 100) {
        $formError = 'Full name is required and must be 100 characters or fewer.';
    } elseif (!valid_user_username($username)) {
        $formError = 'Username must be 3-30 characters (a-z, 0-9, _ .).';
    } elseif (!valid_user_email($email)) {
        $formError = 'Enter a valid email address (maximum 254 characters).';
    } elseif (strlen($password) < 8) {
        $formError = 'Password must be at least 8 characters.';
    } elseif (one("SELECT id FROM users WHERE username = ?", [$username])) {
        $formError = 'This username is already in use.';
    } elseif (one("SELECT id FROM users WHERE email = ?", [$email])) {
        $formError = 'This email address is already in use.';
    } elseif (one("SELECT id FROM dealers WHERE email = ?", [$email])) {
        $formError = 'This email address is already assigned to a dealer.';
    } else {
        try {
            q("INSERT INTO users (username, role, full_name, email, password_hash, must_change_password)
               VALUES (?, 'admin', ?, ?, ?, 1)",
              [$username, $fullName, $email, password_hash($password, PASSWORD_DEFAULT)]);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) !== 1062) throw $e;
            $formError = 'This username or email address is already in use.';
        }
        if ($formError === '') {
            flash('Client Admin account created. Share the username and temporary password securely.');
            redirect('create_admin.php');
        }
    }
}

page_header('Create Client Admin', 'create_admin');
?>
<div class="page-head"><div><h1>Create Client Admin</h1><p class="sub">Create a client account with the admin role.</p></div></div>
<?php if ($formError !== ''): ?><div class="notice" style="background:var(--red-soft);border-color:#f3c4c4;color:#842029"><?= e($formError) ?></div><?php endif; ?>
<form class="card pad" method="post" style="max-width:640px">
  <?= csrf_field() ?><?= once_field() ?>
  <div class="field"><label>Full Name</label><input type="text" name="full_name" maxlength="100" required value="<?= e(post('full_name')) ?>"></div>
  <div class="field"><label>Username</label><input type="text" name="username" minlength="3" maxlength="30" required value="<?= e(post('username')) ?>"></div>
  <div class="field"><label>Email</label><input type="email" name="email" maxlength="254" required value="<?= e(post('email')) ?>"></div>
  <div class="field"><label>Temporary Password</label><input type="password" name="password" minlength="8" required autocomplete="new-password"></div>
  <p class="hint">The account is created as Client Admin and marked with the password-change flag. This project does not yet enforce that flag at login, so share credentials securely and ask the client to change the password from My Profile.</p>
  <button class="btn primary">Create Client Admin</button>
</form>
<?php page_footer(); ?>
