<?php
require __DIR__ . '/lib.php';
require_login();
require_admin();
check_csrf();

// Handle Dealer Deletion via POST
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'delete_dealer') {
    once_check('dealers.php');
    $delId = (int)post('dealer_id');
    $dealer = one("SELECT * FROM dealers WHERE id = ?", [$delId]);
    if ($dealer) {
        $customerCount = (int)val("SELECT COUNT(*) FROM customers WHERE dealer_id = ?", [$delId]);
        $allocationCount = (int)val("SELECT COUNT(*) FROM dealer_package_allocations WHERE dealer_id = ?", [$delId]);
        $invoiceCount = (int)val("SELECT COUNT(*) FROM dealer_invoices WHERE dealer_id = ?", [$delId]);
        $ledgerCount = (int)val("SELECT COUNT(*) FROM dealer_invoice_ledgers WHERE dealer_id = ?", [$delId]);
        $paymentCount = (int)val("SELECT COUNT(*) FROM dealer_payments WHERE dealer_id = ?", [$delId]);
        if ($customerCount || $allocationCount || $invoiceCount || $ledgerCount || $paymentCount) {
            $reason = ($invoiceCount || $ledgerCount || $paymentCount)
                ? 'This dealer has invoice or payment history and cannot be deleted.'
                : 'This dealer has customer or allocation records. Reassign or remove them before deleting the dealer.';
            flash($reason, 'error');
            redirect('dealers.php');
        }
        // Delete the row first. Keep identity files until the database confirms deletion.
        $deleted = q("DELETE FROM dealers WHERE id = ?", [$delId]);
        if ($deleted->rowCount() !== 1) {
            flash('The dealer was not deleted. Refresh the page and try again.', 'error');
            redirect('dealers.php');
        }
        // Delete uploaded files if exist
        if (!empty($dealer['cnic_front_image']) && file_exists(__DIR__ . '/' . $dealer['cnic_front_image'])) {
            @unlink(__DIR__ . '/' . $dealer['cnic_front_image']);
        }
        if (!empty($dealer['cnic_back_image']) && file_exists(__DIR__ . '/' . $dealer['cnic_back_image'])) {
            @unlink(__DIR__ . '/' . $dealer['cnic_back_image']);
        }
        flash("Dealer '{$dealer['name']}' has been deleted.", 'success');
    } else {
        flash("Dealer not found.", 'error');
    }
    redirect('dealers.php');
}

$q = trim(get('q'));
$dealerTab = get('tab', 'list');
if (!in_array($dealerTab, ['list', 'report'], true)) $dealerTab = 'list';
$statusFilter = get('status', 'all');
if (!in_array($statusFilter, ['all', 'active', 'inactive'], true)) $statusFilter = 'all';
$sort = sort_pick('sort', [
    'newest' => 'd.id DESC',
    'oldest' => 'd.id ASC',
    'name_asc' => 'd.name ASC, d.id ASC',
    'name_desc' => 'd.name DESC, d.id DESC',
], 'newest');
$page = q_int('page', 1, 1, 100000);
$perPage = 10;

$where = '1=1';
$args = [];
if ($statusFilter !== 'all') { $where .= ' AND d.status = ?'; $args[] = $statusFilter; }
if ($q !== '') {
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    $phoneSearch = preg_replace('/\D/', '', $q);
    $phoneSearchSql = $phoneSearch !== '' ? " OR REPLACE(REPLACE(d.phone, '-', ''), ' ', '') LIKE ? ESCAPE '\\\\'" : '';
    $where .= " AND (d.code LIKE ? ESCAPE '\\\\' OR d.name LIKE ? ESCAPE '\\\\' OR d.username LIKE ? ESCAPE '\\\\' OR d.cnic LIKE ? ESCAPE '\\\\' OR d.phone LIKE ? ESCAPE '\\\\' OR d.area LIKE ? ESCAPE '\\\\' OR CAST(d.id AS CHAR) LIKE ? ESCAPE '\\\\'$phoneSearchSql)";
    array_push($args, $like, $like, $like, $like, $like, $like, $like);
    if ($phoneSearch !== '') $args[] = '%' . $phoneSearch . '%';
}

