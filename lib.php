<?php
/* ISP Billing System - common functions */
$CONFIG = require __DIR__ . '/config.php';
require_once __DIR__ . '/slip_styles.php';
require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/lib_panel_sync.php';
date_default_timezone_set($CONFIG['timezone'] ?? 'Asia/Karachi');
if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    session_name('ISPBILLSESS');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
                               'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
    ini_set('session.use_strict_mode', '1');
    session_start();
}

if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
}

const SCHEMA_VERSION = '20';
const PAYMENT_METHODS = ['Cash', 'JazzCash', 'Easypaisa', 'Bank Transfer', 'Other'];
const EXPIRED_CATCHUP_HOURS = 72;   // if the PC was off, still send the "expired" message up to 3 days late
const MAX_FAILED_ATTEMPTS = 3;
const AUTO_CHECK_SECONDS = 50;      // check every minute
const LOGIN_MAX_FAILS = 5;          // after this many wrong attempts...
const LOGIN_LOCK_MINUTES = 15;      // ...login is locked for this many minutes
const LOGIN_IP_MAX_FAILS = 20;      // total wrong attempts from one IP (any username)
const SESSION_IDLE_MINUTES = 240;   // auto logout after 4 hours idle
const SUPER_ADMIN_SETTING_KEYS = [
    'wa_provider', 'bs_endpoint', 'bs_api_key', 'bs_sender', 'bs_footer',
    'meta_token', 'meta_phone_id', 'meta_api_version', 'meta_lang', 'meta_tpl_reminder', 'meta_tpl_expired', 'meta_tpl_payment', 'meta_tpl_bill',
    'ultramsg_instance', 'ultramsg_token', 'greenapi_url', 'greenapi_instance', 'greenapi_token',
    'twilio_sid', 'twilio_token', 'twilio_from', 'cron_key', 'public_url', 'bs_media_endpoint',
    'msg_reminder', 'msg_expired', 'msg_bill', 'msg_payment', 'slip_width', 'slip_footer', 'slip_style', 'expiry_time',
    'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_username', 'smtp_password', 'smtp_from_email', 'smtp_from_name',
    'last_auto_run', 'schema_version',
];

const DEFAULT_SETTINGS = [
    'company_name' => 'My Internet Services',
    'company_phone' => '',
    'company_address' => '',
    'currency' => 'Rs',
    'auto_reminders' => '1',
    'reminder_days' => '3',
    'send_payment_msg' => '1',
    'send_bill_msg' => '1',
    'wa_provider' => 'billsystem',
    'bs_endpoint' => 'https://api.billsystem.pk/public/send-message',
    'bs_api_key' => 'APvkNLqh2J2GJPEXv53rc5xAXbLwe', 'bs_sender' => '', 'bs_footer' => '',
    'meta_token' => '', 'meta_phone_id' => '', 'meta_api_version' => 'v21.0', 'meta_lang' => 'en',
    'meta_tpl_reminder' => '', 'meta_tpl_expired' => '', 'meta_tpl_payment' => '', 'meta_tpl_bill' => '',
    'ultramsg_instance' => '', 'ultramsg_token' => '',
    'greenapi_url' => 'https://api.green-api.com', 'greenapi_instance' => '', 'greenapi_token' => '',
    'twilio_sid' => '', 'twilio_token' => '', 'twilio_from' => '',
    'smtp_host' => 'smtp.gmail.com', 'smtp_port' => '587', 'smtp_encryption' => 'tls',
    'smtp_username' => 'hammadkhalidkhi@gmail.com', 'smtp_password' => '',
    'smtp_from_email' => 'hammadkhalidkhi@gmail.com', 'smtp_from_name' => 'Internet Service Provider',
    'cron_key' => '',
    'slip_width' => '80',                 // thermal printer: 58 ya 80 mm
    'slip_footer' => 'Shukriya! Waqt par payment karein.',
    'slip_style' => 'classic',
    'expiry_time' => '11:59',             // renew / naye customer par expiry ka fixed time (HH:MM). Khali = purana time hi rahe            // WhatsApp slip image: classic | modern | success | dark
    'public_url' => '',                   // system online ho to us ka link (slip IMAGE WhatsApp par jaye)
    'bs_media_endpoint' => 'https://api.billsystem.pk/public/send-media',
    'last_auto_run' => '',
    'schema_version' => '',
    'msg_reminder' => "Assalam o Alaikum {name},\nAap ka {package} package {expiry_date} ko expire ho raha hai ({days} baqi).\n\nPending Payment: Rs {balance}\nNext Month: Rs {monthly_bill}\nTotal Payment: Rs {total}\n\nService jari rakhne ke liye barah-e-karam Rs {total} waqt par jama karwa dein.\nShukriya - {company}",
    'msg_expired' => "Assalam o Alaikum {name},\nAap ka {package} package abhi ({expiry_date}) expire ho gaya hai.\n\nPending Payment: Rs {balance}\nNext Month: Rs {monthly_bill}\nTotal Payment: Rs {total}\n\nService dobara chalu karwane ke liye Rs {total} jama karwa dein.\nShukriya - {company}",
    'msg_bill' => "Assalam o Alaikum {name},\nAap ka naya bill {bill_no} generate ho gaya hai.\nPackage: {package}\nIs mahine ka bill: Rs {bill_amount}\nPichla baqaya: Rs {previous_due}\nKul wajib-ul-ada: Rs {due}\nNayi expiry: {expiry_date}\n- {company}",
    'msg_payment' => "Assalam o Alaikum {name},\nAap ki Rs {paid} payment receive ho gayi hai. Shukriya!\nBaqi balance: Rs {due}\nPackage: {package}\nExpiry: {expiry_date}\n- {company}",
];
// Purane (v2) default templates — agar user ne nahi badle to naye wale se replace honge
const OLD_TEMPLATES = [   // har key: purane default (jo user ne nahi badle) -> naye default se replace
    'msg_reminder' => ["Assalam o Alaikum {name},\nAap ka {package} package {expiry_date} ko expire ho raha hai ({days} baqi).\n\nPichla baqaya: Rs {balance}\nAgle mahine ka bill: Rs {monthly_bill}\nKul wajib-ul-ada: Rs {total}\n\nService jari rakhne ke liye barah-e-karam Rs {total} waqt par jama karwa dein.\nShukriya - {company}", "Assalam o Alaikum {name},\nAap ka {package} package {expiry_date} ko expire ho raha hai ({days} baqi).\nService jari rakhne ke liye barah-e-karam Rs {amount} waqt par jama karwa dein.\nShukriya - {company}"],
    'msg_expired' => ["Assalam o Alaikum {name},\nAap ka {package} package abhi ({expiry_date}) expire ho gaya hai.\n\nPichla baqaya: Rs {balance}\nAgle mahine ka bill: Rs {monthly_bill}\nKul wajib-ul-ada: Rs {total}\n\nService dobara chalu karwane ke liye Rs {total} jama karwa dein.\nShukriya - {company}", "Assalam o Alaikum {name},\nAap ka {package} package abhi ({expiry_date}) expire ho gaya hai.\nService dobara chalu karwane ke liye Rs {amount} jama karwa dein.\nShukriya - {company}"],
    'msg_bill' => "Assalam o Alaikum {name},\nAap ka naya bill {bill_no} generate ho gaya hai.\nPackage: {package}\nAmount: Rs {amount}\nNayi expiry: {expiry_date}\nBarah-e-karam payment jama karwa dein. - {company}",
    'msg_payment' => "Assalam o Alaikum {name},\nAap ki Rs {amount} payment receive ho gayi hai. Shukriya!\nBill: {bill_no}\nPackage: {package}\nNayi expiry: {expiry_date}\n- {company}",
];

