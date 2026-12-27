<?php
require __DIR__ . '/lib.php';
require_once __DIR__ . '/invoice_automation.php';
require_login();
require_admin();
check_csrf();

$id = (int)get('id', '0');
if ($id <= 0) {
    flash('Dealer ID is required.', 'error');
    redirect('dealers.php');
}

$d = one("SELECT * FROM dealers WHERE id = ?", [$id]);
if (!$d) {
    flash('Dealer not found.', 'error');
    redirect('dealers.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'save_allocations') {
    once_check("dealer_view.php?id={$id}");
    if ($d['billing_model'] !== 'manual') {
        flash('Manual allocations are only available for dealers configured for Manual billing.', 'error');
        redirect("dealer_view.php?id={$id}");
    }
    $assignedPackages = array_map('intval', array_column(
        all("SELECT package_id FROM dealer_package_rates WHERE dealer_id = ?", [$id]),
        'package_id'
    ));
    $quantities = $_POST['quantity'] ?? [];
    $errors = [];
    $values = [];
    foreach ($assignedPackages as $packageId) {
        $input = is_array($quantities) ? ($quantities[$packageId] ?? '') : '';
        $raw = is_scalar($input) ? (string)$input : '';
        $normalized = ltrim($raw, '0');
        if ($raw === '' || !ctype_digit($raw) || strlen($normalized) > 10
            || (strlen($normalized) === 10 && strcmp($normalized, '2147483647') > 0)) {
            $errors[] = 'Enter a whole number quantity from 0 to 2,147,483,647 for each assigned package.';
            break;
        }
        $values[$packageId] = (int)($normalized === '' ? '0' : $normalized);
    }
    if ($errors) {
        flash($errors[0], 'error');
    } else {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            foreach ($values as $packageId => $quantity) {
                q("INSERT INTO dealer_package_allocations (dealer_id, package_id, quantity) VALUES (?, ?, ?)
                   ON DUPLICATE KEY UPDATE quantity = VALUES(quantity), updated_at = NOW()",
                   [$id, $packageId, $quantity]);
            }
            $pdo->commit();
            try {
                $invoice = automation_generate_manual_period_invoice((int)$id);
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
                error_log('Manual dealer invoice update after allocation save failed for dealer ' . (int)$id . ': ' . $e->getMessage());
                flash('Package allocations were saved. Invoice update is queued for the next five-minute automation run.', 'success');
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
    redirect("dealer_view.php?id={$id}");
}

// Fetch live assigned packages & rates from DB
$rates = all("SELECT dpr.custom_rate, dpr.selling_price, dpr.assigned_at, p.id AS package_id, p.name AS package_name, p.price AS normal_price, p.description AS package_desc 
              FROM dealer_package_rates dpr 
              JOIN packages p ON p.id = dpr.package_id 
              WHERE dpr.dealer_id = ? 
              ORDER BY p.price ASC", [$id]);

$allocationRows = all("SELECT package_id, quantity FROM dealer_package_allocations WHERE dealer_id = ?", [$id]);
$allocationMap = [];
foreach ($allocationRows as $r) $allocationMap[(int)$r['package_id']] = (int)$r['quantity'];
$activeRows = all("SELECT package_id, COUNT(*) AS quantity FROM customers
                   WHERE dealer_id = ? AND status = 'active' AND (expiry_date IS NULL OR expiry_date >= NOW())
                   GROUP BY package_id", [$id]);
$activeMap = [];
foreach ($activeRows as $r) $activeMap[(int)$r['package_id']] = (int)$r['quantity'];
$dealerTotal = 0.0;
$totalQuantity = 0;
foreach ($rates as &$rate) {
    $rate['quantity'] = $d['billing_model'] === 'portal'
        ? ($activeMap[(int)$rate['package_id']] ?? 0)
        : ($allocationMap[(int)$rate['package_id']] ?? 0);
    $rate['package_total'] = (int)$rate['quantity'] * (float)$rate['custom_rate'];
    $dealerTotal += $rate['package_total'];
    $totalQuantity += (int)$rate['quantity'];
}
unset($rate);
$pkgCount = count($rates);

$canAccessPanelSync = panel_sync_access_allowed();
$panelConnections = [];
$masterDealerLink = null;
$dealerCustomersPreview = [];
if ($canAccessPanelSync && panel_sync_tables_ready()) {
    $panelConnections = all(
        "SELECT c.*, (SELECT COUNT(*) FROM external_panel_customer_links l WHERE l.connection_id = c.id) AS linked_customers
         FROM external_panel_connections c
         WHERE c.dealer_id = ?
         ORDER BY c.id DESC",
        [$id]
    );
    if (panel_sync_hierarchy_ready()) {
        $masterDealerLink = one(
            "SELECT dl.*, c.isp_network, c.last_sync_at AS conn_last_sync, c.last_sync_status AS conn_status
             FROM external_panel_dealer_links dl
             JOIN external_panel_connections c ON c.id = dl.connection_id
             WHERE dl.dealer_id = ? LIMIT 1",
            [$id]
        );
    }
}
$dealerCustomersPreview = all(
    "SELECT c.id, c.name, c.user_id, c.phone, c.status, c.expiry_date, p.name AS package_name
     FROM customers c
     LEFT JOIN packages p ON p.id = c.package_id
     WHERE c.dealer_id = ?
     ORDER BY c.name ASC LIMIT 25",
    [$id]
);
$totalLocalDealerCustomers = (int)val("SELECT COUNT(*) FROM customers WHERE dealer_id = ?", [$id]);

page_header($d['name'], 'dealers', 'dealers.php');
?>

<div class="page-head hide-mobile">
  <div>
    <h1><?= e($d['name']) ?></h1>
    <p class="sub">Dealer profile, credentials, and custom package rates.</p>
  </div>
  <div class="actions">
    <?php if ($canAccessPanelSync): ?><a class="btn" href="dealer_panel_sync.php?dealer_id=<?= (int)$d['id'] ?>"><?= icon('refresh') ?> ISP Panel Sync</a><?php endif; ?>
    <a class="btn" href="dealer_invoices.php?dealer_id=<?= (int)$d['id'] ?>"><?= icon('bill') ?> Invoices</a>
    <a class="btn" href="dealer_settlement.php?dealer_id=<?= (int)$d['id'] ?>"><?= icon('cash') ?> Settlements</a>
    <a class="btn" href="dealer_rates.php?dealer_id=<?= $d['id'] ?>"><?= icon('tag') ?> Manage Rates</a>
    <a class="btn primary" href="dealer_form.php?id=<?= $d['id'] ?>"><?= icon('edit') ?> Edit Dealer</a>
    <a class="btn" href="dealers.php"><?= icon('back') ?> Back</a>
  </div>
</div>

<div class="card pad" style="margin-top:20px;border-left:4px solid var(--brand)">
  <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:14px;flex-wrap:wrap">
    <div>
      <h2 style="margin:0 0 6px;font-size:16px">
        Invoice quantity comes from <?= $d['billing_model'] === 'portal' ? 'eligible active, unexpired dealer customers' : 'manual allocations' ?>
      </h2>
      <?php if ($d['billing_model'] === 'portal'): ?>
        <p class="small muted" style="margin:0">Only this dealer's active, unexpired customers are counted, package by package. Inactive, expired, and deleted customers are excluded from future counts; an already issued cumulative invoice is not automatically credited.</p>
      <?php else: ?>
        <p class="small muted" style="margin:0">You enter the quantity below for each assigned package. The dealer does not log in while portal access is disabled.</p>
      <?php endif; ?>
    </div>
    <div style="text-align:right">
      <div class="small muted">Current quantity estimate</div>
      <b><?= number_format($totalQuantity) ?> cards · <?= cur() ?> <?= money($dealerTotal) ?></b>
      <div class="small muted">Estimate only; the cumulative invoice may include earlier additions.</div>
    </div>
  </div>
</div>

<div class="grid grid-2" style="gap:20px;align-items:start">
  
  <!-- Left Column: Dealer Information -->
  <div class="card pad">
    <div style="display:flex;align-items:center;gap:14px;margin-bottom:18px;padding-bottom:14px;border-bottom:1px solid var(--line-2)">
      <span class="avatar <?= $d['status'] === 'active' ? 'active' : 'inactive' ?>" style="width:48px;height:48px;font-size:18px">
        <?= initials($d['name']) ?>
      </span>
      <div>
        <h2 style="margin:0;font-size:18px;display:flex;align-items:center;gap:8px">
          <?= e($d['name']) ?>
          <?php if ($d['status'] === 'active'): ?>
          <span class="badge active">Active</span>
          <?php else: ?>
          <span class="badge inactive">Inactive</span>
          <?php endif; ?>
        </h2>
        <div class="small muted" style="margin-top:2px">
          Internal Code: <code><?= e($d['code']) ?></code>
        </div>
      </div>
    </div>

    <dl class="info-list" style="margin-bottom:0">
      <dt>Username</dt>
      <dd><code><?= e($d['username']) ?></code></dd>

      <dt>Phone / WhatsApp</dt>
      <dd>
        <a href="tel:<?= e(format_pakistan_mobile((string)$d['phone'])) ?>" style="font-weight:600"><?= e(format_pakistan_mobile((string)$d['phone'])) ?></a>
        <?php if (!empty($d['phone'])): ?>
        <a href="https://wa.me/<?= preg_replace('/\D/', '', $d['phone']) ?>" target="_blank" class="small muted" style="margin-left:8px;color:var(--wa)">
          <?= icon('chat') ?> WhatsApp
        </a>
        <?php endif; ?>
      </dd>

      <dt>CNIC Number</dt>
      <dd><span style="font-family:monospace;font-weight:600"><?= e(format_pakistan_cnic((string)$d['cnic'])) ?></span></dd>

      <dt>Area / Address</dt>
      <dd><?= e($d['area'] ?: 'Not specified') ?></dd>

      <dt>Dealer Mode</dt>
      <dd><?= $d['billing_model'] === 'portal' ? 'Portal — quantity from eligible active customers' : 'Manual — quantity entered by admin' ?></dd>

      <dt>Registered On</dt>
      <dd><?= !empty($d['created_at']) ? date('d M Y, h:i A', strtotime($d['created_at'])) : '—' ?></dd>

      <dt>Last Updated</dt>
      <dd><?= !empty($d['updated_at']) ? date('d M Y, h:i A', strtotime($d['updated_at'])) : '—' ?></dd>
    </dl>
  </div>

  <!-- Right Column: Verification Documents -->
  <div class="card pad">
    <h3 style="margin:0 0 14px;font-size:15px;display:flex;align-items:center;gap:8px">
      <?= icon('id') ?> Identity &amp; CNIC Documents
    </h3>

    <div class="grid grid-2" style="gap:14px">
      <!-- CNIC Front -->
      <div style="border:1px solid var(--line-2);border-radius:12px;padding:12px;text-align:center;background:#fafbfc">
        <div class="small muted" style="font-weight:600;margin-bottom:8px">CNIC Front</div>
        <?php if (!empty($d['cnic_front_image']) && file_exists(__DIR__ . '/' . $d['cnic_front_image'])): ?>
          <a href="javascript:void(0)" onclick="openLightbox('dealer_document.php?id=<?= (int)$id ?>&side=front', 'CNIC Front — <?= addslashes(e($d['name'])) ?>')">
            <img src="dealer_document.php?id=<?= (int)$id ?>&amp;side=front" alt="CNIC Front" style="max-height:120px;max-width:100%;border-radius:8px;object-fit:cover;box-shadow:0 2px 6px rgba(0,0,0,0.1)">
          </a>
          <div style="margin-top:6px">
            <a href="javascript:void(0)" onclick="openLightbox('dealer_document.php?id=<?= (int)$id ?>&side=front', 'CNIC Front — <?= addslashes(e($d['name'])) ?>')" class="small" style="text-decoration:underline">View Full Image</a>
          </div>
        <?php else: ?>
          <div class="empty" style="padding:24px 8px;font-size:13px">
            No front document uploaded
          </div>
        <?php endif; ?>
      </div>

      <!-- CNIC Back -->
      <div style="border:1px solid var(--line-2);border-radius:12px;padding:12px;text-align:center;background:#fafbfc">
        <div class="small muted" style="font-weight:600;margin-bottom:8px">CNIC Back</div>
        <?php if (!empty($d['cnic_back_image']) && file_exists(__DIR__ . '/' . $d['cnic_back_image'])): ?>
          <a href="javascript:void(0)" onclick="openLightbox('dealer_document.php?id=<?= (int)$id ?>&side=back', 'CNIC Back — <?= addslashes(e($d['name'])) ?>')">
            <img src="dealer_document.php?id=<?= (int)$id ?>&amp;side=back" alt="CNIC Back" style="max-height:120px;max-width:100%;border-radius:8px;object-fit:cover;box-shadow:0 2px 6px rgba(0,0,0,0.1)">
          </a>
          <div style="margin-top:6px">
            <a href="javascript:void(0)" onclick="openLightbox('dealer_document.php?id=<?= (int)$id ?>&side=back', 'CNIC Back — <?= addslashes(e($d['name'])) ?>')" class="small" style="text-decoration:underline">View Full Image</a>
          </div>
        <?php else: ?>
          <div class="empty" style="padding:24px 8px;font-size:13px">
            No back document uploaded
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>

</div>

<!-- Assigned Package Rates Table Card -->
<div class="card" style="margin-top:20px">
  <div class="card-head">
    <div style="display:flex;align-items:center;gap:10px">
      <?= icon('tag') ?>
      <h2 style="margin:0">Assigned Package Rates</h2>
      <span class="count"><?= $pkgCount ?> plans assigned</span>
    </div>
    <a href="dealer_rates.php?dealer_id=<?= $d['id'] ?>" class="btn" style="font-size:13px;padding:6px 12px">
      <?= icon('edit') ?> Edit Rates
    </a>
  </div>

  <?php if (empty($rates)): ?>
  <div class="empty" style="padding:30px 20px;text-align:center">
    <p class="muted" style="margin:0 0 12px">No custom rates have been assigned to this dealer yet.</p>
    <a href="dealer_rates.php?dealer_id=<?= $d['id'] ?>" class="btn primary">
      <?= icon('tag') ?> Assign Package Rates Now
    </a>
  </div>
  <?php else: ?>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Package Name</th>
          <th>Plan Details</th>
          <th class="num">Normal Retail Price</th>
          <th class="num">Invoice Quantity</th>
          <th class="num">Wholesale Rate</th>
          <th class="num">Dealer Selling Price</th>
          <th class="num">Dealer Margin</th>
          <th class="num">Current Estimate</th>
          <th class="num">Savings vs ISP Retail</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rates as $p): 
          $saving = (float)$p['normal_price'] - (float)$p['custom_rate'];
          $sellingPrice = $p['selling_price'] === null ? null : (float)$p['selling_price'];
          $dealerMargin = $sellingPrice === null ? null : $sellingPrice - (float)$p['custom_rate'];
        ?>
        <tr>
          <td>
            <div style="font-weight:700;font-size:14.5px"><?= e($p['package_name']) ?></div>
          </td>
          <td>
            <span class="badge" style="background:#f1f5f9;color:#334155;border:1px solid #e2e8f0;font-weight:600">
              <?= e($p['package_desc'] ?: 'Broadband') ?>
            </span>
          </td>
          <td class="num">
            <span style="color:var(--muted);font-weight:600">Rs. <?= number_format($p['normal_price']) ?></span>
          </td>
          <td class="num">
            <b><?= (int)$p['quantity'] ?></b>
          </td>
          <td class="num">
            <div style="font-weight:800;font-size:15px;color:var(--brand)">
              Rs. <?= number_format($p['custom_rate']) ?>
            </div>
          </td>
          <td class="num"><?= $sellingPrice === null ? '<span class="muted">Not set</span>' : 'Rs. ' . number_format($sellingPrice, 2) ?></td>
          <td class="num">
            <?php if ($dealerMargin === null): ?>
            <span class="muted">—</span>
            <?php else: ?>
            <b style="color:<?= $dealerMargin >= 0 ? 'var(--green)' : 'var(--red)' ?>">Rs. <?= number_format($dealerMargin, 2) ?></b>
            <?php endif; ?>
          </td>
          <td class="num"><b><?= cur() ?> <?= money($p['package_total']) ?></b></td>
          <td class="num">
            <?php if ($saving > 0): ?>
            <span class="badge" style="background:var(--green-soft);color:var(--green);font-weight:700">
              ↓ Saves Rs. <?= number_format($saving) ?>
            </span>
            <?php elseif ($saving < 0): ?>
            <span class="badge" style="background:var(--red-soft);color:var(--red)">
              ↑ +Rs. <?= number_format(abs($saving)) ?>
            </span>
            <?php else: ?>
            <span class="badge" style="background:var(--gray-soft);color:var(--muted)">
              Same as retail
            </span>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
      <tfoot><tr><th colspan="4">Total (<?= $totalQuantity ?> packages)</th><th></th><th></th><th></th><th><?= cur() ?> <?= money($dealerTotal) ?></th><th></th></tr></tfoot>
    </table>
  </div>
  <?php endif; ?>
</div>

<?php if ($d['billing_model'] === 'manual'): ?>
<form class="card" method="post" style="margin-top:20px">
  <?= csrf_field() ?><?= once_field() ?>
  <input type="hidden" name="action" value="save_allocations">
  <div class="card-head"><div><h2>Manual Package Allocations</h2><p class="small muted" style="margin:4px 0 0">Only assigned packages are available. Enter zero for no allocation.</p></div>
    <button class="btn primary"><?= icon('check') ?> Save quantities</button></div>
  <?php if (!$rates): ?><div class="empty">Assign package rates before creating allocations.</div>
  <?php else: ?><div class="table-wrap"><table>
    <thead><tr><th>Package</th><th class="num">Dealer Rate</th><th class="num">Quantity</th><th class="num">Package Total</th></tr></thead>
    <tbody><?php foreach ($rates as $p): ?>
      <tr><td><b><?= e($p['package_name']) ?></b></td>
        <td class="num"><?= cur() ?> <?= money($p['custom_rate']) ?></td>
        <td class="num"><input type="number" name="quantity[<?= (int)$p['package_id'] ?>]" min="0" step="1" value="<?= (int)($allocationMap[(int)$p['package_id']] ?? 0) ?>" required style="max-width:130px;text-align:right"></td>
        <td class="num"><?= cur() ?> <?= money((int)($allocationMap[(int)$p['package_id']] ?? 0) * (float)$p['custom_rate']) ?></td>
      </tr>
    <?php endforeach; ?></tbody>
  </table></div><?php endif; ?>
</form>
<?php endif; ?>

<?php if ($canAccessPanelSync && panel_sync_tables_ready()): ?>
<div class="card" style="margin-top:20px">
  <div class="card-head">
    <div style="display:flex;align-items:center;gap:10px">
      <?= icon('refresh') ?>
      <h2 style="margin:0">External ISP Panel Sync</h2>
      <span class="count"><?= count($panelConnections) ?> connection(s)</span>
    </div>
    <a href="dealer_panel_sync.php?dealer_id=<?= (int)$d['id'] ?>" class="btn" style="font-size:13px;padding:6px 12px">
      <?= icon('refresh') ?> Manage Panel Sync
    </a>
  </div>
  <?php if ($masterDealerLink): ?>
  <div style="padding:14px 18px;border-bottom:1px solid var(--line-2);background:#f8fafc;display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap">
    <div>
      <b>Master Panel Link:</b> <code><?= e($masterDealerLink['external_dealer_id']) ?></code>
      <span class="small muted">· Source: <?= e(panel_sync_networks()[$masterDealerLink['isp_network']] ?? $masterDealerLink['isp_network']) ?> · Last synced <?= $masterDealerLink['last_synced_at'] ? fdt($masterDealerLink['last_synced_at']) : 'Never' ?></span>
    </div>
    <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
      <span class="badge" style="background:#eef2ff;color:#3730a3">Reported Count: <?= number_format((int)$masterDealerLink['reported_customer_count']) ?></span>
      <span class="badge active">Synced Count: <?= number_format((int)$masterDealerLink['synced_customer_count']) ?></span>
      <span class="badge pending">Local Total: <?= number_format($totalLocalDealerCustomers) ?></span>
    </div>
  </div>
  <?php endif; ?>
  <?php if (!$panelConnections): ?>
    <div class="empty" style="padding:24px 20px">
      <?= $masterDealerLink ? 'This dealer is synced via Main Client Master Panel.' : 'No dealer-specific external panel connection is configured.' ?>
      <a href="dealer_panel_sync.php?dealer_id=<?= (int)$d['id'] ?>" style="margin-left:6px;text-decoration:underline">Manage in ISP Panel Sync →</a>
    </div>
  <?php else: ?>
    <?php $psNetworks = panel_sync_networks(); $psTypes = panel_sync_types(); ?>
    <div class="table-wrap">
      <table>
        <thead><tr><th>ISP / Panel</th><th>Username / URL</th><th>Last Sync</th><th>Next Sync</th><th>Status</th><th class="num">Synced</th></tr></thead>
        <tbody>
          <?php foreach ($panelConnections as $pc): ?>
          <tr>
            <td>
              <b><?= e($psNetworks[$pc['isp_network']] ?? $pc['isp_network']) ?></b>
              <div class="small muted"><?= e($psTypes[$pc['panel_type']]['label'] ?? $pc['panel_type']) ?></div>
            </td>
            <td>
              <code><?= e($pc['username']) ?></code>
              <div class="small muted"><?= e($pc['login_url']) ?></div>
            </td>
            <td class="small"><?= $pc['last_sync_at'] ? fdt($pc['last_sync_at']) : 'Never' ?></td>
            <td class="small"><?= !empty($pc['auto_sync_enabled']) && !empty($pc['is_active']) ? ($pc['next_sync_at'] ? fdt($pc['next_sync_at']) : 'Due now') : 'Auto-sync off' ?></td>
            <td>
              <span class="badge <?= $pc['last_sync_status'] === 'success' ? 'active' : ($pc['last_sync_status'] === 'failed' ? 'expired' : 'pending') ?>">
                <?= e(ucfirst($pc['last_sync_status'])) ?>
              </span>
              <?php if (!empty($pc['last_error'])): ?><div class="small" style="color:var(--red);margin-top:3px"><?= e(mb_substr((string)$pc['last_error'], 0, 90)) ?></div><?php endif; ?>
            </td>
            <td class="num"><b><?= number_format((int)$pc['linked_customers']) ?></b></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>
<?php endif; ?>

<!-- Dealer Customers List (Strict dealer_id isolation) -->
<div class="card" style="margin-top:20px">
  <div class="card-head">
    <div style="display:flex;align-items:center;gap:10px">
      <?= icon('users') ?>
      <h2 style="margin:0">Dealer Customers</h2>
      <span class="count"><?= number_format($totalLocalDealerCustomers) ?> total</span>
    </div>
    <?php if (is_super_admin_session()): ?>
      <a href="customers.php?owner=dealer&dealer_id=<?= (int)$d['id'] ?>" class="btn" style="font-size:13px;padding:6px 12px">View All in Customers →</a>
    <?php endif; ?>
  </div>
  <?php if (!$dealerCustomersPreview): ?>
    <div class="empty" style="padding:22px">No customers linked to this dealer yet.</div>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead><tr><th>Customer</th><th>User ID</th><th>Package</th><th>Status</th><th>Expiry</th></tr></thead>
        <tbody>
          <?php foreach ($dealerCustomersPreview as $dc): ?>
          <tr>
            <td>
              <?php if (is_super_admin_session()): ?>
                <a href="customer.php?id=<?= (int)$dc['id'] ?>"><b><?= e($dc['name']) ?></b></a>
              <?php else: ?>
                <b><?= e($dc['name']) ?></b>
              <?php endif; ?>
              <div class="small muted"><?= e(format_pakistan_mobile((string)$dc['phone'])) ?></div>
            </td>
            <td><code><?= e($dc['user_id'] ?: '—') ?></code></td>
            <td><?= e($dc['package_name'] ?: '—') ?></td>
            <td><span class="badge <?= $dc['status'] === 'active' ? 'active' : 'inactive' ?>"><?= e(ucfirst($dc['status'])) ?></span></td>
            <td class="small"><?= $dc['expiry_date'] ? fdt($dc['expiry_date']) : '—' ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<!-- Lightbox Modal for CNIC Preview -->
<div id="lightboxModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.75);z-index:9999;align-items:center;justify-content:center;padding:20px" onclick="closeLightbox()">
  <div style="background:#fff;border-radius:14px;max-width:700px;width:100%;padding:18px;box-shadow:0 20px 40px rgba(0,0,0,0.3);position:relative" onclick="event.stopPropagation()">
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px">
      <h3 id="lightboxTitle" style="margin:0;font-size:16px">Document View</h3>
      <button type="button" onclick="closeLightbox()" style="border:none;background:transparent;font-size:22px;cursor:pointer;color:var(--muted)">&times;</button>
    </div>
    <div style="text-align:center">
      <img id="lightboxImg" src="" alt="CNIC Document" style="max-height:75vh;max-width:100%;border-radius:8px;object-fit:contain">
    </div>
  </div>
</div>

<script>
function openLightbox(src, title) {
  document.getElementById('lightboxImg').src = src;
  document.getElementById('lightboxTitle').textContent = title;
  const modal = document.getElementById('lightboxModal');
  modal.style.display = 'flex';
}
function closeLightbox() {
  document.getElementById('lightboxModal').style.display = 'none';
}
document.addEventListener('keydown', function(e) {
  if (e.key === 'Escape') closeLightbox();
});
</script>

<?php page_footer(); ?>
