<?php
/* Areas: customers ko ilaqon mein baantna (add / rename / delete) */
require __DIR__ . '/lib.php';
require_login();
check_csrf();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    once_check('areas.php');
    $aid = (int)post('id');
    if (post('action') === 'delete') {
        $n = (int)val("SELECT COUNT(*) FROM customers WHERE area_id = ?", [$aid]);
        q("UPDATE customers SET area_id = NULL WHERE area_id = ?", [$aid]);
        q("DELETE FROM areas WHERE id = ?", [$aid]);
        flash('Area deleted.' . ($n ? " $n customer(s) now have no area." : ''));
        redirect('areas.php');
    }
    $name = preg_replace('/\s+/', ' ', post('name'));
    if ($name === '' || mb_strlen($name) > 100) { flash('Enter an area name (up to 100 characters).', 'error'); redirect('areas.php' . ($aid ? "?edit=$aid" : '')); }
    $dup = one("SELECT id FROM areas WHERE name = ? AND id <> ?", [$name, $aid]);
    if ($dup) { flash("Area \"$name\" already exists.", 'error'); redirect('areas.php' . ($aid ? "?edit=$aid" : '')); }
    if ($aid) { q("UPDATE areas SET name = ? WHERE id = ?", [$name, $aid]); flash('Area updated.'); }
    else { q("INSERT INTO areas (name) VALUES (?)", [$name]); flash("Area \"$name\" added."); }
    redirect('areas.php');
}
$search = trim(get('q'));
$statusSorts = [
    'name_asc' => 'a.name ASC',
    'name_desc' => 'a.name DESC',
    'customers_desc' => 'total DESC, a.name ASC',
];
$sortKey = get('sort', 'name_asc');
if (!isset($statusSorts[$sortKey])) {
    $sortKey = 'name_asc';
}
$areaPage = q_int('page', 1, 1, 100000);
$areaPerPage = q_int('per_page', 10, 10, 100);
$areaWhere = '1=1';
$areaArgs = [];
if ($search !== '') {
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
    $areaWhere .= " AND a.name LIKE ? ESCAPE '\\\\'";
    $areaArgs[] = $like;
}
$areaCount = (int)val("SELECT COUNT(*) FROM areas a WHERE $areaWhere", $areaArgs);
$areaPager = page_window($areaCount, $areaPage, $areaPerPage);
$rows = all(
    "SELECT a.id, a.name,
            (SELECT COUNT(*) FROM customers c WHERE c.area_id = a.id) AS total,
            (SELECT COUNT(*) FROM customers c WHERE c.area_id = a.id AND c.status = 'active') AS active
     FROM areas a
     WHERE $areaWhere
     ORDER BY {$statusSorts[$sortKey]}
     LIMIT {$areaPager['per_page']} OFFSET {$areaPager['offset']}",
    $areaArgs
);
$totalAreas = (int)val("SELECT COUNT(*) FROM areas");
$assignedActiveCustomers = (int)val("SELECT COUNT(*) FROM customers WHERE area_id IS NOT NULL AND status = 'active'");
$noArea = (int)val("SELECT COUNT(*) FROM customers WHERE area_id IS NULL");
$showNoArea = $noArea > 0 && ($search === '' || stripos('No area', $search) !== false);
$edit = get('edit') !== '' ? one("SELECT * FROM areas WHERE id = ?", [(int)get('edit')]) : null;
page_header('Areas', 'areas', 'menu.php');
?>
<style>
.area-stats { grid-template-columns:repeat(3,minmax(0,1fr)); }
.areas-layout { align-items:start;grid-template-columns:minmax(0,1.3fr) minmax(300px,.85fr);gap:16px; }
.area-form { grid-column:2;grid-row:1;position:sticky;top:84px;align-self:start; }
.area-catalog { grid-column:1;grid-row:1;min-width:0;overflow:hidden; }
.area-form-head { margin-bottom:16px; }
.area-form-head h2 { margin:0;font-size:18px; }
.area-form-head p { margin:4px 0 0; }
.area-filters { display:flex;align-items:center;gap:8px;flex-wrap:wrap;padding:12px 16px;border-top:1px solid var(--line-2);border-bottom:1px solid var(--line-2);background:#f8fafc; }
.area-filters .search { flex:1 1 180px;max-width:340px;min-width:0; }
.area-filters select { flex:1 1 125px;width:auto;min-width:0;min-height:38px; }
.area-filters .btn { min-height:38px; }
.area-filters .clear-filters { display:inline-flex;align-items:center;justify-content:center;min-height:36px;padding:6px 10px;border:1px solid var(--line);border-radius:8px;color:var(--muted);font-size:12px;font-weight:650;text-decoration:none; }
.area-filters .clear-filters:hover { background:#fff;color:var(--ink); }
.area-list { border-top:0; }
.area-list .item { gap:7px;padding:5px 10px 5px 0; }
.area-list .item-link { gap:10px;padding:11px 6px 11px 14px; }
.area-list .item-main { gap:2px; }
.area-list .item-title { min-width:0;font-size:13px;overflow-wrap:anywhere; }
.area-list .item-meta { overflow:visible;white-space:normal;line-height:1.35; }
.area-view-link { flex:0 0 auto;color:var(--brand);font-size:11px;font-weight:650;text-decoration:none; }
.area-row-actions { display:flex;align-items:center;gap:4px;flex:0 0 auto; }
.area-row-actions .icon-btn { width:34px;height:34px; }
.area-empty { padding:34px 18px;text-align:center; }
.area-empty h3 { margin:0 0 5px;font-size:15px; }
.area-empty p { margin:0;color:var(--muted);font-size:12px; }
.area-empty .btn { margin-top:12px; }
.area-no-customers .avatar { background:var(--gray-soft);color:var(--muted); }
.area-form .field label { font-weight:650; }
@media(max-width:1050px) {
  .areas-layout { grid-template-columns:minmax(0,1fr); }
  .area-form,.area-catalog { grid-column:1;position:static; }
  .area-form { grid-row:1; }
  .area-catalog { grid-row:2; }
}
@media(max-width:700px) {
  .area-stats { gap:8px; }
  .area-stats > :last-child:nth-child(odd) { grid-column:auto; }
  .area-stats .stat { min-height:0;padding:10px 9px; }
  .area-stats .stat .label { font-size:10px; }
  .area-stats .stat .value { font-size:19px; }
  .area-stats .stat .foot { display:none; }
  .area-filters { display:grid;grid-template-columns:repeat(2,minmax(0,1fr));padding:11px 12px; }
  .area-filters .search { grid-column:1/-1;width:100%;max-width:none; }
  .area-filters select,.area-filters .btn,.area-filters .clear-filters { width:100%;min-width:0;justify-content:center; }
  .area-filters .filter-submit { grid-column:1/-1; }
  .area-list .item { gap:4px;padding-right:6px; }
  .area-list .item-link { gap:8px;padding:10px 4px 10px 9px; }
  .area-list .avatar { width:34px;height:34px;font-size:12px; }
  .area-view-link { display:none; }
  .area-row-actions { gap:2px; }
  .area-row-actions .icon-btn { width:32px;height:32px; }
}
@media(max-width:380px) {
  .area-stats { grid-template-columns:repeat(2,minmax(0,1fr)); }
  .area-stats > :last-child:nth-child(odd) { grid-column:1/-1; }
}
</style>

<div class="page-head">
  <div>
    <h1>Areas</h1>
    <p class="sub">Organize customers by location.</p>
  </div>
</div>

<div class="stats area-stats">
  <div class="stat brand"><span class="label">Total areas</span><span class="value"><?= number_format($totalAreas) ?></span><span class="foot">Customer locations</span></div>
  <div class="stat green"><span class="label">Active customers in areas</span><span class="value"><?= number_format($assignedActiveCustomers) ?></span><span class="foot">Currently assigned</span></div>
  <div class="stat"><span class="label">No area</span><span class="value"><?= number_format($noArea) ?></span><span class="foot">Customers to organize</span></div>
</div>

<div class="grid areas-layout">
  <form id="area-form" class="card pad area-form" method="post">
    <?= csrf_field() ?><?= once_field() ?>
    <div class="area-form-head">
      <h2><?= $edit ? 'Rename area' : 'Add an area' ?></h2>
      <p class="small muted"><?= $edit ? 'Update the area name.' : 'Create a location for customer grouping.' ?></p>
    </div>
    <input type="hidden" name="id" value="<?= $edit ? (int)$edit['id'] : '' ?>">
    <div class="field">
      <label for="area-name">Area name</label>
      <input id="area-name" type="text" name="name" value="<?= e($edit['name'] ?? '') ?>" placeholder="e.g. Gulshan Block 5" maxlength="100" autocomplete="off" required autofocus>
    </div>
    <div class="form-actions">
      <button class="btn primary" type="submit"><?= icon('check') ?> <?= $edit ? 'Update area' : 'Add area' ?></button>
      <?php if ($edit): ?><a class="btn" href="areas.php">Cancel</a><?php endif; ?>
    </div>
  </form>

  <section class="card area-catalog">
    <div class="card-head">
      <h2 style="margin:0">Area list</h2>
      <span class="count"><?= number_format($areaCount) ?> of <?= number_format($totalAreas) ?></span>
    </div>
    <form class="area-filters" method="get" action="areas.php">
      <?php if ($edit): ?><input type="hidden" name="edit" value="<?= (int)$edit['id'] ?>"><?php endif; ?>
      <div class="search">
        <?= icon('search') ?>
        <input type="search" name="q" value="<?= e($search) ?>" placeholder="Search areas..." aria-label="Search areas" autocomplete="off">
      </div>
      <select name="sort" aria-label="Sort areas">
        <option value="name_asc" <?= $sortKey === 'name_asc' ? 'selected' : '' ?>>Name A–Z</option>
        <option value="name_desc" <?= $sortKey === 'name_desc' ? 'selected' : '' ?>>Name Z–A</option>
        <option value="customers_desc" <?= $sortKey === 'customers_desc' ? 'selected' : '' ?>>Most customers</option>
      </select>
      <select name="per_page" aria-label="Areas per page">
        <?php foreach ([10, 25, 50, 100] as $limit): ?>
        <option value="<?= $limit ?>" <?= $areaPerPage === $limit ? 'selected' : '' ?>><?= $limit ?> per page</option>
        <?php endforeach; ?>
      </select>
      <button class="btn filter-submit" type="submit"><?= icon('search') ?> Apply</button>
      <?php if ($search !== ''): ?><a class="clear-filters" href="areas.php">Clear</a><?php endif; ?>
    </form>

    <?php if (!$rows && !$showNoArea): ?>
    <div class="area-empty">
      <h3><?= $search !== '' ? 'No matching areas' : 'No areas yet' ?></h3>
      <p><?= $search !== '' ? 'Try a different search.' : 'Add your first area using the form.' ?></p>
      <?php if ($search !== ''): ?><a class="btn" href="areas.php">Clear search</a><?php endif; ?>
    </div>
    <?php else: ?>
    <div class="list area-list">
      <?php foreach ($rows as $a): $editParams = $_GET; $editParams['edit'] = (int)$a['id']; ?>
      <div class="item">
        <a class="item-link" href="customers.php?area=<?= (int)$a['id'] ?>">
          <span class="avatar"><?= icon('pin') ?></span>
          <span class="item-main">
            <span class="item-title"><?= e($a['name']) ?></span>
            <span class="item-meta"><?= number_format((int)$a['total']) ?> customers · <?= number_format((int)$a['active']) ?> active</span>
          </span>
          <span class="area-view-link">View customers</span>
        </a>
        <div class="area-row-actions">
          <a class="icon-btn" href="areas.php?<?= e(http_build_query($editParams)) ?>" title="Rename area" aria-label="Rename <?= e($a['name']) ?>"><?= icon('edit') ?></a>
          <form class="inline" method="post" data-confirm="Delete area &quot;<?= e($a['name']) ?>&quot;?"
                data-text="<?= (int)$a['total'] ? number_format((int)$a['total']) . ' customer(s) in this area will have no area. The customers themselves are not deleted.' : 'This area has no customers.' ?>"
                data-yes="Yes, delete" data-tone="danger">
            <?= csrf_field() ?><?= once_field() ?>
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
            <button type="submit" class="icon-btn" title="Delete area" aria-label="Delete <?= e($a['name']) ?>" style="color:var(--red)"><?= icon('trash') ?></button>
          </form>
        </div>
      </div>
      <?php endforeach; ?>
      <?php if ($showNoArea): ?>
      <div class="item area-no-customers">
        <a class="item-link" href="customers.php?area=none">
          <span class="avatar"><?= icon('pin') ?></span>
          <span class="item-main"><span class="item-title">No area</span><span class="item-meta"><?= number_format($noArea) ?> customers without an area</span></span>
          <span class="area-view-link">View customers</span>
        </a>
      </div>
      <?php endif; ?>
    </div>
    <?php if ($areaCount > 0): ?>
    <div class="report-pager-row">
      <p class="report-pager-summary">
        Showing <strong><?= number_format($areaPager['offset'] + 1) ?>–<?= number_format(min($areaCount, $areaPager['offset'] + count($rows))) ?></strong>
        of <strong><?= number_format($areaCount) ?></strong> areas
      </p>
      <div class="report-pager-links"><?= render_pagination($areaPager) ?></div>
    </div>
    <?php endif; ?>
    <?php endif; ?>
  </section>
</div>
<?php page_footer(); ?>
