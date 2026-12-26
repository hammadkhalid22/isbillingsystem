<?php
require __DIR__ . '/lib.php';
require_login();
check_csrf();

$q = trim(get('q'));
$flt = get('filter', 'all');
$area = get('area');
$packageId = q_int('package_id', 0, 0, 2000000000);
$dealerId = q_int('dealer_id', 0, 0, 2000000000);
$ownerFilter = get('owner', 'all'); // all|direct|dealer
$sort = sort_pick('sort', [
    'name_asc' => 'c.name ASC, c.id ASC',
    'name_desc' => 'c.name DESC, c.id DESC',
    'expiry_asc' => 'c.expiry_date ASC, c.name ASC',
    'expiry_desc' => 'c.expiry_date DESC, c.name ASC',
    'due_desc' => 'due DESC, c.name ASC',
    'due_asc' => 'due ASC, c.name ASC',
    'id_desc' => 'c.id DESC',
    'id_asc' => 'c.id ASC',
], 'name_asc');
$page = q_int('page', 1, 1, 100000);
$perPage = q_int('per_page', 25, 10, 100);

$now = now();
$soon = date('Y-m-d H:i:s', time() + reminder_days() * 86400);
$filters = [
    'all' => ['All', "1=1", []],
    'active' => ['Active', "c.status = 'active' AND (c.expiry_date IS NULL OR c.expiry_date > ?)", [$now]],
    'expiring' => ['Expiring', "c.status = 'active' AND c.expiry_date > ? AND c.expiry_date <= ?", [$now, $soon]],
    'expired' => ['Expired', "c.status = 'active' AND c.expiry_date <= ?", [$now]],
    'unpaid' => ['Unpaid', "EXISTS (SELECT 1 FROM bills b WHERE b.customer_id = c.id AND b.status <> 'paid')", []],
    'inactive' => ['Inactive', "c.status = 'inactive'", []],
];
if (!isset($filters[$flt])) $flt = 'all';

$scope = customer_ownership_scope();
$ownerSql = $scope['sql'];
$ownerArgs = $scope['params'];
$isSuper = is_super_admin_session();

$areas = all("SELECT a.id, a.name, (SELECT COUNT(*) FROM customers c WHERE c.area_id = a.id$ownerSql) AS n FROM areas a ORDER BY a.name", $ownerArgs);
$packages = all("SELECT id, name, active FROM packages ORDER BY active DESC, name");
$dealers = $isSuper ? all("SELECT id, name FROM dealers ORDER BY name") : [];

$areaSql = ''; $areaArgs = [];
if ($area === 'none') $areaSql = ' AND c.area_id IS NULL';
elseif (ctype_digit($area)) { $areaSql = ' AND c.area_id = ?'; $areaArgs = [(int)$area]; }
else $area = '';

$extraSql = '';
$extraArgs = [];
if ($packageId > 0) { $extraSql .= ' AND c.package_id = ?'; $extraArgs[] = $packageId; }
if ($isSuper) {
    if ($ownerFilter === 'direct') { $extraSql .= ' AND c.dealer_id IS NULL'; }
    elseif ($ownerFilter === 'dealer') { $extraSql .= ' AND c.dealer_id IS NOT NULL'; }
    if ($dealerId > 0) { $extraSql .= ' AND c.dealer_id = ?'; $extraArgs[] = $dealerId; }
} else {
    $ownerFilter = 'all';
    $dealerId = 0;
}

$counts = [];
foreach ($filters as $k => [, $w, $a]) {
    $counts[$k] = (int)val(
        "SELECT COUNT(*) FROM customers c WHERE $w$areaSql$extraSql$ownerSql",
        array_merge($a, $areaArgs, $extraArgs, $ownerArgs)
    );
}

[, $where, $args] = $filters[$flt];
$args = array_merge($args, $areaArgs, $extraArgs, $ownerArgs);
$baseWhere = "WHERE $where$areaSql$extraSql$ownerSql";
$searchSql = '';
if ($q !== '') {
    $phoneSearch = preg_replace('/\D/', '', $q);
    $phoneSearchSql = $phoneSearch !== ''
        ? " OR REPLACE(REPLACE(c.phone, '-', ''), ' ', '') LIKE ? ESCAPE '\\\\' OR REPLACE(REPLACE(c.phone2, '-', ''), ' ', '') LIKE ? ESCAPE '\\\\' OR REPLACE(REPLACE(c.phone3, '-', ''), ' ', '') LIKE ? ESCAPE '\\\\'"
        : '';
    $searchSql = " AND (c.name LIKE ? ESCAPE '\\\\' OR c.user_id LIKE ? ESCAPE '\\\\' OR c.phone LIKE ? ESCAPE '\\\\' OR c.phone2 LIKE ? ESCAPE '\\\\' OR c.phone3 LIKE ? ESCAPE '\\\\' OR c.cnic LIKE ? ESCAPE '\\\\' OR c.address LIKE ? ESCAPE '\\\\' OR ar.name LIKE ? ESCAPE '\\\\' OR p.name LIKE ? ESCAPE '\\\\' OR d.name LIKE ? ESCAPE '\\\\' OR CAST(c.id AS CHAR) LIKE ? ESCAPE '\\\\'$phoneSearchSql)";
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    array_push($args, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like);
    if ($phoneSearch !== '') {
        $phoneLike = '%' . $phoneSearch . '%';
        array_push($args, $phoneLike, $phoneLike, $phoneLike);
    }
}

