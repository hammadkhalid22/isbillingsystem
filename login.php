<?php
require __DIR__ . '/lib.php';
if (!file_exists(__DIR__ . '/install.lock')) redirect('install.php');
if (!empty($_SESSION['user_id'])) redirect(is_dealer_session() ? 'customers.php' : 'index.php');
$s = settings();
$err = '';
$info = $_SESSION['login_msg'] ?? '';
unset($_SESSION['login_msg']);
$username = '';
$lockLeft = 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = strtolower(post('username'));
    if (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) {
        $err = 'The page had expired. Please log in again.';
    } elseif (post('website') !== '') {                       // bot trap (hidden from humans)
        log_login($username, false);
        $err = 'Wrong username or password.';
    } else {
        [$locked, $lockLeft] = login_lock($username);
        if ($locked) {
            $err = 'Too many wrong attempts — for security, login is locked for ' . ceil($lockLeft / 60) . ' minute(s).';
        } else {
            $u = one("SELECT * FROM users WHERE username = ?", [$username]);
            $isDealer = false;
            if (!$u) {
                $d = one("SELECT * FROM dealers WHERE username = ?", [$username]);
                if ($d) {
                    $u = $d;
                    $isDealer = true;
                }
            }

            // user na mile tab bhi utna hi waqt lage (andaza na lagaya ja sake ke username sahi hai ya nahi)
            $ok = password_verify($_POST['password'] ?? '', $u['password_hash'] ?? '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG');
            if ($u && $ok) {
                if ($isDealer && ($u['status'] ?? 'inactive') !== 'active') {
                    $err = 'This dealer account is currently inactive. Please contact administrator.';
                } elseif ($isDealer && empty($u['portal_enabled'])) {
                    $err = 'Dealer portal access is disabled. Please contact administrator.';
                } else {
                    $table = $isDealer ? 'dealers' : 'users';
                    if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT))
                        q("UPDATE {$table} SET password_hash = ? WHERE id = ?", [password_hash($_POST['password'], PASSWORD_DEFAULT), $u['id']]);
                    $prev = one("SELECT created_at, ip FROM login_attempts WHERE user_id = ? AND success = 1 ORDER BY id DESC LIMIT 1", [$u['id']]);
                    $fails = (int)val("SELECT COUNT(*) FROM login_attempts WHERE username = ? AND success = 0 AND created_at > ?",
                                      [$u['username'], $prev['created_at'] ?? '2000-01-01']);
                    log_login($u['username'], true, (int)$u['id']);
                    session_regenerate_id(true);
                    $_SESSION = [
                        'user_id' => $u['id'],
                        'username' => $u['username'],
                        'full_name' => $u['name'] ?? ($u['full_name'] ?: $u['username']),
                        'is_dealer' => $isDealer,
                        'dealer_id' => $isDealer ? (int)$u['id'] : null,
                        'ua' => hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? ''),
                        'last_seen' => time(),
                        'prev_login' => $prev,
                        'fails_since' => $fails
                    ];
                    if (!$isDealer) $_SESSION['user_role'] = (string)$u['role'];
                    $next = get('next');
                    if (!$isDealer && $next !== '' && str_starts_with($next, '/') && !str_starts_with($next, '//')) {
                        redirect($next);
                    }
                    redirect($isDealer ? 'customers.php' : 'index.php');
                }
            }
            log_login($username, false, $u ? (int)$u['id'] : null);
            [$locked, $lockLeft, $tries] = login_lock($username);
            $err = $locked ? 'Too many wrong attempts — login has been locked for ' . LOGIN_LOCK_MINUTES . ' minutes.'
                           : 'Wrong username or password.' . ($tries <= 3 ? " Only $tries attempt(s) left." : '');
        }
    }
}
$features = [['chat', 'WhatsApp auto reminders', 'Automatic messages before and at expiry'],
             ['bill', 'Full history for every customer', 'Cards loaded, amount paid, balance due'],
             ['chart', 'Monthly report', 'Collections, pending and advance at a glance']];
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#14213d"><meta name="robots" content="noindex, nofollow">
<title>Login · <?= e($s['company_name']) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="icon" type="image/svg+xml" href="assets/brand/favicon.svg?v=2">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap">
<link rel="stylesheet" href="assets/style.css?v=10"><link rel="stylesheet" href="assets/theme.css?v=27"></head>
<body class="lg-body">
<div class="lg">
  <section class="lg-brand">
    <div class="lg-orb a"></div><div class="lg-orb b"></div>
    <div class="lg-top"><img class="lg-brand-logo" src="assets/brand/my-internet-services-horizontal-light.svg?v=2" alt="My Internet Services"></div>
    <div class="lg-hero">
      <h1>Billing Panel</h1>
      <p>Customers, bills, payments and WhatsApp reminders — all in one place.</p>
      <ul class="lg-feat">
        <?php foreach ($features as [$ic, $t, $d]): ?>
        <li><span><?= icon($ic) ?></span><div><b><?= $t ?></b><small><?= $d ?></small></div></li>
        <?php endforeach; ?>
      </ul>
    </div>
    <div class="lg-foot"><?= icon('check') ?> Secure login · auto-lock after wrong attempts · every login recorded</div>
  </section>

  <section class="lg-form">
    <form method="post" class="lg-card" id="lf" autocomplete="on" novalidate>
      <div class="lg-mhead"><img class="lg-brand-logo" src="assets/brand/my-internet-services-horizontal.svg?v=2" alt="My Internet Services"></div>
      <h2>Welcome</h2>
      <p class="muted">Log in to your account</p>
      <?php if ($info): ?><div class="flash success"><?= e($info) ?></div><?php endif; ?>
      <?php if ($err): ?><div class="flash error lg-shake"><?= e($err) ?></div><?php endif; ?>
      <?= csrf_field() ?>
      <div class="lg-hp" aria-hidden="true"><label>Website<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
      <div class="field"><label for="u">Username</label>
        <div class="lg-in"><?= icon('user') ?><input type="text" id="u" name="username" value="<?= e($username) ?>" autocomplete="username" autocapitalize="none" spellcheck="false" required <?= $username === '' ? 'autofocus' : '' ?>></div></div>
      <div class="field"><label for="p">Password</label>
        <div class="lg-in"><svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg>
          <input type="password" id="p" name="password" autocomplete="current-password" required <?= $username !== '' ? 'autofocus' : '' ?>>
          <button type="button" class="lg-eye" id="eye" aria-label="Show password" title="Show / hide password">
            <svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg></button></div>
        <div class="lg-caps" id="caps">Caps Lock is ON</div></div>
      <button class="btn primary block lg-btn" id="lb" <?= $lockLeft > 0 ? 'disabled' : '' ?>><span>Login</span></button>
      <?php if ($lockLeft > 0): ?><p class="small muted lg-timer">Try again in: <b id="tm" data-s="<?= (int)$lockLeft ?>"></b></p><?php endif; ?>
      <p class="small muted lg-note">Forgot your password? <a href="forgot_password.php">Reset it with an email code.</a></p>
    </form>
  </section>
</div>
<script>
(function () {
  var p = document.getElementById('p'), eye = document.getElementById('eye'), caps = document.getElementById('caps'), f = document.getElementById('lf'), b = document.getElementById('lb');
  eye.addEventListener('click', function () { p.type = p.type === 'password' ? 'text' : 'password'; eye.classList.toggle('on', p.type === 'text'); p.focus(); });
  function cl(e) { if (e.getModifierState) caps.classList.toggle('show', e.getModifierState('CapsLock')); }
  p.addEventListener('keyup', cl); p.addEventListener('keydown', cl);
  f.addEventListener('submit', function (e) {
    var u = document.getElementById('u');
    if (!u.value.trim() || !p.value) { e.preventDefault(); (u.value.trim() ? p : u).focus(); return; }
    b.disabled = true; b.classList.add('busy'); b.querySelector('span').textContent = 'Checking…';
  });
  var tm = document.getElementById('tm');
  if (tm) { var s = +tm.dataset.s; (function tick() { tm.textContent = Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');
    if (s-- <= 0) { b.disabled = false; tm.parentNode.style.display = 'none'; return; } setTimeout(tick, 1000); })(); }
})();
</script>
</body></html>
