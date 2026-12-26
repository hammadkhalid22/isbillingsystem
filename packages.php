<?php
require __DIR__ . '/lib.php';
require_login();
check_csrf();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    once_check('packages.php');
    if (post('action') === 'delete') {
        $pid = (int)post('id');
        $inUse = (int)val("SELECT COUNT(*) FROM customers WHERE package_id = ?", [$pid])
               + (int)val("SELECT COUNT(*) FROM dealer_package_rates WHERE package_id = ?", [$pid]);
        if ($inUse) {
            q("UPDATE packages SET active = 0 WHERE id = ?", [$pid]);
            flash('This package is in use by customers or dealers, so it was turned off (inactive) instead of deleted.');
        } else { q("DELETE FROM packages WHERE id = ?", [$pid]); flash('Package deleted.'); }
    } else {
        $name = trim(post('name'));
        $price = (float)post('price', '0');
        $packageId = (int)post('id', '0');
        if ($name === '') {
            flash('Enter a package name.', 'error');
        } else {
            $duplicate = one(
                "SELECT id FROM packages WHERE LOWER(TRIM(name)) = LOWER(?) AND id <> ? LIMIT 1",
                [$name, $packageId]
            );
            if ($duplicate) {
                flash("A package named \"$name\" already exists.", 'error');
            } else {
                try {
                    if (post('id') !== '') {
                        q("UPDATE packages SET name=?, price=?, description=?, active=? WHERE id=?", [$name, $price, post('description'), post('active') ? 1 : 0, $packageId]);
                        flash('Package updated.');
                    } else {
                        q("INSERT INTO packages (name, price, description) VALUES (?,?,?)", [$name, $price, post('description')]);
                        flash('Package added.');
                    }
                } catch (PDOException $e) {
                    if (($e->errorInfo[1] ?? null) !== 1062) throw $e;
                    flash("A package named \"$name\" already exists.", 'error');
                }
            }
        }
    }
    redirect('packages.php');
}
$packageStats = one(
    "SELECT COUNT(*) AS total,
            COALESCE(SUM(active = 1), 0) AS active,
            COALESCE(SUM(active = 0), 0) AS inactive
     FROM packages"
);
$search = trim(get('q'));
$statusFilter = get('status', 'all');
if (!in_array($statusFilter, ['all', 'active', 'inactive'], true)) {
    $statusFilter = 'all';
}
$sortOptions = [
    'price_asc' => 'p.price ASC, p.name ASC',
    'price_desc' => 'p.price DESC, p.name ASC',
    'name_asc' => 'p.name ASC',
    'name_desc' => 'p.name DESC',
];
$sortKey = get('sort', 'price_asc');
if (!isset($sortOptions[$sortKey])) {
    $sortKey = 'price_asc';
}
$packagePage = q_int('page', 1, 1, 100000);
$packagePerPage = q_int('per_page', 10, 10, 100);
$packageWhere = '1=1';
$packageArgs = [];
if ($statusFilter === 'active') {
    $packageWhere .= ' AND p.active = 1';
} elseif ($statusFilter === 'inactive') {
    $packageWhere .= ' AND p.active = 0';
}
if ($search !== '') {
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
    $packageWhere .= " AND (p.name LIKE ? ESCAPE '\\\\' OR p.description LIKE ? ESCAPE '\\\\')";
    array_push($packageArgs, $like, $like);
}
$filteredPackageCount = (int)val("SELECT COUNT(*) FROM packages p WHERE $packageWhere", $packageArgs);
$packagePager = page_window($filteredPackageCount, $packagePage, $packagePerPage);
$rows = all(
    "SELECT p.*,
            (SELECT COUNT(*) FROM customers c WHERE c.package_id = p.id AND c.status = 'active') AS users,
            (SELECT COUNT(*) FROM customers c WHERE c.package_id = p.id) AS customer_count,
            (SELECT COUNT(*) FROM dealer_package_rates dpr WHERE dpr.package_id = p.id) AS dealer_rate_count
     FROM packages p
     WHERE $packageWhere
     ORDER BY p.active DESC, {$sortOptions[$sortKey]}
     LIMIT {$packagePager['per_page']} OFFSET {$packagePager['offset']}",
    $packageArgs
);
$edit = get('edit') !== '' ? one("SELECT * FROM packages WHERE id = ?", [(int)get('edit')]) : null;
page_header('Packages', 'packages', 'menu.php');
?>
<style>
.package-stats { grid-template-columns:repeat(3,minmax(0,1fr)); }
.packages-layout { align-items:start;grid-template-columns:minmax(0,1.3fr) minmax(300px,.85fr);gap:16px; }
.package-form { grid-column:2;grid-row:1;position:sticky;top:84px;align-self:start; }
.package-catalog { grid-column:1;grid-row:1;min-width:0;overflow:hidden; }
.package-form-head { display:flex;align-items:flex-start;justify-content:space-between;gap:10px;margin-bottom:16px; }
.package-form-head h2 { margin:0;font-size:18px; }
.package-form-head p { margin:4px 0 0; }
.package-filters { display:flex;align-items:center;gap:8px;flex-wrap:wrap;padding:12px 16px;border-top:1px solid var(--line-2);border-bottom:1px solid var(--line-2);background:#f8fafc; }
.package-filters .search { flex:1 1 180px;max-width:340px;min-width:0; }
.package-filters select { flex:1 1 125px;width:auto;min-width:0;min-height:38px; }
.package-filters .btn { min-height:38px; }
.package-filters .clear-filters { display:inline-flex;align-items:center;justify-content:center;min-height:36px;padding:6px 10px;border:1px solid var(--line);border-radius:8px;color:var(--muted);font-size:12px;font-weight:650;text-decoration:none; }
.package-filters .clear-filters:hover { background:#fff;color:var(--ink); }
.package-list { border-top:0; }
.package-list .item { gap:8px;padding:5px 12px 5px 0; }
.package-list .item-link { gap:10px;padding:10px 6px 10px 14px; }
.package-list .item-title { min-width:0;font-size:13px; }
.package-list .item-meta { display:flex;flex-direction:column;gap:2px;overflow:visible;white-space:normal;line-height:1.35; }
.package-description { color:var(--ink-2);overflow-wrap:anywhere; }
.package-status { display:inline-flex;align-items:center;padding:2px 7px;border-radius:999px;font-size:10px;font-weight:700; }
.package-status.active { background:#ecfdf3;color:#166534; }
.package-status.inactive { background:#f1f5f9;color:#64748b; }
.package-list .item-side .amt { color:var(--ink);font-size:14px; }
.package-delete { flex:0 0 auto; }
.package-empty { padding:34px 18px;text-align:center; }
.package-empty h3 { margin:0 0 5px;font-size:15px; }
.package-empty p { margin:0;color:var(--muted);font-size:12px; }
.package-empty .btn { margin-top:12px; }
.package-form .field label { font-weight:650; }
.package-form .form-actions { gap:8px; }
@media(max-width:1050px) {
  .packages-layout { grid-template-columns:minmax(0,1fr); }
  .package-form,.package-catalog { grid-column:1;position:static; }
  .package-form { grid-row:1; }
  .package-catalog { grid-row:2; }
}
@media(max-width:700px) {
  .package-stats { gap:8px; }
  .package-stats > :last-child:nth-child(odd) { grid-column:auto; }
  .package-stats .stat { min-height:0;padding:10px 9px; }
  .package-stats .stat .label { font-size:10px; }
  .package-stats .stat .value { font-size:19px; }
  .package-stats .stat .foot { display:none; }
  .package-filters { display:grid;grid-template-columns:repeat(2,minmax(0,1fr));padding:11px 12px; }
  .package-filters .search { grid-column:1/-1;width:100%;max-width:none; }
  .package-filters select,.package-filters .btn,.package-filters .clear-filters { width:100%;min-width:0;justify-content:center; }
  .package-filters .filter-submit { grid-column:1/-1; }
  .package-list .item { gap:5px;padding-right:8px; }
  .package-list .item-link { gap:8px;padding:10px 4px 10px 10px; }
  .package-list .avatar { width:34px;height:34px;font-size:12px; }
  .package-list .item-side .amt { font-size:12px; }
  .package-list .icon-btn { width:34px;height:34px; }
}
@media(max-width:380px) {
  .package-stats { grid-template-columns:repeat(2,minmax(0,1fr)); }
  .package-stats > :last-child:nth-child(odd) { grid-column:1/-1; }
  .package-list .item-link { gap:7px;padding-left:8px; }
  .package-list .item-side .amt { font-size:11px; }
}
</style>

<div class="page-head">
  <div>
    <h1>Packages</h1>
    <p class="sub">Manage package prices and availability.</p>
  </div>
</div>

<div class="stats package-stats">
  <div class="stat brand"><span class="label">Total packages</span><span class="value"><?= number_format((int)$packageStats['total']) ?></span><span class="foot">All plans</span></div>
  <div class="stat green"><span class="label">Active</span><span class="value"><?= number_format((int)$packageStats['active']) ?></span><span class="foot">Available for new customers</span></div>
  <div class="stat"><span class="label">Inactive</span><span class="value"><?= number_format((int)$packageStats['inactive']) ?></span><span class="foot">Hidden from new customers</span></div>
</div>

<div class="grid packages-layout">
  <form id="package-form" class="card pad package-form" method="post">
    <?= csrf_field() ?><?= once_field() ?>
    <div class="package-form-head">
      <div>
        <h2><?= $edit ? 'Edit package' : 'Add a package' ?></h2>
        <p class="small muted"><?= $edit ? 'Update this package details.' : 'Create a plan for your customers.' ?></p>
      </div>
      <?php if ($edit): ?><span class="badge"><?= e($edit['name']) ?></span><?php endif; ?>
    </div>
    <input type="hidden" name="id" value="<?= $edit ? (int)$edit['id'] : '' ?>">
    <div class="field">
      <label for="package-name">Package name</label>
      <input id="package-name" type="text" name="name" value="<?= e($edit['name'] ?? '') ?>" placeholder="e.g. 20 Mbps" autocomplete="off" required>
    </div>
    <div class="field">
      <label for="package-price">Price (<?= e(cur()) ?>)</label>
      <input id="package-price" type="number" step="1" min="0" name="price" value="<?= $edit ? (int)$edit['price'] : '' ?>" inputmode="numeric" placeholder="Enter price" required>
    </div>
    <div class="field">
      <label for="package-description">Description <span class="muted">(optional)</span></label>
      <input id="package-description" type="text" name="description" value="<?= e($edit['description'] ?? '') ?>" placeholder="e.g. Unlimited data">
    </div>
    <?php if ($edit): ?>
    <div class="field"><label class="check"><input type="checkbox" name="active" value="1" <?= $edit['active'] ? 'checked' : '' ?>> Active — available for new customers</label></div>
    <?php endif; ?>
    <div class="form-actions">
      <button class="btn primary" type="submit"><?= icon('check') ?> <?= $edit ? 'Update package' : 'Add package' ?></button>
      <?php if ($edit): ?><a class="btn" href="packages.php">Cancel</a><?php endif; ?>
    </div>
  </form>

  <section class="card package-catalog">
    <div class="card-head">
      <h2 style="margin:0">Package list</h2>
      <span class="count"><?= number_format($filteredPackageCount) ?> of <?= number_format((int)$packageStats['total']) ?></span>
    </div>
    <form class="package-filters" method="get" action="packages.php">
      <?php if ($edit): ?><input type="hidden" name="edit" value="<?= (int)$edit['id'] ?>"><?php endif; ?>
      <div class="search">
        <?= icon('search') ?>
        <input type="search" name="q" value="<?= e($search) ?>" placeholder="Search packages..." aria-label="Search packages" autocomplete="off">
      </div>
      <select name="status" aria-label="Filter by status">
        <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>All statuses</option>
        <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active</option>
        <option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>Inactive</option>
      </select>
      <select name="sort" aria-label="Sort packages">
        <option value="price_asc" <?= $sortKey === 'price_asc' ? 'selected' : '' ?>>Price low–high</option>
        <option value="price_desc" <?= $sortKey === 'price_desc' ? 'selected' : '' ?>>Price high–low</option>
        <option value="name_asc" <?= $sortKey === 'name_asc' ? 'selected' : '' ?>>Name A–Z</option>
        <option value="name_desc" <?= $sortKey === 'name_desc' ? 'selected' : '' ?>>Name Z–A</option>
      </select>
      <select name="per_page" aria-label="Packages per page">
        <?php foreach ([10, 25, 50, 100] as $limit): ?>
        <option value="<?= $limit ?>" <?= $packagePerPage === $limit ? 'selected' : '' ?>><?= $limit ?> per page</option>
        <?php endforeach; ?>
      </select>
      <button class="btn filter-submit" type="submit"><?= icon('search') ?> Apply</button>
      <?php if ($search !== '' || $statusFilter !== 'all'): ?><a class="clear-filters" href="packages.php">Clear</a><?php endif; ?>
    </form>

    <?php if (!$rows): ?>
    <div class="package-empty">
      <h3><?= $search !== '' || $statusFilter !== 'all' ? 'No matching packages' : 'No packages yet' ?></h3>
      <p><?= $search !== '' || $statusFilter !== 'all' ? 'Try a different search or status filter.' : 'Add your first package using the form.' ?></p>
      <?php if ($search !== '' || $statusFilter !== 'all'): ?><a class="btn" href="packages.php">Clear filters</a><?php endif; ?>
    </div>
    <?php else: ?>
    <div class="list package-list">
      <?php foreach ($rows as $p): $editParams = $_GET; $editParams['edit'] = (int)$p['id']; $isInUse = (int)$p['customer_count'] > 0 || (int)$p['dealer_rate_count'] > 0; ?>
      <div class="item">
        <a class="item-link" href="packages.php?<?= e(http_build_query($editParams)) ?>">
          <span class="avatar <?= $p['active'] ? '' : 'inactive' ?>"><?= icon('box') ?></span>
          <span class="item-main">
            <span class="item-title"><?= e($p['name']) ?> <span class="package-status <?= $p['active'] ? 'active' : 'inactive' ?>"><?= $p['active'] ? 'Active' : 'Inactive' ?></span></span>
            <span class="item-meta">
              <span><?= number_format((int)$p['users']) ?> active customers · <?= number_format((int)$p['dealer_rate_count']) ?> dealer rates</span>
              <?php if (!empty($p['description'])): ?><span class="package-description"><?= e($p['description']) ?></span><?php endif; ?>
            </span>
          </span>
          <span class="item-side"><span class="amt"><?= e(cur()) ?> <?= money($p['price']) ?></span></span>
        </a>
        <form class="inline package-delete" method="post"
              data-confirm="Delete package &quot;<?= e($p['name']) ?>&quot;?"
              data-text="<?= $isInUse ? 'This package is linked to customers or dealers, so it will be turned off instead of deleted.' : 'This package has no linked customers or dealer rates and will be permanently removed.' ?>"
              data-yes="Yes, delete" data-tone="danger">
          <?= csrf_field() ?><?= once_field() ?>
          <input type="hidden" name="action" value="delete">
          <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
          <button type="submit" class="icon-btn" title="Delete package" aria-label="Delete <?= e($p['name']) ?>" style="color:var(--red)"><?= icon('trash') ?></button>
        </form>
      </div>
      <?php endforeach; ?>
    </div>
    <div class="report-pager-row">
      <p class="report-pager-summary">
        Showing <strong><?= number_format($packagePager['offset'] + 1) ?>–<?= number_format(min($filteredPackageCount, $packagePager['offset'] + count($rows))) ?></strong>
        of <strong><?= number_format($filteredPackageCount) ?></strong> packages
      </p>
      <div class="report-pager-links"><?= render_pagination($packagePager) ?></div>
    </div>
    <?php endif; ?>
  </section>
</div>
<?php page_footer(); ?>