$countSql = "SELECT COUNT(*) FROM customers c
    LEFT JOIN packages p ON p.id = c.package_id
    LEFT JOIN areas ar ON ar.id = c.area_id
    LEFT JOIN dealers d ON d.id = c.dealer_id
    $baseWhere$searchSql";
$total = (int)val($countSql, $args);
$pager = page_window($total, $page, $perPage);

$dataSql = "SELECT c.*, p.name AS package_name, d.name AS dealer_name,
        CASE WHEN c.dealer_id IS NULL THEN p.price ELSE dpr.selling_price END AS package_price, ar.name AS area_name,
        COALESCE((SELECT SUM(amount - paid_amount) FROM bills b WHERE b.customer_id = c.id), 0) AS due
    FROM customers c
    LEFT JOIN packages p ON p.id = c.package_id
    LEFT JOIN dealer_package_rates dpr ON dpr.dealer_id = c.dealer_id AND dpr.package_id = c.package_id
    LEFT JOIN areas ar ON ar.id = c.area_id
    LEFT JOIN dealers d ON d.id = c.dealer_id
    $baseWhere$searchSql
    ORDER BY $sort
    LIMIT {$pager['per_page']} OFFSET {$pager['offset']}";
$rows = all($dataSql, $args);

$exportParams = $_GET;
$exportParams['type'] = 'customers';
unset($exportParams['page']);
$exportUrl = 'export.php?' . http_build_query($exportParams);
$clearUrl = 'customers.php';
$qs = function(array $o) {
    $params = array_merge($_GET, $o);
    if (($params['page'] ?? 1) == 1) unset($params['page']);
    foreach ($params as $k => $v) if ($v === '' || $v === null || $v === 'all' && in_array($k, ['filter','owner'], true)) unset($params[$k]);
    return 'customers.php' . ($params ? '?' . http_build_query($params) : '');
};

page_header('Customers', 'customers');
?>
<div class="page-head">
  <div><h1>Customers</h1><p class="sub"><?= number_format($total) ?> matching customer<?= $total === 1 ? '' : 's' ?></p></div>
  <div class="actions hide-mobile">
    <a class="btn" href="customers_import.php">Import Customers</a>
    <a class="btn" href="<?= e($exportUrl) ?>"><?= icon('download') ?> Excel</a>
    <a class="btn primary" href="customer_form.php"><?= icon('plus') ?> New Customer</a>
  </div>
