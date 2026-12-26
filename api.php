<?php
/* =====================================================================
   ISP Billing — Mobile app API (JSON)
   Har request: api.php?a=<action>   ·   login ke ilawa header: X-Api-Token: <token>
   ===================================================================== */
ini_set('display_errors', '0');
require __DIR__ . '/lib.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function out(array $data, int $code = 200): void {
    http_response_code($code);
    echo json_encode(['ok' => $code < 400] + $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function fail(string $msg, int $code = 400): void { out(['error' => $msg], $code); }
set_exception_handler(function (Throwable $e) {
    error_log('[api] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    fail('Server error: ' . $e->getMessage(), 500);
});

$IN = $_GET + $_POST;
$raw = file_get_contents('php://input');
if ($raw !== '' && $raw !== false && str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'json')) {
    $j = json_decode($raw, true);
    if (is_array($j)) $IN = $j + $IN;
}
function in(string $k, $d = '') { global $IN; return isset($IN[$k]) && !is_array($IN[$k]) ? trim((string)$IN[$k]) : $d; }
function in_bool(string $k): bool { $v = strtolower(in($k)); return in_array($v, ['1', 'true', 'on', 'yes'], true); }
function is_post(): bool { return $_SERVER['REQUEST_METHOD'] === 'POST'; }
function need_post(): void { if (!is_post()) fail('POST chahiye', 405); }

if (!file_exists(__DIR__ . '/install.lock')) fail('System install nahi hua', 503);
$s = settings();
$a = in('a');

/* ---------------------------------------------------------------- login (token ke baghair) */
if ($a === 'ping') out(['app' => 'isp_billing', 'company' => $s['company_name'], 'version' => SCHEMA_VERSION]);

if ($a === 'login') {
    need_post();
    $username = strtolower(in('username'));
    [$locked, $left] = login_lock($username);
    if ($locked) fail('Bohat zyada ghalat koshishen — ' . ceil($left / 60) . ' minute baad koshish karein.', 429);
    $u = one("SELECT * FROM users WHERE username = ?", [$username]);
    $ok = password_verify(in('password'), $u['password_hash'] ?? '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG');
    if (!$u || !$ok) {
        log_login($username, false, $u ? (int)$u['id'] : null);
        [, , $tries] = login_lock($username);
        fail('Username ya password ghalat hai.' . ($tries > 0 && $tries <= 3 ? " Sirf $tries koshish baqi." : ''), 401);
    }
    log_login($u['username'], true, (int)$u['id']);
    $tok = bin2hex(random_bytes(32));
    q("INSERT INTO api_tokens (user_id, token_hash, device, ip, last_used) VALUES (?,?,?,?,NOW())",
      [$u['id'], hash('sha256', $tok), mb_substr(in('device', 'Android'), 0, 100), client_ip()]);
    out(['token' => $tok, 'user' => ['id' => (int)$u['id'], 'name' => $u['full_name'] ?: $u['username'], 'username' => $u['username']],
         'company' => $s['company_name'], 'currency' => $s['currency']]);
}

/* ---------------------------------------------------------------- token check */
$tok = $_SERVER['HTTP_X_API_TOKEN'] ?? '';
$apiDealerId = null;
if ($tok !== '' && !is_dealer_impersonation()) {
    $T = one("SELECT t.*, u.username, u.full_name, u.role FROM api_tokens t JOIN users u ON u.id = t.user_id WHERE t.token_hash = ?", [hash('sha256', $tok)]);
    if (!$T || ($T['last_used'] && strtotime($T['last_used']) < time() - 90 * 86400)) fail('Session khatam — dobara login karein', 401);
    q("UPDATE api_tokens SET last_used = NOW(), ip = ? WHERE id = ?", [client_ip(), $T['id']]);
    $_SESSION['full_name'] = $T['full_name'] ?: $T['username'];
    $_SESSION['user_id'] = (int)$T['user_id'];
    $_SESSION['username'] = $T['username'];
    $_SESSION['user_role'] = (string)$T['role'];
} elseif (is_dealer_session()) {
    if (is_dealer_impersonation()) {
        $ua = hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? '');
        $idle = time() - (int)($_SESSION['last_seen'] ?? time());
        if (($_SESSION['ua'] ?? $ua) !== $ua || $idle > SESSION_IDLE_MINUTES * 60 || !validate_dealer_impersonation()) {
            close_dealer_impersonation('session_ended', 'api.php', $a);
            fail('Session khatam — dobara login karein', 401);
        }
        $_SESSION['last_seen'] = time();
    }
    $apiDealerId = (int)($_SESSION['dealer_id'] ?? $_SESSION['user_id']);
    $T = one("SELECT id AS user_id, username, name AS full_name FROM dealers WHERE id = ? AND status = 'active' AND portal_enabled = 1", [$apiDealerId]);
    if (!$T) fail('Dealer portal access is disabled', 401);
} else {
    fail('Login zaroori hai', 401);
}
$GLOBALS['__dealer_scope_id'] = $apiDealerId;
if (is_dealer_impersonation()) {
    $apiAction = preg_match('/^[a-zA-Z0-9_-]{1,100}$/D', $a) ? $a : 'api_request';
    log_dealer_impersonation_event(
        dealer_impersonation_audit_id(),
        (int)$_SESSION['dealer_impersonation']['admin_user_id'],
        (int)$_SESSION['dealer_impersonation']['dealer_id'],
        'action',
        'api.php',
        $apiAction
    );
}
if ($apiDealerId !== null && !in_array($a, ['me', 'customers', 'customer', 'packages', 'customer_save', 'dashboard', 'report'], true)) {
    fail('Administrator API access required', 403);
}
if ($apiDealerId !== null && is_post()
    && !hash_equals(csrf_token(), (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? in('csrf')))) {
    fail('Request verification failed', 403);
}

