<?php
require __DIR__ . '/lib.php';
require_login();
check_csrf();
require_roles(['admin', 'super_admin'], (string)($_SESSION['user_role'] ?? ''));

$scope = customer_ownership_scope();
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$returnUrl = 'monthly_billing.php' . ($_GET ? '?' . http_build_query($_GET) : '');
if ($isPost) once_check($returnUrl);

$requestedMonth = get('month', date('Y-m'));
$monthValid = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $requestedMonth) === 1
    && (int)substr($requestedMonth, 0, 4) >= 1970
    && $requestedMonth <= date('Y-m');
$month = $monthValid ? $requestedMonth : date('Y-m');
if (!$monthValid) {
    flash('Choose a valid billing month that is not in the future.', 'error');
    if ($isPost) redirect('monthly_billing.php');
}

$search = mb_substr(trim(get('q')), 0, 100);
$area = get('area');
if ($area !== 'none' && $area !== '' && !preg_match('/^\d{1,10}$/D', $area)) $area = '';
$status = get('status', 'all');
if (!in_array($status, ['all', 'ready', 'already_billed', 'excluded'], true)) $status = 'all';
$page = q_int('page', 1, 1, 100000);
$perPage = 25;

$candidateSql = "SELECT candidate_data.*,
        CASE
          WHEN candidate_data.existing_bill_count > 0 THEN 'already_billed'
          WHEN candidate_data.customer_status <> 'active' THEN 'inactive'
          WHEN candidate_data.package_id IS NULL OR candidate_data.package_name IS NULL THEN 'missing_package'
          WHEN candidate_data.monthly_amount IS NULL OR candidate_data.monthly_amount < 0 THEN 'missing_price'
          ELSE 'ready'
        END AS billing_status
    FROM (
      SELECT c.id, c.dealer_id, d.name AS dealer_name, c.name, c.user_id, c.phone, c.status AS customer_status,
          c.area_id, ar.name AS area_name, c.package_id, p.name AS package_name,
          CASE WHEN c.dealer_id IS NULL THEN p.price ELSE dpr.selling_price END AS monthly_amount,
          COALESCE(existing_bills.bill_count, 0) AS existing_bill_count
      FROM customers c
      LEFT JOIN packages p ON p.id = c.package_id
      LEFT JOIN areas ar ON ar.id = c.area_id
      LEFT JOIN dealers d ON d.id = c.dealer_id
      LEFT JOIN dealer_package_rates dpr ON dpr.dealer_id = c.dealer_id AND dpr.package_id = c.package_id
      LEFT JOIN (
        SELECT customer_id, COUNT(*) AS bill_count
        FROM bills
        WHERE bill_month = ? AND COALESCE(package_name, '') <> ?
        GROUP BY customer_id
      ) existing_bills ON existing_bills.customer_id = c.id
      WHERE 1=1{$scope['sql']}
    ) candidate_data";
$candidateArgs = array_merge([$month, OPENING_NAME], $scope['params']);

$areaSql = '';
$areaArgs = [];
if ($area === 'none') $areaSql = ' AND candidates.area_id IS NULL';
elseif ($area !== '') {
    $areaSql = ' AND candidates.area_id = ?';
    $areaArgs[] = (int)$area;
}

$searchSql = '';
$searchArgs = [];
if ($search !== '') {
    $phoneSearch = preg_replace('/\D/', '', $search);
    $phoneSearchSql = $phoneSearch !== '' ? " OR REPLACE(REPLACE(candidates.phone, '-', ''), ' ', '') LIKE ? ESCAPE '\\\\'" : '';
    $searchSql = " AND (candidates.name LIKE ? ESCAPE '\\\\'
        OR candidates.user_id LIKE ? ESCAPE '\\\\'
        OR candidates.phone LIKE ? ESCAPE '\\\\'
        OR candidates.area_name LIKE ? ESCAPE '\\\\'
        OR candidates.package_name LIKE ? ESCAPE '\\\\'
        OR CAST(candidates.id AS CHAR) LIKE ? ESCAPE '\\\\'$phoneSearchSql)";
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
    $searchArgs = [$like, $like, $like, $like, $like, $like];
    if ($phoneSearch !== '') $searchArgs[] = '%' . $phoneSearch . '%';
}
$summaryWhere = $areaSql . $searchSql;
$summaryArgs = array_merge($candidateArgs, $areaArgs, $searchArgs);

