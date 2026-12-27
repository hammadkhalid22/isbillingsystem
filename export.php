<?php
require __DIR__ . '/lib.php';
require_login();
check_csrf();

$type = get('type', 'customers');
$scope = customer_ownership_scope();
$scopeSql = $scope['sql'];
$scopeParams = $scope['params'];

function export_like(string $v): string {
    return '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $v) . '%';
}

if ($type === 'payments') {
    $q = trim(get('q'));
    $status = get('status', 'all');
    $method = get('method');
    $month = q_month('month');
    $from = q_date('from');
    $to = q_date('to');
    $customerId = q_int('customer_id', 0, 0, 2000000000);
    $dealerId = q_int('dealer_id', 0, 0, 2000000000);
    $packageId = q_int('package_id', 0, 0, 2000000000);
    $where = "1=1{$scopeSql}";
    $args = $scopeParams;
    if ($q !== '') {
        $phoneSearch = preg_replace('/\D/', '', $q);
        $phoneSearchSql = $phoneSearch !== '' ? " OR REPLACE(REPLACE(c.phone, '-', ''), ' ', '') LIKE ? ESCAPE '\\\\'" : '';
        $where .= " AND (c.name LIKE ? ESCAPE '\\\\' OR c.user_id LIKE ? ESCAPE '\\\\' OR c.phone LIKE ? ESCAPE '\\\\' OR p.method LIKE ? ESCAPE '\\\\' OR p.notes LIKE ? ESCAPE '\\\\' OR CAST(p.id AS CHAR) LIKE ? ESCAPE '\\\\'$phoneSearchSql)";
        $like = export_like($q);
        array_push($args, $like, $like, $like, $like, $like, $like);
        if ($phoneSearch !== '') $args[] = '%' . $phoneSearch . '%';
    }
    if (in_array($status, ['paid', 'partial', 'unpaid'], true)) {
        $where .= " AND EXISTS (SELECT 1 FROM payment_allocations pa JOIN bills b ON b.id = pa.bill_id WHERE pa.payment_id = p.id AND b.status = ?)";
        $args[] = $status;
    }
    if ($method !== '' && in_array($method, PAYMENT_METHODS, true)) { $where .= " AND p.method = ?"; $args[] = $method; }
    if ($month !== '') { $where .= " AND DATE_FORMAT(p.paid_at, '%Y-%m') = ?"; $args[] = $month; }
    if ($from !== '') { $where .= " AND DATE(p.paid_at) >= ?"; $args[] = $from; }
    if ($to !== '') { $where .= " AND DATE(p.paid_at) <= ?"; $args[] = $to; }
    if ($customerId > 0) { $where .= " AND c.id = ?"; $args[] = $customerId; }
    if ($packageId > 0) { $where .= " AND c.package_id = ?"; $args[] = $packageId; }
    if ($dealerId > 0 && !is_dealer_session() && ($_SESSION['user_role'] ?? '') === 'super_admin') {
        $where .= " AND c.dealer_id = ?"; $args[] = $dealerId;
    }
    $rows = all("SELECT p.id, p.paid_at, c.name, c.user_id, c.phone, p.amount, p.method, p.notes
                 FROM payments p JOIN customers c ON c.id = p.customer_id
                 WHERE $where ORDER BY p.paid_at DESC, p.id DESC", $args);
    $cols = ['ID', 'Date', 'Customer', 'User ID', 'Phone', 'Amount', 'Method', 'Notes'];
    $map = fn($r) => [$r['id'], $r['paid_at'], $r['name'], $r['user_id'], $r['phone'], $r['amount'], $r['method'], $r['notes']];

} elseif ($type === 'bills') {
    $q = trim(get('q'));
    $status = get('status', 'all');
    $tab = get('tab', get('filter', 'all'));
    $month = q_month('month');
    $from = q_date('from');
    $to = q_date('to');
    $customerId = q_int('customer_id', 0, 0, 2000000000);
    $dealerId = q_int('dealer_id', 0, 0, 2000000000);
    $packageId = q_int('package_id', 0, 0, 2000000000);
    $method = get('method');
    $where = "1=1{$scopeSql}";
    $args = $scopeParams;
    if ($tab === 'paid') $status = 'paid';
    elseif ($tab === 'unpaid' && $status === 'all') $where .= " AND b.status <> 'paid'";
    if (in_array($status, ['paid', 'partial', 'unpaid'], true)) { $where .= " AND b.status = ?"; $args[] = $status; }
    if ($month !== '') { $where .= " AND b.bill_month = ?"; $args[] = $month; }
    if ($from !== '') { $where .= " AND DATE(COALESCE(b.paid_at, b.created_at)) >= ?"; $args[] = $from; }
    if ($to !== '') { $where .= " AND DATE(COALESCE(b.paid_at, b.created_at)) <= ?"; $args[] = $to; }
    if ($customerId > 0) { $where .= " AND c.id = ?"; $args[] = $customerId; }
    if ($packageId > 0) { $where .= " AND c.package_id = ?"; $args[] = $packageId; }
    if ($method !== '' && in_array($method, PAYMENT_METHODS, true)) { $where .= " AND b.method = ?"; $args[] = $method; }
    if ($dealerId > 0 && !is_dealer_session() && ($_SESSION['user_role'] ?? '') === 'super_admin') {
        $where .= " AND c.dealer_id = ?"; $args[] = $dealerId;
    }
    if ($q !== '') {
        $phoneSearch = preg_replace('/\D/', '', $q);
        $phoneSearchSql = $phoneSearch !== '' ? " OR REPLACE(REPLACE(c.phone, '-', ''), ' ', '') LIKE ? ESCAPE '\\\\'" : '';
        $where .= " AND (c.name LIKE ? ESCAPE '\\\\' OR c.user_id LIKE ? ESCAPE '\\\\' OR c.phone LIKE ? ESCAPE '\\\\' OR b.package_name LIKE ? ESCAPE '\\\\' OR b.method LIKE ? ESCAPE '\\\\' OR CAST(b.id AS CHAR) LIKE ? ESCAPE '\\\\'$phoneSearchSql)";
        $like = export_like($q);
        array_push($args, $like, $like, $like, $like, $like, $like);
        if ($phoneSearch !== '') $args[] = '%' . $phoneSearch . '%';
    }
    $rows = all("SELECT b.id, b.bill_month, c.name, c.user_id, b.package_name, b.amount, b.paid_amount, (b.amount-b.paid_amount) AS due, b.status, b.method, b.paid_at, b.period_from, b.period_to
                 FROM bills b JOIN customers c ON c.id=b.customer_id
                 WHERE $where ORDER BY b.id DESC", $args);
    $cols = ['ID', 'Month', 'Customer', 'User ID', 'Package', 'Amount', 'Paid', 'Due', 'Status', 'Method', 'Paid At', 'From', 'To'];
    $map = fn($r) => [$r['id'], $r['bill_month'], $r['name'], $r['user_id'], $r['package_name'], $r['amount'], $r['paid_amount'], $r['due'], $r['status'], $r['method'], $r['paid_at'], $r['period_from'], $r['period_to']];

} else {
    $type = 'customers';
    $q = trim(get('q'));
    $flt = get('filter', 'all');
    $area = get('area');
    $packageId = q_int('package_id', 0, 0, 2000000000);
    $dealerId = q_int('dealer_id', 0, 0, 2000000000);
    $ownerFilter = get('owner', 'all');
    $isSuperAdmin = !is_dealer_session() && (($_SESSION['user_role'] ?? '') === 'super_admin');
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
    [$where, $args] = $filters[$flt];
    $where .= $scopeSql;
    $args = array_merge($args, $scopeParams);
    if ($area === 'none') $where .= ' AND c.area_id IS NULL';
    elseif (ctype_digit($area)) { $where .= ' AND c.area_id = ?'; $args[] = (int)$area; }
    if ($packageId > 0) { $where .= ' AND c.package_id = ?'; $args[] = $packageId; }
    if ($isSuperAdmin) {
        if ($ownerFilter === 'direct') $where .= ' AND c.dealer_id IS NULL';
        elseif ($ownerFilter === 'dealer') $where .= ' AND c.dealer_id IS NOT NULL';
        if ($dealerId > 0) { $where .= ' AND c.dealer_id = ?'; $args[] = $dealerId; }
    }
    if ($q !== '') {
        $phoneSearch = preg_replace('/\D/', '', $q);
        $phoneSearchSql = $phoneSearch !== ''
            ? " OR REPLACE(REPLACE(c.phone, '-', ''), ' ', '') LIKE ? ESCAPE '\\\\' OR REPLACE(REPLACE(c.phone2, '-', ''), ' ', '') LIKE ? ESCAPE '\\\\' OR REPLACE(REPLACE(c.phone3, '-', ''), ' ', '') LIKE ? ESCAPE '\\\\'"
            : '';
        $where .= " AND (c.name LIKE ? ESCAPE '\\\\' OR c.user_id LIKE ? ESCAPE '\\\\' OR c.phone LIKE ? ESCAPE '\\\\' OR c.phone2 LIKE ? ESCAPE '\\\\' OR c.phone3 LIKE ? ESCAPE '\\\\' OR c.cnic LIKE ? ESCAPE '\\\\' OR c.address LIKE ? ESCAPE '\\\\' OR p.name LIKE ? ESCAPE '\\\\' OR a.name LIKE ? ESCAPE '\\\\' OR CAST(c.id AS CHAR) LIKE ? ESCAPE '\\\\'$phoneSearchSql)";
        $like = export_like($q);
        array_push($args, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like);
        if ($phoneSearch !== '') {
            $phoneLike = '%' . $phoneSearch . '%';
            array_push($args, $phoneLike, $phoneLike, $phoneLike);
        }
    }
    $rows = all("SELECT c.*, p.name AS package_name, a.name AS area_name,
                        CASE WHEN c.dealer_id IS NULL THEN p.price ELSE dpr.selling_price END AS package_price,
                        COALESCE((SELECT SUM(amount-paid_amount) FROM bills b WHERE b.customer_id=c.id),0) AS due
                 FROM customers c LEFT JOIN packages p ON p.id=c.package_id
                 LEFT JOIN dealer_package_rates dpr ON dpr.dealer_id = c.dealer_id AND dpr.package_id = c.package_id
                 LEFT JOIN areas a ON a.id=c.area_id
                 WHERE $where ORDER BY c.name", $args);
    $cols = ['ID', 'User ID', 'Name', 'Phone', 'Phone2', 'Phone3', 'CNIC', 'Address', 'Area', 'Package', 'Price', 'Start', 'Expiry', 'Status', 'Due', 'Notes'];
    $map = fn($c) => [$c['id'], $c['user_id'], $c['name'], $c['phone'], $c['phone2'], $c['phone3'], $c['cnic'], $c['address'], $c['area_name'], $c['package_name'], $c['package_price'], $c['start_date'], $c['expiry_date'], $c['status'], $c['due'], $c['notes']];
}

$fn = $type . '-' . date('Y-m-d') . '.csv';
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $fn . '"');
$out = fopen('php://output', 'w');
fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
fputcsv($out, $cols);
foreach ($rows as $r) fputcsv($out, $map($r));
fclose($out);
exit;
