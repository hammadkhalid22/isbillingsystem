<?php
require __DIR__ . '/lib.php';
require_login();
require_admin();
check_csrf();

// Handle Rate Save (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'save_rate') {
    once_check('dealer_rates.php');
    $dealerId = (int)post('dealer_id');
    $packageId = (int)post('package_id');
    $customRate = (float)post('custom_rate');

    $dealer = one("SELECT * FROM dealers WHERE id = ?", [$dealerId]);
    $package = one("SELECT * FROM packages WHERE id = ?", [$packageId]);

    if (!$dealer) {
        flash('Dealer not found.', 'error');
    } elseif (!$package) {
        flash('Package not found.', 'error');
    } elseif ($customRate < 0) {
        flash('Custom rate cannot be negative.', 'error');
    } else {
        // Insert or update rate in database
        q("INSERT INTO dealer_package_rates (dealer_id, package_id, custom_rate, assigned_at) 
           VALUES (?, ?, ?, NOW()) 
           ON DUPLICATE KEY UPDATE custom_rate = VALUES(custom_rate), assigned_at = NOW()",
           [$dealerId, $packageId, $customRate]);
        
        flash("Rate for {$dealer['name']} → {$package['name']} saved at Rs. " . number_format($customRate), 'success');
    }
    $savedPackageId = (int)$packageId;
    redirect("dealer_rates.php?tab=assign&dealer_id={$dealerId}&package_id={$savedPackageId}");
}

// Handle Rate Delete (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'delete_rate') {
    once_check('dealer_rates.php');
    $rateId = (int)post('rate_id');
    $existing = one("SELECT dpr.*, d.name AS dealer_name, p.name AS package_name 
                     FROM dealer_package_rates dpr 
                     JOIN dealers d ON d.id = dpr.dealer_id 
                     JOIN packages p ON p.id = dpr.package_id 
                     WHERE dpr.id = ?", [$rateId]);
    if ($existing) {
        $inUse = (int)val("SELECT COUNT(*) FROM customers WHERE dealer_id = ? AND package_id = ?", [$existing['dealer_id'], $existing['package_id']])
               + (int)val("SELECT COUNT(*) FROM dealer_package_allocations WHERE dealer_id = ? AND package_id = ?", [$existing['dealer_id'], $existing['package_id']]);
        if ($inUse) {
            flash("Rate for {$existing['dealer_name']} → {$existing['package_name']} is in use by customers or allocations and cannot be removed.", 'error');
        } else {
            q("DELETE FROM dealer_package_rates WHERE id = ?", [$rateId]);
            flash("Rate for {$existing['dealer_name']} → {$existing['package_name']} deleted.", 'success');
        }
    } else {
        flash("Rate record not found.", 'error');
    }
    redirect('dealer_rates.php?tab=assigned');
}

// Read live data from database
$dealersRaw = all("SELECT * FROM dealers ORDER BY name ASC");
$dbPackages = all("SELECT * FROM packages WHERE active = 1 ORDER BY price ASC");
$filterPackages = all("SELECT id, name, active FROM packages ORDER BY active DESC, price ASC, name ASC");

// Summary statistics
$totalDealers = (int)val("SELECT COUNT(*) FROM dealers");
$totalAssigned = (int)val("SELECT COUNT(*) FROM dealer_package_rates");
$totalPackages = (int)val("SELECT COUNT(*) FROM packages WHERE active = 1");

// Backend filters for rates list
$rateQ = trim(get('q'));
$rateDealerId = q_int('filter_dealer_id', 0, 0, 2000000000);
$ratePkgId = q_int('filter_pkg_id', 0, 0, 2000000000);
$rateSort = sort_pick('sort', [
    'dealer_asc' => 'd.name ASC, p.price ASC',
    'dealer_desc' => 'd.name DESC, p.price ASC',
    'pkg_asc' => 'p.name ASC, d.name ASC',
    'rate_desc' => 'dpr.custom_rate DESC, d.name ASC',
    'rate_asc' => 'dpr.custom_rate ASC, d.name ASC',
], 'dealer_asc');
$ratePage = q_int('page', 1, 1, 100000);
$ratePerPage = q_int('per_page', 10, 10, 50);
$rateWhere = '1=1';
$rateArgs = [];
if ($rateDealerId > 0) { $rateWhere .= ' AND dpr.dealer_id = ?'; $rateArgs[] = $rateDealerId; }
if ($ratePkgId > 0) { $rateWhere .= ' AND dpr.package_id = ?'; $rateArgs[] = $ratePkgId; }
if ($rateQ !== '') {
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $rateQ) . '%';
    $rateWhere .= " AND (d.name LIKE ? ESCAPE '\\\\' OR d.code LIKE ? ESCAPE '\\\\' OR d.username LIKE ? ESCAPE '\\\\' OR p.name LIKE ? ESCAPE '\\\\' OR p.description LIKE ? ESCAPE '\\\\' OR CAST(dpr.id AS CHAR) LIKE ? ESCAPE '\\\\')";
    array_push($rateArgs, $like, $like, $like, $like, $like, $like);
}
$filteredAssigned = (int)val("SELECT COUNT(*) FROM dealer_package_rates dpr JOIN dealers d ON d.id = dpr.dealer_id JOIN packages p ON p.id = dpr.package_id WHERE $rateWhere", $rateArgs);
$ratePager = page_window($filteredAssigned, $ratePage, $ratePerPage);