$summary = one(
    "SELECT COUNT(*) AS total,
        COALESCE(SUM(billing_status = 'ready'), 0) AS ready_count,
        COALESCE(SUM(billing_status = 'already_billed'), 0) AS billed_count,
        COALESCE(SUM(billing_status IN ('inactive','missing_package','missing_price')), 0) AS excluded_count,
        COALESCE(SUM(CASE WHEN billing_status = 'ready' THEN monthly_amount ELSE 0 END), 0) AS ready_total
     FROM ($candidateSql) candidates
     WHERE 1=1$summaryWhere",
    $summaryArgs
);

$areaRows = all(
    "SELECT DISTINCT ar.id, ar.name
     FROM customers c
     JOIN areas ar ON ar.id = c.area_id
     WHERE 1=1{$scope['sql']}
     ORDER BY ar.name",
    $scope['params']
);

$statusSql = '';
if ($status === 'ready') $statusSql = " AND candidates.billing_status = 'ready'";
elseif ($status === 'already_billed') $statusSql = " AND candidates.billing_status = 'already_billed'";
elseif ($status === 'excluded') $statusSql = " AND candidates.billing_status IN ('inactive','missing_package','missing_price')";

$listWhere = $summaryWhere . $statusSql;
$listArgs = array_merge($summaryArgs);
$total = (int)val("SELECT COUNT(*) FROM ($candidateSql) candidates WHERE 1=1$listWhere", $listArgs);
$pager = page_window($total, $page, $perPage);
$rows = all(
    "SELECT * FROM ($candidateSql) candidates
     WHERE 1=1$listWhere
     ORDER BY CASE billing_status
        WHEN 'ready' THEN 0
        WHEN 'already_billed' THEN 1
        WHEN 'inactive' THEN 2
        WHEN 'missing_package' THEN 3
        ELSE 4
     END, name ASC, id ASC
     LIMIT {$pager['per_page']} OFFSET {$pager['offset']}",
    $listArgs
);

