<?php
require __DIR__ . '/lib.php';
require_login();
check_csrf();

$q = trim(get('q'));
$tab = get('tab', 'all');
$status = get('status', 'all');
$billDate = q_date('date');
$method = get('method');
$packageId = q_int('package_id', 0, 0, 2000000000);
$dealerId = q_int('dealer_id', 0, 0, 2000000000);
$customerId = q_int('customer_id', 0, 0, 2000000000);
$sort = sort_pick('sort', [
    'date_desc' => 'COALESCE(b.paid_at, b.created_at) DESC, b.id DESC',
    'date_asc' => 'COALESCE(b.paid_at, b.created_at) ASC, b.id ASC',
    'amount_desc' => 'b.amount DESC, b.id DESC',
    'amount_asc' => 'b.amount ASC, b.id ASC',
    'due_desc' => '(b.amount - b.paid_amount) DESC, b.id DESC',
    'name_asc' => 'c.name ASC, b.id DESC',
], 'date_desc');
$page = q_int('page', 1, 1, 100000);
$perPage = q_int('per_page', 25, 10, 100);

$scope = customer_ownership_scope();
$isSuper = !is_dealer_session() && (($_SESSION['user_role'] ?? '') === 'super_admin');

$tabs = [
    'all' => 'All',
    'unpaid' => 'Unpaid',
    'partial' => 'Partial',
    'paid' => 'Paid',
];
if (!isset($tabs[$tab])) $tab = 'all';
if (!in_array($status, ['all', 'unpaid', 'partial', 'paid'], true)) $status = 'all';
if ($tab !== 'all') {
    if ($status === 'all') $status = $tab;
    elseif ($status !== $tab) $tab = 'all';
} elseif ($status !== 'all') {
    $tab = $status;
}

$where = "1=1" . $scope['sql'];
$args = $scope['params'];
if (in_array($status, ['paid', 'partial', 'unpaid'], true)) { $where .= ' AND b.status = ?'; $args[] = $status; }
if ($billDate !== '') { $where .= ' AND DATE(COALESCE(b.paid_at, b.created_at)) = ?'; $args[] = $billDate; }
if ($method !== '' && in_array($method, PAYMENT_METHODS, true)) { $where .= ' AND b.method = ?'; $args[] = $method; }
if ($packageId > 0) { $where .= ' AND c.package_id = ?'; $args[] = $packageId; }
if ($customerId > 0) { $where .= ' AND c.id = ?'; $args[] = $customerId; }
if ($isSuper && $dealerId > 0) { $where .= ' AND c.dealer_id = ?'; $args[] = $dealerId; } else { $dealerId = 0; }

if ($q !== '') {
    $phoneSearch = preg_replace('/\D/', '', $q);
    $phoneSearchSql = $phoneSearch !== '' ? " OR REPLACE(REPLACE(c.phone, '-', ''), ' ', '') LIKE ? ESCAPE '\\\\'" : '';
    $where .= " AND (c.name LIKE ? ESCAPE '\\\\' OR c.user_id LIKE ? ESCAPE '\\\\' OR c.phone LIKE ? ESCAPE '\\\\' OR b.package_name LIKE ? ESCAPE '\\\\' OR b.method LIKE ? ESCAPE '\\\\' OR CAST(b.id AS CHAR) LIKE ? ESCAPE '\\\\'$phoneSearchSql)";
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    array_push($args, $like, $like, $like, $like, $like, $like);
    if ($phoneSearch !== '') $args[] = '%' . $phoneSearch . '%';
}

$baseFrom = "FROM bills b
    JOIN customers c ON c.id = b.customer_id
    LEFT JOIN packages p ON p.id = c.package_id
    LEFT JOIN areas ar ON ar.id = c.area_id
    LEFT JOIN dealers d ON d.id = c.dealer_id
    WHERE $where";

$totals = one("SELECT COUNT(*) AS cnt, COALESCE(SUM(b.amount),0) AS amount, COALESCE(SUM(b.paid_amount),0) AS paid, COALESCE(SUM(b.amount - b.paid_amount),0) AS due $baseFrom", $args);
$total = (int)($totals['cnt'] ?? 0);
$pager = page_window($total, $page, $perPage);