/* ---------------------------------------------------------------- database */
function db(): PDO {
    static $pdo = null;
    global $CONFIG;
    if ($pdo) return $pdo;
    $dsn = "mysql:host={$CONFIG['db_host']};port={$CONFIG['db_port']};dbname={$CONFIG['db_name']};charset=utf8mb4";
    try {
        $pdo = new PDO($dsn, $CONFIG['db_user'], $CONFIG['db_pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec("SET time_zone = '" . date('P') . "'");
    } catch (PDOException $e) {
        if (PHP_SAPI === 'cli') { fwrite(STDERR, "DB error: " . $e->getMessage() . "\n"); exit(1); }
        http_response_code(500);
        echo '<div style="font-family:sans-serif;max-width:600px;margin:60px auto;padding:20px;border:1px solid #f3c4c4;background:#fdecec;border-radius:8px">'
           . '<h2>Could not connect to the database</h2><p>' . e($e->getMessage()) . '</p>'
           . '<p>In Laragon press <b>Start All</b> (MySQL must be running), then open <a href="install.php">install.php</a>.</p></div>';
        exit;
    }
    return $pdo;
}
function q(string $sql, array $args = []): PDOStatement { $st = db()->prepare($sql); $st->execute($args); return $st; }
function one(string $sql, array $args = []) { return q($sql, $args)->fetch(); }
function all(string $sql, array $args = []): array { return q($sql, $args)->fetchAll(); }
function val(string $sql, array $args = []) { return q($sql, $args)->fetchColumn(); }

function customer_nb_import_field_definitions(): array {
    return [
        'nb_mobile' => ['label' => 'National Broadband Mobile', 'kind' => 'text', 'max' => 30],
        'nb_major_area' => ['label' => 'National Broadband Major Area', 'kind' => 'text', 'max' => 100],
        'nb_minor_area' => ['label' => 'National Broadband Minor Area', 'kind' => 'text', 'max' => 100],
        'nb_area_assigned' => ['label' => 'National Broadband Area Assigned', 'kind' => 'text', 'max' => 150],
        'nb_source_status' => ['label' => 'National Broadband Source Status', 'kind' => 'text', 'max' => 80],
        'nb_registration_date' => ['label' => 'National Broadband Registration Date', 'kind' => 'datetime'],
        'nb_mac_address' => ['label' => 'MAC Address', 'kind' => 'text', 'max' => 64],
        'nb_device_model' => ['label' => 'Device Model', 'kind' => 'text', 'max' => 150],
        'nb_ipt_bandwidth_mbps' => ['label' => 'IPT Bandwidth (Mbps)', 'kind' => 'number', 'step' => '0.01'],
        'nb_cdn_bandwidth_mbps' => ['label' => 'CDN Bandwidth (Mbps)', 'kind' => 'number', 'step' => '0.01'],
        'nb_total_bandwidth_mbps' => ['label' => 'Total Bandwidth (Mbps)', 'kind' => 'number', 'step' => '0.01'],
        'nb_user_category' => ['label' => 'National Broadband User Category', 'kind' => 'text', 'max' => 50],
        'nb_expiry_plan' => ['label' => 'National Broadband Expiry Plan', 'kind' => 'text', 'max' => 100],
        'nb_block_reason' => ['label' => 'National Broadband Block Reason', 'kind' => 'text', 'max' => 255],
        'nb_termination_date' => ['label' => 'National Broadband Termination Date', 'kind' => 'datetime'],
        'nb_contractor' => ['label' => 'National Broadband Contractor', 'kind' => 'text', 'max' => 150],
        'nb_sub_contractor' => ['label' => 'National Broadband Sub-Contractor', 'kind' => 'text', 'max' => 150],
        'nb_package_name' => ['label' => 'National Broadband Package Name', 'kind' => 'text', 'max' => 150],
        'nb_exempted' => ['label' => 'National Broadband Exempted', 'kind' => 'boolean'],
        'nb_comments' => ['label' => 'National Broadband Comments', 'kind' => 'text', 'max' => 4000],
    ];
}
function customer_nb_import_columns(): array {
    static $columns = null;
    if ($columns !== null) return $columns;
    $fields = array_keys(customer_nb_import_field_definitions());
    $marks = implode(',', array_fill(0, count($fields), '?'));
    $rows = all("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customers' AND COLUMN_NAME IN ($marks)", $fields);
    $columns = array_fill_keys(array_column($rows, 'COLUMN_NAME'), true);
    return $columns;
}

function table_exists(string $t): bool {
    return (bool)val("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?", [$t]);
}
function column_exists(string $t, string $c): bool {
    return (bool)val("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?", [$t, $c]);
}
function index_exists(string $t, string $idx): bool {
    return (bool)val("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?", [$t, $idx]);
}
function index_with_columns_exists(string $t, array $columns, bool $unique = false): bool {
    $rows = all("SELECT INDEX_NAME, COLUMN_NAME, NON_UNIQUE FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX", [$t]);
    $indexes = [];
    foreach ($rows as $r) {
        $indexes[$r['INDEX_NAME']]['columns'][] = $r['COLUMN_NAME'];
        $indexes[$r['INDEX_NAME']]['unique'] = (int)$r['NON_UNIQUE'] === 0;
    }
    foreach ($indexes as $idx) {
        if ($idx['columns'] === $columns && (!$unique || $idx['unique'])) return true;
    }
    return false;
}
function foreign_key_exists(string $t, array $columns, string $refTable, array $refColumns): bool {
    $rows = all("SELECT CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
                 FROM information_schema.KEY_COLUMN_USAGE
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL
                 ORDER BY CONSTRAINT_NAME, ORDINAL_POSITION", [$t]);
    $keys = [];
    foreach ($rows as $r) {
        $name = $r['CONSTRAINT_NAME'];
        $keys[$name]['table'] = $r['REFERENCED_TABLE_NAME'];
        $keys[$name]['columns'][] = $r['COLUMN_NAME'];
        $keys[$name]['ref_columns'][] = $r['REFERENCED_COLUMN_NAME'];
    }
    foreach ($keys as $key) {
        if ($key['table'] === $refTable && $key['columns'] === $columns && $key['ref_columns'] === $refColumns) return true;
    }
    return false;
}
function ensure_column(string $table, string $column, string $definition): void {
    if (table_exists($table) && !column_exists($table, $column)) {
        db()->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
    }
}
function valid_user_username(string $username): bool {
    return (bool)preg_match('/^[a-z0-9_.]{3,30}$/', $username);
}
function valid_user_email(string $email): bool {
    return strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}
function smtp_mailer(): PHPMailer\PHPMailer\PHPMailer {
    $settings = settings();
    $host = trim((string)($settings['smtp_host'] ?? ''));
    $username = trim((string)($settings['smtp_username'] ?? ''));
    $password = (string)($settings['smtp_password'] ?? '');
    $fromEmail = trim((string)($settings['smtp_from_email'] ?? ''));
    $fromName = trim((string)($settings['smtp_from_name'] ?? ''));
    $port = (int)($settings['smtp_port'] ?? 0);
    $encryption = strtolower(trim((string)($settings['smtp_encryption'] ?? '')));
    if ($host === '' || $username === '' || $password === '' || !valid_user_email($username) ||
        !valid_user_email($fromEmail) || $fromName === '' || $port < 1 || $port > 65535 ||
        !in_array($encryption, ['tls', 'ssl'], true)) {
        throw new RuntimeException('SMTP settings are incomplete. Configure Email OTP in Settings.');
    }
    $mail = new PHPMailer\PHPMailer\PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = $host;
    $mail->SMTPAuth = true;
    $mail->Username = $username;
    $mail->Password = $password;
    $mail->Timeout = 15;
    $mail->SMTPSecure = $encryption === 'ssl'
        ? PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS
        : PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port = $port;
    $mail->CharSet = PHPMailer\PHPMailer\PHPMailer::CHARSET_UTF8;
    $mail->setFrom($fromEmail, $fromName);
    return $mail;
}
function send_password_reset_code(string $to, string $code): void {
    $mail = smtp_mailer();
    $mail->addAddress($to);
    $mail->isHTML(true);
    $companyName = trim((string)(settings()['company_name'] ?? 'ISP Billing')) ?: 'ISP Billing';
    $safeCompanyName = e($companyName);
    $safeCode = e($code);
    $mail->Subject = 'Your password reset code';
    $mail->Body =
        '<!doctype html><html lang="en"><body style="margin:0;padding:0;background:#f3f6fb;font-family:Arial,Helvetica,sans-serif;color:#172033;">' .
        '<div style="display:none;max-height:0;overflow:hidden;opacity:0;">Use this one-time code to reset your password. It expires in 10 minutes.</div>' .
        '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3f6fb;padding:32px 12px;"><tr><td align="center">' .
        '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border:1px solid #e3eaf3;border-radius:14px;overflow:hidden;">' .
        '<tr><td style="background:#14213d;padding:25px 32px;color:#ffffff;">' .
        '<div style="font-size:12px;letter-spacing:1.5px;font-weight:bold;color:#a8c7fa;">ACCOUNT SECURITY</div>' .
        '<div style="font-size:23px;font-weight:bold;margin-top:8px;">Password reset</div>' .
        '</td></tr>' .
        '<tr><td style="padding:30px 32px 24px;">' .
        '<p style="font-size:16px;line-height:1.6;margin:0 0 12px;">Hello,</p>' .
        '<p style="font-size:15px;line-height:1.7;color:#475569;margin:0 0 22px;">We received a request to reset the password for your ' . $safeCompanyName . ' account. Enter this one-time code to continue:</p>' .
        '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 22px;"><tr><td align="center" style="background:#f1f5ff;border:1px solid #dbe6ff;border-radius:10px;padding:20px 12px;">' .
        '<div style="font-size:12px;font-weight:bold;letter-spacing:1.4px;color:#52627a;margin-bottom:8px;">YOUR VERIFICATION CODE</div>' .
        '<div style="font-size:34px;line-height:1.2;font-weight:bold;letter-spacing:9px;color:#1d4ed8;padding-left:9px;">' . $safeCode . '</div>' .
        '</td></tr></table>' .
        '<p style="font-size:14px;line-height:1.7;color:#475569;margin:0 0 18px;">This code expires in <strong>10 minutes</strong>. For your security, do not share it with anyone.</p>' .
        '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 20px;"><tr><td style="background:#fff8e8;border-left:3px solid #f0b429;padding:12px 14px;font-size:13px;line-height:1.6;color:#624a14;">If you did not request a password reset, you can safely ignore this email. Your password will not change.</td></tr></table>' .
        '<p style="font-size:14px;line-height:1.6;color:#475569;margin:0;">Regards,<br><strong>' . $safeCompanyName . '</strong></p>' .
        '</td></tr>' .
        '<tr><td style="border-top:1px solid #edf1f6;padding:16px 32px;text-align:center;font-size:12px;color:#8792a2;">This is an automated security email. Please do not reply.</td></tr>' .
        '</table></td></tr></table></body></html>';
    $mail->AltBody = "Password reset for {$companyName}\n\nWe received a request to reset your account password.\n\nYour verification code: {$code}\n\nThis code expires in 10 minutes. Do not share it with anyone.\n\nIf you did not request this, ignore this email. Your password will not change.";
    $mail->send();
}
function send_smtp_test_email(string $to): void {
    $mail = smtp_mailer();
    $mail->addAddress($to);
    $mail->Subject = 'ISP Billing email test';
    $mail->Body = 'Email delivery is configured correctly for password reset codes.';
    $mail->AltBody = 'Email delivery is configured correctly for password reset codes.';
    $mail->send();
}
function ensure_foreign_key(string $table, array $columns, string $refTable, array $refColumns, string $constraint): void {
    if (table_exists($table) && table_exists($refTable) && !foreign_key_exists($table, $columns, $refTable, $refColumns)) {
        $from = implode(', ', array_map(fn($c) => "`{$c}`", $columns));
        $to = implode(', ', array_map(fn($c) => "`{$c}`", $refColumns));
        db()->exec("ALTER TABLE `{$table}` ADD CONSTRAINT `{$constraint}` FOREIGN KEY ({$from}) REFERENCES `{$refTable}` ({$to})");
    }
}

/** Purana (v1/v2) database naye structure (v3) par le aata hai. Data mehfooz rehta hai (backup tables bhi banti hain). */
function migrate(): void {
    $pdo = db();
    $from = (string)val("SELECT svalue FROM settings WHERE skey = 'schema_version'");
    $legacyMigration = (int)$from < 9;
    if ($legacyMigration) {
        // v1: DATE -> DATETIME
        $col = one("SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customers' AND COLUMN_NAME = 'expiry_date'");
        if ($col && strtolower($col['DATA_TYPE']) === 'date') {
            $pdo->exec("ALTER TABLE customers MODIFY expiry_date DATETIME NULL");
            $pdo->exec("UPDATE customers SET expiry_date = DATE_ADD(DATE(expiry_date), INTERVAL 21 HOUR) WHERE TIME(expiry_date) = '00:00:00'");
        }
        $col = one("SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'messages' AND COLUMN_NAME = 'expiry_date'");
        if ($col && strtolower($col['DATA_TYPE']) === 'date') $pdo->exec("ALTER TABLE messages MODIFY expiry_date DATETIME NULL");
        // v1 ki purani "payments" table (paid_on column wali) ko backup naam de do
        if (table_exists('payments') && column_exists('payments', 'paid_on')) {
            if (table_exists('payments_v1_backup')) {
                throw new RuntimeException('Legacy payments and payments_v1_backup both exist. Migration stopped to preserve both tables.');
            }
            $pdo->exec("RENAME TABLE payments TO payments_v1_backup");
        }
        // v2 bills table ko naye columns
        if (table_exists('bills')) {
            if (!table_exists('bills_v2_backup') && !column_exists('bills', 'paid_amount')) $pdo->exec("CREATE TABLE bills_v2_backup AS SELECT * FROM bills");
            if (!column_exists('bills', 'paid_amount')) $pdo->exec("ALTER TABLE bills ADD paid_amount DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER amount");
            if (!column_exists('bills', 'bill_month')) $pdo->exec("ALTER TABLE bills ADD bill_month CHAR(7) NULL AFTER paid_amount, ADD INDEX idx_bill_month (bill_month)");
            $pdo->exec("ALTER TABLE bills MODIFY status ENUM('unpaid','partial','paid') NOT NULL DEFAULT 'unpaid'");
        }
    }
    $sql = preg_replace('/^\s*--.*$/m', '', file_get_contents(__DIR__ . '/schema.sql'));
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) $pdo->exec($stmt);
    if ($legacyMigration) {
        // v4: customer ke reminders band karne ka option
        if (!column_exists('customers', 'reminders_off')) $pdo->exec("ALTER TABLE customers ADD reminders_off TINYINT(1) NOT NULL DEFAULT 0 AFTER status");
        // v8: User ID (login / MikroTik ID) + Area
        if (!column_exists('customers', 'user_id')) $pdo->exec("ALTER TABLE customers ADD user_id VARCHAR(60) NULL AFTER name, ADD UNIQUE KEY uq_user_id (user_id)");
        if (!column_exists('customers', 'area_id')) $pdo->exec("ALTER TABLE customers ADD area_id INT NULL AFTER package_id, ADD INDEX idx_area (area_id)");
        // v9: 3 phone numbers tak (reminder / expiry sab numbers par)
        if (!column_exists('customers', 'phone2')) $pdo->exec("ALTER TABLE customers ADD phone2 VARCHAR(30) NULL AFTER phone, ADD phone3 VARCHAR(30) NULL AFTER phone2");
        q("UPDATE settings SET svalue = ? WHERE skey = 'bs_media_endpoint' AND svalue IN ('https://api.billsystem.pk/send-media', '')", [DEFAULT_SETTINGS['bs_media_endpoint']]);
        // v1 se seedha aaye: purani payments -> bills
        if (table_exists('payments_v1_backup') && !val("SELECT COUNT(*) FROM bills")) {
            $pdo->exec("INSERT INTO bills (customer_id, package_name, amount, period_from, period_to, status, method, paid_at, notes, created_by, received_by, created_at)
                        SELECT customer_id, package_name, amount, period_from, period_to, 'paid', method, paid_on, notes, received_by, received_by, created_at FROM payments_v1_backup");
        }
        // v2 ke "paid" bills -> payments (sirf pehli dafa)
        if ((int)$from < 3 && !val("SELECT COUNT(*) FROM payments")) {
            $pdo->exec("INSERT INTO payments (customer_id, amount, method, paid_at, notes, received_by, created_at)
                        SELECT customer_id, amount, COALESCE(method, 'Cash'), COALESCE(paid_at, created_at), CONCAT('Bill B-', LPAD(id, 5, '0')), received_by, COALESCE(paid_at, created_at)
                        FROM bills WHERE status = 'paid' ORDER BY id");
        }
        $pdo->exec("UPDATE bills SET bill_month = DATE_FORMAT(COALESCE(period_from, created_at), '%Y-%m') WHERE bill_month IS NULL");
        foreach (OLD_TEMPLATES as $k => $olds) foreach ((array)$olds as $old) {
            q("UPDATE settings SET svalue = ? WHERE skey = ? AND REPLACE(svalue, '\r', '') = ?", [DEFAULT_SETTINGS[$k], $k, $old]);
        }
        q("UPDATE settings SET svalue = 'billsystem' WHERE skey = 'wa_provider' AND svalue = 'none'");
        foreach (all("SELECT id FROM customers") as $r) recompute_customer((int)$r['id']);
    }

    // v10: dealer portal, customer ownership, package rates and manual allocations.
    ensure_column('dealers', 'portal_enabled', 'TINYINT(1) NOT NULL DEFAULT 0');
    ensure_column('customers', 'dealer_id', 'INT NULL');
    if (table_exists('customers') && !index_with_columns_exists('customers', ['dealer_id', 'package_id'])) {
        $pdo->exec("ALTER TABLE customers ADD INDEX idx_customer_dealer_package (dealer_id, package_id)");
    }
    if (table_exists('dealer_package_rates') && !index_with_columns_exists('dealer_package_rates', ['dealer_id', 'package_id'], true)) {
        $pdo->exec("ALTER TABLE dealer_package_rates ADD UNIQUE KEY uq_dealer_package_rate (dealer_id, package_id)");
    }
    if (table_exists('dealer_package_allocations') && !index_with_columns_exists('dealer_package_allocations', ['dealer_id', 'package_id'], true)) {
        $pdo->exec("ALTER TABLE dealer_package_allocations ADD UNIQUE KEY uq_dealer_package_allocation (dealer_id, package_id)");
    }
    ensure_foreign_key('dealer_package_rates', ['dealer_id'], 'dealers', ['id'], 'fk_rate_dealer');
    ensure_foreign_key('dealer_package_rates', ['package_id'], 'packages', ['id'], 'fk_rate_package');
    ensure_foreign_key('customers', ['dealer_id', 'package_id'], 'dealer_package_rates', ['dealer_id', 'package_id'], 'fk_customer_dealer_package_rate');
    ensure_foreign_key('dealer_package_allocations', ['dealer_id'], 'dealers', ['id'], 'fk_allocation_dealer');
    ensure_foreign_key('dealer_package_allocations', ['package_id'], 'packages', ['id'], 'fk_allocation_package');
    ensure_foreign_key('dealer_package_allocations', ['dealer_id', 'package_id'], 'dealer_package_rates', ['dealer_id', 'package_id'], 'fk_allocation_dealer_package_rate');

    // v11: dealer-managed retail price; existing wholesale rates and assignments are preserved.
    ensure_column('dealer_package_rates', 'selling_price', 'DECIMAL(12,2) NULL');
    // v12: the dealer invoice tables are created idempotently by schema.sql above.

    // v13: regular-user roles and first-login password change flag.
    if ((int)$from < 13) {
        ensure_column('users', 'role', "ENUM('super_admin','admin') NOT NULL DEFAULT 'admin' AFTER username");
        ensure_column('users', 'must_change_password', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER password_hash');

        $adminCount = (int)val("SELECT COUNT(*) FROM users WHERE username = ?", ['admin']);
        if ($adminCount !== 1) {
            throw new RuntimeException("Schema v13 migration aborted: expected exactly one user with username 'admin'; found {$adminCount}. No roles were changed.");
        }

        $pdo->beginTransaction();
        try {
            q("UPDATE users SET role = 'admin'");
            q("UPDATE users SET role = 'super_admin' WHERE username = ?", ['admin']);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    // v14: optional email address for existing accounts, unique when supplied.
    if ((int)$from < 14) {
        ensure_column('users', 'email', 'VARCHAR(254) NULL AFTER full_name');
        $duplicateEmails = (int)val("SELECT COUNT(*) FROM (
            SELECT email FROM users WHERE email IS NOT NULL GROUP BY email HAVING COUNT(*) > 1
        ) AS duplicate_emails");
        if ($duplicateEmails > 0) {
            throw new RuntimeException("Schema v14 migration aborted: duplicate non-NULL user email addresses exist. No email index or schema version update was applied.");
        }
        if (!index_with_columns_exists('users', ['email'], true)) {
            $pdo->exec("ALTER TABLE users ADD UNIQUE KEY uq_users_email (email)");
        }
    }

    // v15: user-uploaded profile photos are stored as relative file paths.
    ensure_column('users', 'profile_photo', 'VARCHAR(255) NULL AFTER email');

    // v16: internal audit trail for Admin sessions temporarily viewing a dealer portal.
    // The audit rows intentionally have no foreign keys so deleting an account cannot erase history.
    $pdo->exec("CREATE TABLE IF NOT EXISTS dealer_impersonation_sessions (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        admin_user_id INT NOT NULL,
        dealer_id INT NOT NULL,
        started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        ended_at DATETIME NULL,
        INDEX idx_impersonation_admin_started (admin_user_id, started_at),
        INDEX idx_impersonation_dealer_started (dealer_id, started_at),
        INDEX idx_impersonation_ended (ended_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS dealer_impersonation_events (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        impersonation_id BIGINT UNSIGNED NOT NULL,
        admin_user_id INT NOT NULL,
        dealer_id INT NOT NULL,
        event_type VARCHAR(30) NOT NULL,
        page_name VARCHAR(100) NULL,
        action_name VARCHAR(100) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_impersonation_event_session (impersonation_id, created_at),
        INDEX idx_impersonation_event_admin (admin_user_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // v17: dealer recovery email addresses and one-time password reset codes.
    ensure_column('dealers', 'email', 'VARCHAR(254) NULL AFTER username');
    if (!index_with_columns_exists('dealers', ['email'], true)) {
        $pdo->exec("ALTER TABLE dealers ADD UNIQUE KEY uq_dealers_email (email)");
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS password_reset_otps (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        account_type ENUM('user','dealer') NULL,
        account_id INT NULL,
        email_hash CHAR(64) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        code_hash VARCHAR(255) NULL,
        expires_at DATETIME NULL,
        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        used_at DATETIME NULL,
        INDEX idx_password_reset_email_created (email_hash, created_at),
        INDEX idx_password_reset_ip_created (ip_hash, created_at),
        INDEX idx_password_reset_account (account_type, account_id, used_at),
        INDEX idx_password_reset_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // v18: payment promise and promise-payment allocation tables are created by schema.sql above.
    q("INSERT INTO settings (skey, svalue) VALUES ('schema_version', ?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)", [SCHEMA_VERSION]);
}

/* ---------------------------------------------------------------- settings */
function settings(bool $reload = false): array {
    static $s = null;
    if ($s === null || $reload) {
        $s = DEFAULT_SETTINGS;
        foreach (all("SELECT skey, svalue FROM settings") as $r) $s[$r['skey']] = (string)$r['svalue'];
        if ($s['schema_version'] !== SCHEMA_VERSION) {
            val("SELECT GET_LOCK('isp_billing_migrate', 60)");
            try {
                if ((string)val("SELECT svalue FROM settings WHERE skey = 'schema_version'") !== SCHEMA_VERSION) migrate();
            } finally { val("SELECT RELEASE_LOCK('isp_billing_migrate')"); }
            return settings(true);
        }
    }
    return $s;
}
function set_setting(string $k, string $v): void {
    q("INSERT INTO settings (skey, svalue) VALUES (?, ?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)", [$k, $v]);
}
function reminder_days(): int { return max(1, (int)(settings()['reminder_days'] ?: 3)); }

/* ---------------------------------------------------------------- helpers */
function e($v): string { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }
function now(): string { return date('Y-m-d H:i:s'); }
function today(): string { return date('Y-m-d'); }
function fdate($d): string { return $d ? date('d-m-Y', strtotime($d)) : '-'; }
function fdt($d): string { return $d ? date('d-m-Y h:i A', strtotime($d)) : '-'; }
function money($v): string { return number_format((float)$v, 0); }
function money_s($v): string { return settings()['currency'] . ' ' . money($v); }
function cur(): string { return e(settings()['currency']); }
function bill_no($id): string { return 'B-' . str_pad((string)$id, 5, '0', STR_PAD_LEFT); }
function valid_date($d): bool { $t = DateTime::createFromFormat('Y-m-d', (string)$d); return $t && $t->format('Y-m-d') === $d; }
/** datetime-local input ("2026-10-23T20:00") -> "2026-10-23 20:00:00" ya null */
function parse_dt(string $v): ?string {
    $v = str_replace('T', ' ', trim($v));
    foreach (['Y-m-d H:i', 'Y-m-d H:i:s'] as $f) {
        $t = DateTime::createFromFormat($f, $v);
        if ($t && $t->format($f) === $v) return $t->format('Y-m-d H:i:00');
    }
    return null;
}
function dt_input($d): string { return $d ? date('Y-m-d\TH:i', strtotime($d)) : ''; }

/** Same date + same time agle mahine (31 tareekh wale mahine ke aakhri din par aa jate hain) */
function add_month(string $dt, int $n = 1): string {
    $t = new DateTime($dt);
    $day = (int)$t->format('j');
    $first = (new DateTime($t->format('Y-m-01 H:i:s')))->modify(sprintf('%+d month', $n));
    $day = min($day, (int)$first->format('t'));
    return $first->format('Y-m-') . str_pad((string)$day, 2, '0', STR_PAD_LEFT) . $t->format(' H:i:s');
}
/** Settings ka fixed expiry time ("HH:MM") ya '' */
function expiry_time(): string {
    $t = trim((string)(settings()['expiry_time'] ?? ''));
    return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t) ? $t : '';
}
/** Date wahi rahe, time Settings wala lag jaye */
function at_expiry_time(string $dt): string {
    $t = expiry_time();
    return $t === '' ? $dt : date('Y-m-d', strtotime($dt)) . " $t:00";
}
/** Renew: purani expiry se 1 mahina aage (time = Settings ka fixed time); agar wo bhi guzar chuki ho to aage barhte jao */
function next_expiry(?string $old): string {
    if (!$old) return at_expiry_time(add_month(date('Y-m-d H:i:00')));
    $n = at_expiry_time(add_month($old));
    $guard = 0;
    while (strtotime($n) <= time() && $guard++ < 120) $n = add_month($n);
    return $n;
}

function seconds_left(array $c): ?int { return empty($c['expiry_date']) ? null : strtotime($c['expiry_date']) - time(); }
function days_left(array $c): ?int { $s = seconds_left($c); return $s === null ? null : (int)floor($s / 86400); }
function human_left(?string $dt): string {
    if (!$dt) return '';
    $s = strtotime($dt) - time();
    $a = abs($s);
    if ($a < 3600) $t = max(1, (int)round($a / 60)) . ' min';
    elseif ($a < 86400) { $h = (int)floor($a / 3600); $t = $h . ($h === 1 ? ' hour' : ' hours'); }
    else { $d = (int)floor($a / 86400); $h = (int)floor(($a % 86400) / 3600); $t = $d . ($d === 1 ? ' day' : ' days') . ($h && $d < 3 ? " $h h" : ''); }
    return $s >= 0 ? "$t left" : "$t ago";
}
function customer_state(array $c): string {
    if ($c['status'] !== 'active') return 'inactive';
    $s = seconds_left($c);
    if ($s === null) return 'active';
    if ($s <= 0) return 'expired';
    if ($s <= reminder_days() * 86400) return 'expiring';
    return 'active';
}
const STATE_LABEL = ['active' => 'Active', 'expiring' => 'Expiring', 'expired' => 'Expired', 'inactive' => 'Inactive'];
function badge(string $state): string { return '<span class="badge ' . $state . '">' . STATE_LABEL[$state] . '</span>'; }
function initials(string $n): string {
    $p = preg_split('/\s+/', trim($n));
    return e(mb_strtoupper(mb_substr($p[0] ?? '', 0, 1) . mb_substr($p[1] ?? '', 0, 1)));
}
function profile_photo_file(?string $path): ?string {
    if ($path === null || !preg_match('#\Auploads/profile_photos/[a-f0-9]{32}\.(?:jpg|png|webp)\z#D', $path)) return null;
    $directory = __DIR__ . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'profile_photos';
    if (!is_dir($directory) || is_link($directory)) return null;
    $file = $directory . DIRECTORY_SEPARATOR . basename($path);
    if (!is_file($file) || is_link($file)) return null;
    $realDirectory = realpath($directory);
    $realFile = realpath($file);
    if ($realDirectory === false || $realFile === false) return null;
    $prefix = $realDirectory . DIRECTORY_SEPARATOR;
    if (strncasecmp($realFile, $prefix, strlen($prefix)) !== 0) return null;
    return $realFile;
}
function profile_photo_url(?string $path): ?string {
    $file = profile_photo_file($path);
    return $file === null ? null : $path . '?v=' . (string)filemtime($file);
}
function user_avatar_markup(string $name, ?string $photoPath, string $class): string {
    $url = profile_photo_url($photoPath);
    $class = e($class);
    if ($url !== null) {
        return '<span class="' . $class . ' has-photo" aria-hidden="true"><img src="' . e($url) . '" alt="" loading="lazy"></span>';
    }
    return '<span class="' . $class . '" aria-hidden="true">' . initials($name !== '' ? $name : 'U') . '</span>';
}

function redirect(string $url): void {
    // ek-dafa wala form kamyab hua: is token ka natija (kahan gaye) yaad rakho — dobara aaye to wahin bhejo
    if (!empty($GLOBALS['__once'])) { $_SESSION['once_done'][$GLOBALS['__once']] = $url; $GLOBALS['__once'] = null; }
    header("Location: $url"); exit;
}

/* ---------------------------------------------------------------- double-click guard (one-time forms) */
/** Hidden field: har form ka apna ek-dafa token. Wohi form dobara submit ho (double click / refresh) to kaam dobara nahi hota. */
function once_field(): string {
    $t = bin2hex(random_bytes(12));
    $_SESSION['once'][$t] = time();
    if (count($_SESSION['once']) > 300) $_SESSION['once'] = array_slice($_SESSION['once'], -200, null, true);
    return '<input type="hidden" name="_once" value="' . $t . '">';
}
/** POST ke shuru mein. Token pehle use ho chuka ho to kuch nahi hota — pehle wale natije par bhej deta hai. */
function once_check(string $fallback): void {
    $t = (string)($_POST['_once'] ?? '');
    if ($t !== '' && isset($_SESSION['once'][$t])) {
        unset($_SESSION['once'][$t]);
        $GLOBALS['__once'] = $t;
        if (count($_SESSION['once_done'] ?? []) > 100) $_SESSION['once_done'] = array_slice($_SESSION['once_done'], -50, null, true);
        return;
    }
    $done = $_SESSION['once_done'][$t] ?? null;
    flash($done ? 'Already saved — the form was submitted twice, so the second click was ignored.' : 'This form was already submitted or has expired. Nothing was saved twice.', $done ? 'success' : 'error');
    header('Location: ' . ($done ?: $fallback)); exit;
}
function flash(string $msg, string $type = 'success'): void { $_SESSION['flash'][] = [$type, $msg]; }
function post($k, $d = '') { return isset($_POST[$k]) ? trim((string)$_POST[$k]) : $d; }
function get($k, $d = '') { return isset($_GET[$k]) ? trim((string)$_GET[$k]) : $d; }
function q_int(string $key, int $default, int $min, int $max): int {
    $value = $_GET[$key] ?? null;
    if (!is_scalar($value)) return $default;
    $parsed = filter_var(trim((string)$value), FILTER_VALIDATE_INT);
    if ($parsed === false) return $default;
    return max($min, min($max, $parsed));
}
function q_date(string $key): string {
    $value = $_GET[$key] ?? null;
    if (!is_scalar($value)) return '';
    $value = trim((string)$value);
    return valid_date($value) ? $value : '';
}
function q_month(string $key): string {
    $value = $_GET[$key] ?? null;
    if (!is_scalar($value)) return '';
    $value = trim((string)$value);
    return preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', $value) ? $value : '';
}
function sort_pick(string $key, array $choices, string $default): string {
    if (!array_key_exists($default, $choices)) {
        throw new InvalidArgumentException('Default sort must be present in the choices.');
    }
    $value = $_GET[$key] ?? null;
    if (is_scalar($value)) {
        $value = trim((string)$value);
        if (array_key_exists($value, $choices)) return $choices[$value];
    }
    return $choices[$default];
}
function page_window(int $total, int $page, int $perPage): array {
    $total = max(0, $total);
    $perPage = max(1, $perPage);
    $lastPage = max(1, (int)ceil($total / $perPage));
    $page = max(1, min($page, $lastPage));
    return [
        'page' => $page,
        'per_page' => $perPage,
        'offset' => ($page - 1) * $perPage,
        'total_pages' => $lastPage,
    ];
}
function render_pagination(array $pager, string $pageParam = 'page', string $ariaLabel = 'Pagination'): string {
    $totalPages = max(1, (int)($pager['total_pages'] ?? 1));
    if ($totalPages <= 1) return '';

    $currentPage = max(1, min((int)($pager['page'] ?? 1), $totalPages));
    $queryParams = $_GET;
    $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $hrefForPage = static function (int $page) use ($queryParams, $script, $pageParam): string {
        $params = $queryParams;
        if ($page === 1) unset($params[$pageParam]);
        else $params[$pageParam] = $page;
        $query = http_build_query($params);
        return e($script . ($query === '' ? '' : '?' . $query));
    };
    $pageLink = static function (int $page, string $label, bool $active = false) use ($hrefForPage): string {
        $class = $active ? 'page-item active' : 'page-item';
        $current = $active ? ' aria-current="page"' : '';
        return '<li class="' . $class . '"><a class="page-link" href="' . $hrefForPage($page) . '"' . $current . '>' . e($label) . '</a></li>';
    };
    $ellipsis = '<li class="page-item disabled"><span class="page-link">&hellip;</span></li>';
    $start = max(1, $currentPage - 2);
    $end = min($totalPages, $currentPage + 2);

    $html = '<nav aria-label="' . e($ariaLabel) . '"><ul class="pagination">';
    if ($currentPage > 1) $html .= $pageLink($currentPage - 1, 'Previous');
    else $html .= '<li class="page-item disabled"><span class="page-link">Previous</span></li>';
    if ($start > 1) {
        $html .= $pageLink(1, '1');
        if ($start > 2) $html .= $ellipsis;
    }
    for ($page = $start; $page <= $end; $page++) {
        $html .= $pageLink($page, (string)$page, $page === $currentPage);
    }
    if ($end < $totalPages) {
        if ($end < $totalPages - 1) $html .= $ellipsis;
        $html .= $pageLink($totalPages, (string)$totalPages);
    }
    if ($currentPage < $totalPages) $html .= $pageLink($currentPage + 1, 'Next');
    else $html .= '<li class="page-item disabled"><span class="page-link">Next</span></li>';
    return $html . '</ul></nav>';
}

/* ---------------------------------------------------------------- auth + csrf */
function require_login(): void {
    if (!file_exists(__DIR__ . '/install.lock')) redirect('install.php');
    $next = 'login.php?next=' . urlencode($_SERVER['REQUEST_URI'] ?? '');
    if (empty($_SESSION['user_id'])) redirect($next);
    $ua = hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? '');
    $idle = time() - (int)($_SESSION['last_seen'] ?? time());
    $isDealer = is_dealer_session();
    $impersonation = $_SESSION['dealer_impersonation'] ?? null;
    $GLOBALS['__dealer_impersonation_name'] = null;
    if ($isDealer) {
        $dealerId = (int)($_SESSION['dealer_id'] ?? $_SESSION['user_id']);
        if (is_array($impersonation)) {
            $userValid = validate_dealer_impersonation();
            if ($userValid) {
                $requestPage = basename($_SERVER['SCRIPT_NAME'] ?? '');
                $requestAction = '';
                if (isset($_POST['action']) && is_string($_POST['action'])
                    && preg_match('/^[a-zA-Z0-9_-]{1,100}$/D', $_POST['action'])) $requestAction = $_POST['action'];
                log_dealer_impersonation_event(
                    (int)$impersonation['audit_id'], (int)$impersonation['admin_user_id'], $dealerId,
                    $requestAction !== '' ? 'action' : 'page_view', $requestPage,
                    $requestAction !== '' ? $requestAction : null
                );
            }
        } else {
            $userValid = (bool)one("SELECT 1 FROM dealers WHERE id = ? AND status = 'active' AND portal_enabled = 1", [$dealerId]);
        }
    } else {
        $user = one("SELECT role FROM users WHERE id = ?", [(int)$_SESSION['user_id']]);
        $userValid = (bool)$user;
        if ($userValid) $_SESSION['user_role'] = (string)$user['role'];
        else unset($_SESSION['user_role']);
        if (is_array($impersonation)) $userValid = false;
    }

    if (($_SESSION['ua'] ?? $ua) !== $ua || $idle > SESSION_IDLE_MINUTES * 60 || !$userValid) {
        if (is_array($impersonation)) close_dealer_impersonation('session_ended', basename($_SERVER['SCRIPT_NAME'] ?? ''), null);
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['login_msg'] = $idle > SESSION_IDLE_MINUTES * 60 ? 'You were logged out after a long period of inactivity. Please log in again.' : 'Your session has ended. Please log in again.';
        redirect($next);
    }
    if ($isDealer && !in_array(basename($_SERVER['SCRIPT_NAME'] ?? ''), ['index.php', 'report.php', 'analytics.php', 'customers.php', 'customers_import.php', 'customer.php', 'customer_form.php', 'dealer_packages.php', 'dealer_whatsapp.php', 'dealer_settlement.php', 'impersonate_dealer.php'], true)) {
        http_response_code(403);
        exit('This page is available to administrators only.');
    }
    $_SESSION['last_seen'] = time();
    settings();
}
function is_dealer_session(): bool { return !empty($_SESSION['is_dealer']); }
function is_super_admin_session(): bool { return !is_dealer_session() && (($_SESSION['user_role'] ?? '') === 'super_admin'); }
function is_dealer_session_context(array $context): bool { return !empty($context['is_dealer']); }
function is_dealer_impersonation(): bool { return is_array($_SESSION['dealer_impersonation'] ?? null); }
function validate_dealer_impersonation(): bool {
    $state = $_SESSION['dealer_impersonation'] ?? null;
    if (!is_array($state) || !is_dealer_session()) return false;
    $dealerId = (int)($state['dealer_id'] ?? 0);
    $adminId = (int)($state['admin_user_id'] ?? 0);
    $adminSession = $state['admin_session'] ?? null;
    $auditId = (int)($state['audit_id'] ?? 0);
    if ($dealerId < 1 || $adminId < 1 || $auditId < 1 || !is_array($adminSession)
        || (int)($_SESSION['user_id'] ?? 0) !== $dealerId
        || (int)($_SESSION['dealer_id'] ?? 0) !== $dealerId
        || (int)($adminSession['user_id'] ?? 0) !== $adminId
        || is_dealer_session_context($adminSession)) return false;
    $audit = one("SELECT 1 FROM dealer_impersonation_sessions
                  WHERE id = ? AND admin_user_id = ? AND dealer_id = ? AND ended_at IS NULL",
                 [$auditId, $adminId, $dealerId]);
    $dealer = one("SELECT name FROM dealers WHERE id = ? AND status = 'active' AND portal_enabled = 1", [$dealerId]);
    $admin = one("SELECT role FROM users WHERE id = ?", [$adminId]);
    if (!$audit || !$dealer || !$admin || !in_array((string)$admin['role'], ['super_admin', 'admin'], true)
        || (string)($adminSession['user_role'] ?? '') !== (string)$admin['role']) return false;
    $GLOBALS['__dealer_impersonation_name'] = (string)$dealer['name'];
    return true;
}
function log_dealer_impersonation_event(int $auditId, int $adminId, int $dealerId, string $event, ?string $page = null, ?string $action = null): void {
    q("INSERT INTO dealer_impersonation_events
       (impersonation_id, admin_user_id, dealer_id, event_type, page_name, action_name)
       VALUES (?, ?, ?, ?, ?, ?)",
      [$auditId, $adminId, $dealerId, $event, $page !== null ? mb_substr($page, 0, 100) : null,
       $action !== null ? mb_substr($action, 0, 100) : null]);
}
function close_dealer_impersonation(string $event, ?string $page = null, ?string $action = null): bool {
    $state = $_SESSION['dealer_impersonation'] ?? null;
    if (!is_array($state)) return false;
    $auditId = (int)($state['audit_id'] ?? 0);
    $adminId = (int)($state['admin_user_id'] ?? 0);
    $dealerId = (int)($state['dealer_id'] ?? 0);
    if ($auditId < 1 || $adminId < 1 || $dealerId < 1) return false;
    $updated = q("UPDATE dealer_impersonation_sessions SET ended_at = NOW()
                  WHERE id = ? AND admin_user_id = ? AND dealer_id = ? AND ended_at IS NULL",
                 [$auditId, $adminId, $dealerId]);
    if ($updated->rowCount() !== 1) return false;
    log_dealer_impersonation_event($auditId, $adminId, $dealerId, $event, $page, $action);
    return true;
}
function dealer_impersonation_audit_id(): int {
    return (int)(($_SESSION['dealer_impersonation']['audit_id'] ?? 0));
}
function current_dealer_id(): ?int {
    if (array_key_exists('__dealer_scope_id', $GLOBALS)) {
        return $GLOBALS['__dealer_scope_id'] === null ? null : (int)$GLOBALS['__dealer_scope_id'];
    }
    return is_dealer_session() ? (int)($_SESSION['dealer_id'] ?? $_SESSION['user_id'] ?? 0) : null;
}
function customer_ownership_scope(): array {
    if (is_dealer_session()) {
        $dealerId = current_dealer_id();
        if ($dealerId === null || $dealerId < 1) {
            http_response_code(403);
            exit('Dealer customer scope is unavailable.');
        }
        return ['sql' => ' AND c.dealer_id = ?', 'params' => [$dealerId]];
    }
    if (($_SESSION['user_role'] ?? '') === 'super_admin') return ['sql' => '', 'params' => []];
    if (($_SESSION['user_role'] ?? '') === 'admin') return ['sql' => ' AND c.dealer_id IS NULL', 'params' => []];
    http_response_code(403);
    exit('Customer data access denied.');
}
function dashboard_customer_scope(): array { return customer_ownership_scope(); }
function dealer_has_package(int $dealerId, int $packageId): bool {
    return (bool)one("SELECT 1 FROM dealer_package_rates WHERE dealer_id = ? AND package_id = ?", [$dealerId, $packageId]);
}
function require_admin(): void {
    if (is_dealer_session()) {
        http_response_code(403);
        exit('Administrator access required.');
    }
}
/** API callers may pass only a role fetched from the authenticated account row. */
function require_roles(array $roles, ?string $authenticatedRole = null): void {
    if ($authenticatedRole === null) {
        require_login();
        $authenticatedRole = (string)($_SESSION['user_role'] ?? '');
    }
    if (!in_array($authenticatedRole, $roles, true)) {
        if (function_exists('fail')) fail('Access denied.', 403);
        http_response_code(403);
        exit('Access denied.');
    }
}
function require_super_admin(?string $authenticatedRole = null): void {
    require_roles(['super_admin'], $authenticatedRole);
}
function panel_sync_allowed_roles(): array { return ['super_admin']; }
function panel_sync_access_allowed(?string $authenticatedRole = null): bool {
    if ($authenticatedRole === null) {
        $authenticatedRole = is_dealer_session() ? '' : (string)($_SESSION['user_role'] ?? '');
    }
    return in_array($authenticatedRole, panel_sync_allowed_roles(), true);
}
function require_panel_sync_access(?string $authenticatedRole = null): void {
    if ($authenticatedRole === null) {
        require_login();
        $authenticatedRole = is_dealer_session() ? '' : (string)($_SESSION['user_role'] ?? '');
    }
    require_roles(panel_sync_allowed_roles(), $authenticatedRole);
}
function client_ip(): string { return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45); }
/** Login lock: [locked?, kitne second baqi] */
function login_lock(string $username): array {
    $since = date('Y-m-d H:i:s', time() - LOGIN_LOCK_MINUTES * 60);
    $u = one("SELECT COUNT(*) AS n, MAX(created_at) AS last FROM login_attempts
              WHERE username = ? AND success = 0 AND created_at > ?
                AND created_at > COALESCE((SELECT MAX(created_at) FROM login_attempts WHERE username = ? AND success = 1), '2000-01-01')",
             [$username, $since, $username]);
    $ip = one("SELECT COUNT(*) AS n, MAX(created_at) AS last FROM login_attempts WHERE ip = ? AND success = 0 AND created_at > ?", [client_ip(), $since]);
    foreach ([[$u, LOGIN_MAX_FAILS], [$ip, LOGIN_IP_MAX_FAILS]] as [$r, $max]) {
        if ((int)$r['n'] >= $max) return [true, max(60, strtotime($r['last']) + LOGIN_LOCK_MINUTES * 60 - time()), 0];
    }
    return [false, 0, LOGIN_MAX_FAILS - (int)$u['n']];
}
function log_login(string $username, bool $ok, ?int $userId = null): void {
    q("INSERT INTO login_attempts (user_id, username, ip, user_agent, success) VALUES (?,?,?,?,?)",
      [$userId, mb_substr($username, 0, 60), client_ip(), mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 250), $ok ? 1 : 0]);
}
function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . csrf_token() . '">'; }
function check_csrf(): void {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        exit('This form has expired. Refresh the page and try again.');
    }
}
function get_customer(int $id, bool $directOnly = false): array {
    $dealerId = current_dealer_id();
    if ($dealerId !== null) {
        $scope = ' AND c.dealer_id = ?';
        $args = [$id, $dealerId];
    } elseif (!is_super_admin_session()) {
        $scope = ' AND c.dealer_id IS NULL';
        $args = [$id];
    } else {
        $scope = '';
        $args = [$id];
    }
    $c = one("SELECT c.*, p.name AS package_name, p.price AS package_price, dpr.custom_rate AS dealer_rate,
                     dpr.selling_price AS dealer_selling_price, ar.name AS area_name, d.name AS dealer_name
              FROM customers c LEFT JOIN packages p ON p.id = c.package_id
              LEFT JOIN dealer_package_rates dpr ON dpr.dealer_id = c.dealer_id AND dpr.package_id = c.package_id
              LEFT JOIN areas ar ON ar.id = c.area_id
              LEFT JOIN dealers d ON d.id = c.dealer_id
              WHERE c.id = ?{$scope}", $args);
    if (!$c) { http_response_code(404); exit('Customer not found.'); }
    return $c;
}

/* ---------------------------------------------------------------- whatsapp */
function normalize_pakistan_mobile(string $phone): string {
    $phone = trim($phone);
    if ($phone === '' || !preg_match('/^[0-9+\s().-]+$/D', $phone)) return '';
    $digits = preg_replace('/\D/', '', $phone);
    if (strlen($digits) === 10 && $digits[0] === '3') $digits = '0' . $digits;
    elseif (strlen($digits) === 12 && substr($digits, 0, 2) === '92' && $digits[2] === '3') $digits = '0' . substr($digits, 2);
    elseif (strlen($digits) === 14 && substr($digits, 0, 4) === '0092' && $digits[4] === '3') $digits = '0' . substr($digits, 4);
    return preg_match('/^03\d{9}$/D', $digits) ? $digits : '';
}
function format_pakistan_mobile(string $phone): string {
    $digits = normalize_pakistan_mobile($phone);
    return $digits !== '' ? substr($digits, 0, 4) . '-' . substr($digits, 4) : trim($phone);
}
function normalize_pakistan_cnic(string $cnic): string {
    $cnic = trim($cnic);
    if ($cnic === '' || !preg_match('/^[0-9-]+$/D', $cnic)) return '';
    $digits = preg_replace('/\D/', '', $cnic);
    return strlen($digits) === 13 ? $digits : '';
}
function format_pakistan_cnic(string $cnic): string {
    $digits = normalize_pakistan_cnic($cnic);
    return $digits !== '' ? substr($digits, 0, 5) . '-' . substr($digits, 5, 7) . '-' . substr($digits, 12, 1) : trim($cnic);
}
function normalize_phone(string $phone): string {
    $d = preg_replace('/\D/', '', $phone);
    if (str_starts_with($d, '00')) $d = substr($d, 2);
    if (strlen($d) === 11 && $d[0] === '0') $d = '92' . substr($d, 1);
    elseif (strlen($d) === 10 && $d[0] === '3') $d = '92' . $d;
    return $d;
}
function wa_link(string $phone, string $text = ''): string {
    return 'https://wa.me/' . normalize_phone($phone) . ($text !== '' ? '?text=' . rawurlencode($text) : '');
}
function wa_bridge_dir(): string {
    return dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'wa-service';
}
function wa_bridge_token(): string {
    $path = wa_bridge_dir() . DIRECTORY_SEPARATOR . '.token';
    if (!is_file($path) || !is_readable($path)) return '';
    $token = trim((string)file_get_contents($path));
    return preg_match('/^[a-fA-F0-9]{64}$/D', $token) ? $token : '';
}
function wa_account_id(?array $customer = null): string {
    if ($customer !== null) {
        $dealerId = (int)($customer['dealer_id'] ?? 0);
        return $dealerId > 0 ? 'dealer-' . $dealerId : 'system';
    }
    if (is_dealer_session()) {
        $dealerId = current_dealer_id();
        return $dealerId !== null && $dealerId > 0 ? 'dealer-' . $dealerId : 'dealer-invalid';
    }
    return 'system';
}
function wa_provider_for_account(array $s, string $accountId): string {
    return str_starts_with($accountId, 'dealer-') ? 'baileys' : (string)$s['wa_provider'];
}
function wa_bridge_request(string $method, string $path, array $payload = []): array {
    $token = wa_bridge_token();
    if ($token === '') return [false, [], 'WhatsApp bridge setup is incomplete. Run the one-time installation setup; no token needs to be entered in Settings.'];
    $validStatusPath = preg_match('~^/status(?:\?account=(?:system|dealer-[1-9]\d{0,9}))?$~D', $path) === 1;
    if (!in_array($method, ['GET', 'POST'], true)
        || !($validStatusPath || in_array($path, ['/send', '/send-image', '/send-document', '/disconnect', '/reconnect'], true))) {
        return [false, [], 'Invalid WhatsApp bridge request.'];
    }
    $headers = "Authorization: Bearer $token\r\nAccept: application/json\r\n";
    $content = '';
    if ($method === 'POST') {
        $content = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($content === false) return [false, [], 'Could not encode the WhatsApp request.'];
        $headers .= "Content-Type: application/json\r\n";
    }
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => $headers,
        'content' => $content,
        'timeout' => $method === 'POST' ? 65 : 2,
        'ignore_errors' => true,
    ]]);
    $response = @file_get_contents('http://127.0.0.1:3210' . $path, false, $context);
    if ($response === false) {
        return [false, [], 'The WhatsApp bridge is offline or starting. Its persistent local service must be running.'];
    }
    $code = 0;
    if (isset($http_response_header[0]) && preg_match('{HTTP/\S+\s(\d{3})}', $http_response_header[0], $match)) {
        $code = (int)$match[1];
    }
    $data = json_decode($response, true);
    if (!is_array($data)) return [false, [], "WhatsApp bridge returned an invalid response (HTTP $code)."];
    // /status returns HTTP 200 while reporting account-level states such as
    // logged_out in its `error` field. That is a valid status, not a bridge
    // request failure; the connect page needs to show the recovery action.
    $ok = $code >= 200 && $code < 300 && ($validStatusPath || empty($data['error']));
    $info = $ok ? (string)($data['id'] ?? '') : (string)($data['error'] ?? "WhatsApp bridge returned HTTP $code.");
    return [$ok, $data, $info];
}
function wa_bridge_status(?string $accountId = null): array {
    $accountId = $accountId ?? wa_account_id();
    if (!preg_match('/^(system|dealer-[1-9]\d{0,9})$/D', $accountId)) {
        return [false, [], 'Invalid WhatsApp account.'];
    }
    return wa_bridge_request('GET', '/status?account=' . rawurlencode($accountId));
}
function wa_configured(array $s, ?array $customer = null, ?string $accountId = null): bool {
    $accountId = $accountId ?? wa_account_id($customer);
    $provider = wa_provider_for_account($s, $accountId);
    if ($provider === 'baileys') {
        if (wa_bridge_token() === '') return false;
        [$ok, $status] = wa_bridge_status($accountId);
        return $ok && !empty($status['connected']);
    }
    switch ($provider) {
        case 'billsystem': return $s['bs_api_key'] !== '' && $s['bs_sender'] !== '';
        case 'meta': return $s['meta_token'] !== '' && $s['meta_phone_id'] !== '';
        case 'ultramsg': return $s['ultramsg_instance'] !== '' && $s['ultramsg_token'] !== '';
        case 'greenapi': return $s['greenapi_instance'] !== '' && $s['greenapi_token'] !== '';
        case 'twilio': return $s['twilio_sid'] !== '' && $s['twilio_token'] !== '' && $s['twilio_from'] !== '';
    }
    return false;
}
function http_post(string $url, $body, array $headers = [], ?string $basicAuth = null): array {
    // Add Authorization header if basicAuth is provided
    if ($basicAuth) {
        $headers[] = 'Authorization: Basic ' . base64_encode($basicAuth);
    }

    // Ensure Content-Type is set if $body is JSON and not already defined
    $hasContentType = false;
    foreach ($headers as $header) {
        if (stripos($header, 'Content-Type:') === 0) {
            $hasContentType = true;
            break;
        }
    }
    if (!$hasContentType && is_string($body) && is_json($body)) {
        $headers[] = 'Content-Type: application/json';
    }

    $options = [
        'http' => [
            'method'  => 'POST',
            'header'  => implode("\r\n", $headers),
            'content' => $body,
            'timeout' => 30,
            'ignore_errors' => true // Allows capturing error responses like 400 or 500
        ]
    ];

    $context  = stream_context_create($options);
    
    // Suppress warnings and handle errors gracefully
    $resp = @file_get_contents($url, false, $context);

    if ($resp === false) {
        $error = error_get_last();
        $errMessage = $error['message'] ?? 'Unknown network error';
        return [false, "Network error: $errMessage"];
    }

    // Extract HTTP status code from response headers ($http_response_header is created automatically)
    $code = 0;
    if (isset($http_response_header[0])) {
        preg_match('{HTTP\/\S*\s(\d{3})}', $http_response_header[0], $match);
        $code = (int)($match[1] ?? 0);
    }

    return [$code >= 200 && $code < 300, "HTTP $code: " . substr((string)$resp, 0, 500)];
}

// Helper function to check if string is JSON
function is_json($string): bool {
    json_decode($string);
    return json_last_error() === JSON_ERROR_NONE;
}

function wa_send(array $s, string $phone, string $text, ?string $kind = null, array $params = [], ?string $accountId = null): array {
    $to = normalize_phone($phone);
    if (strlen($to) < 10) return [false, "Invalid phone number: $phone"];
    $accountId = $accountId ?? wa_account_id();
    $provider = wa_provider_for_account($s, $accountId);
    if (!wa_configured($s, null, $accountId)) return [false, 'WhatsApp is not connected or configured for this account.'];
    switch ($provider) {
        case 'billsystem':
            $payload = ['api_key' => $s['bs_api_key'], 'sender' => normalize_phone($s['bs_sender']), 'number' => $to, 'message' => $text];
            if ($s['bs_footer'] !== '') $payload['footer'] = $s['bs_footer'];
            [$ok, $info] = http_post($s['bs_endpoint'] ?: DEFAULT_SETTINGS['bs_endpoint'], json_encode($payload),
                                     ['Content-Type: application/json', 'Accept: application/json']);
            $json = json_decode(substr($info, strpos($info, ':') + 2), true);
            if ($ok && is_array($json) && ((isset($json['status']) && in_array($json['status'], [false, 'false', 'error', 0], true)) || isset($json['error']))) $ok = false;
            return [$ok, $info];
        case 'meta':
            $url = "https://graph.facebook.com/" . ($s['meta_api_version'] ?: 'v21.0') . "/{$s['meta_phone_id']}/messages";
            $tpl = in_array($kind, ['reminder', 'expired', 'payment', 'bill'], true) ? $s["meta_tpl_$kind"] : '';
            $payload = $tpl !== ''
                ? ['messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'template', 'template' => [
                    'name' => $tpl, 'language' => ['code' => $s['meta_lang'] ?: 'en'],
                    'components' => [['type' => 'body', 'parameters' => array_map(fn($p) => ['type' => 'text', 'text' => (string)$p], $params)]]]]
                : ['messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'text', 'text' => ['body' => $text]];
            [$ok, $info] = http_post($url, json_encode($payload), ["Authorization: Bearer {$s['meta_token']}", 'Content-Type: application/json']);
            if ($ok && str_contains($info, '"error"')) $ok = false;
            return [$ok, $info];
        case 'ultramsg':
            [$ok, $info] = http_post("https://api.ultramsg.com/{$s['ultramsg_instance']}/messages/chat",
                http_build_query(['token' => $s['ultramsg_token'], 'to' => "+$to", 'body' => $text]));
            if ($ok && (str_contains($info, '"error"') || str_contains($info, '"sent":"false"'))) $ok = false;
            return [$ok, $info];
        case 'greenapi':
            $base = rtrim($s['greenapi_url'] ?: 'https://api.green-api.com', '/');
            return http_post("$base/waInstance{$s['greenapi_instance']}/sendMessage/{$s['greenapi_token']}",
                json_encode(['chatId' => "$to@c.us", 'message' => $text]), ['Content-Type: application/json']);
        case 'twilio':
            $from = trim($s['twilio_from']);
            if (!str_starts_with($from, 'whatsapp:')) $from = 'whatsapp:+' . normalize_phone($from);
            return http_post("https://api.twilio.com/2010-04-01/Accounts/{$s['twilio_sid']}/Messages.json",
                http_build_query(['From' => $from, 'To' => "whatsapp:+$to", 'Body' => $text]), [], "{$s['twilio_sid']}:{$s['twilio_token']}");
        case 'baileys':
            [$ok, , $info] = wa_bridge_request('POST', '/send', ['account' => $accountId, 'phone' => $to, 'text' => $text]);
            return [$ok, $info];
    }
    return [false, 'Unknown provider'];
}

/* ---------------------------------------------------------------- messages / reminders */
/**
 * $ctx: ['bill' => bill row] ya ['paid' => payment amount]
 * Placeholders: {name} {phone} {package} {expiry_date} {days} {amount} {bill_no} {bill_amount} {previous_due} {due} {paid} {company}
 *               {balance} pichla baqaya · {monthly_bill} agle mahine ka bill · {total} dono mila kar
 */
function build_message(array $c, array $s, string $kind, array $ctx = []): array {
    $sec = seconds_left($c);
    $bill = $ctx['bill'] ?? null;
    $due = customer_due((int)$c['id']);
    $billLeft = $bill ? (float)$bill['amount'] - (float)$bill['paid_amount'] : 0;
    // Reminder / expiry: pichla baqaya + agle mahine ka bill (package price) = kul (advance ho to us mein se kat jata hai)
    $monthly = (float)($c['package_price'] ?? 0);
    $total = max(0, $due + $monthly);
    $amount = match ($kind) {
        'bill' => $bill['amount'] ?? 0,
        'payment' => $ctx['paid'] ?? 0,
        default => $total,
    };
    $v = [
        'name' => $c['name'], 'phone' => $c['phone'], 'package' => $c['package_name'] ?? ($bill['package_name'] ?? ''),
        'expiry_date' => $c['expiry_date'] ? fdt($c['expiry_date']) : '',
        'days' => $sec === null ? '' : ($sec > 0 ? human_left($c['expiry_date']) : '0 days'),
        'amount' => money($amount), 'company' => $s['company_name'],
        'bill_no' => $bill ? bill_no($bill['id']) : '',
        'bill_amount' => money($bill['amount'] ?? 0),
        'previous_due' => money(max(0, $due - $billLeft)),
        'due' => money(max(0, $due)),
        'paid' => money($ctx['paid'] ?? 0),
        'balance' => $due < -0.5 ? money(-$due) . ' (advance)' : money(max(0, $due)),
        'monthly_bill' => money($monthly),
        'total' => money($total),
    ];
    $v['days'] = preg_replace('/ left$/', '', $v['days']);
    $text = $s["msg_$kind"] ?? '';
    foreach ($v as $k => $val) $text = str_replace('{' . $k . '}', (string)$val, $text);
    $params = match ($kind) {
        'reminder' => [$v['name'], $v['package'], $v['expiry_date'], $v['days']],
        'expired' => [$v['name'], $v['package'], $v['expiry_date'], $v['total']],
        'bill' => [$v['name'], $v['bill_amount'], $v['previous_due'], $v['due']],
        'payment' => [$v['name'], $v['paid'], $v['due'], $v['expiry_date']],
        default => [],
    };
    return [$text, $params];
}

/** Customer ke sab WhatsApp numbers (phone, phone2, phone3) — khali / duplicate hata kar */
function customer_phones(array $c): array {
    $out = [];
    foreach (['phone', 'phone2', 'phone3'] as $k) {
        $p = trim((string)($c[$k] ?? ''));
        if ($p !== '' && !isset($out[normalize_phone($p)])) $out[normalize_phone($p)] = $p;
    }
    return array_values($out);
}
/** Reminder / expiry message sab numbers par jata hai; bill, payment, slip sirf pehle number par */
function msg_phones(array $c, string $kind): array {
    return in_array($kind, ['reminder', 'expired'], true) ? customer_phones($c) : [$c['phone']];
}
/** Message bhejo + log karo. $phones na diye hon to kind ke hisaab se. Return: [koi ek gaya?, info] */
function send_and_log(array $s, array $c, string $kind, string $text, array $params, ?string $logKind = null, ?array $phones = null): array {
    $phones = $phones ?? msg_phones($c, $kind);
    $accountId = wa_account_id($c);
    $any = false; $infos = [];
    foreach ($phones as $ph) {
        [$ok, $info] = wa_send($s, $ph, $text, $kind, $params, $accountId);
        q("INSERT INTO messages (customer_id, customer_name, phone, kind, expiry_date, body, status, response) VALUES (?,?,?,?,?,?,?,?)",
          [$c['id'], $c['name'], $ph, $logKind ?? $kind, $c['expiry_date'] ?: null, $text, $ok ? 'sent' : 'failed', $info]);
        $any = $any || $ok;
        $infos[] = count($phones) > 1 ? "$ph: " . ($ok ? 'sent' : $info) : $info;
    }
    return [$any, implode(' | ', $infos)];
}
/** Is expiry ke liye kin numbers par abhi auto message jana baqi hai (har number ka apna sent / failed hisaab) */
function pending_phones(array $c, string $kind): array {
    $sent = []; $failed = []; $held = false;
    foreach (all("SELECT phone, status FROM messages WHERE customer_id = ? AND kind = ? AND expiry_date = ?", [$c['id'], $kind, $c['expiry_date']]) as $r) {
        $n = normalize_phone((string)$r['phone']);
        if ($r['status'] === 'skipped') $held = true;
        elseif ($r['status'] === 'sent') $sent[$n] = true;
        elseif ($r['status'] === 'failed') $failed[$n] = ($failed[$n] ?? 0) + 1;
    }
    if ($held) return [];
    return array_values(array_filter(customer_phones($c), fn($p) => empty($sent[normalize_phone($p)]) && ($failed[normalize_phone($p)] ?? 0) < MAX_FAILED_ATTEMPTS));
}

/** Jin customers ko abhi message jana hai: reminder (expiry se N din pehle, usi time) aur expired (expiry time par) */
function due_customers(array $s): array {
    $days = max(1, (int)$s['reminder_days']);
    $now = now();
    $rows = all("SELECT c.*, p.name AS package_name, p.price AS package_price
                 FROM customers c LEFT JOIN packages p ON p.id = c.package_id
                 WHERE c.status = 'active' AND c.reminders_off = 0 AND c.expiry_date IS NOT NULL
                   AND c.expiry_date BETWEEN DATE_SUB(?, INTERVAL ? HOUR) AND DATE_ADD(?, INTERVAL ? DAY)
                 ORDER BY c.expiry_date", [$now, EXPIRED_CATCHUP_HOURS, $now, $days]);
    $due = [];
    foreach ($rows as $c) {
        $left = seconds_left($c);
        if ($left > 0 && $left <= $days * 86400) $kind = 'reminder';
        elseif ($left <= 0) $kind = 'expired';
        else continue;
        $phones = pending_phones($c, $kind);
        if (!$phones) continue;
        $due[] = [$c, $kind, $phones];
    }
    return $due;
}
/** Agle scheduled messages (preview ke liye) */
function upcoming_messages(array $s, int $limit = 20): array {
    $days = max(1, (int)$s['reminder_days']);
    $rows = all("SELECT c.*, p.name AS package_name FROM customers c LEFT JOIN packages p ON p.id = c.package_id
                 WHERE c.status = 'active' AND c.expiry_date > ? ORDER BY c.expiry_date LIMIT 200", [now()]);
    $out = [];
    foreach ($rows as $c) {
        $rem = date('Y-m-d H:i:s', strtotime($c['expiry_date']) - $days * 86400);
        if ($rem > now()) $out[] = [$rem, 'reminder', $c, msg_state((int)$c['id'], 'reminder', $c['expiry_date'], (bool)$c['reminders_off'])];
        $out[] = [$c['expiry_date'], 'expired', $c, msg_state((int)$c['id'], 'expired', $c['expiry_date'], (bool)$c['reminders_off'])];
    }
    usort($out, fn($a, $b) => strcmp($a[0], $b[0]));
    return array_slice($out, 0, $limit);
}

/** Is expiry ka message: 'sent' | 'held' (roka hua) | 'off' (customer ke reminders band) | 'pending' */
function msg_state(int $cid, string $kind, ?string $expiry, bool $off = false): string {
    if ($off) return 'off';
    if (!$expiry) return 'pending';
    $st = val("SELECT GROUP_CONCAT(DISTINCT status) FROM messages WHERE customer_id = ? AND kind = ? AND expiry_date = ?", [$cid, $kind, $expiry]);
    $st = explode(',', (string)$st);
    if (in_array('sent', $st, true)) return 'sent';
    if (in_array('skipped', $st, true)) return 'held';
    return 'pending';
}
/** Is expiry ka reminder / expiry msg roko (auto nahi jayega). Renew par nayi expiry ka reminder phir se normal jayega. */
function hold_message(array $c, string $kind): void {
    if (!$c['expiry_date'] || msg_state((int)$c['id'], $kind, $c['expiry_date']) !== 'pending') return;
    q("INSERT INTO messages (customer_id, customer_name, phone, kind, expiry_date, body, status, response) VALUES (?,?,?,?,?,?,?,?)",
      [$c['id'], $c['name'], $c['phone'], $kind, $c['expiry_date'], ($kind === 'reminder' ? 'Reminder' : 'Expiry message') . ' held by ' . ($_SESSION['full_name'] ?? 'admin'), 'skipped', '']);
}
function unhold_message(array $c, string $kind): void {
    q("DELETE FROM messages WHERE customer_id = ? AND kind = ? AND expiry_date = ? AND status = 'skipped'", [$c['id'], $kind, $c['expiry_date']]);
}
/** Save karte hi kaunsa message turant chala jayega (agar roka na jaye): reminder / expired / null */
function instant_kind(?string $expiry, string $status = 'active'): ?string {
    if (!$expiry || $status !== 'active') return null;
    $left = strtotime($expiry) - time();
    if ($left <= 0) return $left > -EXPIRED_CATCHUP_HOURS * 3600 ? 'expired' : null;
    return $left <= reminder_days() * 86400 ? 'reminder' : null;
}

function run_reminders(array $s): array {
    $sum = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'note' => ''];
    foreach (due_customers($s) as [$c, $kind, $phones]) {
        if (!wa_configured($s, $c)) {
            $sum['skipped']++;
            continue;
        }
        [$text, $params] = build_message($c, $s, $kind);
        [$ok] = send_and_log($s, $c, $kind, $text, $params, null, $phones);
        $sum[$ok ? 'sent' : 'failed']++;
    }
    if ($sum['skipped'] > 0) $sum['note'] = 'Some reminders were skipped because the WhatsApp account for those customers is not connected.';
    return $sum;
}
function auto_run_if_due(bool $force = false): ?array {
    $s = settings(true);
    if ($s['auto_reminders'] !== '1') return null;
    if (!$force && $s['last_auto_run'] !== '' && time() - strtotime($s['last_auto_run']) < AUTO_CHECK_SECONDS) return null;
    if ((int)val("SELECT GET_LOCK('isp_billing_reminders', 0)") !== 1) return null;
    try {
        set_setting('last_auto_run', now());
        return run_reminders($s);
    } finally {
        val("SELECT RELEASE_LOCK('isp_billing_reminders')");
    }
}

/* ---------------------------------------------------------------- ledger: bills + payments */
/** Customer ka kul baqaya (minus ho to advance jama hai) */
function customer_due(int $cid): float {
    return (float)val("SELECT COALESCE((SELECT SUM(amount) FROM bills WHERE customer_id = ?), 0)
                            - COALESCE((SELECT SUM(amount) FROM payments WHERE customer_id = ?), 0)", [$cid, $cid]);
}
function fmt_due(float $d): string {
    if (abs($d) < 0.5) return 'Clear';
    return $d > 0 ? cur() . ' ' . money($d) . ' due' : cur() . ' ' . money(-$d) . ' advance';
}

/** Customer ki payments ko bills aur payment promises mein FIFO jama karta hai. */
function recompute_customer(int $cid): void {
    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        q("DELETE a FROM payment_allocations a JOIN payments p ON p.id = a.payment_id WHERE p.customer_id = ?", [$cid]);
        q("DELETE a FROM promise_payment_allocations a
           JOIN payment_promises pp ON pp.id = a.promise_id
           WHERE pp.customer_id = ?", [$cid]);
        $bills = all("SELECT id, amount FROM bills WHERE customer_id = ? ORDER BY COALESCE(period_from, created_at), id", [$cid]);
        $pays = all("SELECT id, amount, paid_at, method, received_by, created_at FROM payments WHERE customer_id = ? ORDER BY paid_at, id", [$cid]);
        $paid = array_fill_keys(array_column($bills, 'id'), 0.0);
        $last = [];
        $bi = 0;
        foreach ($pays as $p) {
            $left = (float)$p['amount'];
            while ($left > 0.004 && $bi < count($bills)) {
                $b = $bills[$bi];
                $need = (float)$b['amount'] - $paid[$b['id']];
                if ($need <= 0.004) { $bi++; continue; }
                $take = min($need, $left);
                q("INSERT INTO payment_allocations (payment_id, bill_id, amount) VALUES (?,?,?)", [$p['id'], $b['id'], $take]);
                $paid[$b['id']] += $take;
                $left -= $take;
                $last[$b['id']] = $p;
                if ((float)$b['amount'] - $paid[$b['id']] <= 0.004) $bi++;
            }
        }
        foreach ($bills as $b) {
            $pa = round($paid[$b['id']], 2);
            $st = $pa <= 0.004 ? 'unpaid' : ($pa + 0.004 >= (float)$b['amount'] ? 'paid' : 'partial');
            $lp = $last[$b['id']] ?? null;
            q("UPDATE bills SET paid_amount = ?, status = ?, paid_at = ?, method = ?, received_by = ? WHERE id = ?",
              [$pa, $st, $st === 'paid' && $lp ? $lp['paid_at'] : null, $lp['method'] ?? null, $lp['received_by'] ?? null, $b['id']]);
        }

        $promises = all("SELECT id, amount, starting_payment_id, created_at
                        FROM payment_promises WHERE customer_id = ? ORDER BY created_at, id", [$cid]);
        $promisePaid = array_fill_keys(array_column($promises, 'id'), 0.0);
        foreach ($pays as $p) {
            $left = (float)$p['amount'];
            foreach ($promises as $promise) {
                if ($left <= 0.004) break;
                if ((int)$p['id'] <= (int)$promise['starting_payment_id'] || $p['created_at'] < $promise['created_at']) continue;
                $need = (float)$promise['amount'] - $promisePaid[$promise['id']];
                if ($need <= 0.004) continue;
                $take = min($need, $left);
                q("INSERT INTO promise_payment_allocations (promise_id, payment_id, amount) VALUES (?,?,?)",
                  [$promise['id'], $p['id'], $take]);
                $promisePaid[$promise['id']] += $take;
                $left -= $take;
            }
        }
        if ($own) $pdo->commit();
    } catch (Throwable $e) {
        if ($own) $pdo->rollBack();
        throw $e;
    }
}

function create_bill(array $c, float $amount, ?string $from, ?string $to, string $notes = '', ?string $month = null): int {
    $month = $month ?: date('Y-m', strtotime($from ?: now()));
    q("INSERT INTO bills (customer_id, package_name, amount, bill_month, period_from, period_to, status, notes, created_by)
       VALUES (?,?,?,?,?,?,'unpaid',?,?)",
      [$c['id'], $c['package_name'] ?? '', $amount, $month, $from, $to, $notes, $_SESSION['full_name'] ?? '']);
    $id = (int)db()->lastInsertId();
    recompute_customer((int)$c['id']);
    return $id;
}
function add_payment(int $cid, float $amount, string $method, ?string $paidAt = null, string $notes = ''): int {
    q("INSERT INTO payments (customer_id, amount, method, paid_at, notes, received_by) VALUES (?,?,?,?,?,?)",
      [$cid, $amount, $method, $paidAt ?: now(), $notes, $_SESSION['full_name'] ?? '']);
    $id = (int)db()->lastInsertId();
    recompute_customer($cid);
    return $id;
}
function send_bill_message(int $billId): ?array {
    $s = settings();
    $b = one("SELECT * FROM bills WHERE id = ?", [$billId]);
    if (!$b) return null;
    $c = get_customer((int)$b['customer_id']);
    if (!wa_configured($s, $c)) return null;
    [$text, $params] = build_message($c, $s, 'bill', ['bill' => $b]);
    return send_and_log($s, $c, 'bill', $text, $params);
}
function notify_bill(int $billId): ?array {
    if (settings()['send_bill_msg'] !== '1') return null;
    return send_bill_message($billId);
}
function notify_payment(int $payId): ?array {
    $s = settings();
    $p = one("SELECT * FROM payments WHERE id = ?", [$payId]);
    if (!$p || $s['send_payment_msg'] !== '1') return null;
    $c = get_customer((int)$p['customer_id']);
    if (!wa_configured($s, $c)) return null;
    [$text, $params] = build_message($c, $s, 'payment', ['paid' => $p['amount']]);
    return send_and_log($s, $c, 'payment', $text, $params);
}
function receipt_no($id): string { return 'P-' . str_pad((string)$id, 5, '0', STR_PAD_LEFT); }
const BILL_LABEL = ['paid' => 'Paid', 'partial' => 'Partial', 'unpaid' => 'Unpaid'];
function bill_badge(string $st): string { return '<span class="badge ' . $st . '">' . BILL_LABEL[$st] . '</span>'; }
function month_label(string $ym): string { return date('F Y', strtotime("$ym-01")); }
/** Purani history ka "Purana baqaya" bill (data mein yahi naam rehta hai) — screen par English */
const OPENING_NAME = 'Purana baqaya';
function pkg_label(?string $n): string { return $n === OPENING_NAME ? 'Previous balance' : (string)$n; }

/** Customer statement: bills (debit) aur payments (credit) date ke hisaab se, running balance ke saath */
function customer_ledger(int $cid): array {
    $rows = [];
    foreach (all("SELECT * FROM bills WHERE customer_id = ?", [$cid]) as $b)
        $rows[] = ['date' => $b['created_at'], 'type' => 'bill', 'ref' => bill_no($b['id']), 'id' => $b['id'], 'debit' => (float)$b['amount'], 'credit' => 0.0,
                   'desc' => (pkg_label($b['package_name']) ?: 'Bill') . ' · ' . month_label($b['bill_month'] ?: date('Y-m', strtotime($b['created_at']))), 'status' => $b['status']];
    foreach (all("SELECT * FROM payments WHERE customer_id = ?", [$cid]) as $p)
        $rows[] = ['date' => $p['paid_at'], 'type' => 'payment', 'ref' => receipt_no($p['id']), 'id' => $p['id'], 'debit' => 0.0, 'credit' => (float)$p['amount'],
                   'desc' => 'Payment · ' . $p['method'] . ($p['notes'] ? ' · ' . $p['notes'] : ''), 'status' => ''];
    usort($rows, fn($a, $b) => [$a['date'], $a['type'] === 'payment'] <=> [$b['date'], $b['type'] === 'payment']);
    $bal = 0.0;
    foreach ($rows as &$r) { $bal += $r['debit'] - $r['credit']; $r['balance'] = $bal; }
    return $rows;
}

/* ---------------------------------------------------------------- thermal slip */
/** Slip ka data. $pid = payment receipt slip, warna sirf customer ka bill slip */
function slip_data(int $cid, int $pid = 0): array {
    $s = settings();
    $c = get_customer($cid);
    $p = $pid ? one("SELECT * FROM payments WHERE id = ? AND customer_id = ?", [$pid, $cid]) : null;
    $due = customer_due($cid);
    $next = (float)($c['package_price'] ?? 0);
    return [
        'company' => $s['company_name'], 'company_phone' => $s['company_phone'], 'company_address' => $s['company_address'],
        'title' => $p ? 'PAYMENT RECEIPT' : 'BILL SLIP',
        'no' => $p ? receipt_no($p['id']) : 'C-' . str_pad((string)$cid, 5, '0', STR_PAD_LEFT),
        'date' => fdt($p['paid_at'] ?? now()),
        'customer' => $c['name'], 'phone' => $c['phone'], 'cid' => $cid, 'user_id' => (string)($c['user_id'] ?? ''),
        'package' => $c['package_name'] ?: '-', 'expiry' => $c['expiry_date'] ? fdt($c['expiry_date']) : '-',
        'received' => $p ? (float)$p['amount'] : null, 'method' => $p['method'] ?? '', 'by' => $p['received_by'] ?? '',
        'pending' => $due, 'next' => $next, 'total' => max(0, $due + $next),
        'footer' => $s['slip_footer'], 'cur' => $s['currency'], 'width' => $s['slip_width'] === '58' ? 58 : 80,
        'style' => isset(SLIP_STYLES[$s['slip_style'] ?? '']) ? $s['slip_style'] : 'classic',
    ];
}
/** Slip ki lines: [type, left, right] — type: center|bold|line|row|rowb|text */
function slip_lines(array $d): array {
    $cur = $d['cur'] . ' ';
    $L = [['bold', strtoupper($d['company']), '']];
    if ($d['company_address']) $L[] = ['center', $d['company_address'], ''];
    if ($d['company_phone']) $L[] = ['center', 'Ph: ' . $d['company_phone'], ''];
    $L[] = ['line', '', ''];
    $L[] = ['bold', $d['title'], ''];
    $L[] = ['row', $d['no'], $d['date']];
    $L[] = ['line', '', ''];
    $L[] = ['row', 'Customer', $d['customer']];
    if ($d['user_id'] !== '') $L[] = ['row', 'User ID', $d['user_id']];
    $L[] = ['row', 'Phone', $d['phone']];
    $L[] = ['row', 'Package', $d['package']];
    $L[] = ['row', 'Expiry', $d['expiry']];
    $L[] = ['line', '', ''];
    if ($d['received'] !== null) {
        $L[] = ['rowb', 'Received' . ($d['method'] ? ' (' . $d['method'] . ')' : ''), $cur . money($d['received'])];
        $L[] = ['line', '', ''];
    }
    $L[] = $d['pending'] < -0.5 ? ['row', 'Advance (credit)', $cur . money(-$d['pending'])] : ['row', 'Pending Payment', $cur . money(max(0, $d['pending']))];
    $L[] = ['row', 'Next Month', $cur . money($d['next'])];
    $L[] = ['rowb', 'Total Payment', $cur . money($d['total'])];
    $L[] = ['line', '', ''];
    if ($d['footer'] !== '') $L[] = ['center', $d['footer'], ''];
    return $L;
}
/** WhatsApp ke liye text slip (monospace) */
function slip_text(array $d): string {
    $w = $d['width'] === 58 ? 30 : 38;
    $out = [];
    $fit = fn($t) => mb_strimwidth($t, 0, $w, '');
    foreach (slip_lines($d) as [$t, $a, $b]) {
        if ($t === 'line') { $out[] = str_repeat('-', $w); continue; }
        if ($t === 'center' || $t === 'bold') {
            foreach (explode("\n", wordwrap($a, $w, "\n", true)) as $x) $out[] = str_repeat(' ', max(0, intdiv($w - mb_strlen($x), 2))) . $x;
            continue;
        }
        $b = mb_strimwidth($b, 0, $w - 2, '…');
        $a = mb_strimwidth($a, 0, max(1, $w - mb_strlen($b) - 1), '…');
        $out[] = $fit($a . str_repeat(' ', max(1, $w - mb_strlen($a) - mb_strlen($b))) . $b);
    }
    return "```\n" . implode("\n", $out) . "\n```";
}
function slip_token(int $cid, int $pid): string {
    $k = settings()['cron_key'] ?: 'isp-billing';
    return substr(hash_hmac('sha256', "slip:$cid:$pid", $k), 0, 24);
}
/** Slip PNG (GD). Thermal printer jitni chaurai: 80mm = 576px, 58mm = 384px */
function slip_png(array $d): ?string {
    if (($d['style'] ?? 'classic') !== 'classic') return slip_style_png($d, $d['style']);
    if (!function_exists('imagecreatetruecolor') || !function_exists('imagettftext')) return null;
    $font = __DIR__ . '/assets/fonts/DejaVuSans.ttf';
    $bold = __DIR__ . '/assets/fonts/DejaVuSans-Bold.ttf';
    if (!is_file($font) || !is_file($bold)) return null;
    $W = $d['width'] === 58 ? 384 : 576; $pad = 22; $fs = $d['width'] === 58 ? 15 : 19;
    $lines = slip_lines($d);
    $H = 40;
    foreach ($lines as [$t]) $H += $t === 'line' ? 22 : ($t === 'bold' ? $fs * 2.1 : $fs * 1.9);
    $im = imagecreatetruecolor($W, (int)$H + 30);
    $white = imagecolorallocate($im, 255, 255, 255); $black = imagecolorallocate($im, 0, 0, 0); $gray = imagecolorallocate($im, 90, 90, 90);
    imagefill($im, 0, 0, $white);
    $y = 34;
    $tw = function ($size, $f, $txt) { $b = imagettfbbox($size, 0, $f, $txt); return $b[2] - $b[0]; };
    $fitw = function ($size, $f, $txt, $max) use ($tw) { while ($txt !== '' && $tw($size, $f, $txt) > $max) $txt = mb_substr($txt, 0, -1); return $txt; };
    foreach ($lines as [$t, $a, $b]) {
        if ($t === 'line') { for ($x = $pad; $x < $W - $pad; $x += 10) imageline($im, $x, (int)$y - 6, $x + 5, (int)$y - 6, $black); $y += 22; continue; }
        if ($t === 'bold' || $t === 'center') {
            $f = $t === 'bold' ? $bold : $font; $sz = $t === 'bold' ? $fs + 3 : $fs - 2;
            $a = $fitw($sz, $f, $a, $W - 2 * $pad);
            imagettftext($im, $sz, 0, (int)(($W - $tw($sz, $f, $a)) / 2), (int)$y, $t === 'bold' ? $black : $gray, $f, $a);
            $y += $t === 'bold' ? $fs * 2.1 : $fs * 1.9; continue;
        }
        $f = $t === 'rowb' ? $bold : $font; $sz = $t === 'rowb' ? $fs + 1 : $fs;
        $bw = $tw($sz, $f, $b);
        $a = $fitw($sz, $f, $a, $W - 2 * $pad - $bw - 12);
        imagettftext($im, $sz, 0, $pad, (int)$y, $black, $f, $a);
        imagettftext($im, $sz, 0, $W - $pad - $bw, (int)$y, $black, $f, $b);
        $y += $fs * 1.9;
    }
    ob_start(); imagepng($im); imagedestroy($im);
    return ob_get_clean();
}
/** BillSystem send-media (image URL + caption) */
function wa_send_media(array $s, string $phone, string $url, string $caption): array {
    $payload = ['api_key' => $s['bs_api_key'], 'sender' => normalize_phone($s['bs_sender']), 'number' => normalize_phone($phone),
                'media_type' => 'image', 'caption' => $caption, 'url' => $url];
    if ($s['bs_footer'] !== '') $payload['footer'] = $s['bs_footer'];
    [$ok, $info] = http_post($s['bs_media_endpoint'] ?: DEFAULT_SETTINGS['bs_media_endpoint'], json_encode($payload), ['Content-Type: application/json', 'Accept: application/json']);
    $json = json_decode(substr($info, strpos($info, ':') + 2), true);
    if ($ok && is_array($json) && ((isset($json['status']) && in_array($json['status'], [false, 'false', 'error', 0], true)) || isset($json['error']))) $ok = false;
    return [$ok, $info];
}
function wa_send_image(array $s, string $phone, string $png, string $caption, ?string $accountId = null): array {
    $accountId = $accountId ?? wa_account_id();
    if (wa_provider_for_account($s, $accountId) !== 'baileys') return [false, 'Image sending is not configured for this provider.'];
    if ($png === '' || strlen($png) > 1300000) return [false, 'Slip image is empty or too large to send.'];
    [$ok, , $info] = wa_bridge_request('POST', '/send-image', [
        'account' => $accountId,
        'phone' => normalize_phone($phone),
        'image' => base64_encode($png),
        'caption' => $caption,
    ]);
    return [$ok, $info];
}
function wa_send_document(array $s, string $phone, string $pdf, string $filename, string $caption, ?string $accountId = null): array {
    $accountId = $accountId ?? wa_account_id();
    if (wa_provider_for_account($s, $accountId) !== 'baileys') {
        return [false, 'PDF document sending requires the Baileys WhatsApp bridge.'];
    }
    $to = normalize_phone($phone);
    if (strlen($to) < 10 || strlen($to) > 15) return [false, 'Dealer phone number is invalid.'];
    if ($pdf === '' || strlen($pdf) > 10 * 1024 * 1024 || substr($pdf, 0, 5) !== '%PDF-') {
        return [false, 'The invoice PDF is empty, invalid, or too large to send.'];
    }
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,119}\.pdf$/iD', $filename)) {
        return [false, 'The invoice PDF filename is invalid.'];
    }
    [$ok, , $info] = wa_bridge_request('POST', '/send-document', [
        'account' => $accountId,
        'phone' => $to,
        'document' => base64_encode($pdf),
        'fileName' => $filename,
        'caption' => $caption,
    ]);
    return [$ok, $info];
}
function is_public_url(string $u): bool {
    if (!preg_match('~^https?://([^/:]+)~i', $u, $m)) return false;
    $h = strtolower($m[1]);
    return !preg_match('~^(localhost|127\.|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.|0\.0\.0\.0|\[?::1)~', $h) && !preg_match('~\.(test|local|localhost|lan)$~', $h) && str_contains($h, '.');
}
/** Slip image ke liye system ka public link: Settings wala, warna (live server par) isi page ka domain khud le lo */
function slip_base_url(array $s): string {
    $base = rtrim(trim($s['public_url']), '/');
    if (is_public_url($base)) return $base;
    if (PHP_SAPI !== 'cli' && !empty($_SERVER['HTTP_HOST'])) {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' || ($_SERVER['SERVER_PORT'] ?? '') === '443';
        $auto = ($https ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'] . rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
        if (is_public_url($auto)) { set_setting('public_url', $auto); return $auto; }
    }
    return '';
}
/** Slip WhatsApp par: system online (public link) ho to IMAGE, warna text slip.
 *  Return: [ok, info, 'image'|'text', note] — note batata hai ke image kyun nahi gayi */
function send_slip(int $cid, int $pid = 0): array {
    $s = settings();
    $c = get_customer($cid);
    $d = slip_data($cid, $pid);
    $caption = $d['title'] === 'PAYMENT RECEIPT'
        ? "*{$d['company']}*\nPayment of Rs " . money($d['received']) . " received. Thank you!\nPending Payment: Rs " . money(max(0, $d['pending'])) . "\nNext Month: Rs " . money($d['next']) . "\nTotal Payment: Rs " . money($d['total'])
        : "*{$d['company']}*\nPending Payment: Rs " . money(max(0, $d['pending'])) . "\nNext Month: Rs " . money($d['next']) . "\nTotal Payment: Rs " . money($d['total']);
    $accountId = wa_account_id($c);
    $provider = wa_provider_for_account($s, $accountId);
    $mode = 'text'; $note = '';
    $base = slip_base_url($s);
    if ($provider === 'baileys') {
        $png = slip_png($d);
        if ($png === null) {
            $note = 'Image slip needs the PHP GD extension and its fonts; sending a text slip instead.';
        } else {
            [$ok, $info] = wa_send_image($s, $c['phone'], $png, $caption, $accountId);
            $mode = 'image';
            if (!$ok) {
                $note = 'Image send failed (' . mb_strimwidth($info, 0, 160, '…') . ') — text slip sent instead.';
                [$ok, $info] = wa_send($s, $c['phone'], slip_text($d), 'slip', [], $accountId);
                $mode = 'text';
            }
        }
    } elseif ($provider !== 'billsystem') $note = 'Image slip is not supported by the selected WhatsApp provider.';
    elseif ($base === '') $note = 'Image not possible: this system is running on localhost / a local network, so WhatsApp cannot download the image. On the live server (your own domain) it goes as an image.';
    elseif (slip_png($d) === null) $note = 'Image not possible: the PHP "GD" extension is off on this server (cPanel > Select PHP Version > Extensions > tick "gd").';
    else {
        $url = "$base/slip_img.php?c=$cid&p=$pid&t=" . slip_token($cid, $pid) . '&f=slip.png';
        [$ok, $info] = wa_send_media($s, $c['phone'], $url, $caption);
        $mode = 'image';
        if (!$ok) { $note = 'Image send failed (' . mb_strimwidth($info, 0, 160, '…') . ') — text slip sent instead.'; [$ok, $info] = wa_send($s, $c['phone'], slip_text($d), 'slip', [], $accountId); $mode = 'text'; }
    }
    if ($mode === 'text' && $note !== '' && !isset($ok)) [$ok, $info] = wa_send($s, $c['phone'], slip_text($d), 'slip', [], $accountId);
    q("INSERT INTO messages (customer_id, customer_name, phone, kind, expiry_date, body, status, response) VALUES (?,?,?,?,?,?,?,?)",
      [$cid, $c['name'], $c['phone'], 'slip', $c['expiry_date'] ?: null, $mode === 'image' ? "[Slip image] $caption" : slip_text($d), $ok ? 'sent' : 'failed', trim($info . ($note ? " | $note" : ''))]);
    return [$ok, $info, $mode, $note];
}

/* ---------------------------------------------------------------- icons + layout */
function icon(string $n): string {
    $p = [
        'home' => '<path d="M3 10.5 12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/>',
        'users' => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.8-3.5 3.4-5.5 6.5-5.5s5.7 2 6.5 5.5"/><path d="M16 4.6a3.5 3.5 0 0 1 0 6.8M18 14.8c1.8.7 3 2.5 3.5 5.2"/>',
        'plus' => '<path d="M12 5v14M5 12h14"/>',
        'bill' => '<path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"/><path d="M9 8h6M9 12h6M9 16h3"/>',
        'menu' => '<path d="M4 6h16M4 12h16M4 18h16"/>',
        'bell' => '<path d="M6 16V11a6 6 0 0 1 12 0v5l1.5 2h-15z"/><path d="M10 20a2 2 0 0 0 4 0"/>',
        'box' => '<path d="M3 7.5 12 3l9 4.5v9L12 21l-9-4.5z"/><path d="M3 7.5 12 12l9-4.5M12 12v9"/>',
        'gear' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
        'user' => '<circle cx="12" cy="8" r="4"/><path d="M4 21c1-4 4.2-6 8-6s7 2 8 6"/>',
        'logout' => '<path d="M15 4h4a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1h-4M10 17l5-5-5-5M15 12H3"/>',
        'search' => '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
        'info' => '<circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/>',
        'refresh' => '<path d="M20 11a8 8 0 0 0-14.9-3M4 4v4h4M4 13a8 8 0 0 0 14.9 3M20 20v-4h-4"/>',
        'chat' => '<path d="M4 20l1.3-3.9A8 8 0 1 1 8 19.3z"/>',
        'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'edit' => '<path d="M4 20h4L19 9l-4-4L4 16z"/>',
        'trash' => '<path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13"/>',
        'print' => '<path d="M7 9V3h10v6M7 17H4v-7h16v7h-3M7 14h10v7H7z"/>',
        'check' => '<path d="m5 12 5 5 9-10"/>',
        'back' => '<path d="M15 5l-7 7 7 7"/>',
        'download' => '<path d="M12 4v11M7 10l5 5 5-5M5 20h14"/>',
        'chart' => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
        'cash' => '<rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/><path d="M6 10v4M18 10v4"/>',
        'phone' => '<path d="M5 3h4l2 5-2.5 1.5a11 11 0 0 0 6 6L16 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 5a2 2 0 0 1 2-2z"/>',
        'pin' => '<path d="M12 21s-7-6.2-7-11.5a7 7 0 0 1 14 0C19 14.8 12 21 12 21z"/><circle cx="12" cy="9.5" r="2.5"/>',
        'id' => '<rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="9" cy="11" r="2.2"/><path d="M5.8 16c.6-1.6 1.8-2.4 3.2-2.4s2.6.8 3.2 2.4M14.5 10h4M14.5 13.5h3"/>',
        'dealers' => '<rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/><path d="M12 12v.01"/>',
        'tag' => '<path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><circle cx="7" cy="7" r="1.5"/>',
    ];
    return '<svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($p[$n] ?? '') . '</svg>';
}

function page_header(string $title, string $active = '', string $back = ''): void {
    $s = settings();
    $groups = is_dealer_session() ? [
        'Dealer Portal' => [
            'dashboard' => ['index.php', 'Dashboard', 'home'],
            '__reports' => [
                'analytics' => ['analytics.php', 'Analytics', 'chart'],
                'report' => ['report.php', 'Reports', 'bill'],
            ],
            'customers' => ['customers.php', 'My Customers', 'users'],
            'dealer_packages' => ['dealer_packages.php', 'My Packages', 'box'],
            'dealer_settlement' => ['dealer_settlement.php', 'My Account', 'bill'],
            'dealer_whatsapp' => ['dealer_whatsapp.php', 'WhatsApp', 'chat'],
        ],
    ] : [
        'Main' => [
            'dashboard' => ['index.php', 'Dashboard', 'home'],
            'customers' => ['customers.php', 'Customers', 'users'],
            'dealers' => ['dealers.php', 'Dealers', 'dealers'],
        ],
        'Billing' => [
            'bills'        => ['bills.php', 'Bills & Payments', 'bill'],
            'monthly_billing' => ['monthly_billing.php', 'Monthly Billing', 'refresh'],
            '__reports' => [
                'analytics' => ['analytics.php', 'Analytics', 'chart'],
                'report' => ['report.php', 'Reports', 'bill'],
            ],
            'dealer_rates' => ['dealer_rates.php', 'Dealer Rates', 'tag'],
            'dealer_allocations' => ['dealer_allocations.php', 'Allocations', 'box'],
            'dealer_panel_sync' => ['dealer_panel_sync.php', 'ISP Panel Sync', 'refresh'],
            'invoices' => ['dealer_invoices.php', 'Invoices', 'bill'],
            'dealer_settlement' => ['dealer_settlement.php', 'Dealer Settlements', 'cash'],
            'master_settings' => ['master_settings.php', 'Master Settings', 'gear'],
            'packages'     => ['packages.php', 'Packages', 'box'],
            'areas'        => ['areas.php', 'Areas', 'pin'],
        ],
        'System' => [
            'messages' => ['messages.php', 'WhatsApp Reminders', 'bell'],
            'settings' => ['settings.php', 'Settings', 'gear'],
            'profile' => ['profile.php', 'My Profile', 'user'],
        ],
    ];
    if (!is_dealer_session() && !panel_sync_access_allowed()) {
        unset($groups['Billing']['dealer_panel_sync']);
    }
    if (!is_dealer_session() && ($_SESSION['user_role'] ?? '') === 'super_admin') {
        $groups['System']['create_admin'] = ['create_admin.php', 'Create Client Admin', 'user'];
    }
    $nav_ic = fn($n) => str_replace('class="ic"', 'class="ic nav-icon"', icon($n));
    $me = $_SESSION['full_name'] ?? '';
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">';
    echo '<meta name="theme-color" content="#14213d"><title>' . e($title) . ' · ' . e($s['company_name']) . '</title>';
    echo '<link rel="preconnect" href="https://fonts.googleapis.com">';
    echo '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>';
    echo '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap">';
    echo '<link rel="icon" type="image/svg+xml" href="assets/brand/favicon.svg?v=2">';
    echo '<link rel="stylesheet" href="assets/vendor/adminlte.min.css?v=3.2.0">';
    echo '<link rel="stylesheet" href="assets/style.css?v=10"><link rel="stylesheet" href="assets/theme.css?v=27"></head>';
    echo '<body class="hold-transition sidebar-mini layout-fixed layout-navbar-fixed"><div class="wrapper">';

    // ---- top navbar
    echo '<nav class="main-header navbar navbar-expand navbar-dark no-print">';
    echo '<ul class="navbar-nav"><li class="nav-item"><a class="nav-link" data-widget="pushmenu" href="#" role="button" aria-label="Menu">' . icon('menu') . '</a></li>';
    if ($back) echo '<li class="nav-item"><a class="nav-link" href="' . e($back) . '" aria-label="Back">' . icon('back') . '</a></li>';
    echo '</ul><span class="nav-title">' . e($title) . '</span>';
    echo '<ul class="navbar-nav ml-auto">';
    if (!is_dealer_session()) echo '<li class="nav-item"><a class="nav-link" href="messages.php" title="Reminders" aria-label="Reminders">' . icon('bell') . '</a></li>';
    echo '<li class="nav-item d-none d-sm-block"><a class="nav-link" href="logout.php" title="Logout" aria-label="Logout">' . icon('logout') . '</a></li>';
    echo '</ul></nav>';

    // ---- sidebar
    echo '<aside class="main-sidebar elevation-4 no-print">';
    echo '<a href="index.php" class="brand-link">'
       . '<img class="brand-icon" src="assets/brand/my-internet-services-icon-light.svg?v=2" alt="" aria-hidden="true">'
       . '<span class="brand-text">My Internet Services</span></a>';
    echo '<div class="sidebar">';
    $photoPath = null;
    if (!is_dealer_session()) {
        $photoPath = one("SELECT profile_photo FROM users WHERE id = ?", [(int)($_SESSION['user_id'] ?? 0)]);
        $photoPath = $photoPath['profile_photo'] ?? null;
    }
    echo '<div class="user-panel">' . user_avatar_markup($me ?: 'U', $photoPath, 'u-avatar') . '<div class="info"><b>' . e($me) . '</b><small>' . (is_dealer_session() ? 'Dealer Portal' : 'Billing System') . '</small></div></div>';
    echo '<a class="btn primary block side-cta" href="customer_form.php">' . icon('plus') . '<span>New Customer</span></a>';
    echo '<nav class="mt-2"><ul class="nav nav-pills nav-sidebar flex-column" data-widget="treeview" role="menu">';
    foreach ($groups as $g => $items) {
        echo '<li class="nav-header">' . e($g) . '</li>';
        foreach ($items as $k => $item) {
            if ($k === '__reports') {
                $reportsOpen = in_array($active, ['analytics', 'report'], true);
                echo '<li class="nav-item has-treeview' . ($reportsOpen ? ' menu-open' : '') . '"><a href="#" class="nav-link reports-menu-toggle" aria-expanded="' . ($reportsOpen ? 'true' : 'false') . '" aria-controls="reports-submenu">'
                   . $nav_ic('chart') . '<p>Insights</p><span class="reports-chevron" aria-hidden="true"></span></a><ul class="nav nav-treeview" id="reports-submenu">';
                foreach ($item as $childKey => [$childHref, $childLabel, $childIcon]) {
                    echo '<li class="nav-item"><a href="' . e($childHref) . '" class="nav-link' . ($childKey === $active ? ' active' : '') . '">' . $nav_ic($childIcon) . '<p>' . e($childLabel) . '</p></a></li>';
                }
                echo '</ul></li>';
                continue;
            }
            [$href, $label, $ic] = $item;
            echo '<li class="nav-item"><a href="' . $href . '" class="nav-link' . ($k === $active ? ' active' : '') . '">' . $nav_ic($ic) . '<p>' . e($label) . '</p></a></li>';
        }
    }
    echo '<li class="nav-header">Account</li><li class="nav-item"><a href="logout.php" class="nav-link">' . $nav_ic('logout') . '<p>Logout</p></a></li>';
    echo '</ul></nav></div></aside>';

    // ---- content
    echo '<div class="content-wrapper"><section class="content"><div class="container-fluid main">';
    foreach ($_SESSION['flash'] ?? [] as [$t, $m]) echo '<div class="flash ' . e($t) . '">' . e($m) . '</div>';
    unset($_SESSION['flash']);
    if (is_dealer_impersonation()) {
        $dealerName = (string)($GLOBALS['__dealer_impersonation_name'] ?? '');
        echo '<div class="impersonation-banner" role="status"><div><strong>Admin preview</strong><span>You are currently viewing as Dealer: ' . e($dealerName) . '</span></div>'
           . '<form method="post" action="impersonate_dealer.php">' . csrf_field() . once_field()
           . '<input type="hidden" name="action" value="return_admin"><button class="btn" type="submit">Return to Admin</button></form></div>';
    }
    $GLOBALS['__active'] = $active;
}

/** Confirm popup (Yes / Cancel) + double-click lock — har page par.
 *  Form par: data-confirm="Title" data-text="..." data-yes="Yes, renew" data-tone="danger|ok"
 *  Dynamic text: data-confirm-js="fnName" (fn(form) => {title, text, yes}) */
function ui_guard(): string {
    return <<<'HTML'
<style>
.cf-ov{position:fixed;inset:0;background:rgba(5,8,18,.62);display:none;align-items:center;justify-content:center;z-index:2000;padding:16px;backdrop-filter:blur(2px)}
.cf-ov.show{display:flex;animation:cfIn .14s ease-out}
.cf-box{background:#1b2033;color:#eef1f8;border-radius:16px;width:100%;max-width:480px;padding:30px 26px 24px;text-align:center;box-shadow:0 30px 70px -20px rgba(0,0,0,.6)}
.cf-ic{width:88px;height:88px;border-radius:50%;border:4px solid #87adbd;color:#87adbd;display:flex;align-items:center;justify-content:center;font-size:52px;font-weight:300;margin:0 auto 18px;line-height:1}
.cf-box.danger .cf-ic{border-color:#f27474;color:#f27474}
.cf-t{font-size:24px;font-weight:700;margin:0 0 10px;word-break:break-word}
.cf-x{font-size:15.5px;color:#d3d8e4;line-height:1.55;margin:0 0 22px;white-space:pre-line}
.cf-b{display:flex;gap:10px;justify-content:center;flex-wrap:wrap}
.cf-b button{border:0;border-radius:8px;padding:12px 22px;font-size:16px;font-weight:700;cursor:pointer;font-family:inherit;min-width:110px}
.cf-yes{background:#16a34a;color:#fff}.cf-box.danger .cf-yes{background:#dc2626}
.cf-no{background:#6b7280;color:#fff}
.cf-b button:focus-visible{outline:3px solid #93c5fd;outline-offset:2px}
@keyframes cfIn{from{opacity:0}to{opacity:1}}
button.is-busy,.btn.is-busy{opacity:.65;pointer-events:none;cursor:wait}
</style>
<div class="cf-ov" id="cfOv" role="dialog" aria-modal="true" aria-labelledby="cfT"><div class="cf-box" id="cfBox">
<div class="cf-ic" aria-hidden="true">?</div><h2 class="cf-t" id="cfT"></h2><p class="cf-x" id="cfX"></p>
<div class="cf-b"><button type="button" class="cf-yes" id="cfY">Yes</button><button type="button" class="cf-no" id="cfN">Cancel</button></div></div></div>
<script>
(function () {
  var ov = document.getElementById('cfOv'), box = document.getElementById('cfBox'), yes = document.getElementById('cfY'), no = document.getElementById('cfN'), pending = null, lastFocus = null;
  function close() { ov.classList.remove('show'); pending = null; if (lastFocus) lastFocus.focus(); }
  function lock(f, btn) {
    f.dataset.busy = '1';
    f.querySelectorAll('button, input[type=submit]').forEach(function (b) { if (b.type !== 'button') b.classList.add('is-busy'); });
    var b = btn || f.querySelector('button:not([type=button]), input[type=submit]');
    if (b && b.tagName === 'BUTTON') { b.dataset.label = b.innerHTML; var svg = b.querySelector('svg'); b.innerHTML = (svg ? svg.outerHTML + ' ' : '') + 'Please wait…'; }
  }
  window.cfAsk = function (o, onYes) {
    lastFocus = document.activeElement;
    document.getElementById('cfT').textContent = o.title || 'Are you sure?';
    document.getElementById('cfX').textContent = o.text || '';
    yes.textContent = o.yes || 'Yes';
    box.classList.toggle('danger', o.tone === 'danger');
    pending = onYes; ov.classList.add('show'); setTimeout(function () { yes.focus(); }, 30);
  };
  yes.addEventListener('click', function () { var fn = pending; close(); if (fn) fn(); });
  no.addEventListener('click', close);
  ov.addEventListener('click', function (e) { if (e.target === ov) close(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && ov.classList.contains('show')) close(); });
  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (!f || !f.getAttribute || (f.getAttribute('method') || '').toLowerCase() !== 'post') return;   // f.method nahi: form mein "method" naam ka field ho sakta hai
    if (f.hasAttribute('data-ajax-submit')) return; // AJAX forms own their submit lock and response handling.
    if (f.dataset.busy === '1') { e.preventDefault(); return; }           // doosra click — kuch nahi
    if (f.dataset.ok === '1' || (!f.dataset.confirm && !f.dataset.confirmJs)) { lock(f, e.submitter); return; }
    e.preventDefault();
    if (f.checkValidity && !f.checkValidity()) { f.reportValidity(); return; }
    var o = { title: f.dataset.confirm, text: f.dataset.text, yes: f.dataset.yes, tone: f.dataset.tone };
    if (f.dataset.confirmJs && window[f.dataset.confirmJs]) { var r = window[f.dataset.confirmJs](f); if (r === false) return; o = Object.assign(o, r || {}); }
    var sub = e.submitter;
    cfAsk(o, function () { f.dataset.ok = '1'; lock(f, sub);
      if (sub && sub.name) { var h = document.createElement('input'); h.type = 'hidden'; h.name = sub.name; h.value = sub.value; f.appendChild(h); }
      HTMLFormElement.prototype.submit.call(f); });
  }, true);
  window.addEventListener('pageshow', function (e) { if (e.persisted) document.querySelectorAll('form[data-busy]').forEach(function (f) { delete f.dataset.busy; delete f.dataset.ok;
    f.querySelectorAll('.is-busy').forEach(function (b) { b.classList.remove('is-busy'); if (b.dataset.label) b.innerHTML = b.dataset.label; }); }); });
})();
</script>
HTML;
}

function page_footer(string $scripts = ''): void {
    $s = settings();
    $a = $GLOBALS['__active'] ?? '';
    echo '</div></section></div>';
    echo '<footer class="main-footer no-print"><strong>' . e($s['company_name']) . '</strong> · Billing System<span class="float-right d-none d-sm-inline">' . date('d M Y') . '</span></footer>';
    $tabs = is_dealer_session()
        ? [['dashboard', 'index.php', 'Home', 'home'], ['customers', 'customers.php', 'Customers', 'users'], ['report', 'report.php', 'Reports', 'chart'], ['dealer_packages', 'dealer_packages.php', 'My Packages', 'box'],
           ['add', 'customer_form.php', 'Add', 'plus'], ['logout', 'logout.php', 'Logout', 'logout']]
        : [['dashboard', 'index.php', 'Home', 'home'], ['customers', 'customers.php', 'Customers', 'users'],
           ['add', 'customer_form.php', 'Add', 'plus'], ['bills', 'bills.php', 'Bills', 'bill'], ['more', 'menu.php', 'More', 'menu']];
    $moreActive = in_array($a, ['packages', 'areas', 'messages', 'settings', 'master_settings', 'more', 'report', 'analytics', 'dealers', 'dealer_rates', 'dealer_allocations', 'dealer_panel_sync', 'dealer_invoices', 'invoices', 'dealer_settlement'], true);
    $reportTabActive = in_array($a, ['report', 'analytics'], true);
    echo '<nav class="tabbar no-print">';
    foreach ($tabs as [$k, $href, $label, $ic]) {
        $on = $k === $a || ($k === 'report' && $reportTabActive) || ($k === 'more' && $moreActive);
        echo '<a href="' . $href . '" class="' . ($k === 'add' ? 'fab' : '') . ($on ? ' on' : '') . '">' . icon($ic) . '<span>' . $label . '</span></a>';
    }
    echo '</nav></div>';
    echo '<script src="assets/vendor/jquery.min.js"></script><script src="assets/vendor/bootstrap.bundle.min.js"></script><script src="assets/vendor/adminlte.min.js"></script><script src="assets/input-masks.js?v=1"></script>';
    // While the panel is open in a browser, check reminders every minute (exact message at expiry time)
    if (!is_dealer_session()) echo '<script>(function(){function p(){fetch("cron.php?auto=1",{credentials:"same-origin"}).catch(function(){});}setTimeout(p,2000);setInterval(p,60000);})();</script>';
    echo ui_guard() . $scripts . '</body></html>';
}

/** Ek customer row (list ke liye, mobile + desktop dono) */
function customer_row(array $c, bool $actions = true): string {
    $st = customer_state($c);
    $h = '<div class="item"><a class="item-link" href="customer.php?id=' . $c['id'] . '"><span class="avatar ' . $st . '">' . initials($c['name']) . '</span>';
    $h .= '<span class="item-main"><span class="item-title">' . e($c['name']) . ' ' . badge($st) . '</span>';
    $h .= '<span class="item-meta">' . (!empty($c['user_id']) ? '<b>' . e($c['user_id']) . '</b> · ' : '') . e(format_pakistan_mobile((string)$c['phone'])) . (count(customer_phones($c)) > 1 ? ' <span class="muted">+' . (count(customer_phones($c)) - 1) . '</span>' : '')
        . ($c['package_name'] ? ' · ' . e($c['package_name']) : '') . (!empty($c['area_name']) ? ' · ' . e($c['area_name']) : '') . '</span></span>';
    $h .= '<span class="item-side"><span class="when">' . ($c['expiry_date'] ? fdt($c['expiry_date']) : '—') . '</span>';
    if ($c['expiry_date'] && $st !== 'inactive') $h .= '<span class="item-meta ' . $st . '-t">' . human_left($c['expiry_date']) . '</span>';
    if (isset($c['due']) && (float)$c['due'] > 0.5) $h .= '<span class="item-meta" style="color:var(--red);font-weight:600">' . cur() . ' ' . money($c['due']) . ' due</span>';
    $h .= '</span></a>';
    if ($actions) $h .= '<a class="icon-btn renew" href="renew.php?id=' . $c['id'] . '" title="Renew / Bill">' . icon('refresh') . '</a>';
    return $h . '</div>';
}