if ($isPost) {
    $action = $_POST['action'] ?? '';
    if (!is_string($action) || trim($action) !== 'generate') {
        flash('Invalid monthly billing action.', 'error');
        redirect($returnUrl);
    }
    if (!in_array($status, ['all', 'ready'], true)) {
        flash('Select All or Ready to bill before generating bills.', 'error');
        redirect($returnUrl);
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $lockAreaSql = '';
        if ($area === 'none') $lockAreaSql = ' AND c.area_id IS NULL';
        elseif ($area !== '') $lockAreaSql = ' AND c.area_id = ?';
        $lockSearchSql = '';
        if ($search !== '') {
            $lockPhoneSearchSql = $phoneSearch !== '' ? " OR REPLACE(REPLACE(c.phone, '-', ''), ' ', '') LIKE ? ESCAPE '\\\\'" : '';
            $lockSearchSql = " AND (c.name LIKE ? ESCAPE '\\\\'
                OR c.user_id LIKE ? ESCAPE '\\\\'
                OR c.phone LIKE ? ESCAPE '\\\\'
                OR ar.name LIKE ? ESCAPE '\\\\'
                OR p.name LIKE ? ESCAPE '\\\\'
                OR CAST(c.id AS CHAR) LIKE ? ESCAPE '\\\\'$lockPhoneSearchSql)";
        }
        $lockArgs = array_merge($scope['params'], $areaArgs, $searchArgs);
        all(
            "SELECT c.id
             FROM customers c
             LEFT JOIN packages p ON p.id = c.package_id
             LEFT JOIN areas ar ON ar.id = c.area_id
             LEFT JOIN dealer_package_rates dpr ON dpr.dealer_id = c.dealer_id AND dpr.package_id = c.package_id
             WHERE 1=1{$scope['sql']}{$lockAreaSql}{$lockSearchSql}
               AND c.status = 'active' AND c.package_id IS NOT NULL AND p.id IS NOT NULL
               AND (c.dealer_id IS NULL OR dpr.selling_price IS NOT NULL)
               AND (CASE WHEN c.dealer_id IS NULL THEN p.price ELSE dpr.selling_price END) >= 0
             ORDER BY c.id
             FOR UPDATE",
            $lockArgs
        );

        $billRows = all(
            "SELECT candidates.*
             FROM ($candidateSql) candidates
             WHERE 1=1$summaryWhere AND candidates.billing_status = 'ready'
             ORDER BY candidates.id",
            $summaryArgs
        );
        if (!$billRows) {
            $pdo->rollBack();
            flash('No bills were generated. No eligible customers remain for this month and filter.', 'error');
            redirect($returnUrl);
        }

        $from = $month . '-01 00:00:00';
        $to = date('Y-m-t', strtotime($from)) . ' 23:59:59';
        $billTotal = 0.0;
        foreach ($billRows as $customer) {
            $amount = (float)$customer['monthly_amount'];
            create_bill($customer, $amount, $from, $to, 'Monthly billing', $month);
            $billTotal += $amount;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    flash(number_format(count($billRows)) . ' bill(s) created for ' . month_label($month) . ' · total ' . cur() . ' ' . money($billTotal) . '. No payment was received and expiry was unchanged.');
    redirect($returnUrl);
}

$filters = [
    'all' => ['All', (int)$summary['total']],
    'ready' => ['Ready to bill', (int)$summary['ready_count']],
    'already_billed' => ['Already billed', (int)$summary['billed_count']],
    'excluded' => ['Not eligible', (int)$summary['excluded_count']],
];
$qs = function (array $changes): string {
    $params = array_merge($_GET, $changes);
    unset($params['page']);
    foreach ($params as $key => $value) {
        if ($value === '' || $value === null || ($value === 'all' && $key === 'status')) unset($params[$key]);
    }
    return 'monthly_billing.php' . ($params ? '?' . http_build_query($params) : '');
};
$canGenerate = in_array($status, ['all', 'ready'], true) && (int)$summary['ready_count'] > 0;
$statusLabels = [
    'ready' => ['Ready to bill', 'active'],
    'already_billed' => ['Already billed', 'paid'],
    'inactive' => ['Inactive', 'inactive'],
    'missing_package' => ['No package', 'pending'],
    'missing_price' => ['Invalid/missing price', 'pending'],
];

page_header('Monthly Billing', 'monthly_billing');
?>
<style>
@media (max-width: 640px) {
  .monthly-billing-toolbar {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    align-items: center;
    gap: 8px;
    padding: 10px 12px;
  }
  .monthly-billing-toolbar > * { box-sizing: border-box; min-width: 0; margin: 0; }
  .monthly-billing-toolbar .search { grid-column: 1 / -1; width: 100%; min-width: 0; max-width: none; }
  .monthly-billing-toolbar .search input,
  .monthly-billing-toolbar > input[type="month"],
  .monthly-billing-toolbar > select {
    box-sizing: border-box;
    width: 100%;
    min-width: 0;
    max-width: none !important;
    height: 37px;
    min-height: 36px;
    padding: 7px 9px;
    font-size: 12px;
  }
  .monthly-billing-toolbar .search input { padding-left: 36px; }
  .monthly-billing-toolbar > .btn { width: 100%; min-height: 36px; height: 36px; padding: 7px 10px; justify-content: center; font-size: 12px; }
  .monthly-billing-card > .chips {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 7px;
    overflow: visible;
    padding: 0 12px 11px;
  }
  .monthly-billing-card > .chips a { display: flex; align-items: center; justify-content: space-between; gap: 6px; min-width: 0; padding: 7px 9px; font-size: 11px; white-space: normal; }
  .monthly-billing-card .billing-table table { display: block; width: 100%; min-width: 0; }
  .monthly-billing-card .billing-table thead { display: none; }
  .monthly-billing-card .billing-table tbody { display: grid; gap: 9px; padding: 10px 12px; }
  .monthly-billing-card .billing-table tbody tr:not(.monthly-empty-row) {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    overflow: hidden;
    border: 1px solid var(--line);
    border-radius: 12px;
    background: #fff;
  }
  .monthly-billing-card .billing-table tbody td {
    display: flex;
    flex-direction: column;
    gap: 5px;
    min-width: 0;
    padding: 9px 10px;
    border-bottom: 1px solid var(--line-2);
    background: #fff !important;
    overflow-wrap: anywhere;
    text-align: left !important;
  }
  .monthly-billing-card .billing-table tbody td::before {
    content: attr(data-label);
    color: var(--muted);
    font-size: 9px;
    font-weight: 700;
    letter-spacing: .04em;
    text-transform: uppercase;
  }
  .monthly-billing-card .billing-table tbody td:first-child { grid-column: 1 / -1; }
  .monthly-billing-card .billing-table .customer-cell { min-width: 0; width: 100%; overflow-wrap: anywhere; }
  .monthly-billing-card .billing-table .customer-cell small { overflow-wrap: anywhere; white-space: normal; }
  .monthly-billing-card .billing-table tr.monthly-empty-row { display: block; border: 0; background: transparent; }
  .monthly-billing-card .billing-table tr.monthly-empty-row td { display: block; border: 0; background: transparent !important; text-align: center !important; }
  .monthly-billing-card .billing-table tr.monthly-empty-row td::before { display: none; }
  .monthly-billing-card > .form-actions { padding: 0 12px 12px !important; }
  .monthly-billing-card > .form-actions form, .monthly-billing-card > .form-actions .btn { width: 100%; justify-content: center; }
}
@media (max-width: 360px) {
  .monthly-billing-toolbar > input[type="month"],
  .monthly-billing-toolbar > select[name="area"] { grid-column: 1 / -1; }
}
</style>
<div class="page-head">
  <div><h1>Monthly Billing</h1><p class="sub">Preview monthly charges and avoid duplicate bills. This does not renew expiry or collect payment.</p></div>
</div>

<div class="stats">
  <div class="stat brand"><div class="label">Ready to bill</div><div class="value"><?= number_format((int)$summary['ready_count']) ?></div></div>
  <div class="stat green"><div class="label">Bill total</div><div class="value"><?= cur() ?> <?= money((float)$summary['ready_total']) ?></div></div>
  <div class="stat amber"><div class="label">Already billed</div><div class="value"><?= number_format((int)$summary['billed_count']) ?></div></div>
  <div class="stat red"><div class="label">Not eligible</div><div class="value"><?= number_format((int)$summary['excluded_count']) ?></div></div>
</div>

<div class="card monthly-billing-card">
  <form class="toolbar monthly-billing-toolbar" method="get">
    <div class="search"><?= icon('search') ?><input type="search" name="q" value="<?= e($search) ?>" placeholder="Customer, phone, package..."></div>
    <input type="month" name="month" value="<?= e($month) ?>" max="<?= e(date('Y-m')) ?>" aria-label="Billing month">
    <select name="area" aria-label="Area">
      <option value="">All areas</option>
      <?php foreach ($areaRows as $areaRow): ?>
        <option value="<?= (int)$areaRow['id'] ?>" <?= $area === (string)$areaRow['id'] ? 'selected' : '' ?>><?= e($areaRow['name']) ?></option>
      <?php endforeach; ?>
      <option value="none" <?= $area === 'none' ? 'selected' : '' ?>>No area</option>
    </select>
    <input type="hidden" name="status" value="<?= e($status) ?>">
    <button class="btn">Preview</button>
    <a class="btn" href="monthly_billing.php">Clear</a>
  </form>
  <div class="chips">
    <?php foreach ($filters as $key => [$label, $count]): ?>
      <a class="<?= $status === $key ? 'on' : '' ?>" href="<?= e($qs(['status' => $key])) ?>"><?= e($label) ?><span class="n"><?= number_format($count) ?></span></a>
    <?php endforeach; ?>
  </div>
  <div class="table-wrap billing-table">
    <table>
      <thead><tr><th>Customer</th><th>Area</th><th>Package</th><th class="num">Monthly amount</th><th>Status</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $customer): $state = $statusLabels[$customer['billing_status']]; ?>
      <tr>
        <td data-label="Customer"><?php if ($customer['dealer_id'] === null): ?><a class="customer-cell" href="customer.php?id=<?= (int)$customer['id'] ?>"><?php else: ?><span class="customer-cell"><?php endif; ?>
          <span class="avatar"><?= initials($customer['name']) ?></span>
          <span><b><?= e($customer['name']) ?></b><small><?= e(format_pakistan_mobile((string)$customer['phone'])) ?><?= $customer['user_id'] ? ' · ' . e($customer['user_id']) : '' ?><?= $customer['dealer_name'] ? ' · ' . e($customer['dealer_name']) : '' ?></small></span>
        <?php if ($customer['dealer_id'] === null): ?></a><?php else: ?></span><?php endif; ?></td>
        <td data-label="Area"><?= e($customer['area_name'] ?: 'No area') ?></td>
        <td data-label="Package"><?= e($customer['package_name'] ?: 'No package') ?></td>
        <td class="num" data-label="Monthly amount"><?= $customer['monthly_amount'] !== null ? cur() . ' ' . money((float)$customer['monthly_amount']) : '—' ?></td>
        <td data-label="Status"><span class="badge <?= e($state[1]) ?>"><?= e($state[0]) ?></span></td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$rows): ?><tr class="monthly-empty-row"><td colspan="5" class="empty">No customers match these filters.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
  <?php if ($total > 0): ?>
  <div class="report-pager-row">
    <p class="report-pager-summary">Showing <strong><?= number_format($pager['offset'] + 1) ?>–<?= number_format(min($total, $pager['offset'] + $pager['per_page'])) ?></strong> of <strong><?= number_format($total) ?></strong> customers</p>
    <div class="report-pager-links"><?= render_pagination($pager) ?></div>
  </div>
  <?php endif; ?>
  <?php if ($canGenerate): ?>
  <div class="form-actions" style="padding:0 18px 18px">
    <form method="post" action="<?= e($returnUrl) ?>"
          data-confirm="Generate monthly bills?"
          data-text="This will create bills for all <?= number_format((int)$summary['ready_count']) ?> eligible customer(s) matching these filters, including other pages. Total: <?= e(cur() . ' ' . money((float)$summary['ready_total'])) ?>. No payment will be received and expiry will not change; existing payment allocations follow normal billing rules."
          data-yes="Generate bills">
      <?= csrf_field() ?><?= once_field() ?>
      <input type="hidden" name="action" value="generate">
      <button class="btn primary"><?= icon('check') ?> Generate <?= number_format((int)$summary['ready_count']) ?> bill(s)</button>
    </form>
  </div>
  <?php elseif (!in_array($status, ['all', 'ready'], true) && (int)$summary['ready_count'] > 0): ?>
  <p class="small muted" style="padding:0 18px 18px;margin:0">Choose All or Ready to bill to generate the eligible bills for these filters.</p>
  <?php endif; ?>
</div>
<?php page_footer(); ?>