</div>
<div class="card">
  <form class="toolbar" method="get">
    <div class="search"><?= icon('search') ?><input type="search" name="q" value="<?= e($q) ?>" placeholder="Name, User ID, phone, area, CNIC, address..."></div>
    <select name="area" style="max-width:180px" aria-label="Area">
      <option value="">All areas</option>
      <?php foreach ($areas as $a): ?><option value="<?= $a['id'] ?>" <?= $area === (string)$a['id'] ? 'selected' : '' ?>><?= e($a['name']) ?></option><?php endforeach; ?>
      <option value="none" <?= $area === 'none' ? 'selected' : '' ?>>? No area ?</option>
    </select>
    <select name="package_id" style="max-width:180px" aria-label="Package">
      <option value="0">All packages</option>
      <?php foreach ($packages as $p): ?><option value="<?= (int)$p['id'] ?>" <?= $packageId === (int)$p['id'] ? 'selected' : '' ?>><?= e($p['name']) ?><?= empty($p['active']) ? ' (inactive)' : '' ?></option><?php endforeach; ?>
    </select>
    <?php if ($isSuper): ?>
    <select name="owner" style="max-width:160px" aria-label="Ownership">
      <option value="all" <?= $ownerFilter === 'all' ? 'selected' : '' ?>>All owners</option>
      <option value="direct" <?= $ownerFilter === 'direct' ? 'selected' : '' ?>>Direct / unassigned</option>
      <option value="dealer" <?= $ownerFilter === 'dealer' ? 'selected' : '' ?>>Dealer-owned</option>
    </select>
    <select name="dealer_id" style="max-width:180px" aria-label="Dealer">
      <option value="0">All dealers</option>
      <?php foreach ($dealers as $d): ?><option value="<?= (int)$d['id'] ?>" <?= $dealerId === (int)$d['id'] ? 'selected' : '' ?>><?= e($d['name']) ?></option><?php endforeach; ?>
    </select>
    <?php endif; ?>
    <select name="sort" style="max-width:170px" aria-label="Sort">
      <option value="name_asc" <?= $sort === 'c.name ASC, c.id ASC' ? 'selected' : '' ?>>Name A-Z</option>
      <option value="name_desc" <?= $sort === 'c.name DESC, c.id DESC' ? 'selected' : '' ?>>Name Z-A</option>
      <option value="expiry_asc" <?= $sort === 'c.expiry_date ASC, c.name ASC' ? 'selected' : '' ?>>Expiry soonest</option>
      <option value="expiry_desc" <?= $sort === 'c.expiry_date DESC, c.name ASC' ? 'selected' : '' ?>>Expiry latest</option>
      <option value="due_desc" <?= $sort === 'due DESC, c.name ASC' ? 'selected' : '' ?>>Due high-low</option>
      <option value="due_asc" <?= $sort === 'due ASC, c.name ASC' ? 'selected' : '' ?>>Due low-high</option>
      <option value="id_desc" <?= $sort === 'c.id DESC' ? 'selected' : '' ?>>Newest ID</option>
      <option value="id_asc" <?= $sort === 'c.id ASC' ? 'selected' : '' ?>>Oldest ID</option>
    </select>
    <input type="hidden" name="filter" value="<?= e($flt) ?>">
    <button class="btn">Apply</button>
    <a class="btn" href="<?= e($clearUrl) ?>">Clear</a>
  </form>
  <div class="chips">
    <?php foreach ($filters as $k => [$label]): ?>
      <a class="<?= $flt === $k ? 'on' : '' ?>" href="<?= e($qs(['filter' => $k, 'page' => null])) ?>"><?= $label ?><span class="n"><?= $counts[$k] ?></span></a>
    <?php endforeach; ?>
  </div>
  <div class="table-wrap customer-table">
    <table>
      <thead><tr><th>Customer</th><th>User ID / Area</th><th>Package</th><th>Status</th><th>Expiry</th><th class="num">Due</th><th class="actions-cell">Actions</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $c): $state = customer_state($c); ?>
      <tr>
        <td><a class="customer-cell" href="customer.php?id=<?= (int)$c['id'] ?>"><span class="avatar <?= e($state) ?>"><?= initials($c['name']) ?></span><span><b><?= e($c['name']) ?></b><small><?= e(format_pakistan_mobile((string)$c['phone'])) ?><?= !empty($c['dealer_name']) ? ' ? ' . e($c['dealer_name']) : '' ?></small></span></a></td>
        <td><?= $c['user_id'] ? '<b>' . e($c['user_id']) . '</b>' : '<span class="muted">?</span>' ?><small class="table-secondary"><?= $c['area_name'] ? e($c['area_name']) : 'No area' ?></small></td>
        <td><?= e($c['package_name'] ?: '?') ?></td>
        <td><?= badge($state) ?></td>
        <td><?= $c['expiry_date'] ? fdt($c['expiry_date']) : '?' ?><small class="table-secondary"><?= $c['expiry_date'] && $state !== 'inactive' ? e(human_left($c['expiry_date'])) : '' ?></small></td>
        <td class="num"><?= isset($c['due']) && (float)$c['due'] > 0.5 ? '<span class="customer-due">' . cur() . ' ' . money($c['due']) . '</span>' : '?' ?></td>
        <td class="actions-cell"><div class="row-actions">
          <a class="icon-btn renew" href="renew.php?id=<?= (int)$c['id'] ?>" title="Renew / Bill" aria-label="Renew <?= e($c['name']) ?>"><?= icon('refresh') ?></a>
          <a class="icon-btn" href="customer_form.php?id=<?= (int)$c['id'] ?>" title="Edit customer" aria-label="Edit <?= e($c['name']) ?>"><?= icon('edit') ?></a>
          <a class="icon-btn customer-wa" target="_blank" rel="noopener" href="<?= e(wa_link($c['phone'])) ?>" title="Open WhatsApp" aria-label="WhatsApp <?= e($c['name']) ?>"><?= icon('chat') ?></a>
        </div></td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$rows): ?><tr><td colspan="7" class="empty">No customers found. <a href="<?= e($clearUrl) ?>">Clear filters</a></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
  <?php if ($total > 0): ?>
  <div class="report-pager-row customer-pager-row">
    <p class="report-pager-summary">Showing <strong><?= number_format($pager['offset'] + 1) ?>–<?= number_format(min($total, $pager['offset'] + $pager['per_page'])) ?></strong> of <strong><?= number_format($total) ?></strong> customers</p>
    <div class="report-pager-links"><?= render_pagination($pager) ?></div>
  </div>
  <?php endif; ?>
</div>
<?php page_footer(); ?>
