<?php
require __DIR__ . '/lib.php';
require_once __DIR__ . '/invoice_automation.php';
require_login();
require_admin();
check_csrf();

$dealers = all("SELECT id, name, code, portal_enabled, billing_model, status FROM dealers ORDER BY name ASC");
$selectedDealerId = (int)get('dealer_id', '0');
$selectedDealer = $selectedDealerId > 0
    ? one("SELECT id, name, code, portal_enabled, billing_model, status FROM dealers WHERE id = ?", [$selectedDealerId])
    : null;
if (!$selectedDealer) {
    $selectedDealerId = 0;
}

$parseQuantity = static function ($input): ?int {
    if (!is_scalar($input)) {
        return null;
    }
    $raw = trim((string)$input);
    if ($raw === '') {
        return 0;
    }
    if (!ctype_digit($raw)) {
        return null;
    }
    $normalized = ltrim($raw, '0');
    if (strlen($normalized) > 10
        || (strlen($normalized) === 10 && strcmp($normalized, '2147483647') > 0)) {
        return null;
    }
    return (int)($normalized === '' ? '0' : $normalized);
};

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'save_allocations') {
    once_check('dealer_allocations.php');
    $dealerInput = $_POST['dealer_id'] ?? null;
    $dealerId = is_scalar($dealerInput) ? (int)$dealerInput : 0;
    $dealer = one("SELECT id, name, billing_model FROM dealers WHERE id = ?", [$dealerId]);

    if (!$dealer) {
        flash('Select a valid dealer.', 'error');
    } elseif ($dealer['billing_model'] !== 'manual') {
        flash('Manual allocations are available only for dealers configured for Manual billing.', 'error');
    } else {
        $assignedRows = all(
            "SELECT dpr.package_id, p.name AS package_name
             FROM dealer_package_rates dpr
             JOIN packages p ON p.id = dpr.package_id
             WHERE dpr.dealer_id = ?",
            [$dealerId]
        );
        $assigned = [];
        foreach ($assignedRows as $row) {
            $assigned[(int)$row['package_id']] = $row;
        }

        $submitted = $_POST['quantity'] ?? null;
        $error = '';
        $values = [];
        if (!is_array($submitted)) {
            $error = 'Package quantities are missing. Refresh the page and try again.';
        } else {
            foreach ($submitted as $packageKey => $input) {
                $packageKey = (string)$packageKey;
                if (!ctype_digit($packageKey) || !isset($assigned[(int)$packageKey])) {
                    $error = 'One or more packages are not assigned to this dealer.';
                    break;
                }
            }
        }

        if ($error === '') {
            foreach ($assigned as $packageId => $package) {
                $input = $submitted[$packageId] ?? null;
                $quantity = $parseQuantity($input);
                if ($quantity === null) {
                    $error = 'Enter a whole number quantity from 0 to 2,147,483,647 for each assigned package.';
                    break;
                }
                $values[$packageId] = $quantity;
            }
        }

        if ($error !== '') {
            flash($error, 'error');
        } else {
            $pdo = db();
            $pdo->beginTransaction();
            try {
                foreach ($values as $packageId => $quantity) {
                    q(
                        "INSERT INTO dealer_package_allocations (dealer_id, package_id, quantity)
                         VALUES (?, ?, ?)
                         ON DUPLICATE KEY UPDATE quantity = VALUES(quantity), updated_at = NOW()",
                        [$dealerId, $packageId, $quantity]
                    );
                }
                $pdo->commit();
                try {
                    $invoice = automation_generate_manual_period_invoice((int)$dealerId);
                    $delivery = $invoice ? automation_deliver_manual_invoice_now($invoice) : [];
                    if (!empty($delivery['sent'])) {
                        flash('Package allocations saved and the invoice PDF was sent to the dealer on WhatsApp.', 'success');
                    } elseif (!empty($delivery['failed']) || !empty($delivery['unsupported'])) {
                        flash('Package allocations were saved. WhatsApp delivery failed; the invoice remains in the retry queue.', 'error');
                    } elseif (!empty($delivery['pending'])) {
                        flash('Package allocations were saved. The invoice is queued for WhatsApp delivery.', 'success');
                    } else {
                        flash('Package allocations saved. No new invoice delivery was needed.', 'success');
                    }
                } catch (Throwable $e) {
                    error_log('Manual dealer invoice update after allocation save failed for dealer ' . (int)$dealerId . ': ' . $e->getMessage());
                    flash('Package allocations were saved. Invoice update is queued for the next five-minute automation run.', 'success');
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        }
    }

    redirect('dealer_allocations.php?dealer_id=' . $dealerId);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'update_allocation') {
    once_check('dealer_allocations.php');
    $allocationInput = $_POST['allocation_id'] ?? null;
    $allocationId = is_scalar($allocationInput) ? (int)$allocationInput : 0;
    $quantityInput = $_POST['quantity'] ?? null;
    $quantity = $parseQuantity($quantityInput);
    $allocation = $allocationId > 0
        ? one(
            "SELECT a.id, a.dealer_id, a.package_id, d.billing_model
             FROM dealer_package_allocations a
             JOIN dealers d ON d.id = a.dealer_id
             JOIN dealer_package_rates dpr ON dpr.dealer_id = a.dealer_id AND dpr.package_id = a.package_id
             WHERE a.id = ?",
            [$allocationId]
        )
        : null;

    if (!$allocation) {
        flash('Allocation not found or no longer assigned to this dealer.', 'error');
    } elseif ($allocation['billing_model'] !== 'manual') {
        flash('Manual allocations cannot be edited for a Portal billing dealer.', 'error');
    } elseif ($quantity === null) {
        flash('Enter a whole number quantity from 0 to 2,147,483,647.', 'error');
    } else {
        try {
            q(
                "UPDATE dealer_package_allocations
                 SET quantity = ?, updated_at = NOW()
                 WHERE id = ? AND dealer_id = ? AND package_id = ?",
                [$quantity, $allocationId, $allocation['dealer_id'], $allocation['package_id']]
            );
            try {
                $invoice = automation_generate_manual_period_invoice((int)$allocation['dealer_id']);
                $delivery = $invoice ? automation_deliver_manual_invoice_now($invoice) : [];
                if (!empty($delivery['sent'])) {
                    flash('Allocation quantity updated and the invoice PDF was sent to the dealer on WhatsApp.', 'success');
                } elseif (!empty($delivery['failed']) || !empty($delivery['unsupported'])) {
                    flash('Allocation quantity was updated. WhatsApp delivery failed; the invoice remains in the retry queue.', 'error');
                } elseif (!empty($delivery['pending'])) {
                    flash('Allocation quantity was updated. The invoice is queued for WhatsApp delivery.', 'success');
                } else {
                    flash('Allocation quantity updated. No new invoice delivery was needed.', 'success');
                }
            } catch (Throwable $e) {
                error_log('Manual dealer invoice update after allocation edit failed for dealer ' . (int)$allocation['dealer_id'] . ': ' . $e->getMessage());
                flash('Allocation quantity was updated. Invoice update is queued for the next five-minute automation run.', 'success');
            }
        } catch (PDOException $e) {
            error_log('Dealer allocation update failed: ' . $e->getMessage());
            flash('The allocation could not be updated. Please refresh and try again.', 'error');
        }
    }

    $returnDealerId = isset($allocation['dealer_id']) ? (int)$allocation['dealer_id'] : 0;
    redirect('dealer_allocations.php?filter_dealer_id=' . $returnDealerId);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'delete_allocation') {
    once_check('dealer_allocations.php');
    $allocationInput = $_POST['allocation_id'] ?? null;
    $allocationId = is_scalar($allocationInput) ? (int)$allocationInput : 0;
    $allocation = $allocationId > 0
        ? one(
            "SELECT a.id, a.dealer_id, a.package_id, d.billing_model
             FROM dealer_package_allocations a
             JOIN dealers d ON d.id = a.dealer_id
             JOIN dealer_package_rates dpr ON dpr.dealer_id = a.dealer_id AND dpr.package_id = a.package_id
             WHERE a.id = ?",
            [$allocationId]
        )
        : null;

    if (!$allocation) {
        flash('Allocation not found or no longer assigned to this dealer.', 'error');
    } elseif ($allocation['billing_model'] !== 'manual') {
        flash('Manual allocations cannot be deleted for a Portal billing dealer.', 'error');
    } else {
        try {
            $deleted = q(
                "DELETE FROM dealer_package_allocations
                 WHERE id = ? AND dealer_id = ? AND package_id = ?",
                [$allocationId, $allocation['dealer_id'], $allocation['package_id']]
            )->rowCount();
            if ($deleted === 1) {
                flash('Allocation deleted.', 'success');
            } else {
                flash('Allocation was not found or could not be deleted. Refresh and try again.', 'error');
            }
        } catch (PDOException $e) {
            error_log('Dealer allocation delete failed: ' . $e->getMessage());
            flash('The allocation could not be deleted. Please refresh and try again.', 'error');
        }
    }

    $returnDealerId = isset($allocation['dealer_id']) ? (int)$allocation['dealer_id'] : 0;
    redirect('dealer_allocations.php?filter_dealer_id=' . $returnDealerId);
}

$assignedPackages = [];
$allocationMap = [];
$activeMap = [];
if ($selectedDealer) {
    $assignedPackages = all(
        "SELECT dpr.package_id, dpr.custom_rate, p.name AS package_name, p.description AS package_desc
         FROM dealer_package_rates dpr
         JOIN packages p ON p.id = dpr.package_id
         WHERE dpr.dealer_id = ?
         ORDER BY p.price ASC, p.name ASC",
        [$selectedDealerId]
    );
    $allocationRows = all(
        "SELECT package_id, quantity FROM dealer_package_allocations WHERE dealer_id = ?",
        [$selectedDealerId]
    );
    foreach ($allocationRows as $row) {
        $allocationMap[(int)$row['package_id']] = (int)$row['quantity'];
    }
    if ($selectedDealer['billing_model'] === 'portal') {
        $activeRows = all(
            "SELECT package_id, COUNT(*) AS quantity
             FROM customers
             WHERE dealer_id = ? AND status = 'active' AND (expiry_date IS NULL OR expiry_date >= NOW())
             GROUP BY package_id",
            [$selectedDealerId]
        );
        foreach ($activeRows as $row) {
            $activeMap[(int)$row['package_id']] = (int)$row['quantity'];
        }
    }
}

$filterDealerId = (int)get('filter_dealer_id', '0');
$search = trim(get('q'));
$allocPage = q_int('page', 1, 1, 100000);
$allocPerPage = q_int('per_page', 25, 10, 100);
$allocSort = sort_pick('sort', [
    'dealer_asc' => 'd.name ASC, p.price ASC, p.name ASC',
    'dealer_desc' => 'd.name DESC, p.price ASC, p.name ASC',
    'qty_desc' => 'quantity DESC, d.name ASC',
    'total_desc' => '(quantity * dpr.custom_rate) DESC, d.name ASC',
], 'dealer_asc');
$where = [];
$args = [];
if ($filterDealerId > 0) {
    $where[] = 'd.id = ?';
    $args[] = $filterDealerId;
}
if ($search !== '') {
    $where[] = "(d.name LIKE ? ESCAPE '\\\\' OR d.code LIKE ? ESCAPE '\\\\' OR p.name LIKE ? ESCAPE '\\\\' OR p.description LIKE ? ESCAPE '\\\\')";
    $needle = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
    array_push($args, $needle, $needle, $needle, $needle);
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$baseAllocSql = "FROM dealers d
     JOIN dealer_package_rates dpr ON dpr.dealer_id = d.id
     JOIN packages p ON p.id = dpr.package_id
     LEFT JOIN dealer_package_allocations a
       ON a.dealer_id = d.id AND a.package_id = p.id
     LEFT JOIN (
         SELECT dealer_id, package_id, COUNT(*) AS quantity
         FROM customers
         WHERE status = 'active' AND (expiry_date IS NULL OR expiry_date >= NOW())
         GROUP BY dealer_id, package_id
     ) active_counts ON active_counts.dealer_id = d.id AND active_counts.package_id = p.id
     {$whereSql}";
$totRow = one("SELECT COUNT(*) AS cnt, COALESCE(SUM(q.quantity),0) AS qty, COALESCE(SUM(q.quantity * q.custom_rate),0) AS total
    FROM (
        SELECT CASE WHEN d.billing_model = 'portal' THEN COALESCE(active_counts.quantity, 0) ELSE COALESCE(a.quantity, 0) END AS quantity, dpr.custom_rate
        $baseAllocSql
    ) q", $args);
$allocTotalRows = (int)($totRow['cnt'] ?? 0);
$reportQuantity = (int)($totRow['qty'] ?? 0);
$reportTotal = (float)($totRow['total'] ?? 0);
$allocPager = page_window($allocTotalRows, $allocPage, $allocPerPage);
$reportRows = all(
    "SELECT d.id AS dealer_id, d.name AS dealer_name, d.code AS dealer_code,
            d.portal_enabled, d.billing_model, d.status AS dealer_status, p.id AS package_id,
            p.name AS package_name, dpr.custom_rate, a.id AS allocation_id,
            CASE WHEN d.billing_model = 'portal'
                 THEN COALESCE(active_counts.quantity, 0)
                 ELSE COALESCE(a.quantity, 0)
            END AS quantity
     $baseAllocSql
     ORDER BY {$allocSort}
     LIMIT {$allocPager['per_page']} OFFSET {$allocPager['offset']}",
    $args
);

page_header('Dealer Package Allocation', 'dealer_allocations');
?>

<style>
.allocation-summary { display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px;margin-bottom:20px; }
.allocation-stat { padding:18px 20px; }
.allocation-stat .label { color:var(--muted);font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.04em; }
.allocation-stat .value { color:var(--ink);font-size:23px;font-weight:800;margin-top:5px; }
.allocation-dealer-picker { display:grid;grid-template-columns:minmax(0,1fr) auto;align-items:end;gap:10px; }
.allocation-dealer-picker .field { min-width:0;margin:0; }
.allocation-dealer-picker > .btn { min-height:42px;white-space:nowrap; }
.dealer-search { position:relative;width:100%; }
.dealer-search-input { box-sizing:border-box;width:100%;min-height:42px;padding:9px 40px 9px 12px;border:1px solid var(--line,#d7dee8);border-radius:9px;background:#fff;color:var(--ink,#1f2937);font:inherit;transition:border-color .16s,box-shadow .16s; }
.dealer-search-input::placeholder { color:#8492a6; }
.dealer-search-input:focus { outline:0;border-color:var(--brand,#4f46e5);box-shadow:0 0 0 3px rgba(79,70,229,.12); }
.dealer-search::after { position:absolute;top:50%;right:15px;width:8px;height:8px;border-right:2px solid #607087;border-bottom:2px solid #607087;content:"";pointer-events:none;transform:translateY(-70%) rotate(45deg); }
.dealer-search-list { position:absolute;z-index:40;top:calc(100% + 6px);right:0;left:0;display:none;max-height:min(270px,45vh);overflow-y:auto;overscroll-behavior:contain;-webkit-overflow-scrolling:touch;padding:6px;border:1px solid #dce4ee;border-radius:11px;background:#fff;box-shadow:0 14px 34px rgba(24,42,67,.16); }
.dealer-search.open { z-index:110; }
.dealer-search.open .dealer-search-list { display:block; }
#dealerChooserCard:focus-within { position:relative;z-index:100;overflow:visible!important; }
.dealer-search-option { display:block;width:100%;padding:10px 11px;border:0;border-radius:8px;background:#fff;color:#26374d;text-align:left;font:inherit;font-size:13.5px;cursor:pointer; }
.dealer-search-option:hover,.dealer-search-option.active { background:#f0f4ff;color:#3730a3; }
.dealer-search-empty { padding:11px;color:#718096;font-size:13px; }
.dealer-select-native { position:absolute!important;width:1px!important;height:1px!important;margin:-1px!important;padding:0!important;overflow:hidden!important;clip:rect(0,0,0,0)!important;white-space:nowrap!important;border:0!important; }
.allocation-filters { display:flex;gap:8px;flex-wrap:wrap;align-items:center;padding:14px 18px;border-bottom:1px solid var(--line-2); }
.allocation-filters input[type=search] { min-width:220px; }
.allocation-filters select { width:auto;min-width:170px;min-height:38px;font-size:13.5px; }
.allocation-filters .clr-btn { font-size:13px;font-weight:600;color:var(--muted);background:none;border:1px solid var(--line);border-radius:8px;padding:7px 12px;text-decoration:none; }
.allocation-filters .clr-btn:hover { background:#f8fafc;color:var(--ink); }
.info-pill { display:inline-flex;align-items:center;background:#eff6ff;color:#1e40af;border:1px solid #bfdbfe;border-radius:8px;padding:3px 10px;font-size:12.5px;font-weight:600; }
.info-pill.green { background:#f0fdf4;color:#166534;border-color:#bbf7d0; }
.info-pill.gray { background:#f1f5f9;color:#64748b;border-color:#e2e8f0; }
.allocation-input { max-width:150px;text-align:right;font-weight:700; }
.allocation-total { white-space:nowrap;font-weight:800; }
.allocation-note { border-radius:10px;padding:12px 14px;margin:0 18px 16px;font-size:13px; }
.allocation-note.portal { background:#eff6ff;color:#1e40af;border:1px solid #bfdbfe; }
.allocation-note.manual { background:#f0fdf4;color:#166534;border:1px solid #bbf7d0; }
.allocation-save { display:flex;align-items:center;justify-content:space-between;gap:14px;padding:16px 18px;border-top:1px solid var(--line-2); }
.allocation-empty { padding:34px 20px;text-align:center; }
.allocation-overview { margin-bottom:20px;border:1px solid var(--line);border-radius:14px;background:#fff;overflow:hidden; }
.allocation-overview > summary { display:flex;align-items:center;justify-content:space-between;gap:14px;list-style:none;cursor:pointer;padding:16px 18px; }
.allocation-overview > summary::-webkit-details-marker { display:none; }
.allocation-overview > summary::after { content:'Show report';flex:0 0 auto;font-size:12px;font-weight:700;color:#1d4ed8; }
.allocation-overview[open] > summary::after { content:'Hide report'; }
.allocation-overview-content { padding:0 16px 16px; }
.dr-wrap { position:relative;display:inline-block; }
.dr-btn { display:inline-flex;align-items:center;justify-content:center;width:34px;height:34px;padding:0;border-radius:8px;border:1px solid #e2e8f0;background:#fff;color:#64748b;cursor:pointer;transition:all .15s; }
.dr-btn:hover,.dr-btn.open { background:#f1f5f9;color:#0f172a;border-color:#cbd5e1; }
.dr-pane { position:fixed;display:none;min-width:150px;background:#fff;border:1px solid #e2e8f0;border-radius:12px;box-shadow:0 10px 28px -5px rgba(15,23,42,.16);padding:6px;z-index:1050; }
.dr-pane.open { display:block; }
.dr-item { display:flex;align-items:center;gap:9px;width:100%;padding:8px 10px;font-size:13.5px;font-weight:500;color:#334155;background:transparent;border:0;border-radius:8px;cursor:pointer;text-align:left;font-family:inherit; }
.dr-item:hover { background:#f8fafc;color:#0f172a; }
.dr-item.danger { color:#dc2626; }
.dr-item.danger:hover { background:#fef2f2;color:#b91c1c; }
.dr-item .di { display:inline-flex;width:18px; }
.allocation-row-input { display:none;max-width:118px;text-align:right;font-weight:700; }
.allocation-edit-actions { display:none;gap:5px;justify-content:flex-end; }
.allocation-edit-actions .btn { padding:6px 9px;font-size:12px; }
@media(max-width:700px) {
  .allocation-summary { grid-template-columns:1fr;gap:10px; }
  .allocation-stat { padding:14px 16px; }
  .allocation-dealer-picker { grid-template-columns:minmax(0,1fr); }
  .allocation-dealer-picker > .btn { width:100%;justify-content:center; }
  .allocation-overview > summary { flex-wrap:wrap; }
  .allocation-filters input[type=search],.allocation-filters select { width:100%;min-width:0; }
  .allocation-save { align-items:stretch;flex-direction:column; }
  .allocation-save .btn { justify-content:center; }
  .allocation-edit-actions { flex-direction:column; }
  .allocation-edit-actions .btn { min-width:64px; }
}
</style>

<div class="page-head">
  <div>
    <h1>Dealer Package Allocation</h1>
    <p class="sub">Manage package quantities and review dealer allocations.</p>
  </div>
  <div class="actions">
    <a class="btn" href="dealer_rates.php"><?= icon('tag') ?> Manage Dealer Rates</a>
  </div>
</div>

<div class="card pad" id="dealerChooserCard" style="margin-bottom:20px">
  <div style="display:flex;align-items:center;gap:10px;margin-bottom:14px">
    <?= icon('dealers') ?>
    <h2 style="margin:0;font-size:16px">Choose a dealer</h2>
  </div>
  <form method="get" action="dealer_allocations.php" class="allocation-dealer-picker" id="dealerChooserForm">
    <div class="field"><label for="dealerSearchInput">Dealer</label>
    <select id="dealerChooserSelect" name="dealer_id" aria-label="Select dealer" required>
      <option value="">Choose a dealer</option>
      <?php foreach ($dealers as $dealer): ?>
      <option value="<?= (int)$dealer['id'] ?>" <?= $selectedDealerId === (int)$dealer['id'] ? 'selected' : '' ?>>
        <?= e($dealer['name']) ?>
      </option>
      <?php endforeach; ?>
    </select>
    </div>
    <button class="btn primary" type="submit"><?= icon('search') ?> Load packages</button>
  </form>
</div>

<?php if ($selectedDealer): ?>
<div class="card" style="margin-bottom:20px">
  <div class="card-head">
    <div>
      <h2 style="margin:0"><?= e($selectedDealer['name']) ?></h2>
      <p class="small muted" style="margin:4px 0 0"><?= e($selectedDealer['code']) ?> · <?= ucfirst(e($selectedDealer['billing_model'])) ?> billing · Portal access <?= !empty($selectedDealer['portal_enabled']) ? 'enabled' : 'disabled' ?></p>
    </div>
    <a class="btn" href="dealer_view.php?id=<?= $selectedDealerId ?>"><?= icon('id') ?> Dealer profile</a>
  </div>

  <?php if ($selectedDealer['billing_model'] === 'portal'): ?>
  <div class="allocation-note portal">Portal is enabled. Quantities below use active, unexpired customers only; manual allocations are not included.</div>
  <?php else: ?>
  <div class="allocation-note manual">Enter the quantity for each package. Leave it blank or enter 0 for none; saving updates the dealer's current quantities.</div>
  <?php endif; ?>

  <?php if (!$assignedPackages): ?>
  <div class="empty allocation-empty">
    <p style="margin:0 0 12px">No packages are assigned to this dealer yet.</p>
    <a class="btn primary" href="dealer_rates.php?dealer_id=<?= $selectedDealerId ?>"><?= icon('tag') ?> Assign package rates</a>
  </div>
  <?php elseif ($selectedDealer['billing_model'] === 'portal'): ?>
  <div class="table-wrap">
    <table>
      <thead><tr><th>Package</th><th>Plan Details</th><th class="num">Active Customers</th><th class="num">Dealer Rate</th><th class="num">Package Total</th></tr></thead>
      <tbody>
      <?php $portalTotal = 0.0; $portalQuantity = 0; foreach ($assignedPackages as $package):
        $quantity = $activeMap[(int)$package['package_id']] ?? 0;
        $packageTotal = $quantity * (float)$package['custom_rate'];
        $portalTotal += $packageTotal;
        $portalQuantity += $quantity;
      ?>
        <tr>
          <td><b><?= e($package['package_name']) ?></b></td>
          <td><span class="info-pill gray"><?= e($package['package_desc'] ?: 'Broadband') ?></span></td>
          <td class="num"><b><?= (int)$quantity ?></b></td>
          <td class="num"><?= cur() ?> <?= money($package['custom_rate']) ?></td>
          <td class="num"><b><?= cur() ?> <?= money($packageTotal) ?></b></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot><tr><th colspan="2">Active customer total (<?= $portalQuantity ?>)</th><th class="num"><?= $portalQuantity ?></th><th></th><th class="num"><?= cur() ?> <?= money($portalTotal) ?></th></tr></tfoot>
    </table>
  </div>
  <?php else: ?>
  <form method="post" action="dealer_allocations.php?dealer_id=<?= $selectedDealerId ?>" id="allocationForm">
    <?= csrf_field() ?><?= once_field() ?>
    <input type="hidden" name="action" value="save_allocations">
    <input type="hidden" name="dealer_id" value="<?= $selectedDealerId ?>">
    <div class="table-wrap">
      <table>
        <thead><tr><th>Package</th><th>Plan Details</th><th class="num">Dealer Rate</th><th class="num">Quantity</th><th class="num">Package Total</th></tr></thead>
        <tbody>
        <?php $manualTotal = 0.0; foreach ($assignedPackages as $package):
          $quantity = $allocationMap[(int)$package['package_id']] ?? 0;
          $packageTotal = $quantity * (float)$package['custom_rate'];
          $manualTotal += $packageTotal;
        ?>
          <tr>
            <td><b><?= e($package['package_name']) ?></b></td>
            <td><span class="info-pill gray"><?= e($package['package_desc'] ?: 'Broadband') ?></span></td>
            <td class="num"><?= cur() ?> <?= money($package['custom_rate']) ?></td>
            <td class="num">
              <input class="allocation-input" type="number" name="quantity[<?= (int)$package['package_id'] ?>]"
                     inputmode="numeric" min="0" max="2147483647" step="1" placeholder="0"
                     value="<?= $quantity > 0 ? (int)$quantity : '' ?>" data-rate="<?= e((string)$package['custom_rate']) ?>"
                     aria-label="Quantity for <?= e($package['package_name']) ?>">
            </td>
            <td class="num allocation-total" data-package-total><?= cur() ?> <?= money($packageTotal) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot>
          <tr>
            <th colspan="4">Overall allocation total</th>
            <th class="num" id="allocationGrandTotal" data-currency="<?= e(cur()) ?>"><?= cur() ?> <?= money($manualTotal) ?></th>
          </tr>
        </tfoot>
      </table>
    </div>
    <div class="allocation-save">
      <span class="small muted">Quantities must be whole numbers and cannot be negative.</span>
      <button class="btn primary" type="submit"><?= icon('check') ?> Save quantities</button>
    </div>
  </form>
  <?php endif; ?>
</div>
<?php endif; ?>

<details class="allocation-overview"<?= ($search !== '' || $filterDealerId > 0 || get('sort') !== '' || $allocPage > 1) ? ' open' : '' ?>>
  <summary>
    <div>
      <strong>Allocation overview &amp; reports</strong>
      <div class="small muted" style="margin-top:3px">Search, filter, edit, or delete existing allocations here.</div>
    </div>
    <span class="info-pill"><?= number_format($allocTotalRows) ?> package rows</span>
  </summary>
  <div class="allocation-overview-content">
<div class="allocation-summary">
  <div class="card allocation-stat"><div class="label">Package rows</div><div class="value"><?= number_format($allocTotalRows) ?></div></div>
  <div class="card allocation-stat"><div class="label">Total quantity</div><div class="value"><?= number_format($reportQuantity) ?></div></div>
  <div class="card allocation-stat"><div class="label">Allocation total</div><div class="value"><?= cur() ?> <?= money($reportTotal) ?></div></div>
</div>

<div class="card">
  <div class="card-head">
    <div><h2 style="margin:0">Dealer-wise Package Quantities</h2><p class="small muted" style="margin:4px 0 0">Portal dealers show eligible active customers; other dealers show manual allocations.</p></div>
  </div>
  <form class="allocation-filters" method="get" action="dealer_allocations.php">
    <div class="search" style="max-width:320px;flex:1">
      <?= icon('search') ?>
      <input type="search" name="q" value="<?= e($search) ?>" placeholder="Search dealer or package..." autocomplete="off">
    </div>
    <select name="filter_dealer_id" aria-label="Filter by dealer">
      <option value="0">All Dealers</option>
      <?php foreach ($dealers as $dealer): ?>
      <option value="<?= (int)$dealer['id'] ?>" <?= $filterDealerId === (int)$dealer['id'] ? 'selected' : '' ?>><?= e($dealer['name']) ?></option>
      <?php endforeach; ?>
    </select>
    <select name="sort" aria-label="Sort"><option value="dealer_asc" <?= $allocSort==='d.name ASC, p.price ASC, p.name ASC'?'selected':'' ?>>Dealer A-Z</option><option value="dealer_desc" <?= $allocSort==='d.name DESC, p.price ASC, p.name ASC'?'selected':'' ?>>Dealer Z-A</option><option value="qty_desc" <?= $allocSort==='quantity DESC, d.name ASC'?'selected':'' ?>>Quantity high-low</option><option value="total_desc" <?= $allocSort==='(quantity * dpr.custom_rate) DESC, d.name ASC'?'selected':'' ?>>Total high-low</option></select>
    <button class="btn" type="submit"><?= icon('search') ?> Filter</button>
    <?php if ($search !== '' || $filterDealerId > 0): ?><a class="clr-btn" href="dealer_allocations.php">Clear filters</a><?php endif; ?>
  </form>

  <?php if (!$reportRows): ?>
  <div class="empty allocation-empty">No assigned dealer packages match these filters.</div>
  <?php else: ?>
  <div class="table-wrap">
    <table>
      <thead><tr><th>Dealer</th><th>Package</th><th>Quantity source</th><th class="num">Quantity</th><th class="num">Dealer Rate</th><th class="num">Package Total</th><th class="num">Actions</th></tr></thead>
      <tbody>
      <?php foreach ($reportRows as $row):
        $quantity = (int)$row['quantity'];
        $packageTotal = $quantity * (float)$row['custom_rate'];
        $hasManualAllocation = $row['billing_model'] === 'manual' && !empty($row['allocation_id']);
      ?>
        <tr data-allocation-row="<?= $hasManualAllocation ? (int)$row['allocation_id'] : '' ?>"
            data-package-name="<?= e($row['package_name']) ?>" data-dealer-name="<?= e($row['dealer_name']) ?>">
          <td>
            <a href="dealer_allocations.php?dealer_id=<?= (int)$row['dealer_id'] ?>" style="font-weight:700;color:inherit"><?= e($row['dealer_name']) ?></a>
            <div class="small muted"><?= e($row['dealer_code']) ?></div>
          </td>
          <td><b><?= e($row['package_name']) ?></b></td>
          <td><span class="info-pill <?= $row['billing_model'] === 'portal' ? 'gray' : 'green' ?>"><?= $row['billing_model'] === 'portal' ? 'Eligible active customers' : 'Manual allocation' ?></span></td>
          <td class="num">
            <b class="allocation-qty-display"><?= number_format($quantity) ?></b>
            <?php if ($hasManualAllocation): ?>
            <input class="allocation-row-input" type="number" inputmode="numeric" min="0" max="2147483647" step="1"
                   placeholder="0" value="<?= $quantity > 0 ? $quantity : '' ?>" aria-label="Edit allocation quantity">
            <?php endif; ?>
          </td>
          <td class="num"><?= cur() ?> <?= money($row['custom_rate']) ?></td>
          <td class="num"><b><?= cur() ?> <?= money($packageTotal) ?></b></td>
          <td class="num">
            <?php if ($hasManualAllocation): ?>
            <div class="dr-wrap">
              <button type="button" class="dr-btn" aria-label="Allocation actions" aria-haspopup="true" onclick="toggleAllocationMenu(event, this)">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                  <circle cx="12" cy="5" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="12" cy="19" r="2"/>
                </svg>
              </button>
              <div class="dr-pane">
                <button type="button" class="dr-item" onclick="startAllocationEdit(this)"><span class="di"><?= icon('edit') ?></span>Edit</button>
                <button type="button" class="dr-item danger" onclick="triggerDeleteAllocation(<?= (int)$row['allocation_id'] ?>, this)"><span class="di"><?= icon('trash') ?></span>Delete</button>
              </div>
            </div>
            <div class="allocation-edit-actions">
              <button type="button" class="btn primary" onclick="saveAllocationEdit(this)">Save</button>
              <button type="button" class="btn" onclick="cancelAllocationEdit(this)">Cancel</button>
            </div>
            <?php else: ?>—<?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <div class="report-pager-row">
    <p class="report-pager-summary">
      Showing <strong><?= number_format($allocPager['offset'] + 1) ?>–<?= number_format(min($allocTotalRows, $allocPager['offset'] + count($reportRows))) ?></strong>
      of <strong><?= number_format($allocTotalRows) ?></strong> package rows
    </p>
    <div class="report-pager-links"><?= render_pagination($allocPager, 'page', 'Allocation report pages') ?></div>
  </div>
  <?php endif; ?>
</div>
</div>
</details>

<form id="editAllocationForm" method="post" action="dealer_allocations.php" style="display:none">
  <?= csrf_field() ?><?= once_field() ?>
  <input type="hidden" name="action" value="update_allocation">
  <input type="hidden" name="allocation_id" id="editAllocationId">
  <input type="hidden" name="quantity" id="editAllocationQuantity">
</form>
<form id="deleteAllocationForm" method="post" action="dealer_allocations.php" style="display:none">
  <?= csrf_field() ?><?= once_field() ?>
  <input type="hidden" name="action" value="delete_allocation">
  <input type="hidden" name="allocation_id" id="deleteAllocationId">
</form>

<script>
(function () {
  var form = document.getElementById('allocationForm');
  if (!form) return;
  var inputs = form.querySelectorAll('[data-rate]');
  var grandTotal = document.getElementById('allocationGrandTotal');
  var currency = grandTotal.getAttribute('data-currency');
  var formatter = new Intl.NumberFormat('en-PK', {minimumFractionDigits: 0, maximumFractionDigits: 2});
  function recalculate() {
    var total = 0;
    inputs.forEach(function (input) {
      var quantity = Math.max(0, parseInt(input.value, 10) || 0);
      var packageTotal = quantity * (parseFloat(input.getAttribute('data-rate')) || 0);
      total += packageTotal;
      var cell = input.closest('tr').querySelector('[data-package-total]');
      cell.textContent = currency + ' ' + formatter.format(packageTotal);
    });
    grandTotal.textContent = currency + ' ' + formatter.format(total);
  }
  inputs.forEach(function (input) { input.addEventListener('input', recalculate); });
})();

function toggleAllocationMenu(event, button) {
  event.stopPropagation();
  var wrapper = button.closest('.dr-wrap');
  var pane = wrapper && wrapper.querySelector('.dr-pane');
  if (!pane) return;
  var wasOpen = pane.classList.contains('open');
  closeAllocationMenus();
  if (!wasOpen) {
    pane.classList.add('open');
    button.classList.add('open');
    var rect = button.getBoundingClientRect();
    var width = pane.offsetWidth || 155;
    var top = rect.bottom + 4;
    var left = rect.right - width;
    if (top + 100 > window.innerHeight - 10) top = Math.max(10, rect.top - 105);
    if (left < 10) left = 10;
    pane.style.top = top + 'px';
    pane.style.left = left + 'px';
  }
}

function closeAllocationMenus() {
  document.querySelectorAll('.dr-pane.open').forEach(function (pane) {
    pane.classList.remove('open');
    pane.style.top = pane.style.left = '';
    var button = pane.closest('.dr-wrap').querySelector('.dr-btn');
    if (button) button.classList.remove('open');
  });
}

document.addEventListener('click', function (event) {
  if (!event.target.closest('.dr-wrap')) closeAllocationMenus();
});
document.addEventListener('keydown', function (event) {
  if (event.key === 'Escape') closeAllocationMenus();
});
window.addEventListener('scroll', closeAllocationMenus, true);
window.addEventListener('resize', closeAllocationMenus);

(function () {
  const select = document.getElementById('dealerChooserSelect');
  const form = document.getElementById('dealerChooserForm');
  if (!select || !form) return;

  const wrapper = document.createElement('div');
  wrapper.className = 'dealer-search';
  const input = document.createElement('input');
  input.id = 'dealerSearchInput';
  input.className = 'dealer-search-input';
  input.type = 'search';
  input.placeholder = 'Search dealer by name';
  input.autocomplete = 'off';
  input.required = true;
  input.setAttribute('role', 'combobox');
  input.setAttribute('aria-autocomplete', 'list');
  input.setAttribute('aria-expanded', 'false');
  input.setAttribute('aria-label', 'Search dealer by name');
  const list = document.createElement('div');
  list.className = 'dealer-search-list';
  list.id = 'allocation-dealer-options';
  list.setAttribute('role', 'listbox');
  input.setAttribute('aria-controls', list.id);
  select.parentNode.insertBefore(wrapper, select);
  wrapper.append(input, list);
  wrapper.appendChild(select);
  select.classList.add('dealer-select-native');
  select.setAttribute('aria-hidden', 'true');
  select.tabIndex = -1;
  select.removeAttribute('required');

  let matches = [];
  let activeIndex = -1;
  let hasQuery = false;
  const selectedLabel = () => select.value ? select.options[select.selectedIndex].textContent.trim() : '';
  const close = (restore = true) => {
    wrapper.classList.remove('open');
    input.setAttribute('aria-expanded', 'false');
    activeIndex = -1;
    if (restore) input.value = selectedLabel();
  };
  const choose = option => {
    select.value = option.value;
    input.value = option.textContent.trim();
    input.setCustomValidity('');
    select.dispatchEvent(new Event('change', { bubbles: true }));
    close(false);
  };
  const render = query => {
    list.replaceChildren();
    const needle = query.trim().toLocaleLowerCase();
    matches = Array.from(select.options).filter(option =>
      option.value && option.textContent.trim().toLocaleLowerCase().includes(needle)
    );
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
      button.setAttribute('aria-selected', option.value === select.value ? 'true' : 'false');
      button.textContent = option.textContent.trim();
      button.addEventListener('pointerdown', event => event.preventDefault());
      button.addEventListener('click', () => choose(option));
      list.appendChild(button);
    });
  };
  const open = query => {
    render(query);
    wrapper.classList.add('open');
    input.setAttribute('aria-expanded', 'true');
  };

  input.value = selectedLabel();
  input.addEventListener('focus', () => {
    hasQuery = false;
    if (input.value) input.select();
    open('');
  });
  input.addEventListener('input', () => {
    hasQuery = true;
    activeIndex = -1;
    select.value = '';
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
    } else if (event.key === 'Enter' && wrapper.classList.contains('open') && matches.length && (hasQuery || activeIndex >= 0)) {
      event.preventDefault();
      choose(matches[activeIndex >= 0 ? activeIndex : 0]);
    }
  });
  input.addEventListener('blur', () => window.setTimeout(() => {
    if (!wrapper.contains(document.activeElement)) close();
  }, 100));
})();

function startAllocationEdit(button) {
  var row = button.closest('tr');
  closeAllocationMenus();
  row.querySelector('.allocation-qty-display').style.display = 'none';
  var input = row.querySelector('.allocation-row-input');
  input.style.display = 'inline-block';
  row.querySelector('.dr-wrap').style.display = 'none';
  row.querySelector('.allocation-edit-actions').style.display = 'flex';
  input.focus();
}

function cancelAllocationEdit(button) {
  var row = button.closest('tr');
  row.querySelector('.allocation-row-input').style.display = 'none';
  row.querySelector('.allocation-qty-display').style.display = '';
  row.querySelector('.allocation-edit-actions').style.display = 'none';
  row.querySelector('.dr-wrap').style.display = 'inline-block';
}

function saveAllocationEdit(button) {
  var row = button.closest('tr');
  var input = row.querySelector('.allocation-row-input');
  if (!input.checkValidity()) {
    input.reportValidity();
    return;
  }
  document.getElementById('editAllocationId').value = row.getAttribute('data-allocation-row');
  document.getElementById('editAllocationQuantity').value = input.value;
  HTMLFormElement.prototype.submit.call(document.getElementById('editAllocationForm'));
}

function triggerDeleteAllocation(allocationId, button) {
  var row = button.closest('tr');
  closeAllocationMenus();
  var submit = function () {
    document.getElementById('deleteAllocationId').value = allocationId;
    HTMLFormElement.prototype.submit.call(document.getElementById('deleteAllocationForm'));
  };
  var text = 'Delete the allocation for "' + row.getAttribute('data-dealer-name') + ' → ' + row.getAttribute('data-package-name') + '"? This will not delete the dealer, package, or rate.';
  if (window.cfAsk) {
    window.cfAsk({title:'Delete package allocation?', text:text, yes:'Yes, delete', tone:'danger'}, submit);
  } else if (window.confirm(text)) {
    submit();
  }
}
</script>

<?php page_footer(); ?>
