<?php
/* One-time installer (live server / cPanel): creates tables, admin user and default data. */
$CONFIG = require __DIR__ . '/config.php';
date_default_timezone_set($CONFIG['timezone'] ?? 'Asia/Karachi');
$lock = __DIR__ . '/install.lock';
$log = [];
$error = '';
$done = false;
$needForm = false;

function h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

if (file_exists($lock)) {
    $done = true;
    $log[] = 'The system is already installed. (To reinstall, delete install.lock first.)';
} elseif (strpos((string)($CONFIG['db_user'] ?? ''), 'CPANEL_') === 0 || ($CONFIG['db_pass'] ?? '') === 'YAHAN_PASSWORD') {
    $error = 'First enter the cPanel database name, user and password in config.php.';
} else {
    $pdo = null;
    try {
        $pdo = new PDO("mysql:host={$CONFIG['db_host']};port={$CONFIG['db_port']};dbname={$CONFIG['db_name']};charset=utf8mb4",
            $CONFIG['db_user'], $CONFIG['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $log[] = 'Connected to the database (MySQL ' . $pdo->query('SELECT VERSION()')->fetchColumn() . ')';
    } catch (Throwable $e) {
        $error = 'Could not connect to the database — check the name / user / password in config.php. (' . $e->getMessage() . ')';
    }
    if ($pdo) {
        try { $pdo->exec("ALTER DATABASE `{$CONFIG['db_name']}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"); } catch (Throwable $e) { /* fine if not permitted */ }
    }

    if (!$error) {
        $hasUsers = false;
        try { $hasUsers = (bool)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(); } catch (Throwable $e) { }
        $u = strtolower(trim($_POST['username'] ?? ''));
        $email = strtolower(trim($_POST['email'] ?? ''));
        $p = (string)($_POST['password'] ?? '');
        if (!$hasUsers && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            $needForm = true;
        } elseif (!$hasUsers && (!preg_match('/^[a-z0-9_.]{3,30}$/', $u) || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($p) < 8 || $p !== ($_POST['password2'] ?? ''))) {
            $needForm = true;
            $error = 'Enter a valid email address, a username of 3-30 characters (a-z, 0-9, _ .), a password of at least 8 characters, and matching passwords.';
        } else {
            try {
                $sql = file_get_contents(__DIR__ . '/schema.sql');
                $sql = preg_replace('/^\s*--.*$/m', '', $sql);
                foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) $pdo->exec($stmt);
                $log[] = 'Tables created';
                if (!$hasUsers) {
                    $st = $pdo->prepare('INSERT INTO users (username, role, full_name, email, password_hash) VALUES (?, ?, ?, ?, ?)');
                    $st->execute([$u, 'super_admin', trim($_POST['full_name'] ?? '') ?: 'Administrator', $email, password_hash($p, PASSWORD_DEFAULT)]);
                    $log[] = "Admin user created: $u";
                }
                if (!$pdo->query('SELECT COUNT(*) FROM packages')->fetchColumn()) {
                    $pdo->exec("INSERT INTO packages (name, price, description) VALUES
                        ('Basic 10 Mbps', 2000, '10 Mbps unlimited'),
                        ('Standard 20 Mbps', 3000, '20 Mbps unlimited'),
                        ('Premium 50 Mbps', 5000, '50 Mbps unlimited')");
                    $log[] = '3 sample packages added (you can change them later)';
                }
                $pdo->prepare("INSERT IGNORE INTO settings (skey, svalue) VALUES ('cron_key', ?)")->execute([bin2hex(random_bytes(12))]);
                $pdo->exec("INSERT INTO settings (skey, svalue) VALUES ('schema_version', '20') ON DUPLICATE KEY UPDATE svalue = svalue");
                $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
                $url = ($https ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? '') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/\\');
                $pdo->prepare("INSERT INTO settings (skey, svalue) VALUES ('public_url', ?) ON DUPLICATE KEY UPDATE svalue = IF(svalue = '', VALUES(svalue), svalue)")->execute([$url]);
                $log[] = "System link saved: $url";
                if (@file_put_contents($lock, date('c')) === false) throw new RuntimeException('Could not create install.lock — check the folder permissions.');
                $log[] = 'Installation complete! Now delete the install.php file.';
                $done = true;
                $error = '';
            } catch (Throwable $e) {
                $error = $e->getMessage();
            }
        }
    }
}
?><!doctype html>
<html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Install · ISP Billing</title><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap">
<link rel="stylesheet" href="assets/style.css?v=10"><link rel="stylesheet" href="assets/theme.css?v=27"></head>
<body><div class="login-box" style="max-width:560px"><div class="card">
<h1>ISP Billing — Install</h1>
<?php foreach ($log as $l): ?><div class="flash success"><?= h($l) ?></div><?php endforeach; ?>
<?php if ($error): ?><div class="flash error"><b>Error:</b> <?= h($error) ?></div><?php endif; ?>
<?php if ($needForm): ?>
  <p>Create your admin account (only you should know this password):</p>
  <form method="post">
    <div class="field"><label>Username</label><input name="username" required pattern="[a-z0-9_.]{3,30}" value="<?= h($_POST['username'] ?? 'admin') ?>" autocomplete="username"></div>
    <div class="field"><label>Name</label><input name="full_name" value="<?= h($_POST['full_name'] ?? '') ?>"></div>
    <div class="field"><label>Email for password recovery</label><input type="email" name="email" maxlength="254" required value="<?= h($_POST['email'] ?? '') ?>" autocomplete="email"></div>
    <div class="field"><label>Password (at least 8 characters)</label><input type="password" name="password" required minlength="8" autocomplete="new-password"></div>
    <div class="field"><label>Repeat password</label><input type="password" name="password2" required minlength="8" autocomplete="new-password"></div>
    <button class="btn primary">Install</button>
  </form>
<?php endif; ?>
<?php if ($done): ?>
  <a class="btn primary" href="login.php">Go to the login page →</a>
<?php endif; ?>
</div></div></body></html>