// Read assigned rates with joined dealer and package info
$rateRows = all("SELECT dpr.id AS rate_id, dpr.dealer_id, dpr.package_id, dpr.custom_rate, dpr.selling_price, dpr.assigned_at,
                        d.name AS dealer_name, d.code AS dealer_code, d.username, d.status AS dealer_status, d.area,
                        p.name AS pkg_name, p.price AS normal_price, p.description AS pkg_desc
                 FROM dealer_package_rates dpr
                 JOIN dealers d ON d.id = dpr.dealer_id
                 JOIN packages p ON p.id = dpr.package_id
                 WHERE $rateWhere
                 ORDER BY $rateSort
                 LIMIT {$ratePager['per_page']} OFFSET {$ratePager['offset']}", $rateArgs);

// Full map for assignment form lookup (all rates)
$allRateMapRows = all("SELECT dealer_id, package_id, custom_rate FROM dealer_package_rates");

// Build assigned rates mapping for quick client-side lookup: [dealer_id => [package_id => rate]]
$assignedMap = [];
foreach ($allRateMapRows as $r) {
    $assignedMap[(int)$r['dealer_id']][(int)$r['package_id']] = (float)$r['custom_rate'];
}

// Selected dealer for assignment form
$formDealerId = (int)get('dealer_id', '0');
if ($formDealerId <= 0 && !empty($dealersRaw)) {
    $formDealerId = (int)$dealersRaw[0]['id'];
}
$formDealer = null;
foreach ($dealersRaw as $dlr) {
    if ((int)$dlr['id'] === $formDealerId) {
        $formDealer = $dlr;
        break;
    }
}
if (!$formDealer && !empty($dealersRaw)) {
    $formDealer = $dealersRaw[0];
    $formDealerId = (int)$formDealer['id'];
}

$formPackageId = (int)get('package_id', '0');
$firstPkg = $dbPackages[0] ?? ['id' => 0, 'price' => 0, 'description' => ''];
foreach ($dbPackages as $pkg) {
    if ((int)$pkg['id'] === $formPackageId) {
        $firstPkg = $pkg;
        break;
    }
}
$activeTab = get('tab', get('dealer_id') !== '' ? 'assign' : 'assigned');
if (!in_array($activeTab, ['assign', 'assigned'], true)) {
    $activeTab = 'assigned';
}

page_header('Dealer Rates', 'dealer_rates');
?>

<style>
/* ── Rate Form ─────────────────────────────────────────────────────── */
.rate-input-wrap { position: relative; display: flex; align-items: center; }
.rate-input-wrap .prefix { position: absolute; left: 11px; font-weight: 700; color: var(--muted); font-size: 13px; pointer-events: none; user-select: none; }
.rate-input-wrap input[type=number] { padding-left: 36px; font-weight: 700; font-size: 15px; }
.dealer-search { position:relative;width:100%; }
.dealer-search-input { box-sizing:border-box;width:100%;min-height:42px;padding:9px 40px 9px 12px;border:1px solid var(--line,#d7dee8);border-radius:9px;background:#fff;color:var(--ink,#1f2937);font:inherit;transition:border-color .16s,box-shadow .16s; }
.dealer-search-input::placeholder { color:#8492a6; }
.dealer-search-input:focus { outline:0;border-color:var(--brand,#4f46e5);box-shadow:0 0 0 3px rgba(79,70,229,.12); }
.dealer-search::after { position:absolute;top:50%;right:15px;width:8px;height:8px;border-right:2px solid #607087;border-bottom:2px solid #607087;content:"";pointer-events:none;transform:translateY(-70%) rotate(45deg); }
.dealer-search-list { position:absolute;z-index:40;top:calc(100% + 6px);right:0;left:0;display:none;max-height:260px;overflow-y:auto;padding:6px;border:1px solid #dce4ee;border-radius:11px;background:#fff;box-shadow:0 14px 34px rgba(24,42,67,.16); }
.dealer-search.open { z-index:110; }
.dealer-search.open .dealer-search-list { display:block; }
#assignCard:focus-within { position:relative;z-index:100;overflow:visible!important; }
.dealer-search-option { display:block;width:100%;padding:10px 11px;border:0;border-radius:8px;background:#fff;color:#26374d;text-align:left;font:inherit;font-size:13.5px;cursor:pointer; }
.dealer-search-option:hover,.dealer-search-option.active { background:#f0f4ff;color:#3730a3; }
.dealer-search-empty { padding:11px;color:#718096;font-size:13px; }
.dealer-select-native { position:absolute!important;width:1px!important;height:1px!important;margin:-1px!important;padding:0!important;overflow:hidden!important;clip:rect(0,0,0,0)!important;white-space:nowrap!important;border:0!important; }

/* ── Info pills ────────────────────────────────────────────────────── */
.info-pill {
  display: inline-flex; align-items: center; gap: 5px;
  background: #eff6ff; color: #1e40af; border-radius: 8px;
  padding: 3px 10px; font-size: 12.5px; font-weight: 600; border: 1px solid #bfdbfe;
}
.info-pill.green { background: #f0fdf4; color: #166534; border-color: #bbf7d0; }
.info-pill.gray  { background: #f1f5f9; color: #64748b; border-color: #e2e8f0; }

/* ── 3-dot dropdown ────────────────────────────────────────────────── */
.dr-wrap { position: relative; display: inline-block; }
.dr-btn {
  display: inline-flex; align-items: center; justify-content: center;
  width: 34px; height: 34px; padding: 0; border-radius: 8px;
  border: 1px solid #e2e8f0; background: #fff; color: #64748b;
  cursor: pointer; transition: all .15s; outline: none;
}
.dr-btn:hover, .dr-btn.open { background: #f1f5f9; color: #0f172a; border-color: #cbd5e1; }
.dr-pane {
  position: fixed; display: none; min-width: 160px;
  background: #fff; border: 1px solid #e2e8f0; border-radius: 12px;
  box-shadow: 0 10px 28px -5px rgba(15,23,42,.16); padding: 6px; z-index: 1050;
  animation: drFade .13s ease-out;
}
.dr-pane.open { display: block; }
@keyframes drFade { from { opacity:0; transform:translateY(-4px); } to { opacity:1; transform:translateY(0); } }
.dr-item {
  display: flex; align-items: center; gap: 10px; width: 100%; padding: 8px 12px;
  font-size: 13.5px; font-weight: 500; color: #334155; background: transparent;
  border: 0; border-radius: 8px; cursor: pointer; text-decoration: none !important;
  text-align: left; font-family: inherit; transition: background .1s, color .1s; box-sizing: border-box;
}
.dr-item .di { display: inline-flex; width: 18px; }
.dr-item:hover { background: #f8fafc; color: #0f172a; }
.dr-item.danger { color: #dc2626; }
.dr-item.danger:hover { background: #fef2f2; color: #b91c1c; }
.dr-sep { height: 1px; background: #f1f5f9; margin: 5px 0; }

/* ── Filter bar ────────────────────────────────────────────────────── */
.filter-bar { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; padding: 14px 18px; border-bottom: 1px solid var(--line-2); }
.filter-bar select { width: auto; min-width: 155px; min-height: 38px; font-size: 13.5px; }
.clr-btn { font-size: 13px; font-weight: 600; color: var(--muted); background: none; border: 1px solid var(--line); border-radius: 8px; padding: 7px 12px; cursor: pointer; font-family: inherit; }
.clr-btn:hover { background: #f8fafc; color: var(--ink); }

/* ── Saving badge ──────────────────────────────────────────────────── */
.save-badge { font-size: 11.5px; font-weight: 600; color: var(--green); background: var(--green-soft); border-radius: 999px; padding: 2px 8px; white-space: nowrap; }

/* ── Detail modal ──────────────────────────────────────────────────── */
.dr-modal-bg { display: none; position: fixed; inset: 0; background: rgba(0,0,0,.45); z-index: 1200; align-items: center; justify-content: center; }
.dr-modal-bg.open { display: flex; }
.dr-modal { background: #fff; border-radius: 18px; padding: 28px; max-width: 540px; width: calc(100% - 32px); max-height: 90vh; overflow-y: auto; box-shadow: 0 24px 48px rgba(0,0,0,.2); }
.dr-rate-row { display: flex; align-items: center; justify-content: space-between; padding: 10px 0; border-bottom: 1px solid var(--line-2); }
.dr-rate-row:last-child { border-bottom: 0; }

.dealer-rate-tabs { display:inline-flex; gap:4px; width:auto; max-width:100%; padding:3px; margin:0 0 12px; border:1px solid var(--line); border-radius:12px; background:#f8fafc; }
.dealer-rate-tab { display:flex; flex:0 0 auto; align-items:center; justify-content:center; gap:7px; min-width:130px; min-height:32px; padding:5px 10px; border-radius:9px; color:var(--muted); font-size:12px; line-height:1.2; font-weight:700; text-decoration:none; }
.dealer-rate-tab:hover { color:var(--ink); background:#fff; }
.dealer-rate-tab.active { color:#fff; background:var(--brand); box-shadow:0 2px 6px rgba(49,86,184,.2); }
.dealer-rate-tab .tab-count { padding:2px 7px; border-radius:999px; background:rgba(255,255,255,.2); font-size:11px; }
.dealer-rate-tab:not(.active) .tab-count { background:#e9eef6; color:#536176; }
.rates-mobile-list { display:none; padding:12px; gap:10px; }
.rate-mobile-card { min-width:0; padding:13px; border:1px solid var(--line); border-radius:12px; background:#fff; }
.rate-mobile-head { display:flex; align-items:center; justify-content:space-between; gap:10px; }
.rate-mobile-dealer { display:flex; align-items:center; min-width:0; gap:9px; }
.rate-mobile-dealer > div { min-width:0; }
.rate-mobile-dealer strong { display:block; overflow-wrap:anywhere; }
.rate-mobile-package { margin:12px 0; padding:10px; border-radius:9px; background:#f8fafc; }
.rate-mobile-package strong { display:block; }
.rate-mobile-values { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:8px; }
.rate-mobile-value { min-width:0; padding:9px; border:1px solid var(--line-2); border-radius:9px; }
.rate-mobile-value span { display:block; margin-bottom:4px; color:var(--muted); font-size:11px; }
.rate-mobile-value strong { display:block; overflow-wrap:anywhere; font-size:13px; }
.rate-mobile-actions { display:flex; align-items:center; gap:7px; margin-top:11px; }
.rate-mobile-actions > * { flex:1; justify-content:center; min-width:0; }
.rate-mobile-actions button { min-height:36px; padding:6px 8px; border:1px solid var(--line); border-radius:8px; background:#fff; color:var(--ink); font:inherit; font-size:12px; font-weight:650; cursor:pointer; }
.rate-mobile-actions .danger { color:#b91c1c; border-color:#fecaca; }
.rate-mobile-actions .danger:hover { background:#fef2f2; }
.rate-empty-action { margin-top:12px; }
.dealer-rate-back-btn { min-height:32px; padding:6px 9px; gap:6px; font-size:12px; text-decoration:none; }
.dealer-rate-back-btn:hover,
.dealer-rate-back-btn:focus,
.dealer-rate-back-btn:active { text-decoration:none; }
.dealer-rate-back-btn:focus-visible { outline:2px solid rgba(65,105,216,.3); outline-offset:2px; }
.dealer-rate-back-btn .ic { width:16px; height:16px; }

@media(max-width:700px) {
  .rate-input-wrap input[type=number] { max-width: 100%; }
  .page-head .actions:not(.hide-mobile) { width:auto; margin-top:0; }
  .page-head .actions:not(.hide-mobile) .btn { width:auto; min-height:34px; padding:7px 11px; flex:0 0 auto; }
  .page-head .actions:not(.hide-mobile) .dealer-rate-back-btn { min-height:32px; padding:6px 9px; font-size:12px; }
  .stats { grid-template-columns:repeat(3,minmax(0,1fr)); gap:7px; }
  .stats > :last-child:nth-child(odd) { grid-column:auto; }
  .stats .stat { min-height:0; padding:10px 8px; }
  .stats .stat .label { font-size:10px; line-height:1.2; }
  .stats .stat .value { font-size:18px; }
  .stats .stat .foot { display:none; }
  .filter-bar { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); padding:12px; }
  .filter-bar .search { grid-column:1 / -1; max-width:none !important; width:100%; }
  .filter-bar select, .filter-bar .btn, .filter-bar .clr-btn { width:100%; min-width:0; }
  .filter-bar .filter-submit { grid-column:1 / -1; justify-content:center; }
  .dealer-rate-tab { flex:1; min-width:0; flex-direction:column; gap:3px; min-height:54px; padding:7px 5px; font-size:12px; }
  .dealer-rate-tabs { display:flex; width:100%; margin-bottom:12px; }
  .grid.grid-2 { grid-template-columns:1fr; }
  .rate-assignment-form { padding:0 13px 14px !important; }
  .rate-save-row { display:block !important; }
  .rate-save-row > div:last-child { margin-top:10px; }
  .rate-save-row .btn { width:100%; justify-content:center; }
  .rate-card-head { align-items:flex-start; gap:8px; padding:13px; }
  .rate-card-head .badge { margin-left:auto; white-space:nowrap; }
}
@media(max-width:1000px) {
  .rates-desktop-table { display:none; }
  .rates-mobile-list { display:grid; }
}
@media(max-width:360px) {
  .rate-mobile-values { grid-template-columns:1fr; }
}
</style>

<div class="page-head">
  <div>
    <h1>Dealer Rates</h1>
    <p class="sub">Set and manage dealer package rates.</p>
  </div>
  <div class="actions">
    <a class="btn dealer-rate-back-btn" href="dealers.php"><?= icon('dealers') ?> All Dealers</a>
  </div>
</div>

<!-- ── Summary Cards ─────────────────────────────────────────────── -->
<div class="stats">
  <div class="stat brand">
    <span class="label">Total Dealers</span>
    <span class="value"><?= $totalDealers ?></span>
    <span class="foot">Registered partners</span>
  </div>
  <div class="stat green">
    <span class="label">Assigned Rates</span>
    <span class="value"><?= $totalAssigned ?></span>
    <span class="foot">Dealer-package pairs</span>
  </div>
  <div class="stat">
    <span class="label">Available Packages</span>
    <span class="value"><?= $totalPackages ?></span>
    <span class="foot">Active internet plans</span>
  </div>
</div>

<nav class="dealer-rate-tabs" aria-label="Dealer rate sections">
  <a class="dealer-rate-tab<?= $activeTab === 'assign' ? ' active' : '' ?>"
     href="dealer_rates.php?tab=assign<?= $formDealerId > 0 ? '&dealer_id=' . $formDealerId : '' ?>"
     <?= $activeTab === 'assign' ? 'aria-current="page"' : '' ?>>
    Assign Rate
  </a>
  <a class="dealer-rate-tab<?= $activeTab === 'assigned' ? ' active' : '' ?>"
     href="dealer_rates.php?tab=assigned" <?= $activeTab === 'assigned' ? 'aria-current="page"' : '' ?>>
    Assigned Rates <span class="tab-count"><?= number_format($totalAssigned) ?></span>
  </a>
</nav>

<!-- ── Rate Assignment Form ───────────────────────────────────────── -->
<?php if ($activeTab === 'assign'): ?>
<div class="card" id="assignCard">
  <div class="card-head">
    <?= icon('tag') ?>
    <div style="flex:1">
      <h2 style="margin:0">Assign a rate</h2>
    </div>
  </div>

  <?php if (empty($dealersRaw)): ?>
  <div class="empty" style="padding:30px 20px;text-align:center">
    <p class="muted" style="margin:0 0 12px">No dealers have been created yet. First add a dealer to assign custom rates.</p>
    <a href="dealer_form.php" class="btn primary"><?= icon('plus') ?> Add Dealer First</a>
  </div>
  <?php elseif (empty($dbPackages)): ?>
  <div class="empty" style="padding:30px 20px;text-align:center">
    <p class="muted" style="margin:0 0 12px">No active packages found in database.</p>
    <a href="packages.php" class="btn primary"><?= icon('box') ?> Create Packages First</a>
  </div>
  <?php else: ?>
  <form method="post" action="dealer_rates.php?tab=assign" class="card-body rate-assignment-form" style="padding:0 18px 18px">
    <?= csrf_field() ?>
    <?= once_field() ?>
    <input type="hidden" name="action" value="save_rate">

    <!-- Row 1: Dealer + Package selects -->
    <div class="grid grid-2" style="gap:14px;margin-bottom:14px">
      <!-- Dealer select -->
      <div class="field" style="margin:0">
        <label for="formDealerSel">Select Dealer</label>
        <select id="formDealerSel" name="dealer_id" onchange="onDealerChange(this.value)" required>
          <?php foreach ($dealersRaw as $dlr): ?>
          <option value="<?= $dlr['id'] ?>"<?= (int)$dlr['id'] === $formDealerId ? ' selected' : '' ?>>
            <?= e($dlr['name']) ?>
          </option>
          <?php endforeach; ?>
        </select>
        <div style="margin-top:6px;display:flex;gap:6px;flex-wrap:wrap">
          <span class="info-pill" id="dealerAreaPill"><?= icon('pin') ?><?= e($formDealer['area'] ?: 'General Area') ?></span>
          <span class="info-pill<?= ($formDealer['status'] ?? 'active') === 'active' ? ' green' : ' gray' ?>" id="dealerStatusPill">
            <?= ($formDealer['status'] ?? 'active') === 'active' ? '● Active' : '○ Inactive' ?>
          </span>
        </div>
      </div>

      <!-- Package select -->
      <div class="field" style="margin:0">
        <label for="formPkgSel">Select Package</label>
        <select id="formPkgSel" name="package_id" onchange="onPkgChange(this.value)" required>
          <?php foreach ($dbPackages as $pkg): ?>
          <option value="<?= $pkg['id'] ?>"
                  data-price="<?= (float)$pkg['price'] ?>"
                  data-desc="<?= e($pkg['description']) ?>"<?= (int)$pkg['id'] === (int)$firstPkg['id'] ? ' selected' : '' ?>>
            <?= e($pkg['name']) ?> — Rs. <?= number_format($pkg['price']) ?>
          </option>
          <?php endforeach; ?>
        </select>
        <div style="margin-top:6px;display:flex;gap:6px;flex-wrap:wrap">
          <span class="info-pill green" id="pkgDescPill"><?= e($firstPkg['description'] ?: 'Broadband Plan') ?></span>
          <span class="info-pill" id="pkgNormalPill">Normal: Rs. <?= number_format($firstPkg['price']) ?></span>
        </div>
      </div>
    </div>

    <!-- Row 2: Rate input + Save button -->
    <div class="grid grid-2 rate-save-row" style="gap:14px;align-items:flex-end">
      <div class="field" style="margin:0">
        <label for="formRate">Custom Dealer Rate (PKR)</label>
        <div class="rate-input-wrap">
          <span class="prefix">Rs.</span>
          <input type="number" id="formRate" name="custom_rate" value="0" min="0" step="50"
                 placeholder="Enter custom rate" style="width:100%" oninput="calcSaving()" required>
        </div>
        <div class="hint" id="savingHint" style="margin-top:5px"></div>
      </div>
      <div style="display:flex;justify-content:flex-end">
        <button type="submit" class="btn primary"
                style="min-width:190px">
          <?= icon('check') ?> Save Rate
        </button>
      </div>
    </div>

  </form>
  <?php endif; ?>
</div>
<?php endif; ?>

<!-- ── Rates Listing Card ─────────────────────────────────────────── -->
<?php if ($activeTab === 'assigned'): ?>
<div class="card">
  <div class="card-head rate-card-head">
    <?= icon('bill') ?>
    <div style="flex:1">
      <h2 style="margin:0">Assigned rates</h2>
    </div>
    <span class="badge" style="background:#eef2ff;color:#3730a3"><?= number_format($filteredAssigned) ?> of <?= number_format($totalAssigned) ?> rates</span>
  </div>

  <!-- Filters -->
  <form class="filter-bar" method="get" action="dealer_rates.php">
    <input type="hidden" name="tab" value="assigned">
    <div class="search" style="max-width:280px">
      <?= icon('search') ?>
      <input type="search" name="q" value="<?= e($rateQ) ?>" placeholder="Search dealer, package..." autocomplete="off">
    </div>
    <select name="filter_dealer_id" aria-label="Filter by dealer">
      <option value="0">All Dealers</option>
      <?php foreach ($dealersRaw as $dlr): ?>
      <option value="<?= (int)$dlr['id'] ?>" <?= $rateDealerId === (int)$dlr['id'] ? 'selected' : '' ?>><?= e($dlr['name']) ?></option>
      <?php endforeach; ?>
    </select>
    <select name="filter_pkg_id" aria-label="Filter by package">
      <option value="0">All Packages</option>
      <?php foreach ($filterPackages as $pkg): ?>
      <option value="<?= (int)$pkg['id'] ?>" <?= $ratePkgId === (int)$pkg['id'] ? 'selected' : '' ?>><?= e($pkg['name']) ?><?= empty($pkg['active']) ? ' (inactive)' : '' ?></option>
      <?php endforeach; ?>
    </select>
    <select name="sort" aria-label="Sort"><option value="dealer_asc" <?= $rateSort==='d.name ASC, p.price ASC'?'selected':'' ?>>Dealer A-Z</option><option value="dealer_desc" <?= $rateSort==='d.name DESC, p.price ASC'?'selected':'' ?>>Dealer Z-A</option><option value="pkg_asc" <?= $rateSort==='p.name ASC, d.name ASC'?'selected':'' ?>>Package</option><option value="rate_desc" <?= $rateSort==='dpr.custom_rate DESC, d.name ASC'?'selected':'' ?>>Rate high-low</option><option value="rate_asc" <?= $rateSort==='dpr.custom_rate ASC, d.name ASC'?'selected':'' ?>>Rate low-high</option></select>
    <select name="per_page" aria-label="Rates per page">
      <?php foreach ([10, 25, 50] as $pageSize): ?>
      <option value="<?= $pageSize ?>"<?= $ratePerPage === $pageSize ? ' selected' : '' ?>><?= $pageSize ?> per page</option>
      <?php endforeach; ?>
    </select>
    <button class="btn filter-submit" type="submit"><?= icon('search') ?> Apply</button>
    <?php if ($rateQ !== '' || $rateDealerId > 0 || $ratePkgId > 0): ?><a class="clr-btn" href="dealer_rates.php?tab=assigned">Clear filters</a><?php endif; ?>
  </form>

  <?php if ($filteredAssigned === 0): ?>
  <div class="empty" style="padding:40px 20px;text-align:center">
    <h3 style="margin:0 0 6px;font-size:16px"><?= ($rateQ !== '' || $rateDealerId > 0 || $ratePkgId > 0) ? 'No matching rates' : 'No rates assigned yet' ?></h3>
    <p class="small muted" style="margin:0"><?= ($rateQ !== '' || $rateDealerId > 0 || $ratePkgId > 0) ? 'Try different filters.' : 'Assign a rate to get started.' ?></p>
    <?php if ($rateQ === '' && $rateDealerId === 0 && $ratePkgId === 0): ?>
    <a class="btn primary rate-empty-action" href="dealer_rates.php?tab=assign">Assign Rate</a>
    <?php endif; ?>
  </div>
  <?php else: ?>
  <div class="table-wrap rates-desktop-table">
    <table id="ratesTable">
      <thead>
        <tr>
          <th style="min-width:200px">Dealer Name</th>
          <th style="min-width:120px">Username</th>
          <th style="min-width:160px">Package</th>
          <th style="min-width:140px">Plan / Speed</th>
          <th class="num" style="min-width:140px">Normal Price</th>
          <th class="num" style="min-width:150px">Dealer Rate</th>
          <th class="num" style="min-width:150px">Dealer Selling Price</th>
          <th class="num" style="min-width:130px">Dealer Margin</th>
          <th class="num" style="width:70px">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rateRows as $row): 
          $normal = (float)$row['normal_price'];
          $rate = (float)$row['custom_rate'];
          $saving = $normal - $rate;
          $sellingPrice = $row['selling_price'] === null ? null : (float)$row['selling_price'];
          $margin = $sellingPrice === null ? null : $sellingPrice - $rate;
        ?>
        <tr data-dealer-id="<?= $row['dealer_id'] ?>"
            data-pkg-id="<?= $row['package_id'] ?>"
            data-search="<?= strtolower(e($row['dealer_name'] . ' ' . $row['username'] . ' ' . $row['pkg_name'] . ' ' . $row['pkg_desc'] . ' ' . $row['dealer_code'])) ?>">
          <!-- Dealer -->
          <td>
            <div style="display:flex;align-items:center;gap:9px">
              <span class="avatar" style="width:32px;height:32px;font-size:11px;flex-shrink:0">
                <?= initials($row['dealer_name']) ?>
              </span>
              <div>
                <a href="dealer_view.php?id=<?= $row['dealer_id'] ?>" style="font-weight:700;color:inherit">
                  <?= e($row['dealer_name']) ?>
                </a>
                <div class="small muted"><?= e($row['dealer_code']) ?></div>
              </div>
            </div>
          </td>
          <!-- Username -->
          <td><code><?= e($row['username']) ?></code></td>
          <!-- Package -->
          <td>
            <div style="font-weight:600"><?= e($row['pkg_name']) ?></div>
          </td>
          <!-- Speed/desc -->
          <td>
            <span class="info-pill green"><?= e($row['pkg_desc'] ?: 'Broadband') ?></span>
          </td>
          <!-- Normal price -->
          <td class="num">
            <span style="color:var(--muted);font-weight:600">Rs. <?= number_format($normal) ?></span>
          </td>
          <!-- Dealer rate -->
          <td class="num">
            <div style="font-weight:800;font-size:15px;color:var(--brand)">Rs. <?= number_format($rate) ?></div>
            <?php if ($saving > 0): ?>
            <div class="save-badge" style="margin-top:2px">↓ Rs. <?= number_format($saving) ?></div>
            <?php endif; ?>
          </td>
          <td class="num">
            <?= $sellingPrice === null ? '<span class="muted">Not set</span>' : '<b>Rs. ' . number_format($sellingPrice, 2) . '</b>' ?>
          </td>
          <td class="num">
            <?php if ($margin === null): ?>
            <span class="muted">—</span>
            <?php else: ?>
            <b style="color:<?= $margin >= 0 ? 'var(--green)' : 'var(--red)' ?>">Rs. <?= number_format($margin, 2) ?></b>
            <?php endif; ?>
          </td>
          <!-- Actions -->
          <td class="num">
            <div class="dr-wrap">
              <button type="button" class="dr-btn" aria-label="Actions" onclick="toggleDrMenu(event, this)">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor">
                  <circle cx="12" cy="5" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="12" cy="19" r="2"/>
                </svg>
              </button>
              <div class="dr-pane">
                <a class="dr-item" href="dealer_view.php?id=<?= $row['dealer_id'] ?>">
                  <span class="di"><?= icon('id') ?></span> View Details
                </a>
                <button type="button" class="dr-item" onclick="closeDrMenus(); editRate(<?= $row['dealer_id'] ?>, <?= $row['package_id'] ?>)">
                  <span class="di"><?= icon('edit') ?></span> Edit Rate
                </button>
                <div class="dr-sep"></div>
                <button type="button" class="dr-item danger" onclick="closeDrMenus(); triggerDeleteRate(<?= $row['rate_id'] ?>, '<?= addslashes(e($row['dealer_name'])) ?>', '<?= addslashes(e($row['pkg_name'])) ?>')">
                  <span class="di"><?= icon('trash') ?></span> Delete Rate
                </button>
              </div>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <div class="rates-mobile-list">
    <?php foreach ($rateRows as $row):
      $normal = (float)$row['normal_price'];
      $rate = (float)$row['custom_rate'];
      $saving = $normal - $rate;
      $sellingPrice = $row['selling_price'] === null ? null : (float)$row['selling_price'];
      $margin = $sellingPrice === null ? null : $sellingPrice - $rate;
    ?>
    <article class="rate-mobile-card">
      <div class="rate-mobile-head">
        <div class="rate-mobile-dealer">
          <span class="avatar" style="width:34px;height:34px;font-size:11px;flex-shrink:0"><?= initials($row['dealer_name']) ?></span>
          <div>
            <strong><?= e($row['dealer_name']) ?></strong>
            <span class="small muted"><?= e($row['dealer_code']) ?></span>
          </div>
        </div>
        <a class="btn sm" href="dealer_view.php?id=<?= (int)$row['dealer_id'] ?>">View</a>
      </div>
      <div class="rate-mobile-package">
        <span class="small muted">Package</span>
        <strong><?= e($row['pkg_name']) ?></strong>
        <span class="small muted"><?= e($row['pkg_desc'] ?: 'Broadband') ?></span>
      </div>
      <div class="rate-mobile-values">
        <div class="rate-mobile-value">
          <span>Dealer rate</span>
          <strong style="color:var(--brand)">Rs. <?= number_format($rate) ?></strong>
          <?php if ($saving > 0): ?><span class="save-badge" style="display:inline-block;margin-top:5px">Saves Rs. <?= number_format($saving) ?></span><?php endif; ?>
        </div>
        <div class="rate-mobile-value">
          <span>Normal price</span>
          <strong>Rs. <?= number_format($normal) ?></strong>
        </div>
        <div class="rate-mobile-value">
          <span>Selling price</span>
          <strong><?= $sellingPrice === null ? 'Not set' : 'Rs. ' . number_format($sellingPrice, 2) ?></strong>
        </div>
        <div class="rate-mobile-value">
          <span>Dealer margin</span>
          <strong style="color:<?= $margin === null ? 'var(--muted)' : ($margin >= 0 ? 'var(--green)' : 'var(--red)') ?>">
            <?= $margin === null ? 'Not set' : 'Rs. ' . number_format($margin, 2) ?>
          </strong>
        </div>
      </div>
      <div class="rate-mobile-actions">
        <button type="button" onclick="editRate(<?= (int)$row['dealer_id'] ?>, <?= (int)$row['package_id'] ?>)">Edit rate</button>
        <button type="button" class="danger" onclick="triggerDeleteRate(<?= (int)$row['rate_id'] ?>, '<?= addslashes(e($row['dealer_name'])) ?>', '<?= addslashes(e($row['pkg_name'])) ?>')">Delete</button>
      </div>
    </article>
    <?php endforeach; ?>
  </div>
  <div class="report-pager-row">
    <p class="report-pager-summary">
      Showing <strong><?= number_format($ratePager['offset'] + 1) ?>–<?= number_format(min($ratePager['offset'] + count($rateRows), $filteredAssigned)) ?></strong>
      of <strong><?= number_format($filteredAssigned) ?></strong> rates
    </p>
    <div class="report-pager-links"><?= render_pagination($ratePager, 'page', 'Assigned rate pages') ?></div>
  </div>
  <?php endif; ?>
</div>
<?php endif; ?>

<!-- Hidden delete form -->
<form id="deleteRateForm" method="post" style="display:none">
  <?= csrf_field() ?>
  <?= once_field() ?>
  <input type="hidden" name="action" value="delete_rate">
  <input type="hidden" name="rate_id" id="deleteRateId" value="">
</form>

<script>
// Live database mirrors for dynamic client-side interactivity
const dealers = <?= json_encode($dealersRaw, JSON_UNESCAPED_UNICODE) ?>;
const packages = <?= json_encode($dbPackages, JSON_UNESCAPED_UNICODE) ?>;
const assignedRates = <?= json_encode($assignedMap, JSON_UNESCAPED_UNICODE) ?>;

// Build lookup maps
const dealerById = {};
dealers.forEach(d => dealerById[d.id] = d);

const pkgById = {};
packages.forEach(p => pkgById[p.id] = p);

function esc(s) { const d = document.createElement('div'); d.textContent = s; return d.innerHTML; }
function fmt(n) { return 'Rs. ' + Number(n).toLocaleString('en-PK'); }

// Form event handlers
function onDealerChange(did) {
  const d = dealerById[did];
  if (!d) return;

  const areaPill = document.getElementById('dealerAreaPill');
  if (areaPill) areaPill.innerHTML = '<?= icon('pin') ?>' + esc(d.area || 'General Area');

  const sp = document.getElementById('dealerStatusPill');
  if (sp) {
    sp.className = 'info-pill ' + (d.status === 'active' ? 'green' : 'gray');
    sp.textContent = d.status === 'active' ? '● Active' : '○ Inactive';
  }

  const pkgSel = document.getElementById('formPkgSel');
  if (pkgSel) prefillRate(did, pkgSel.value);
}

function onPkgChange(pid) {
  const pkg = pkgById[pid];
  if (!pkg) return;

  const descPill = document.getElementById('pkgDescPill');
  if (descPill) descPill.textContent = pkg.description || pkg.name;

  const normPill = document.getElementById('pkgNormalPill');
  if (normPill) normPill.textContent = 'Normal: ' + fmt(pkg.price);

  const dealerSel = document.getElementById('formDealerSel');
  if (dealerSel) prefillRate(dealerSel.value, pid);
}

function prefillRate(did, pid) {
  const pkg = pkgById[pid];
  const rateInput = document.getElementById('formRate');
  if (!rateInput) return;

  const existing = ((assignedRates[did] || {})[pid]);
  rateInput.value = (existing !== undefined) ? existing : (pkg ? pkg.price : 0);
  calcSaving();
}

function calcSaving() {
  const pkgSel = document.getElementById('formPkgSel');
  const rateInput = document.getElementById('formRate');
  if (!pkgSel || !rateInput) return;

  const pkg = pkgById[pkgSel.value];
  if (!pkg) return;

  const rate = parseFloat(rateInput.value) || 0;
  const diff = parseFloat(pkg.price) - rate;
  const hint = document.getElementById('savingHint');
  if (!hint) return;

  if (diff > 0) {
    hint.innerHTML = `<span style="color:var(--green);font-weight:600">↓ Dealer saves ${fmt(diff)} vs normal price ${fmt(pkg.price)}</span>`;
  } else if (diff < 0) {
    hint.innerHTML = `<span style="color:var(--red);font-weight:600">↑ Rate is ${fmt(-diff)} above normal retail price</span>`;
  } else {
    hint.innerHTML = `<span style="color:var(--muted)">Same as normal retail customer price</span>`;
  }
}

// Filters are backend-driven via GET form submission.

// 3-dot dropdown menu handling
function toggleDrMenu(e, btn) {
  e.stopPropagation();
  const wrap = btn.closest('.dr-wrap');
  const pane = wrap && wrap.querySelector('.dr-pane');
  if (!pane) return;
  const wasOpen = pane.classList.contains('open');
  closeDrMenus();
  if (!wasOpen) {
    pane.classList.add('open');
    btn.classList.add('open');
    const r  = btn.getBoundingClientRect();
    const pw = pane.offsetWidth || 165;
    let top  = r.bottom + 4, left = r.right - pw;
    if (top + 140 > window.innerHeight - 10) top = Math.max(10, r.top - 145);
    if (left < 10) left = 10;
    pane.style.top = top + 'px'; pane.style.left = left + 'px';
  }
}

function closeDrMenus() {
  document.querySelectorAll('.dr-pane.open').forEach(p => {
    p.classList.remove('open');
    p.style.top = p.style.left = '';
    const b = p.closest('.dr-wrap')?.querySelector('.dr-btn');
    if (b) b.classList.remove('open');
  });
}

document.addEventListener('click', e => { if (!e.target.closest('.dr-wrap')) closeDrMenus(); });
document.addEventListener('keydown', e => { if (e.key === 'Escape') closeDrMenus(); });
window.addEventListener('scroll', closeDrMenus, true);
window.addEventListener('resize', closeDrMenus);

// Open the assignment section with the selected dealer and package.
function editRate(did, pid) {
  const params = new URLSearchParams({ tab: 'assign', dealer_id: String(did), package_id: String(pid) });
  window.location.href = 'dealer_rates.php?' + params.toString() + '#assignCard';
}

// Delete rate trigger
function triggerDeleteRate(rateId, dealerName, pkgName) {
  const doSubmit = function() {
    document.getElementById('deleteRateId').value = rateId;
    document.getElementById('deleteRateForm').submit();
  };

  if (window.cfAsk) {
    window.cfAsk({
      title: 'Delete Rate Assignment?',
      text: `Remove custom rate for "${dealerName}" → "${pkgName}"? The dealer will no longer have this rate assigned.`,
      yes: 'Yes, delete',
      tone: 'danger'
    }, doSubmit);
  } else {
    if (confirm(`Remove custom rate for "${dealerName}" → "${pkgName}"?`)) {
      doSubmit();
    }
  }
}

// Initial form prefill
(function() {
  const dSel = document.getElementById('formDealerSel');
  const pSel = document.getElementById('formPkgSel');
  if (dSel && pSel) {
    const wrapper = document.createElement('div');
    wrapper.className = 'dealer-search';
    const input = document.createElement('input');
    input.className = 'dealer-search-input';
    input.type = 'search';
    input.placeholder = 'Search dealer by name';
    input.autocomplete = 'off';
    input.required = true;
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-label', 'Search dealer by name');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-expanded', 'false');
    const list = document.createElement('div');
    list.className = 'dealer-search-list';
    list.id = 'rate-dealer-options';
    list.setAttribute('role', 'listbox');
    input.setAttribute('aria-controls', list.id);
    dSel.parentNode.insertBefore(wrapper, dSel);
    wrapper.append(input, list);
    wrapper.appendChild(dSel);
    dSel.classList.add('dealer-select-native');
    dSel.removeAttribute('required');
    let matches = [];
    let activeIndex = -1;
    let hasQuery = false;
    const currentLabel = () => dSel.options[dSel.selectedIndex]?.textContent.trim() || '';
    const close = (restore = true) => {
      wrapper.classList.remove('open');
      input.setAttribute('aria-expanded', 'false');
      activeIndex = -1;
      if (restore) input.value = currentLabel();
    };
    const choose = option => {
      dSel.value = option.value;
      input.value = option.textContent.trim();
      input.setCustomValidity('');
      dSel.dispatchEvent(new Event('change', { bubbles: true }));
      close(false);
    };
    const render = query => {
      list.replaceChildren();
      const needle = query.trim().toLocaleLowerCase();
      matches = Array.from(dSel.options).filter(option => option.value && option.textContent.trim().toLocaleLowerCase().includes(needle));
      if (!matches.length) {
        const empty = document.createElement('div');
        empty.className = 'dealer-search-empty';
        empty.textContent = 'No dealers found';
        list.appendChild(empty);
        return;
      }
      matches.forEach((option, index) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'dealer-search-option';
        button.setAttribute('role', 'option');
        button.setAttribute('aria-selected', option.value === dSel.value ? 'true' : 'false');
        button.textContent = option.textContent.trim();
        button.addEventListener('mousedown', event => event.preventDefault());
        button.addEventListener('click', () => choose(option));
        list.appendChild(button);
      });
    };
    const open = query => {
      render(query);
      wrapper.classList.add('open');
      input.setAttribute('aria-expanded', 'true');
    };
    input.value = currentLabel();
    input.addEventListener('focus', () => { hasQuery = false; input.select(); open(''); });
    input.addEventListener('input', () => {
      hasQuery = true;
      dSel.value = '';
      input.setCustomValidity('Choose a dealer from the list.');
      open(input.value);
    });
    input.addEventListener('keydown', event => {
      if (event.key === 'Escape') { event.preventDefault(); close(); return; }
      if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        if (!wrapper.classList.contains('open')) open(input.value);
        activeIndex = Math.max(0, Math.min(matches.length - 1, activeIndex + (event.key === 'ArrowDown' ? 1 : -1)));
        list.querySelectorAll('.dealer-search-option').forEach((option, index) => option.classList.toggle('active', index === activeIndex));
        list.querySelector('.dealer-search-option.active')?.scrollIntoView({ block: 'nearest' });
      } else if (event.key === 'Enter' && wrapper.classList.contains('open') && hasQuery && matches.length) {
        event.preventDefault();
        choose(matches[activeIndex >= 0 ? activeIndex : 0]);
      }
    });
    input.addEventListener('blur', () => window.setTimeout(() => {
      if (!wrapper.contains(document.activeElement)) close();
    }, 100));
    onDealerChange(dSel.value);
    onPkgChange(pSel.value);
  }
})();
</script>

<?php page_footer(); ?>