$rows = all("SELECT b.*, c.name AS customer, c.user_id, c.phone, c.expiry_date, c.status AS cstatus, ar.name AS area_name, d.name AS dealer_name
    $baseFrom
    ORDER BY $sort
    LIMIT {$pager['per_page']} OFFSET {$pager['offset']}", $args);

$packages = all("SELECT id, name, active FROM packages ORDER BY active DESC, name");
$dealers = $isSuper ? all("SELECT id, name FROM dealers ORDER BY name") : [];

$exportParams = $_GET;
$exportParams['type'] = 'bills';
unset($exportParams['page'], $exportParams['month'], $exportParams['from'], $exportParams['to']);
$exportUrl = 'export.php?' . http_build_query($exportParams);
$qs = function(array $o) {
    $params = array_merge($_GET, $o);
    unset($params['month'], $params['from'], $params['to']);
    if (($params['page'] ?? 1) == 1) unset($params['page']);
    foreach ($params as $k => $v) { if ($v === '' || $v === null) unset($params[$k]); }
    return 'bills.php' . ($params ? '?' . http_build_query($params) : '');
};

page_header('Bills & Payments', 'bills');
?>
<style>
@media (max-width: 640px) {
  .bills-toolbar {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    align-items: center;
    gap: 8px;
    padding: 10px 12px;
  }
  .bills-toolbar > * { box-sizing: border-box; min-width: 0; margin: 0; }
  .bills-toolbar .search { grid-column: 1 / -1; width: 100%; min-width: 0; max-width: none; }
  .bills-toolbar .search input,
  .bills-toolbar > select,
  .bills-toolbar > input:not([type="hidden"]) {
    box-sizing: border-box;
    width: 100%;
    min-width: 0;
    max-width: none !important;
    height: 37px;
    min-height: 36px;
    padding: 7px 9px;
    font-size: 12px;
  }
  .bills-toolbar .search input { padding-left: 36px; }
  .bills-toolbar > input[type="date"],
  .bills-toolbar > select[name="package_id"],
  .bills-toolbar > select[name="dealer_id"],
  .bills-toolbar > select[name="sort"] { grid-column: 1 / -1; }
  .bills-toolbar > .btn { width: 100%; min-height: 36px; height: 36px; padding: 7px 10px; justify-content: center; font-size: 12px; }
}
@media (max-width: 360px) {
  .bills-toolbar { gap: 6px; padding-right: 10px; padding-left: 10px; }
  .bills-toolbar > input[type="date"] { padding-right: 5px; padding-left: 7px; font-size: 11px; }
}
</style>
<div class="page-head">
  <div><h1>Bills &amp; Payments</h1><p class="sub"><?= number_format($total) ?> matching bill<?= $total === 1 ? '' : 's' ?></p></div>
  <div class="actions">
    <a class="btn" href="<?= e($exportUrl) ?>"><?= icon('download') ?> Excel</a>
  </div>
</div>

<section class="stats" aria-label="Bill totals">
  <div class="stat brand dash-stat">
    <span class="dash-stat-icon"><?= icon('bill') ?></span>
    <span class="label">Amount</span>
    <span class="value"><?= money_s($totals['amount'] ?? 0) ?></span>
  </div>
  <div class="stat green dash-stat">
    <span class="dash-stat-icon"><?= icon('cash') ?></span>
    <span class="label">Received</span>
    <span class="value"><?= money_s($totals['paid'] ?? 0) ?></span>
  </div>
  <div class="stat <?= ((float)($totals['due'] ?? 0)) > 0.5 ? 'red' : 'green' ?> dash-stat">
    <span class="dash-stat-icon"><?= icon('bill') ?></span>
    <span class="label">Due</span>
    <span class="value"><?= money_s($totals['due'] ?? 0) ?></span>
  </div>
</section>

<div class="card">
  <form class="toolbar bills-toolbar" method="get">
    <div class="search"><?= icon('search') ?><input type="search" name="q" value="<?= e($q) ?>" placeholder="Customer, user ID, phone, bill, package, method..."></div>
    <select name="status" style="max-width:140px"><option value="all" <?= $status === 'all' ? 'selected' : '' ?>>All statuses</option><option value="unpaid" <?= $status === 'unpaid' ? 'selected' : '' ?>>Unpaid</option><option value="partial" <?= $status === 'partial' ? 'selected' : '' ?>>Partial</option><option value="paid" <?= $status === 'paid' ? 'selected' : '' ?>>Paid</option></select>
    <select name="method" style="max-width:140px"><option value="">All methods</option><?php foreach (PAYMENT_METHODS as $m): ?><option <?= $method === $m ? 'selected' : '' ?>><?= e($m) ?></option><?php endforeach; ?></select>
    <input type="date" name="date" value="<?= e($billDate) ?>" style="max-width:150px" aria-label="Bill date">
    <select name="package_id" style="max-width:160px"><option value="0">All packages</option><?php foreach ($packages as $p): ?><option value="<?= (int)$p['id'] ?>" <?= $packageId === (int)$p['id'] ? 'selected' : '' ?>><?= e($p['name']) ?><?= empty($p['active']) ? ' (inactive)' : '' ?></option><?php endforeach; ?></select>
    <?php if ($isSuper): ?><select name="dealer_id" style="max-width:160px"><option value="0">All dealers</option><?php foreach ($dealers as $d): ?><option value="<?= (int)$d['id'] ?>" <?= $dealerId === (int)$d['id'] ? 'selected' : '' ?>><?= e($d['name']) ?></option><?php endforeach; ?></select><?php endif; ?>
    <select name="sort" style="max-width:150px"><option value="date_desc" <?= $sort==='COALESCE(b.paid_at, b.created_at) DESC, b.id DESC'?'selected':'' ?>>Newest</option><option value="date_asc" <?= $sort==='COALESCE(b.paid_at, b.created_at) ASC, b.id ASC'?'selected':'' ?>>Oldest</option><option value="amount_desc" <?= $sort==='b.amount DESC, b.id DESC'?'selected':'' ?>>Amount high-low</option><option value="amount_asc" <?= $sort==='b.amount ASC, b.id ASC'?'selected':'' ?>>Amount low-high</option><option value="due_desc" <?= $sort==='(b.amount - b.paid_amount) DESC, b.id DESC'?'selected':'' ?>>Due high-low</option><option value="name_asc" <?= $sort==='c.name ASC, b.id DESC'?'selected':'' ?>>Customer A-Z</option></select>
    <input type="hidden" name="tab" value="<?= e($tab) ?>">
    <button class="btn">Apply</button>
    <a class="btn" href="bills.php">Clear</a>
  </form>
  <div class="chips">
    <?php foreach ($tabs as $k => $label): ?>
      <a class="<?= $tab === $k ? 'on' : '' ?>" href="<?= e($qs(['tab'=>$k,'status'=>'all','page'=>null])) ?>"><?= $label ?></a>
    <?php endforeach; ?>
  </div>
  <div class="table-wrap">
    <table>
      <thead><tr><th>Bill</th><th>Customer</th><th>Period</th><th class="num">Amount</th><th class="num">Received</th><th class="num">Due</th><th>Status</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $b):
        $due = (float)$b['amount'] - (float)$b['paid_amount'];
        $cstate = $b['cstatus'] === 'inactive' ? 'inactive' : (!$b['expiry_date'] ? 'new' : (strtotime($b['expiry_date']) <= time() ? 'expired' : (strtotime($b['expiry_date']) <= time() + reminder_days() * 86400 ? 'expiring' : 'active')));
      ?>
      <tr>
        <td><a href="bill.php?id=<?= $b['id'] ?>"><b><?= bill_no($b['id']) ?></b></a><div class="muted" style="font-size:12px"><?= fdt($b['created_at']) ?></div></td>
        <td><a href="customer.php?id=<?= $b['customer_id'] ?>"><b><?= e($b['customer']) ?></b></a><div class="muted" style="font-size:12px"><?= e(format_pakistan_mobile((string)$b['phone'])) ?><?= !empty($b['dealer_name']) ? ' ? ' . e($b['dealer_name']) : '' ?></div></td>
        <td><?= e($b['package_name']) ?><div class="muted" style="font-size:12px"><?= e(month_label($b['bill_month'])) ?></div></td>
        <td class="num"><?= money_s($b['amount']) ?></td>
        <td class="num"><?= money_s($b['paid_amount']) ?></td>
        <td class="num"><b class="<?= $due > 0.5 ? 'bad-t' : 'ok-t' ?>"><?= money_s(max(0, $due)) ?></b></td>
        <td><span class="pill <?= $b['status'] ?>"><?= $b['status'] ?></span></td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$rows): ?><tr><td colspan="7" class="empty">No bills found. <a href="bills.php">Clear filters</a></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
  <?php if ($total > 0): ?>
  <div class="report-pager-row">
    <p class="report-pager-summary">Showing <strong><?= number_format($pager['offset'] + 1) ?>–<?= number_format(min($total, $pager['offset'] + $pager['per_page'])) ?></strong> of <strong><?= number_format($total) ?></strong> bills</p>
    <div class="report-pager-links"><?= render_pagination($pager) ?></div>
  </div>
  <?php endif; ?>
</div>
<?php page_footer(); ?>