$totalDealers = (int)val("SELECT COUNT(*) FROM dealers d", []);
$activeDealers = (int)val("SELECT COUNT(*) FROM dealers d WHERE d.status = 'active'", []);
$inactiveDealers = (int)val("SELECT COUNT(*) FROM dealers d WHERE d.status = 'inactive'", []);
$filteredTotal = 0;
$pager = page_window(0, $page, $perPage);
$dealers = [];
$dealerPackages = [];
$dealerSyncCounts = [];
if ($dealerTab === 'list') {
    $filteredTotal = (int)val("SELECT COUNT(*) FROM dealers d WHERE $where", $args);
    $pager = page_window($filteredTotal, $page, $perPage);
    $dealers = all("SELECT d.*,
        (SELECT COUNT(*) FROM dealer_package_rates dpr WHERE dpr.dealer_id = d.id) AS assigned_count
        FROM dealers d WHERE $where ORDER BY $sort LIMIT {$pager['per_page']} OFFSET {$pager['offset']}", $args);

    // Fetch assigned package names and synced customer counts for displayed dealers only
    if (!empty($dealers)) {
        $ids = array_map(fn($d) => (int)$d['id'], $dealers);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $rates = all("SELECT dpr.dealer_id, p.name
                      FROM dealer_package_rates dpr
                      JOIN packages p ON p.id = dpr.package_id
                      WHERE dpr.dealer_id IN ($ph)
                      ORDER BY p.price ASC", $ids);
        foreach ($rates as $r) {
            $dealerPackages[$r['dealer_id']][] = $r['name'];
        }
        if (panel_sync_access_allowed() && panel_sync_hierarchy_ready()) {
            $syncRows = all(
                "SELECT dealer_id, reported_customer_count, synced_customer_count
                 FROM external_panel_dealer_links WHERE dealer_id IN ($ph)",
                $ids
            );
            foreach ($syncRows as $sr) {
                $dealerSyncCounts[(int)$sr['dealer_id']] = $sr;
            }
        }
    }
}

$dealerReports = [];
$reportPortal = get('report_portal', 'all');
if (!in_array($reportPortal, ['all', 'portal', 'no_portal'], true)) $reportPortal = 'all';
$portalDealerCount = 0;
$noPortalDealerCount = 0;
$reportTotal = 0;
$visibleDealerReports = [];
$reportPager = page_window(0, q_int('report_page', 1, 1, 100000), 5);
if ($dealerTab === 'report') {
    $reportRows = all("SELECT d.id AS dealer_id, d.name AS dealer_name, d.code, d.portal_enabled, d.billing_model,
                          dpr.package_id, p.name AS package_name, dpr.custom_rate,
                          CASE WHEN d.billing_model = 'portal' THEN COALESCE(pc.quantity, 0) ELSE COALESCE(a.quantity, 0) END AS quantity
                   FROM dealers d
                   LEFT JOIN dealer_package_rates dpr ON dpr.dealer_id = d.id
                   LEFT JOIN packages p ON p.id = dpr.package_id
                   LEFT JOIN (SELECT dealer_id, package_id, COUNT(*) AS quantity FROM customers
                              WHERE status = 'active' AND (expiry_date IS NULL OR expiry_date >= NOW())
                                AND dealer_id IS NOT NULL GROUP BY dealer_id, package_id) pc
                     ON pc.dealer_id = d.id AND pc.package_id = dpr.package_id
                   LEFT JOIN dealer_package_allocations a ON a.dealer_id = d.id AND a.package_id = dpr.package_id
                   ORDER BY d.name, p.price, p.name");
    foreach ($reportRows as $r) {
        $dealerId = (int)$r['dealer_id'];
        if (!isset($dealerReports[$dealerId])) {
            $dealerReports[$dealerId] = ['id' => $dealerId, 'name' => $r['dealer_name'], 'code' => $r['code'], 'portal_enabled' => (int)$r['portal_enabled'], 'billing_model' => $r['billing_model'],
                                         'quantity' => 0, 'total' => 0.0, 'packages' => []];
        }
        if ($r['package_id'] === null) continue;
        $quantity = (int)$r['quantity'];
        $packageTotal = $quantity * (float)$r['custom_rate'];
        $dealerReports[$dealerId]['quantity'] += $quantity;
        $dealerReports[$dealerId]['total'] += $packageTotal;
        $dealerReports[$dealerId]['packages'][] = ['name' => $r['package_name'], 'quantity' => $quantity,
                                                    'rate' => (float)$r['custom_rate'], 'total' => $packageTotal];
    }

    $portalDealerCount = count(array_filter($dealerReports, fn($report) => $report['billing_model'] === 'portal'));
    $noPortalDealerCount = count($dealerReports) - $portalDealerCount;
    $visibleDealerReports = $reportPortal === 'portal'
        ? array_filter($dealerReports, fn($report) => $report['billing_model'] === 'portal')
        : ($reportPortal === 'no_portal'
            ? array_filter($dealerReports, fn($report) => $report['billing_model'] === 'manual')
            : $dealerReports);
    $reportTotal = count($visibleDealerReports);
    $reportPager = page_window($reportTotal, q_int('report_page', 1, 1, 100000), 5);
    $visibleDealerReports = array_slice($visibleDealerReports, $reportPager['offset'], $reportPager['per_page'], true);
}
$reportFilterQuery = $_GET;
$reportFilterUrl = static function (string $filter) use ($reportFilterQuery): string {
    $query = $reportFilterQuery;
    $query['tab'] = 'report';
    $query['report_portal'] = $filter;
    unset($query['report_page']);
    return 'dealers.php?' . http_build_query($query);
};
$tabUrl = static function (string $tab): string {
    $query = $_GET;
    $query['tab'] = $tab;
    if ($tab === 'report') unset($query['page']);
    else unset($query['report_page']);
    return 'dealers.php?' . http_build_query($query);
};

page_header('Dealer Management', 'dealers');
?>

<style>
/* ---------- Dealer Actions 3-Dot Dropdown ---------- */
.dealer-actions-menu {
  position: relative;
  display: inline-block;
  text-align: left;
}

.dealer-menu-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 34px;
  height: 34px;
  padding: 0;
  border-radius: 8px;
  border: 1px solid #e2e8f0;
  background: #ffffff;
  color: #64748b;
  cursor: pointer;
  transition: all 0.15s ease;
  outline: none;
}

.dealer-menu-btn:hover {
  background: #f1f5f9;
  color: #0f172a;
  border-color: #cbd5e1;
}

.dealer-menu-btn.active {
  background: #e2e8f0;
  color: #0f172a;
  border-color: #94a3b8;
}

.dealer-dropdown-pane {
  position: fixed;
  display: none;
  min-width: 175px;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  box-shadow: 0 10px 25px -5px rgba(15, 23, 42, 0.14), 0 8px 10px -6px rgba(15, 23, 42, 0.08);
  padding: 6px;
  z-index: 1050;
  animation: dealerDropFade 0.15s ease-out;
}

.dealer-dropdown-pane.show {
  display: block;
}

@keyframes dealerDropFade {
  from { opacity: 0; transform: translateY(-4px); }
  to { opacity: 1; transform: translateY(0); }
}

.dealer-menu-item {
  display: flex;
  align-items: center;
  gap: 10px;
  width: 100%;
  padding: 8px 12px;
  font-size: 13.5px;
  font-weight: 500;
  color: #334155;
  background: transparent;
  border: 0;
  border-radius: 8px;
  cursor: pointer;
  text-decoration: none !important;
  text-align: left;
  transition: background 0.12s ease, color 0.12s ease;
  box-sizing: border-box;
  font-family: inherit;
}

.dealer-impersonate-form { margin: 0; }
.dealer-menu-item:hover {
  background: #f8fafc;
  color: #0f172a;
}

.dealer-menu-item .menu-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 18px;
  height: 18px;
  flex-shrink: 0;
  color: #64748b;
}

.dealer-menu-item:hover .menu-icon {
  color: #0f172a;
}

.dealer-menu-item:disabled,
.dealer-menu-item:disabled:hover { color: #94a3b8; cursor: not-allowed; background: transparent; }
.dealer-menu-item:disabled .menu-icon,
.dealer-menu-item:disabled:hover .menu-icon { color: #94a3b8; }

.dealer-menu-item.danger {
  color: #dc2626;
}

.dealer-menu-item.danger .menu-icon {
  color: #dc2626;
}

.dealer-menu-item.danger:hover {
  background: #fef2f2;
  color: #b91c1c;
}

.dealer-menu-item.danger:hover .menu-icon {
  color: #b91c1c;
}

.dealer-menu-sep {
  height: 1px;
  background: #f1f5f9;
  margin: 5px 0;
}

.dealer-report-list { padding: 14px 16px 16px; }
.dealer-tabs {
  display: flex;
  width: max-content;
  max-width: 100%;
  gap: 5px;
  margin: 18px 0;
  padding: 5px;
  border: 1px solid var(--line);
  border-radius: 13px;
  background: #f8fafc;
}
.dealer-tabs a {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-height: 40px;
  padding: 0 16px;
  border-radius: 9px;
  color: var(--ink-2);
  font-size: 13px;
  font-weight: 650;
  text-decoration: none;
  white-space: nowrap;
}
.dealer-tabs a.active {
  background: #fff;
  color: #4338ca;
  box-shadow: 0 1px 3px rgba(15, 23, 42, .12);
}
.dealer-report-group {
  overflow: hidden;
  margin-bottom: 12px;
  border: 1px solid var(--line);
  border-radius: 14px;
  background: #fff;
}
.dealer-report-group:last-child { margin-bottom: 0; }
.dealer-report-accordion > summary { list-style: none; cursor: pointer; }
.dealer-report-accordion > summary::-webkit-details-marker { display: none; }
.dealer-report-accordion > summary::after {
  content: "+";
  flex: 0 0 28px;
  width: 28px;
  height: 28px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  border: 1px solid var(--line);
  border-radius: 8px;
  background: #fff;
  color: #475569;
  font-size: 19px;
  line-height: 1;
}
.dealer-report-accordion[open] > summary::after { content: "-"; }
.dealer-report-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  padding: 15px 16px;
  background: #fbfcff;
  border-bottom: 1px solid var(--line-2);
}
.dealer-report-identity { display: block; min-width: 180px; }
.dealer-report-name { display: block; color: var(--ink); font-size: 15px; font-weight: 750; }
.dealer-report-code { display: block; margin-top: 3px; color: var(--muted); font-size: 12px; }
.dealer-report-summary {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 22px;
}
.dealer-report-metric { text-align: right; white-space: nowrap; }
.dealer-report-metric small { display: block; color: var(--muted); font-size: 11px; }
.dealer-report-metric strong { display: block; margin-top: 2px; color: var(--ink); font-size: 14px; }
.dealer-report-metric.total strong { color: #4338ca; font-size: 16px; }
.dealer-report-body { padding: 0 16px 16px; }
.dealer-report-actions { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 12px; }
.dealer-report-actions .btn { white-space: nowrap; }
.dealer-report-table table { min-width: 600px; }
.dealer-report-table th, .dealer-report-table td { padding: 11px 15px; vertical-align: middle; }
.dealer-report-table th { color: var(--muted); font-size: 11px; letter-spacing: .04em; }
.dealer-report-table td { color: #334155; }
.dealer-report-table .package-name { color: var(--ink); font-weight: 650; }
.dealer-report-foot {
  display: flex;
  justify-content: flex-end;
  gap: 22px;
  padding: 11px 16px;
  border-top: 1px solid var(--line-2);
  background: #f8fafc;
  font-size: 12px;
  font-weight: 700;
}
.dealer-report-foot strong { color: #4338ca; font-size: 14px; }
.dealer-report-empty { padding: 18px 16px; color: var(--muted); font-size: 13px; }
.dealer-report-filters { display: flex; flex-wrap: wrap; gap: 8px; padding: 0 16px 14px; }
.dealer-report-filters a {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 7px 12px;
  border: 1px solid var(--line);
  border-radius: 999px;
  background: #fff;
  color: var(--ink-2);
  font-size: 13px;
  font-weight: 600;
  white-space: nowrap;
}
.dealer-report-filters a:hover { border-color: #c3cbd4; text-decoration: none; }
.dealer-report-filters a.on { border-color: #4f46e5; background: #4f46e5; color: #fff; }
.dealer-report-filters .count { opacity: .75; }
@media (max-width: 700px) {
  .dealer-tabs { width: 100%; }
  .dealer-tabs a { flex: 1; padding: 0 10px; font-size: 12px; }
  .dealer-report-list { padding: 10px; }
  .dealer-report-filters { padding: 0 10px 12px; }
  .dealer-report-head { align-items: flex-start; flex-direction: column; padding: 13px; }
  .dealer-report-accordion > summary::after { position: absolute; top: 12px; right: 12px; }
  .dealer-report-accordion > summary { position: relative; padding-right: 48px; }
  .dealer-report-identity { min-width: 0; }
  .dealer-report-summary { width: 100%; justify-content: space-between; gap: 8px; }
  .dealer-report-metric { text-align: left; }
  .dealer-report-body { padding: 0 12px 12px; }
  .dealer-report-actions { width: 100%; }
  .dealer-report-foot { justify-content: space-between; gap: 8px; padding: 10px 12px; }
  .dealer-report-table table, .dealer-report-table tbody { display: block; width: 100%; min-width: 0; }
  .dealer-report-table thead { display: none; }
  .dealer-report-table tbody tr { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); border-bottom: 1px solid var(--line-2); }
  .dealer-report-table tbody td { display: flex; flex-direction: column; min-width: 0; padding: 8px 5px; overflow-wrap: anywhere; word-break: break-word; font-size: 10px; line-height: 1.25; }
  .dealer-report-table tbody td::before { content: attr(data-label); margin-bottom: 3px; color: var(--muted); font-size: 9px; font-weight: 700; text-transform: uppercase; }
  .dealer-report-table tbody td:first-child { grid-column: 1 / -1; }
  #dealersTable { min-width: 0; }
  #dealersTable thead { display: none; }
  #dealersTable tbody { display: grid; gap: 10px; padding: 10px; }
  #dealersTable tr { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); overflow: hidden; border: 1px solid var(--line); border-radius: 12px; background: #fff; }
  #dealersTable td { display: flex; flex-direction: column; gap: 6px; min-width: 0; padding: 10px 12px; border-bottom: 1px solid var(--line-2); background: #fff !important; overflow-wrap: anywhere; text-align: left !important; }
  #dealersTable td::before { content: attr(data-label); color: var(--muted); font-size: 10px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; }
  #dealersTable td:first-child, #dealersTable td:nth-child(4), #dealersTable td:nth-child(5) { grid-column: 1 / -1; }
  #dealersTable td:last-child { flex-direction: row; align-items: center; justify-content: space-between; border-bottom: 0; }
  #dealersTable .nowrap { white-space: normal; }
}
</style>

<div class="page-head">
  <div>
    <h1>Dealer Management</h1>
    <p class="sub">Manage your internet service dealers and their assigned packages.</p>
  </div>
  <div class="actions">
    <?php if (panel_sync_access_allowed()): ?><a class="btn" href="dealer_panel_sync.php"><?= icon('refresh') ?> ISP Panel Sync</a><?php endif; ?>
    <a class="btn" href="dealer_rates.php"><?= icon('tag') ?> Manage Package Rates</a>
    <a class="btn primary" href="dealer_form.php"><?= icon('plus') ?> Add New Dealer</a>
  </div>
</div>

<!-- Summary Cards -->
<div class="stats">
  <div class="stat">
    <span class="label">Total Dealers</span>
    <span class="value"><?= $totalDealers ?></span>
    <span class="foot">Registered partners</span>
  </div>
  <div class="stat green">
    <span class="label">Active Dealers</span>
    <span class="value"><?= $activeDealers ?></span>
    <span class="foot">Operational networks</span>
  </div>
  <div class="stat amber">
    <span class="label">Inactive Dealers</span>
    <span class="value"><?= $inactiveDealers ?></span>
    <span class="foot">Suspended or pending</span>
  </div>
</div>

<nav class="dealer-tabs" aria-label="Dealer management sections">
  <a class="<?= $dealerTab === 'list' ? 'active' : '' ?>" href="<?= e($tabUrl('list')) ?>" <?= $dealerTab === 'list' ? 'aria-current="page"' : '' ?>>Dealers List</a>
  <a class="<?= $dealerTab === 'report' ? 'active' : '' ?>" href="<?= e($tabUrl('report')) ?>" <?= $dealerTab === 'report' ? 'aria-current="page"' : '' ?>>Dealer Package Report</a>
</nav>

<?php if ($dealerTab === 'list'): ?>
<div class="card">
  <form class="toolbar" method="get">
    <input type="hidden" name="tab" value="list">
    <div class="search">
      <?= icon('search') ?>
      <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search dealer name, username, CNIC, area..." autocomplete="off">
    </div>
    <select name="sort" style="max-width:160px"><option value="newest" <?= $sort==='d.id DESC'?'selected':'' ?>>Newest</option><option value="name_asc" <?= $sort==='d.name ASC, d.id ASC'?'selected':'' ?>>Name A-Z</option><option value="name_desc" <?= $sort==='d.name DESC, d.id DESC'?'selected':'' ?>>Name Z-A</option><option value="oldest" <?= $sort==='d.id ASC'?'selected':'' ?>>Oldest</option></select>
    <input type="hidden" name="status" value="<?= e($statusFilter) ?>">
    <button class="btn">Apply</button>
    <a class="btn" href="dealers.php?tab=list">Clear</a>
  </form>
</div>
<?php endif; ?>

<?php if ($dealerTab === 'report'): ?>
<div class="card">
  <div class="card-head"><div class="small muted">Portal units count eligible active customers; manual units use allocations. Value = quantity × dealer rate.</div></div>
  <?php if (!$dealerReports): ?><div class="empty">No dealers to report.</div>
  <?php else: ?>
  <nav class="dealer-report-filters" aria-label="Filter package report by dealer portal">
    <a class="<?= $reportPortal === 'all' ? 'on' : '' ?>" href="<?= e($reportFilterUrl('all')) ?>" <?= $reportPortal === 'all' ? 'aria-current="page"' : '' ?>>All dealers <span class="count"><?= count($dealerReports) ?></span></a>
    <a class="<?= $reportPortal === 'portal' ? 'on' : '' ?>" href="<?= e($reportFilterUrl('portal')) ?>" <?= $reportPortal === 'portal' ? 'aria-current="page"' : '' ?>>Portal billing <span class="count"><?= $portalDealerCount ?></span></a>
    <a class="<?= $reportPortal === 'no_portal' ? 'on' : '' ?>" href="<?= e($reportFilterUrl('no_portal')) ?>" <?= $reportPortal === 'no_portal' ? 'aria-current="page"' : '' ?>>Manual billing <span class="count"><?= $noPortalDealerCount ?></span></a>
  </nav>
  <?php if (!$visibleDealerReports): ?>
    <div class="empty">No dealers in this group.</div>
  <?php else: ?><div class="dealer-report-list">
    <?php foreach ($visibleDealerReports as $report): ?>
    <details class="dealer-report-group dealer-report-accordion">
      <summary class="dealer-report-head">
        <span class="dealer-report-identity">
          <span class="dealer-report-name"><?= e($report['name']) ?></span>
          <small class="dealer-report-code">Code: <?= e($report['code']) ?></small>
        </span>
        <span class="dealer-report-summary">
          <span class="dealer-report-metric"><small>Packages</small><strong><?= count($report['packages']) ?></strong></span>
          <span class="dealer-report-metric"><small><?= $report['billing_model'] === 'portal' ? 'Eligible customers' : 'Allocated units' ?></small><strong><?= number_format($report['quantity']) ?></strong></span>
          <span class="dealer-report-metric total"><small>Combined value</small><strong><?= cur() ?> <?= money($report['total']) ?></strong></span>
        </span>
      </summary>
      <div class="dealer-report-body">
      <?php if (!$report['packages']): ?>
        <div class="dealer-report-empty">No package rates assigned yet. Use “Manage rates” to add packages for this dealer.</div>
      <?php else: ?>
      <div class="table-wrap dealer-report-table"><table>
        <thead><tr>
          <th>Package</th>
          <th class="num"><?= $report['billing_model'] === 'portal' ? 'Eligible active customers' : 'Allocated quantity' ?></th>
          <th class="num">Rate per unit</th>
          <th class="num">Package value</th>
        </tr></thead>
        <tbody>
          <?php foreach ($report['packages'] as $p): ?>
          <tr>
            <td class="package-name" data-label="Package Name"><?= e($p['name']) ?></td>
            <td class="num" data-label="<?= $report['billing_model'] === 'portal' ? 'Eligible Quantity' : 'Allocated Quantity' ?>"><?= number_format($p['quantity']) ?></td>
            <td class="num" data-label="Rate Per Unit"><?= cur() ?> <?= money($p['rate']) ?></td>
            <td class="num" data-label="Package Value"><b><?= cur() ?> <?= money($p['total']) ?></b></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table></div>
      <div class="dealer-report-foot"><span>Total <?= $report['billing_model'] === 'portal' ? 'eligible customers' : 'allocated units' ?>: <?= number_format($report['quantity']) ?></span><span>Combined package value: <strong><?= cur() ?> <?= money($report['total']) ?></strong></span></div>
      <?php endif; ?>
        <div class="dealer-report-actions">
          <a class="btn sm" href="dealer_rates.php?dealer_id=<?= (int)$report['id'] ?>">Manage rates</a>
          <?php if ($report['billing_model'] === 'manual'): ?>
          <a class="btn sm" href="dealer_allocations.php?dealer_id=<?= (int)$report['id'] ?>">Manage quantities</a>
          <?php endif; ?>
        </div>
      </div>
    </details>
    <?php endforeach; ?>
  </div>
  <?php if ($reportTotal > 0): ?>
  <div class="report-pager-row">
    <p class="report-pager-summary">Showing <strong><?= number_format($reportPager['offset'] + 1) ?>–<?= number_format(min($reportTotal, $reportPager['offset'] + $reportPager['per_page'])) ?></strong> of <strong><?= number_format($reportTotal) ?></strong> dealers</p>
    <div class="report-pager-links"><?= render_pagination($reportPager, 'report_page', 'Dealer package report pagination') ?></div>
  </div>
  <?php endif; ?>
  <?php endif; ?><?php endif; ?>
</div>
<?php endif; ?>

<!-- Dealer Listing Card -->
<?php if ($dealerTab === 'list'): ?>
<div class="card">
  <div class="chips">
    <?php foreach (['all' => ['All', $totalDealers], 'active' => ['Active', $activeDealers], 'inactive' => ['Inactive', $inactiveDealers]] as $k => [$label, $cnt]): ?>
      <?php $dealerListQuery = $_GET; $dealerListQuery['tab'] = 'list'; if ($k === 'all') unset($dealerListQuery['status']); else $dealerListQuery['status'] = $k; unset($dealerListQuery['page']); ?>
      <a class="<?= $statusFilter === $k ? 'on' : '' ?>" href="<?= e('dealers.php?' . http_build_query($dealerListQuery)) ?>"><?= $label ?><span class="n"><?= $cnt ?></span></a>
    <?php endforeach; ?>
  </div>
  <div class="muted" style="padding:0 16px 10px;font-size:13px"><?= number_format($filteredTotal) ?> matching dealer<?= $filteredTotal === 1 ? '' : 's' ?></div>

  <?php if (empty($dealers)): ?>
  <div class="empty" style="padding:40px 20px;text-align:center">
    <h3 style="margin:0 0 8px;font-size:18px">No dealers found</h3>
    <p class="small muted" style="margin:0 0 18px"><?= ($q !== '' || $statusFilter !== 'all') ? 'Try adjusting your search or filters.' : 'Start by adding your first internet service dealer or franchise partner.' ?></p>
    <?php if ($q !== '' || $statusFilter !== 'all'): ?><a href="dealers.php?tab=list" class="btn">Clear Filters</a><?php else: ?><a href="dealer_form.php" class="btn primary"><?= icon('plus') ?> Add New Dealer</a><?php endif; ?>
  </div>
  <?php else: ?>
  <div class="table-wrap">
    <table id="dealersTable">
      <thead>
        <tr>
          <th style="min-width:210px">Dealer Name</th>
          <th style="min-width:140px">Username</th>
          <th style="min-width:145px">CNIC Number</th>
          <th style="min-width:180px">Area / Address</th>
          <th>Assigned Packages</th>
          <th>Portal</th>
          <th style="width:110px">Status</th>
          <th class="num" style="width:75px;text-align:right">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($dealers as $d): 
          $pkgs = $dealerPackages[$d['id']] ?? [];
          $pkgCount = count($pkgs);
        ?>
        <tr data-status="<?= e($d['status']) ?>" data-search="<?= strtolower(e($d['code'] . ' ' . $d['name'] . ' ' . $d['username'] . ' ' . $d['cnic'] . ' ' . $d['area'])) ?>" data-dealer-id="<?= $d['id'] ?>" data-dealer-code="<?= e($d['code']) ?>">
          <td data-label="Dealer Name">
            <div style="display:flex;align-items:center;gap:10px">
              <span class="avatar <?= $d['status'] === 'active' ? 'active' : 'inactive' ?>" style="width:34px;height:34px;font-size:12px">
                <?= initials($d['name']) ?>
              </span>
              <div>
                <a href="dealer_view.php?id=<?= $d['id'] ?>" style="font-weight:700;color:inherit">
                  <?= e($d['name']) ?>
                </a>
                <div class="small muted"><?= e(format_pakistan_mobile((string)$d['phone'])) ?>
                  <?php if (panel_sync_access_allowed() && isset($dealerSyncCounts[(int)$d['id']])): $sc = $dealerSyncCounts[(int)$d['id']]; ?>
                    · Panel: <?= (int)$sc['synced_customer_count'] ?>/<?= (int)$sc['reported_customer_count'] ?> cust
                  <?php endif; ?>
                </div>
              </div>
            </div>
          </td>
          <td data-label="Username">
            <?php if (strncmp((string)$d['username'], 'disabled_', 9) === 0): ?>
              <span class="small muted" title="Dealer portal login is not configured">Not set</span>
            <?php else: ?>
              <code><?= e($d['username']) ?></code>
            <?php endif; ?>
          </td>
          <td data-label="CNIC Number">
            <span style="font-family:monospace;font-size:13px"><?= e(format_pakistan_cnic((string)$d['cnic'])) ?></span>
          </td>
          <td data-label="Area / Address">
            <span class="nowrap"><?= e($d['area'] ?: '—') ?></span>
          </td>
          <td data-label="Assigned Packages">
            <div style="display:flex;flex-wrap:wrap;gap:4px">
              <?php if ($pkgCount > 0): ?>
                <span class="badge" style="background:#f1f5f9;color:#334155;border:1px solid #e2e8f0;font-weight:600">
                  <?= $pkgCount ?> Packages
                </span>
                <?php foreach (array_slice($pkgs, 0, 2) as $pkgName): ?>
                <span class="badge" style="background:#eff6ff;color:#1e40af;font-size:11px">
                  <?= e($pkgName) ?>
                </span>
                <?php endforeach; ?>
                <?php if ($pkgCount > 2): ?>
                <span class="badge" style="background:#f1f5f9;color:#64748b;font-size:11px">
                  +<?= $pkgCount - 2 ?>
                </span>
                <?php endif; ?>
              <?php else: ?>
                <a href="dealer_rates.php?dealer_id=<?= $d['id'] ?>" class="small muted" style="text-decoration:underline">
                  + Assign rates
                </a>
              <?php endif; ?>
            </div>
          </td>
          <td data-label="Portal">
            <span class="badge <?= !empty($d['portal_enabled']) ? 'active' : 'inactive' ?>"><?= !empty($d['portal_enabled']) ? 'Enabled' : 'Disabled' ?></span>
          </td>
          <td data-label="Status">
            <?php if ($d['status'] === 'active'): ?>
            <span class="badge active">Active</span>
            <?php else: ?>
            <span class="badge inactive">Inactive</span>
            <?php endif; ?>
          </td>
          <td class="num" data-label="Actions" style="text-align:right">
            <div class="dealer-actions-menu">
              <button type="button" class="dealer-menu-btn" title="Actions" aria-label="Dealer actions" aria-haspopup="true" aria-expanded="false" onclick="toggleDealerMenu(event, this)">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor">
                  <circle cx="12" cy="5" r="2"></circle>
                  <circle cx="12" cy="12" r="2"></circle>
                  <circle cx="12" cy="19" r="2"></circle>
                </svg>
              </button>
              <div class="dealer-dropdown-pane" role="menu">
                <a class="dealer-menu-item" href="dealer_view.php?id=<?= $d['id'] ?>" role="menuitem">
                  <span class="menu-icon"><?= icon('id') ?></span>
                  <span>View Details</span>
                </a>
                <form class="dealer-impersonate-form" method="post" action="impersonate_dealer.php">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="start_dealer">
                  <input type="hidden" name="dealer_id" value="<?= (int)$d['id'] ?>">
                  <button class="dealer-menu-item" type="submit" role="menuitem"
                          <?= $d['status'] !== 'active' || empty($d['portal_enabled']) ? 'disabled title="Dealer portal must be active and enabled."' : '' ?>>
                    <span class="menu-icon"><?= icon('users') ?></span>
                    <span>Login as Dealer</span>
                  </button>
                </form>
                <a class="dealer-menu-item" href="dealer_form.php?id=<?= $d['id'] ?>" role="menuitem">
                  <span class="menu-icon"><?= icon('edit') ?></span>
                  <span>Edit Dealer</span>
                </a>
                <a class="dealer-menu-item" href="dealer_rates.php?dealer_id=<?= $d['id'] ?>" role="menuitem">
                  <span class="menu-icon" style="color:var(--g-ocean, #0e7490)"><?= icon('tag') ?></span>
                  <span>Manage Rates</span>
                </a>
                <?php if (panel_sync_access_allowed()): ?><a class="dealer-menu-item" href="dealer_panel_sync.php?dealer_id=<?= $d['id'] ?>" role="menuitem">
                  <span class="menu-icon" style="color:var(--g-teal, #0f766e)"><?= icon('refresh') ?></span>
                  <span>ISP Panel Sync</span>
                </a><?php endif; ?>
                <div class="dealer-menu-sep"></div>
                <button type="button" class="dealer-menu-item danger" role="menuitem"
                        onclick="closeAllDealerMenus(); triggerDeleteDealer(<?= $d['id'] ?>, '<?= addslashes(e($d['name'])) ?>')">
                  <span class="menu-icon"><?= icon('trash') ?></span>
                  <span>Delete Dealer</span>
                </button>
              </div>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php if ($filteredTotal > 0): ?>
  <div class="report-pager-row">
    <p class="report-pager-summary">Showing <strong><?= number_format($pager['offset'] + 1) ?>–<?= number_format(min($filteredTotal, $pager['offset'] + $pager['per_page'])) ?></strong> of <strong><?= number_format($filteredTotal) ?></strong> dealers</p>
    <div class="report-pager-links"><?= render_pagination($pager) ?></div>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</div>
<?php endif; ?>

<!-- Hidden delete form -->
<form id="deleteDealerForm" method="post" style="display:none">
  <?= csrf_field() ?>
  <?= once_field() ?>
  <input type="hidden" name="action" value="delete_dealer">
  <input type="hidden" name="dealer_id" id="deleteDealerId" value="">
</form>

<script>
// Dropdown menu toggle & auto-positioning
function toggleDealerMenu(e, btn) {
  e.stopPropagation();
  const parent = btn.closest('.dealer-actions-menu');
  if (!parent) return;
  const pane = parent.querySelector('.dealer-dropdown-pane');
  if (!pane) return;

  const wasOpen = pane.classList.contains('show');
  closeAllDealerMenus();

  if (!wasOpen) {
    pane.classList.add('show');
    btn.classList.add('active');
    btn.setAttribute('aria-expanded', 'true');

    // Calculate fixed coordinates
    const rect = btn.getBoundingClientRect();
    const paneWidth = pane.offsetWidth || 175;
    const paneHeight = pane.offsetHeight || 165;

    let top = rect.bottom + 4;
    let left = rect.right - paneWidth;

    // Viewport edge collision detection
    if (top + paneHeight > window.innerHeight - 10) {
      top = Math.max(10, rect.top - paneHeight - 4);
    }
    if (left < 10) left = 10;

    pane.style.top = top + 'px';
    pane.style.left = left + 'px';
  }
}

function closeAllDealerMenus() {
  document.querySelectorAll('.dealer-dropdown-pane.show').forEach(pane => {
    pane.classList.remove('show');
    pane.style.top = '';
    pane.style.left = '';
    const btn = pane.closest('.dealer-actions-menu')?.querySelector('.dealer-menu-btn');
    if (btn) {
      btn.classList.remove('active');
      btn.setAttribute('aria-expanded', 'false');
    }
  });
}

window.toggleDealerMenu = toggleDealerMenu;
window.closeAllDealerMenus = closeAllDealerMenus;

// Close dropdown on click outside
document.addEventListener('click', function(e) {
  if (!e.target.closest('.dealer-dropdown-pane') && !e.target.closest('.dealer-menu-btn')) {
    closeAllDealerMenus();
  }
});

// Close dropdown on Escape key
document.addEventListener('keydown', function(e) {
  if (e.key === 'Escape') {
    closeAllDealerMenus();
  }
});

// Close dropdown when scrolling
window.addEventListener('scroll', closeAllDealerMenus, true);
window.addEventListener('resize', closeAllDealerMenus);

// Real dealer deletion trigger
window.triggerDeleteDealer = function(dealerId, dealerName) {
    const doSubmit = function() {
      document.getElementById('deleteDealerId').value = dealerId;
      document.getElementById('deleteDealerForm').submit();
    };

    if (window.cfAsk) {
      window.cfAsk({
        title: 'Delete Dealer ' + dealerName + '?',
        text: 'Are you sure you want to remove dealer "' + dealerName + '"? All assigned custom rates for this dealer will also be removed. This action cannot be undone.',
        yes: 'Yes, delete',
        tone: 'danger'
      }, doSubmit);
    } else {
      if (confirm('Are you sure you want to delete dealer "' + dealerName + '"?')) {
        doSubmit();
      }
    }
  };
</script>

<?php page_footer(); ?>