/* ---------------------------------------------------------------- helpers */
function cust_row(array $c): array {
    $st = customer_state($c);
    return ['id' => (int)$c['id'], 'name' => $c['name'], 'phone' => $c['phone'], 'package' => $c['package_name'] ?? '',
            'expiry' => $c['expiry_date'] ? fdt($c['expiry_date']) : '', 'expiry_raw' => $c['expiry_date'] ?: '',
            'left' => $c['expiry_date'] ? human_left($c['expiry_date']) : '', 'state' => $st, 'state_label' => STATE_LABEL[$st],
            'due' => round((float)($c['due'] ?? 0), 2)];
}
function cust_or_404(int $id): array {
    $dealerId = current_dealer_id();
    if ($dealerId !== null) {
        $scope = ' AND c.dealer_id = ?';
        $args = [$id, $dealerId];
    } else {
        $scope = ' AND c.dealer_id IS NULL';
        $args = [$id];
    }
    $c = one("SELECT c.*, p.name AS package_name, p.price AS package_price, dpr.custom_rate AS dealer_rate,
                     dpr.selling_price AS dealer_selling_price
              FROM customers c LEFT JOIN packages p ON p.id = c.package_id
              LEFT JOIN dealer_package_rates dpr ON dpr.dealer_id = c.dealer_id AND dpr.package_id = c.package_id
              WHERE c.id = ?{$scope}", $args);
    if (!$c) fail('Customer nahi mila', 404);
    return $c;
}
function api_create_client_admin(array $tokenUser): void {
    require_super_admin((string)($tokenUser['role'] ?? ''));
    need_post();
    $fullName = trim(in('full_name', in('name')));
    $username = strtolower(trim(in('username')));
    $email = strtolower(trim(in('email')));
    $password = (string)($IN['password'] ?? '');
    if ($fullName === '' || mb_strlen($fullName, 'UTF-8') > 100) fail('Full name is required and must be 100 characters or fewer.');
    if (!valid_user_username($username)) fail('Username must be 3-30 characters (a-z, 0-9, _ .).');
    if (!valid_user_email($email)) fail('Enter a valid email address (maximum 254 characters).');
    if (strlen($password) < 8) fail('Password must be at least 8 characters.');
    if (one("SELECT id FROM users WHERE username = ?", [$username])) fail('This username is already in use.', 409);
    if (one("SELECT id FROM users WHERE email = ?", [$email])) fail('This email address is already in use.', 409);
    if (one("SELECT id FROM dealers WHERE email = ?", [$email])) fail('This email address is already assigned to a dealer.', 409);
    try {
        q("INSERT INTO users (username, role, full_name, email, password_hash, must_change_password)
           VALUES (?, 'admin', ?, ?, ?, 1)",
          [$username, $fullName, $email, password_hash($password, PASSWORD_DEFAULT)]);
    } catch (PDOException $e) {
        if (($e->errorInfo[1] ?? null) !== 1062) throw $e;
        fail('This username or email address is already in use.', 409);
    }
    out(['msg' => 'Client Admin account created.']);
}

switch ($a) {

case 'me':
    out(['user' => ['name' => $T['full_name'] ?: $T['username'], 'username' => $T['username']], 'company' => $s['company_name'],
         'currency' => $s['currency'], 'reminder_days' => reminder_days(), 'wa_ready' => wa_configured($s),
         'methods' => PAYMENT_METHODS, 'slip_width' => (int)$s['slip_width']]);

case 'profile':
    require_roles(['super_admin', 'admin'], (string)($T['role'] ?? ''));
    $profile = one("SELECT id, username, role, full_name, email FROM users WHERE id = ?", [(int)$T['user_id']]);
    if (!$profile) fail('Account not found.', 404);
    out(['profile' => ['id' => (int)$profile['id'], 'username' => $profile['username'], 'role' => $profile['role'],
                       'full_name' => $profile['full_name'], 'email' => $profile['email']]]);

case 'profile_update':
    require_roles(['super_admin', 'admin'], (string)($T['role'] ?? ''));
    need_post();
    $fullName = trim(in('full_name'));
    $username = strtolower(trim(in('username')));
    $email = strtolower(trim(in('email')));
    $userId = (int)$T['user_id'];
    if ($fullName === '' || mb_strlen($fullName, 'UTF-8') > 100) fail('Full name is required and must be 100 characters or fewer.');
    if (!valid_user_username($username)) fail('Username must be 3-30 characters (a-z, 0-9, _ .).');
    if (!valid_user_email($email)) fail('Enter a valid email address (maximum 254 characters).');
    if (one("SELECT id FROM users WHERE username = ? AND id <> ?", [$username, $userId])) fail('This username is already in use.', 409);
    if (one("SELECT id FROM users WHERE email = ? AND id <> ?", [$email, $userId])) fail('This email address is already in use.', 409);
    if (one("SELECT id FROM dealers WHERE email = ?", [$email])) fail('This email address is already assigned to a dealer.', 409);
    try {
        q("UPDATE users SET full_name = ?, username = ?, email = ? WHERE id = ?", [$fullName, $username, $email, $userId]);
    } catch (PDOException $e) {
        if (($e->errorInfo[1] ?? null) !== 1062) throw $e;
        fail('This username or email address is already in use.', 409);
    }
    $_SESSION['full_name'] = $fullName;
    $_SESSION['username'] = $username;
    out(['msg' => 'Profile updated.']);

case 'logout':
    need_post();
    q("DELETE FROM api_tokens WHERE id = ?", [$T['id']]);
    out(['msg' => 'Logout ho gaya']);

case 'dashboard':
    if ($apiDealerId === null) require_roles(['admin', 'super_admin'], (string)($T['role'] ?? ''));
    $scope = dashboard_customer_scope();
    $scopeSql = $scope['sql'];
    $scopeParams = $scope['params'];
    $now = now();
    $soon = date('Y-m-d H:i:s', time() + reminder_days() * 86400);
    $k = one("SELECT COUNT(*) AS total,
        SUM(c.status = 'active' AND (c.expiry_date IS NULL OR c.expiry_date > ?)) AS active,
        SUM(c.status = 'active' AND c.expiry_date <= ?) AS expired,
        SUM(c.status = 'active' AND c.expiry_date > ? AND c.expiry_date <= ?) AS expiring
        FROM customers c WHERE 1=1{$scopeSql}", array_merge([$now, $now, $now, $soon], $scopeParams));
    $status = one("SELECT
        COALESCE(SUM(CASE WHEN c.status = 'active' AND (c.expiry_date IS NULL OR c.expiry_date > ?) THEN 1 ELSE 0 END),0) AS current_count,
        COALESCE(SUM(CASE WHEN c.status = 'active' AND c.expiry_date > ? AND c.expiry_date <= ? THEN 1 ELSE 0 END),0) AS expiring_count,
        COALESCE(SUM(CASE WHEN c.status = 'active' AND c.expiry_date <= ? THEN 1 ELSE 0 END),0) AS expired_count,
        COALESCE(SUM(c.status = 'inactive'),0) AS inactive_count
        FROM customers c WHERE 1=1{$scopeSql}", array_merge([$soon, $now, $soon, $now], $scopeParams));
    $un = one("SELECT COUNT(DISTINCT b.customer_id) AS n, COUNT(*) AS unpaid_bills,
                      COALESCE(SUM(b.amount - b.paid_amount),0) AS amt
               FROM bills b JOIN customers c ON c.id = b.customer_id
               WHERE b.status <> 'paid'{$scopeSql}", $scopeParams);
    $billCounts = one("SELECT COUNT(*) AS total, COALESCE(SUM(b.status <> 'paid'),0) AS unpaid
                       FROM bills b JOIN customers c ON c.id = b.customer_id WHERE 1=1{$scopeSql}", $scopeParams);
    $paymentTotals = one("SELECT COUNT(*) AS n, COALESCE(SUM(p.amount),0) AS amount
                          FROM payments p JOIN customers c ON c.id = p.customer_id WHERE 1=1{$scopeSql}", $scopeParams);
    $base = "SELECT c.*, p.name AS package_name,
                    COALESCE((SELECT SUM(b.amount - b.paid_amount) FROM bills b WHERE b.customer_id = c.id), 0) AS due
             FROM customers c LEFT JOIN packages p ON p.id = c.package_id WHERE 1=1{$scopeSql}";
    $recentCustomers = all($base . " ORDER BY c.created_at DESC, c.id DESC LIMIT 8", $scopeParams);
    $recentBills = all("SELECT b.id, b.customer_id, c.name AS customer_name, b.amount, b.paid_amount,
                               b.status, b.bill_month, b.created_at
                        FROM bills b JOIN customers c ON c.id = b.customer_id
                        WHERE 1=1{$scopeSql} ORDER BY b.created_at DESC, b.id DESC LIMIT 8", $scopeParams);
    $recentPayments = all("SELECT p.id, p.customer_id, c.name AS customer_name, p.amount, p.method, p.paid_at
                           FROM payments p JOIN customers c ON c.id = p.customer_id
                           WHERE 1=1{$scopeSql} ORDER BY p.paid_at DESC, p.id DESC LIMIT 8", $scopeParams);
    $collectionChart = [];
    for ($i = 5; $i >= 0; $i--) {
        $month = date('Y-m', strtotime(date('Y-m-01') . " -$i months"));
        $collectionChart[] = [
            'month' => $month,
            'label' => date('M', strtotime($month . '-01')),
            'total' => (float)val("SELECT COALESCE(SUM(p.amount),0)
                                  FROM payments p JOIN customers c ON c.id = p.customer_id
                                  WHERE DATE_FORMAT(p.paid_at,'%Y-%m') = ?{$scopeSql}",
                                  array_merge([$month], $scopeParams)),
        ];
    }
    $baseActive = $base . " AND c.status = 'active' ";
    out([
        'stats' => [
            'total' => (int)$k['total'], 'active' => (int)$k['active'], 'expiring' => (int)$k['expiring'], 'expired' => (int)$k['expired'],
            'inactive' => (int)$status['inactive_count'], 'due_amount' => (float)$un['amt'], 'due_customers' => (int)$un['n'],
            'unpaid_bills' => (int)$un['unpaid_bills'], 'total_bills' => (int)$billCounts['total'],
            'total_payments' => (float)$paymentTotals['amount'], 'payment_count' => (int)$paymentTotals['n'],
            'month_collection' => (float)val("SELECT COALESCE(SUM(p.amount),0)
                                              FROM payments p JOIN customers c ON c.id = p.customer_id
                                              WHERE p.paid_at >= ?{$scopeSql}", array_merge([date('Y-m-01 00:00:00')], $scopeParams)),
            'today_collection' => (float)val("SELECT COALESCE(SUM(p.amount),0)
                                              FROM payments p JOIN customers c ON c.id = p.customer_id
                                              WHERE p.paid_at >= ?{$scopeSql}", array_merge([today() . ' 00:00:00'], $scopeParams)),
            'month' => date('F Y'), 'month_short' => strtoupper(date('F')), 'reminder_days' => reminder_days(),
            'month_billed' => (float)val("SELECT COALESCE(SUM(b.amount),0)
                                          FROM bills b JOIN customers c ON c.id = b.customer_id
                                          WHERE b.bill_month = ?{$scopeSql}", array_merge([date('Y-m')], $scopeParams)),
            'month_recovered' => (float)val("SELECT COALESCE(SUM(b.paid_amount),0)
                                             FROM bills b JOIN customers c ON c.id = b.customer_id
                                             WHERE b.bill_month = ?{$scopeSql}", array_merge([date('Y-m')], $scopeParams)),
        ],
        'status_breakdown' => [
            'current' => (int)$status['current_count'], 'expiring' => (int)$status['expiring_count'],
            'expired' => (int)$status['expired_count'], 'inactive' => (int)$status['inactive_count'],
        ],
        'collection_chart' => $collectionChart,
        'recent_customers' => array_map(static function (array $c): array {
            return cust_row($c) + ['created_at' => $c['created_at']];
        }, $recentCustomers),
        'recent_bills' => $recentBills,
        'recent_payments' => $recentPayments,
        'expiring' => array_map('cust_row', all($baseActive . "AND c.expiry_date > ? AND c.expiry_date <= ? ORDER BY c.expiry_date LIMIT 30", array_merge($scopeParams, [$now, $soon]))),
        'expired' => array_map('cust_row', all($baseActive . "AND c.expiry_date <= ? ORDER BY c.expiry_date DESC LIMIT 30", array_merge($scopeParams, [$now]))),
        'wa_ready' => wa_configured($s),
    ]);

case 'customers':
    $flt = in('filter', 'all');
    $qq = trim(in('q'));
    $area = in('area');
    $packageId = ctype_digit(in('package_id', '0')) ? (int)in('package_id', '0') : 0;
    $dealerFilterId = ctype_digit(in('dealer_id', '0')) ? (int)in('dealer_id', '0') : 0;
    $ownerFilter = in('owner', 'all');
    $page = max(1, (int)in('page', '1'));
    $perPage = max(1, min(200, (int)in('per_page', '50')));
    $sortKey = in('sort', 'default');
    $dir = strtolower(in('dir', 'asc')) === 'desc' ? 'DESC' : 'ASC';
    $now = now();
    $soon = date('Y-m-d H:i:s', time() + reminder_days() * 86400);
    $filters = [
        'all' => ["1=1", []],
        'active' => ["c.status = 'active' AND (c.expiry_date IS NULL OR c.expiry_date > ?)", [$now]],
        'expiring' => ["c.status = 'active' AND c.expiry_date > ? AND c.expiry_date <= ?", [$now, $soon]],
        'expired' => ["c.status = 'active' AND c.expiry_date <= ?", [$now]],
        'unpaid' => ["EXISTS (SELECT 1 FROM bills b WHERE b.customer_id = c.id AND b.status <> 'paid')", []],
        'inactive' => ["c.status = 'inactive'", []],
    ];
    if (!isset($filters[$flt])) $flt = 'all';
    $scope = customer_ownership_scope();
    $scopeSql = $scope['sql'];
    $scopeParams = $scope['params'];
    $extraSql = '';
    $extraArgs = [];
    if ($area === 'none') $extraSql .= ' AND c.area_id IS NULL';
    elseif (ctype_digit($area)) { $extraSql .= ' AND c.area_id = ?'; $extraArgs[] = (int)$area; }
    if ($packageId > 0) { $extraSql .= ' AND c.package_id = ?'; $extraArgs[] = $packageId; }
    $isSuper = !is_dealer_session() && (($_SESSION['user_role'] ?? '') === 'super_admin');
    if ($isSuper) {
        if ($ownerFilter === 'direct') $extraSql .= ' AND c.dealer_id IS NULL';
        elseif ($ownerFilter === 'dealer') $extraSql .= ' AND c.dealer_id IS NOT NULL';
        if ($dealerFilterId > 0) { $extraSql .= ' AND c.dealer_id = ?'; $extraArgs[] = $dealerFilterId; }
    }
    $counts = [];
    foreach ($filters as $fk => [$w, $a]) {
        $counts[$fk] = (int)val("SELECT COUNT(*) FROM customers c WHERE $w$extraSql$scopeSql", array_merge($a, $extraArgs, $scopeParams));
    }
    [$where, $args] = $filters[$flt];
    $args = array_merge($args, $extraArgs, $scopeParams);
    $baseWhere = "WHERE $where$extraSql$scopeSql";
    $searchSql = '';
    if ($qq !== '') {
        $phoneSearch = preg_replace('/\D/', '', $qq);
        $phoneSearchSql = $phoneSearch !== ''
            ? " OR REPLACE(REPLACE(c.phone, '-', ''), ' ', '') LIKE ? OR REPLACE(REPLACE(c.phone2, '-', ''), ' ', '') LIKE ? OR REPLACE(REPLACE(c.phone3, '-', ''), ' ', '') LIKE ?"
            : '';
        $searchSql .= " AND (c.name LIKE ? OR c.user_id LIKE ? OR c.phone LIKE ? OR c.phone2 LIKE ? OR c.phone3 LIKE ? OR c.cnic LIKE ? OR c.address LIKE ? OR ar.name LIKE ? OR p.name LIKE ? OR d.name LIKE ? OR CAST(c.id AS CHAR) LIKE ?$phoneSearchSql) ";
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $qq) . '%';
        array_push($args, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like);
        if ($phoneSearch !== '') {
            $phoneLike = '%' . $phoneSearch . '%';
            array_push($args, $phoneLike, $phoneLike, $phoneLike);
        }
    }
    $sortMap = [
        'default' => $flt === 'unpaid' ? "due DESC, c.name ASC" : (in_array($flt, ['expiring', 'expired', 'active'], true) ? "c.expiry_date ASC, c.name ASC" : "c.name ASC"),
        'name' => "c.name $dir, c.id ASC",
        'expiry' => "c.expiry_date $dir, c.name ASC",
        'due' => "due $dir, c.name ASC",
        'id' => "c.id $dir",
        'status' => "c.status $dir, c.name ASC",
    ];
    $orderBy = $sortMap[$sortKey] ?? $sortMap['default'];
    $countSql = "SELECT COUNT(*) FROM customers c LEFT JOIN packages p ON p.id = c.package_id LEFT JOIN areas ar ON ar.id = c.area_id LEFT JOIN dealers d ON d.id = c.dealer_id $baseWhere $searchSql";
    $total = (int)val($countSql, $args);
    $offset = ($page - 1) * $perPage;
    $sql = "SELECT c.*, p.name AS package_name, ar.name AS area_name, d.name AS dealer_name,
            CASE WHEN c.dealer_id IS NULL THEN p.price ELSE dpr.selling_price END AS package_price,
            COALESCE((SELECT SUM(amount - paid_amount) FROM bills b WHERE b.customer_id = c.id), 0) AS due
            FROM customers c
            LEFT JOIN packages p ON p.id = c.package_id
            LEFT JOIN dealer_package_rates dpr ON dpr.dealer_id = c.dealer_id AND dpr.package_id = c.package_id
            LEFT JOIN areas ar ON ar.id = c.area_id
            LEFT JOIN dealers d ON d.id = c.dealer_id
            $baseWhere $searchSql
            ORDER BY $orderBy LIMIT $perPage OFFSET $offset";
    out(['filter' => $flt, 'counts' => $counts, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'items' => array_map('cust_row', all($sql, $args))]);

case 'customer':
    $id = (int)in('id');
    $c = cust_or_404($id);
    $due = customer_due($id);
    $ledger = customer_ledger($id);
    $cards = one("SELECT COUNT(*) AS n, MIN(bill_month) AS first FROM bills WHERE customer_id = ? AND package_name <> 'Purana baqaya'", [$id]);
    $remAt = $c['expiry_date'] ? date('Y-m-d H:i:s', strtotime($c['expiry_date']) - reminder_days() * 86400) : null;
    $rem = [];
    if ($c['expiry_date'] && $c['status'] === 'active') {
        foreach ([['reminder', 'Reminder', $remAt], ['expired', 'Expiry message', $c['expiry_date']]] as [$k, $lbl, $at]) {
            $ms = msg_state($id, $k, $c['expiry_date'], (bool)$c['reminders_off']);
            if ($k === 'reminder' && $ms === 'pending' && strtotime($c['expiry_date']) <= time()) continue;
            $rem[] = ['kind' => $k, 'label' => $lbl, 'at' => fdt($at), 'state' => $ms];
        }
    }
    $st = customer_state($c);
    [$preview] = build_message($c, $s, $st === 'expired' ? 'expired' : 'reminder');
    $lastPay = (int)val("SELECT id FROM payments WHERE customer_id = ? ORDER BY paid_at DESC, id DESC LIMIT 1", [$id]);
    out([
        'customer' => [
            'id' => $id, 'name' => $c['name'], 'phone' => $c['phone'], 'phone2' => $c['phone2'] ?? '', 'phone3' => $c['phone3'] ?? '', 'cnic' => $c['cnic'] ?? '', 'address' => $c['address'] ?? '',
            'package_id' => $c['package_id'] ? (int)$c['package_id'] : null, 'package' => $c['package_name'] ?? '',
            'package_price' => $apiDealerId !== null
                ? ($c['dealer_selling_price'] === null ? null : (float)$c['dealer_selling_price'])
                : (float)($c['package_price'] ?? 0),
            'dealer_rate' => $c['dealer_rate'] !== null ? (float)$c['dealer_rate'] : null,
            'selling_price' => $c['dealer_selling_price'] !== null ? (float)$c['dealer_selling_price'] : null,
            'start_date' => $c['start_date'] ?? '', 'expiry' => $c['expiry_date'] ? fdt($c['expiry_date']) : '', 'expiry_raw' => $c['expiry_date'] ?: '',
            'left' => $c['expiry_date'] ? human_left($c['expiry_date']) : '', 'status' => $c['status'], 'state' => $st, 'state_label' => STATE_LABEL[$st],
            'reminders_off' => (bool)$c['reminders_off'], 'notes' => $c['notes'] ?? '',
        ],
        'due' => round($due, 2), 'paid_total' => array_sum(array_column($ledger, 'credit')),
        'next_month' => (float)($c['package_price'] ?? 0), 'total' => max(0, $due + (float)($c['package_price'] ?? 0)),
        'cards' => ['count' => (int)$cards['n'], 'first' => $cards['first'] ? month_label($cards['first']) : ''],
        'reminders' => $rem, 'preview' => $preview, 'last_payment_id' => $lastPay,
        'ledger' => array_map(fn($r) => ['type' => $r['type'], 'id' => (int)$r['id'], 'ref' => $r['ref'], 'date' => fdt($r['date']), 'desc' => $r['desc'],
                                          'debit' => $r['debit'], 'credit' => $r['credit'], 'balance' => round($r['balance'], 2), 'status' => $r['status']],
                              array_slice(array_reverse($ledger), 0, 60)),
        'wa_ready' => wa_configured($s),
    ]);

case 'packages':
    if ($dealerId = current_dealer_id()) {
        out(['items' => array_map(fn($p) => ['id' => (int)$p['id'], 'name' => $p['name'],
                                            'price' => $p['selling_price'] === null ? null : (float)$p['selling_price'],
                                            'selling_price' => $p['selling_price'] === null ? null : (float)$p['selling_price'],
                                            'wholesale_rate' => (float)$p['custom_rate'], 'description' => $p['description'],
                                            'active' => (bool)$p['active']],
                                  all("SELECT p.*, dpr.custom_rate, dpr.selling_price FROM packages p JOIN dealer_package_rates dpr ON dpr.package_id = p.id
                                       WHERE dpr.dealer_id = ? ORDER BY p.active DESC, p.price", [$dealerId]))]);
    }
    out(['items' => array_map(fn($p) => ['id' => (int)$p['id'], 'name' => $p['name'], 'price' => (float)$p['price'], 'active' => (bool)$p['active']],
                              all("SELECT * FROM packages ORDER BY active DESC, price"))]);

case 'customer_save':
    need_post();
    $id = (int)in('id', '0');
    $isNew = $id === 0;
    $existingCustomer = $isNew ? null : cust_or_404($id);
    $d = ['name' => in('name'), 'phone' => in('phone'), 'cnic' => in('cnic'), 'address' => in('address'), 'notes' => in('notes')];
    $d['package_id'] = ctype_digit(in('package_id')) && (int)in('package_id') > 0 ? (int)in('package_id') : null;
    $d['status'] = in('status', 'active') === 'inactive' ? 'inactive' : 'active';
    $d['start_date'] = valid_date(in('start_date')) ? in('start_date') : null;
    $d['expiry_date'] = parse_dt(in('expiry'));
    $d['reminders_off'] = in_bool('reminders_off') ? 1 : 0;
    $ownerSql = $apiDealerId === null ? ' AND dealer_id IS NULL' : ' AND dealer_id = ?';
    $ownerArgs = $apiDealerId === null ? [] : [$apiDealerId];
    if ($d['name'] === '') fail('Customer ka naam zaroori hai.');
    $phoneDigits = normalize_pakistan_mobile($d['phone']);
    if ($phoneDigits === '') fail('Phone number 11-digit Pakistani mobile hona chahiye (maslan 0311-1332222).');
    $d['phone'] = $phoneDigits;
    if (!$d['expiry_date']) fail('Expiry date aur time zaroori hai.');
    $extra = [];   // phone2 / phone3 sirf tab badlo jab app bheje
    foreach (['phone2', 'phone3'] as $k) if (array_key_exists($k, $IN)) {
        $v = in($k);
        $numberDigits = $v === '' ? '' : normalize_pakistan_mobile($v);
        if ($v !== '' && $numberDigits === '') fail("$k 11-digit Pakistani mobile hona chahiye.");
        $extra[$k] = $v !== '' ? $numberDigits : null;
    }
    if ($d['cnic'] !== '') {
        $cd = normalize_pakistan_cnic($d['cnic']);
        if ($cd === '') fail('CNIC 13 digits ka hona chahiye.');
        $d['cnic'] = substr($cd, 0, 5) . '-' . substr($cd, 5, 7) . '-' . substr($cd, 12);
        $dup = one("SELECT id FROM customers WHERE REPLACE(REPLACE(cnic, '-', ''), ' ', '') = ? AND id <> ?", [$cd, $id]);
        if ($dup) fail('Ye CNIC pehle se istemal ho raha hai.');
    }
    $customerDealerId = $apiDealerId ?? (int)($existingCustomer['dealer_id'] ?? 0);
    if ($customerDealerId && (!$d['package_id'] || !dealer_has_package($customerDealerId, $d['package_id']))) {
        fail('Is dealer ke liye assigned package select karein.');
    }
    if ($apiDealerId !== null && $d['package_id']) {
        $dealerPackage = one(
            "SELECT selling_price FROM dealer_package_rates WHERE dealer_id = ? AND package_id = ?",
            [$apiDealerId, $d['package_id']]
        );
        if (!$dealerPackage || $dealerPackage['selling_price'] === null) {
            fail('My Packages mein is package ki selling price set karein.');
        }
    }
    $vals = [$d['name'], $d['phone'], $d['cnic'] ?: null, $d['address'], $d['package_id'], $d['start_date'], $d['expiry_date'], $d['status'], $d['reminders_off'], $d['notes']];
    $msgs = [];
    if ($isNew) {
        if ($apiDealerId !== null) {
            q("INSERT INTO customers (name, phone, cnic, address, package_id, dealer_id, start_date, expiry_date, status, reminders_off, notes)
               VALUES (?,?,?,?,?,?,?,?,?,?,?)", [$d['name'], $d['phone'], $d['cnic'] ?: null, $d['address'], $d['package_id'], $apiDealerId, $d['start_date'], $d['expiry_date'], $d['status'], $d['reminders_off'], $d['notes']]);
        } else {
            q("INSERT INTO customers (name, phone, cnic, address, package_id, start_date, expiry_date, status, reminders_off, notes) VALUES (?,?,?,?,?,?,?,?,?,?)", $vals);
        }
        $id = (int)db()->lastInsertId();
        foreach ($extra as $k => $v) q("UPDATE customers SET $k = ? WHERE id = ?{$ownerSql}", array_merge([$v, $id], $ownerArgs));
        $msgs[] = 'Customer add ho gaya.';
        if (in_bool('make_bill') && $apiDealerId === null) {
            $cust = get_customer($id);
            $amt = is_numeric(in('bill_amount')) ? (float)in('bill_amount') : (float)($cust['package_price'] ?? 0);
            $method = in_array(in('method'), PAYMENT_METHODS, true) ? in('method') : 'Cash';
            $from = ($d['start_date'] ?: today()) . ' ' . date('H:i:s', strtotime($d['expiry_date']));
            $bid = create_bill($cust, $amt, $from, $d['expiry_date']);
            $recv = max(0, (float)in('received', '0'));
            $pid = $recv > 0 ? add_payment($id, $recv, $method) : 0;
            $msgs[] = 'Bill ' . bill_no($bid) . ' · ' . money_s($amt) . ($recv > 0 ? ' · mila ' . money($recv) : '');
            if (in_bool('notify')) { $r = $pid ? notify_payment($pid) : notify_bill($bid); if ($r && !$r[0]) $msgs[] = 'WhatsApp msg nahi gaya: ' . $r[1]; }
        }
    } else {
        $updateArgs = array_merge($vals, [$id], $ownerArgs);
        q("UPDATE customers SET name=?, phone=?, cnic=?, address=?, package_id=?, start_date=?, expiry_date=?, status=?, reminders_off=?, notes=? WHERE id=?{$ownerSql}", $updateArgs);
        foreach ($extra as $k => $v) q("UPDATE customers SET $k = ? WHERE id = ?{$ownerSql}", array_merge([$v, $id], $ownerArgs));
        $msgs[] = 'Customer update ho gaya.';
    }
    $kind = instant_kind($d['expiry_date'], $d['status']);
    if ($kind && !$d['reminders_off'] && in_bool('hold_now')) {
        hold_message(get_customer($id), $kind);
        $msgs[] = ($kind === 'reminder' ? 'Reminder' : 'Expiry message') . ' roka gaya.';
    }
    out(['id' => $id, 'msg' => implode(' ', $msgs)]);

case 'payment':
    need_post();
    $id = (int)in('id');
    $c = cust_or_404($id);
    $amount = (float)in('amount', '0');
    if ($amount <= 0) fail('Amount sahi likhein.');
    $method = in_array(in('method'), PAYMENT_METHODS, true) ? in('method') : 'Cash';
    $pid = add_payment($id, $amount, $method, parse_dt(in('paid_at')) ?: now(), in('notes'));
    $msgs = ['Payment ' . receipt_no($pid) . ' save ho gayi · ' . fmt_due(customer_due($id))];
    if (in_bool('notify')) { $r = notify_payment($pid); if ($r && !$r[0]) $msgs[] = 'Text msg nahi gaya: ' . $r[1]; }
    if (in_bool('send_slip') && wa_configured($s, $c)) { [$ok, $info] = send_slip($id, $pid); $msgs[] = $ok ? 'Slip WhatsApp par chali gayi.' : 'Slip nahi gayi: ' . $info; }
    out(['payment_id' => $pid, 'due' => round(customer_due($id), 2), 'msg' => implode(' · ', $msgs)]);

case 'renew_info':
    $id = (int)in('id');
    $c = cust_or_404($id);
    $sug = next_expiry($c['expiry_date']);
    out(['suggest' => substr($sug, 0, 16), 'suggest_label' => fdt($sug), 'bill_month' => date('Y-m', strtotime(add_month($sug, -1))),
         'prev_due' => round(customer_due($id), 2), 'package_id' => $c['package_id'] ? (int)$c['package_id'] : null,
         'package_price' => (float)($c['package_price'] ?? 0), 'current_expiry' => $c['expiry_date'] ? fdt($c['expiry_date']) : '']);

case 'renew':
    need_post();
    $id = (int)in('id');
    $c = cust_or_404($id);
    $newExp = parse_dt(in('new_expiry'));
    if (!$newExp) fail('Nayi expiry date/time sahi likhein.');
    $amount = (float)in('amount', '0');
    if ($amount < 0) fail('Amount sahi likhein.');
    $pkg = one("SELECT * FROM packages WHERE id = ?", [(int)in('package_id')]);
    $nextPackageId = (int)($pkg['id'] ?? $c['package_id'] ?? 0);
    if (!empty($c['dealer_id']) && (!$nextPackageId || !dealer_has_package((int)$c['dealer_id'], $nextPackageId))) {
        fail('Selected package is not assigned to this customer dealer.');
    }
    $recv = max(0, (float)in('received', '0'));
    $month = preg_match('/^\d{4}-\d{2}$/', in('bill_month')) ? in('bill_month') : null;
    // Double tap se do dafa renew na ho: isi expiry tak ka bill pehle se ho to ruk jao
    $pdo = db();
    $pdo->beginTransaction();
    try {
        one("SELECT id FROM customers WHERE id = ? FOR UPDATE", [$id]);
        if ($same = one("SELECT id FROM bills WHERE customer_id = ? AND period_to = ?", [$id, $newExp])) {
            $pdo->rollBack();
            fail('Already renewed up to ' . fdt($newExp) . ' (' . bill_no($same['id']) . ') — nothing was added twice.', 409);
        }
        q("UPDATE customers SET expiry_date = ?, package_id = ?, status = 'active' WHERE id = ?", [$newExp, $nextPackageId, $id]);
        $c2 = get_customer($id);
        $method = in_array(in('method'), PAYMENT_METHODS, true) ? in('method') : 'Cash';
        $bid = create_bill($c2, $amount, add_month($newExp, -1), $newExp, in('notes'), $month);
        $pid = $recv > 0 ? add_payment($id, $recv, $method) : 0;
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $msgs = ['Renew ho gaya! Nayi expiry ' . fdt($newExp) . ' · Bill ' . bill_no($bid) . ($recv > 0 ? ' · mila ' . money_s($recv) : '') . ' · ' . fmt_due(customer_due($id))];
    if (in_bool('notify')) { $r = $pid ? notify_payment($pid) : notify_bill($bid); if ($r && !$r[0]) $msgs[] = 'WhatsApp msg nahi gaya: ' . $r[1]; }
    if ($pid && in_bool('send_slip') && wa_configured($s, $c)) { [$ok, $info] = send_slip($id, $pid); $msgs[] = $ok ? 'Slip chali gayi.' : 'Slip nahi gayi: ' . $info; }
    out(['bill_id' => $bid, 'payment_id' => $pid, 'msg' => implode(' · ', $msgs)]);

case 'slip':
    $cid = (int)in('c');
    $pid = (int)in('p');
    if ($pid && !$cid) $cid = (int)val("SELECT customer_id FROM payments WHERE id = ?", [$pid]);
    $c = cust_or_404($cid);
    $d = slip_data($cid, $pid);
    out(['customer' => ['id' => $cid, 'name' => $c['name'], 'phone' => $c['phone'], 'wa' => normalize_phone($c['phone'])],
         'title' => $d['title'], 'no' => $d['no'],
         'image' => "slip_img.php?c=$cid&p=$pid&t=" . slip_token($cid, $pid),
         'text' => trim(slip_text($d), "`\n"), 'lines' => slip_lines($d), 'wa_ready' => wa_configured($s, $c)]);

case 'send_slip':
    need_post();
    $cid = (int)in('c'); $pid = (int)in('p');
    $c = cust_or_404($cid);
    if (!wa_configured($s, $c)) fail('WhatsApp is not connected for this customer account.');
    [$ok, $info, $mode, $note] = send_slip($cid, $pid);
    $ok ? out(['msg' => $mode === 'image' ? 'Slip (image) WhatsApp par chali gayi.' : 'Slip text mein chali gayi.' . ($note ? ' ' . $note : '')]) : fail('Slip nahi gayi: ' . $info, 502);

case 'remind':
    need_post();
    $c = get_customer((int)in('id'), true);
    if (!wa_configured($s, $c)) fail('WhatsApp is not connected for this customer account.');
    $kind = customer_state($c) === 'expired' ? 'expired' : 'reminder';
    [$text, $params] = build_message($c, $s, $kind);
    [$ok, $info] = send_and_log($s, $c, $kind, $text, $params, 'manual');
    $ok ? out(['msg' => 'WhatsApp ne message request accept kar li; recipient ko delivery confirm nahi hui.']) : fail('Message nahi gaya: ' . $info, 502);

case 'hold':
    need_post();
    $c = get_customer((int)in('id'), true);
    $kind = in('kind') === 'expired' ? 'expired' : 'reminder';
    if (in('do') === 'unhold') { unhold_message($c, $kind); out(['msg' => 'Dobara chalu — waqt par khud jayega.']); }
    hold_message($c, $kind);
    out(['msg' => ($kind === 'reminder' ? 'Reminder' : 'Expiry message') . ' roka gaya.']);

case 'reminders_off':
    need_post();
    $c = cust_or_404((int)in('id'));
    q("UPDATE customers SET reminders_off = ? WHERE id = ?", [in_bool('off') ? 1 : 0, $c['id']]);
    out(['msg' => in_bool('off') ? 'Is customer ke auto reminders band.' : 'Auto reminders chalu.']);

case 'toggle_status':
    need_post();
    $c = cust_or_404((int)in('id'));
    q("UPDATE customers SET status = ? WHERE id = ?", [$c['status'] === 'active' ? 'inactive' : 'active', $c['id']]);
    out(['msg' => $c['status'] === 'active' ? 'Connection band kar diya.' : 'Customer active ho gaya.']);

case 'report':
    if ($apiDealerId === null) require_roles(['admin', 'super_admin'], (string)($T['role'] ?? ''));
    $scope = customer_ownership_scope();
    $scopeSql = $scope['sql'];
    $scopeParams = $scope['params'];
    $requestedMonth = in('month');
    $m = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $requestedMonth) ? $requestedMonth : date('Y-m');
    $mStart = "$m-01 00:00:00";
    $mEnd = date('Y-m-d 00:00:00', strtotime("$m-01 +1 month"));
    $A = one("SELECT COUNT(*) n, COALESCE(SUM(amount),0) billed, COALESCE(SUM(paid_amount),0) recovered,
                     SUM(b.status='paid') paid_n, SUM(b.status='partial') partial_n, SUM(b.status='unpaid') unpaid_n
              FROM bills b JOIN customers c ON c.id = b.customer_id
              WHERE b.bill_month = ?{$scopeSql}", array_merge([$m], $scopeParams));
    $coll = (float)val("SELECT COALESCE(SUM(p.amount),0) FROM payments p JOIN customers c ON c.id = p.customer_id
                        WHERE p.paid_at >= ? AND p.paid_at < ?{$scopeSql}", array_merge([$mStart, $mEnd], $scopeParams));
    $split = one("SELECT COALESCE(SUM(CASE WHEN b.bill_month = ? THEN a.amount END),0) this_m, COALESCE(SUM(CASE WHEN b.bill_month < ? THEN a.amount END),0) old_m,
                         COALESCE(SUM(CASE WHEN b.bill_month > ? THEN a.amount END),0) future_m
                  FROM payment_allocations a JOIN payments p ON p.id = a.payment_id
                  JOIN bills b ON b.id = a.bill_id
                  JOIN customers c ON c.id = b.customer_id AND c.id = p.customer_id
                  WHERE p.paid_at >= ? AND p.paid_at < ?{$scopeSql}",
                 array_merge([$m, $m, $m, $mStart, $mEnd], $scopeParams));
    $byMethod = all("SELECT p.method, SUM(p.amount) amt FROM payments p JOIN customers c ON c.id = p.customer_id
                     WHERE p.paid_at >= ? AND p.paid_at < ?{$scopeSql} GROUP BY p.method ORDER BY amt DESC",
                    array_merge([$mStart, $mEnd], $scopeParams));
    $cust = all("SELECT c.id, c.name, COALESCE(SUM(b.amount),0) billed, COALESCE(SUM(b.paid_amount),0) recovered
                 FROM bills b JOIN customers c ON c.id = b.customer_id
                 WHERE b.bill_month = ?{$scopeSql}
                 GROUP BY c.id, c.name ORDER BY (COALESCE(SUM(b.amount),0) - COALESCE(SUM(b.paid_amount),0)) DESC, c.name",
                array_merge([$m], $scopeParams));
    $trend = [];
    for ($i = 6; $i >= 0; $i--) {
        $tm = date('Y-m', strtotime("$m-01 -$i months"));
        $trend[] = ['m' => date('M', strtotime("$tm-01")), 'coll' => (float)val("SELECT COALESCE(SUM(p.amount),0)
                    FROM payments p JOIN customers c ON c.id = p.customer_id
                    WHERE p.paid_at >= ? AND p.paid_at < ?{$scopeSql}",
                    array_merge(["$tm-01 00:00:00", date('Y-m-d 00:00:00', strtotime("$tm-01 +1 month"))], $scopeParams))];
    }
    out(['month' => $m, 'label' => month_label($m), 'trend' => $trend,
         'billed' => (float)$A['billed'], 'recovered' => (float)$A['recovered'], 'pending' => (float)$A['billed'] - (float)$A['recovered'],
         'bills' => (int)$A['n'], 'paid_n' => (int)$A['paid_n'], 'partial_n' => (int)$A['partial_n'], 'unpaid_n' => (int)$A['unpaid_n'],
         'collection' => $coll, 'coll_this' => (float)$split['this_m'], 'coll_old' => (float)$split['old_m'],
         'coll_advance' => $coll - (float)$split['this_m'] - (float)$split['old_m'],
         'outstanding' => (float)val("SELECT COALESCE(SUM(b.amount - b.paid_amount),0)
                                      FROM bills b JOIN customers c ON c.id = b.customer_id WHERE 1=1{$scopeSql}", $scopeParams),
         'by_method' => array_map(fn($r) => ['method' => $r['method'], 'amount' => (float)$r['amt']], $byMethod),
         'customers' => array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'billed' => (float)$r['billed'], 'recovered' => (float)$r['recovered'],
                                            'pending' => (float)$r['billed'] - (float)$r['recovered']], $cust)]);

/* ---------------------------------------------------------------- reminders (auto) */
case 'tick':   // app khuli ho to har minute: waqt aane par reminders bhejo
    $r = auto_run_if_due();
    out(['ran' => $r !== null, 'sent' => $r['sent'] ?? 0]);

case 'messages':
    $due = due_customers($s);
    $up = upcoming_messages($s, 30);
    $log = all("SELECT * FROM messages ORDER BY id DESC LIMIT 150");
    out([
        'auto' => $s['auto_reminders'] === '1' && wa_configured($s), 'wa_ready' => wa_configured($s),
        'last_run' => $s['last_auto_run'] ? fdt($s['last_auto_run']) : '', 'reminder_days' => reminder_days(),
        'due' => array_map(fn($x) => ['id' => (int)$x[0]['id'], 'name' => $x[0]['name'], 'kind' => $x[1], 'expiry' => fdt($x[0]['expiry_date'])], $due),
        'upcoming' => array_map(fn($x) => ['id' => (int)$x[2]['id'], 'name' => $x[2]['name'], 'kind' => $x[1], 'at' => fdt($x[0]), 'left' => human_left($x[0]), 'state' => $x[3] ?? 'pending'], $up),
        'log' => array_map(fn($m) => ['id' => (int)$m['id'], 'customer_id' => $m['customer_id'] ? (int)$m['customer_id'] : null, 'name' => $m['customer_name'],
            'kind' => $m['kind'], 'status' => $m['status'], 'at' => fdt($m['created_at']),
            'body' => mb_strimwidth(str_replace("\n", ' ', (string)$m['body']), 0, 140, '…'),
            'error' => $m['status'] === 'failed' ? mb_strimwidth((string)$m['response'], 0, 160, '…') : ''], $log),
    ]);

case 'run_reminders':
    need_post();
    $r = run_reminders($s);
    if ($r['note']) fail($r['note'], 400);
    out(['msg' => "Reminders: {$r['sent']} gaye, {$r['failed']} fail."]);

/* ---------------------------------------------------------------- packages */
case 'package_save':
    need_post();
    $name = in('name');
    if ($name === '') fail('Package ka naam likhein.');
    $price = max(0, (float)in('price', '0'));
    if ((int)in('id')) {
        q("UPDATE packages SET name=?, price=?, description=?, active=? WHERE id=?", [$name, $price, in('description'), in_bool('active') ? 1 : 0, (int)in('id')]);
        out(['msg' => 'Package update ho gaya.']);
    }
    q("INSERT INTO packages (name, price, description) VALUES (?,?,?)", [$name, $price, in('description')]);
    out(['msg' => 'Package add ho gaya.', 'id' => (int)db()->lastInsertId()]);

case 'package_delete':
    need_post();
    $pid = (int)in('id');
    $inUse = (int)val("SELECT COUNT(*) FROM customers WHERE package_id = ?", [$pid])
           + (int)val("SELECT COUNT(*) FROM dealer_package_rates WHERE package_id = ?", [$pid]);
    if ($inUse) {
        q("UPDATE packages SET active = 0 WHERE id = ?", [$pid]);
        out(['msg' => 'Is package par customers ya dealer rates hain — delete ki bajaye band (inactive) kar diya.']);
    }
    q("DELETE FROM packages WHERE id = ?", [$pid]);
    out(['msg' => 'Package delete ho gaya.']);

case 'packages_full':
    out(['items' => array_map(fn($p) => ['id' => (int)$p['id'], 'name' => $p['name'], 'price' => (float)$p['price'], 'description' => (string)$p['description'],
        'active' => (bool)$p['active'], 'users' => (int)$p['users']],
        all("SELECT p.*, (SELECT COUNT(*) FROM customers c WHERE c.package_id = p.id AND c.status = 'active') AS users FROM packages p ORDER BY p.active DESC, p.price"))]);

/* ---------------------------------------------------------------- settings */
case 'settings':
    $role = (string)($T['role'] ?? '');
    $isSuperAdmin = $role === 'super_admin';
    $keys = ['company_name', 'company_phone', 'company_address', 'currency', 'auto_reminders', 'reminder_days', 'send_payment_msg', 'send_bill_msg',
             'wa_provider', 'bs_api_key', 'bs_sender', 'bs_footer', 'bs_endpoint', 'msg_reminder', 'msg_expired', 'msg_bill', 'msg_payment',
             'slip_width', 'slip_footer', 'slip_style', 'expiry_time', 'public_url'];
    if (is_post()) {
        if (!$isSuperAdmin && array_intersect(array_keys($IN), SUPER_ADMIN_SETTING_KEYS)) require_super_admin($role);
        foreach ($keys as $k) {
            if (!array_key_exists($k, $IN)) continue;
            if (!$isSuperAdmin && in_array($k, SUPER_ADMIN_SETTING_KEYS, true)) continue;
            $v = is_bool($IN[$k]) ? ($IN[$k] ? '1' : '0') : str_replace("\r\n", "\n", trim((string)$IN[$k]));
            if ($k === 'wa_provider' && !in_array($v, ['billsystem', 'meta', 'ultramsg', 'greenapi', 'twilio', 'baileys', 'none'], true)) {
                fail('Supported WhatsApp provider select karein.');
            }
            if (in_array($k, ['auto_reminders', 'send_payment_msg', 'send_bill_msg'], true)) $v = in_array($v, ['1', 'true', 'on'], true) ? '1' : '0';
            if ($k === 'reminder_days') $v = (string)max(1, min(30, (int)$v));
            if ($k === 'slip_width') $v = $v === '58' ? '58' : '80';
            set_setting($k, $v);
        }
        $s = settings(true);
        out(['msg' => 'Settings save ho gayin.']);
    }
    $o = [];
    foreach ($keys as $k) {
        if (!$isSuperAdmin && in_array($k, SUPER_ADMIN_SETTING_KEYS, true)) continue;
        $o[$k] = (string)($s[$k] ?? '');
    }
    out(['settings' => $o, 'wa_ready' => wa_configured($s)]);

case 'test_message':
    require_super_admin((string)($T['role'] ?? ''));
    need_post();
    $phone = in('phone');
    $text = "Test message from {$s['company_name']} billing system. WhatsApp API theek kaam kar rahi hai!";
    [$ok, $info] = wa_send($s, $phone, $text, 'test');
    q("INSERT INTO messages (customer_name, phone, kind, body, status, response) VALUES (?,?,?,?,?,?)", ['(test)', $phone, 'test', $text, $ok ? 'sent' : 'failed', $info]);
    $ok ? out(['msg' => 'Test message chala gaya!']) : fail('Test fail: ' . $info, 502);

/* ---------------------------------------------------------------- users */
case 'users':
    require_super_admin((string)($T['role'] ?? ''));
    out(['me' => (int)$T['user_id'],
         'items' => array_map(fn($u) => ['id' => (int)$u['id'], 'username' => $u['username'], 'name' => (string)$u['full_name']], all("SELECT id, username, full_name FROM users ORDER BY id")),
         'logins' => array_map(fn($l) => ['username' => $l['username'], 'ok' => (bool)$l['success'], 'ip' => $l['ip'], 'at' => fdt($l['created_at']),
             'device' => mb_strimwidth((string)$l['user_agent'], 0, 60, '…')], all("SELECT * FROM login_attempts ORDER BY id DESC LIMIT 40"))]);

case 'user_add':
case 'admin_create':
    api_create_client_admin($T);
    break;

case 'user_delete':
    require_super_admin((string)($T['role'] ?? ''));
    need_post();
    if ((int)in('id') === (int)$T['user_id']) fail('Aap apna account delete nahi kar sakte.');
    q("DELETE FROM users WHERE id = ?", [(int)in('id')]);
    out(['msg' => 'User delete ho gaya.']);

case 'password':
    need_post();
    $u = one("SELECT * FROM users WHERE id = ?", [(int)$T['user_id']]);
    $new = (string)($IN['new'] ?? '');
    if (!password_verify((string)($IN['old'] ?? ''), $u['password_hash'])) fail('Purana password ghalat hai.');
    if (strlen($new) < 6) fail('Naya password kam az kam 6 characters ka ho.');
    q("UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?", [password_hash($new, PASSWORD_DEFAULT), $u['id']]);
    out(['msg' => 'Password badal gaya.']);

/* ---------------------------------------------------------------- card history */
case 'history':
    $id = (int)in('id');
    $c = cust_or_404($id);
    $bills = all("SELECT * FROM bills WHERE customer_id = ? ORDER BY COALESCE(period_from, created_at), id", [$id]);
    $cards = array_values(array_filter($bills, fn($b) => $b['package_name'] !== 'Purana baqaya'));
    $existing = array_values(array_unique(array_column($bills, 'bill_month')));
    $firstEx = $existing ? min($existing) : date('Y-m');
    $defFirst = $c['start_date'] && substr($c['start_date'], 0, 7) < $firstEx ? substr($c['start_date'], 0, 7) : date('Y-m', strtotime("$firstEx-01 -6 month"));
    $billed = array_sum(array_column($bills, 'amount'));
    $defCount = max(1, (int)((strtotime("$firstEx-01") - strtotime("$defFirst-01")) / 86400 / 30.4 + .5));
    if (!$existing) $defCount++;
    out(['default_count' => $defCount, 'customer' => ['id' => $id, 'name' => $c['name'], 'package_price' => (float)($c['package_price'] ?? 0)],
         'count' => count($cards), 'first' => $cards ? month_label($cards[0]['bill_month']) : '',
         'billed' => $billed, 'paid' => (float)val("SELECT COALESCE(SUM(amount),0) FROM payments WHERE customer_id = ?", [$id]), 'due' => round(customer_due($id), 2),
         'existing' => $existing, 'default_first' => $defFirst, 'now' => date('Y-m'),
         'bills' => array_map(fn($b) => ['id' => (int)$b['id'], 'month' => month_label($b['bill_month']), 'package' => $b['package_name'], 'amount' => (float)$b['amount'],
             'paid' => (float)$b['paid_amount'], 'status' => $b['status']], $bills)]);

case 'history_save':
    need_post();
    $id = (int)in('id');
    $c = cust_or_404($id);
    $method = in_array(in('method'), PAYMENT_METHODS, true) ? in('method') : 'Cash';
    $opening = max(0, (float)in('opening', '0'));
    $have = array_flip(array_column(all("SELECT DISTINCT bill_month FROM bills WHERE customer_id = ?", [$id]), 'bill_month'));
    $rows = []; $skipped = [];
    foreach ((array)($IN['rows'] ?? []) as $r) {
        $m = trim((string)($r['month'] ?? ''));
        $amt = (float)($r['amount'] ?? 0); $pd = max(0, (float)($r['paid'] ?? 0));
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m) || $m > date('Y-m') || $amt < 0) continue;
        if (isset($have[$m]) || isset($rows[$m])) { $skipped[] = month_label($m); continue; }
        $rows[$m] = [$amt, $pd];
    }
    if (!$rows && $opening <= 0) fail('Kuch save nahi hua.' . ($skipped ? ' Pehle se mojood: ' . implode(', ', $skipped) . '.' : ''));
    ksort($rows);
    $day = $c['expiry_date'] ? (int)date('j', strtotime($c['expiry_date'])) : 1;
    $time = $c['expiry_date'] ? date('H:i:s', strtotime($c['expiry_date'])) : '12:00:00';
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $by = $_SESSION['full_name'];
        $billSum = 0; $paidSum = 0;
        if ($opening > 0) {
            $om = date('Y-m', strtotime(($rows ? array_key_first($rows) : date('Y-m')) . "-01 -1 month"));
            $from = "$om-01 00:00:00";
            q("INSERT INTO bills (customer_id, package_name, amount, bill_month, period_from, period_to, status, notes, created_by, created_at) VALUES (?,?,?,?,?,?,'unpaid',?,?,?)",
              [$id, 'Purana baqaya', $opening, $om, $from, $from, 'Pehle ka baqaya (purani history)', $by, $from]);
            $billSum += $opening;
        }
        foreach ($rows as $m => [$amt, $pd]) {
            $from = $m . '-' . str_pad((string)min($day, (int)date('t', strtotime("$m-01"))), 2, '0', STR_PAD_LEFT) . " $time";
            q("INSERT INTO bills (customer_id, package_name, amount, bill_month, period_from, period_to, status, notes, created_by, created_at) VALUES (?,?,?,?,?,?,'unpaid',?,?,?)",
              [$id, $c['package_name'] ?: 'Card', $amt, $m, $from, add_month($from), 'Purani history', $by, $from]);
            $billSum += $amt;
            if ($pd > 0) {
                q("INSERT INTO payments (customer_id, amount, method, paid_at, notes, received_by, created_at) VALUES (?,?,?,?,?,?,?)",
                  [$id, $pd, $method, $from, 'Purani history · ' . month_label($m), $by, $from]);
                $paidSum += $pd;
            }
        }
        recompute_customer($id);
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    out(['msg' => count($rows) . ' card add hue · bill ' . money_s($billSum) . ' · mila ' . money_s($paidSum) . ' · ab ' . fmt_due(customer_due($id))
                 . ($skipped ? ' · chhor diye: ' . implode(', ', $skipped) : '')]);

case 'panel_sync_meta':
    require_panel_sync_access((string)($T['role'] ?? ''));
    if ($apiDealerId !== null) fail('Administrator API access required', 403);
    $tablesReady = panel_sync_tables_ready();
    $hierarchyReady = panel_sync_hierarchy_ready();
    $connections = [];
    if ($tablesReady) {
        $scopeCol = $hierarchyReady ? 'c.connection_scope' : "'dealer' AS connection_scope";
        $connections = all(
            "SELECT c.id, {$scopeCol}, c.dealer_id, c.isp_network, c.panel_type,
                    c.connection_label, c.login_url, c.is_active, c.last_sync_at, c.last_sync_status,
                    d.name AS dealer_name
             FROM external_panel_connections c
             LEFT JOIN dealers d ON d.id = c.dealer_id
             WHERE c.is_active = 1
             ORDER BY c.id DESC"
        );
    }
    $dealers = all("SELECT id, code, name, status FROM dealers ORDER BY name ASC");
    $packages = all("SELECT id, name, price, active FROM packages WHERE active = 1 ORDER BY price ASC, name ASC");
    out([
        'tables_ready'       => $tablesReady,
        'hierarchy_ready'    => $hierarchyReady,
        'connections'        => $connections,
        'dealers'            => $dealers,
        'packages'           => $packages,
        'allowlisted_fields' => ['external_user_id', 'name', 'phone', 'package_name', 'expiry_date', 'status', 'address'],
    ]);

case 'panel_sync_import_customers':
    require_panel_sync_access((string)($T['role'] ?? ''));
    if ($apiDealerId !== null) fail('Administrator API access required', 403);
    need_post();
    $connId = (int)in('connection_id', 0);
    $ownershipMode = in('ownership_mode');
    $dealerId = (int)in('dealer_id', 0);
    $pageCount = max(1, min(500, (int)in('page_count', 1)));
    $sourceUrl = in('source_url');
    $rows = $IN['customers'] ?? [];
    if (!is_array($rows) || empty($rows)) {
        fail('Customer records array is required.', 400);
    }
    if (count($rows) > 5000) {
        fail('Too many rows in a single import request (max 5000). Import in smaller batches.', 413);
    }
    $res = panel_sync_import_browser_batch($connId, $rows, [
        'ownership_mode'   => $ownershipMode,
        'dealer_id'        => $dealerId > 0 ? $dealerId : null,
        'page_count'       => $pageCount,
        'source_url'       => $sourceUrl,
        'detected_headers' => is_array($IN['detected_headers'] ?? null) ? $IN['detected_headers'] : [],
    ]);
    if (empty($res['ok'])) {
        fail((string)($res['error'] ?? 'Import failed.'), (int)($res['code'] ?? 400));
    }
    out($res);
}
fail('Ghalat action', 404);
