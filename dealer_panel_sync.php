<?php
require __DIR__ . '/lib.php';
require_panel_sync_access();
check_csrf();

$tablesReady = panel_sync_tables_ready();
$hierarchyReady = panel_sync_hierarchy_ready();
$networks = panel_sync_networks();
$panelTypes = panel_sync_types();
$dealers = all("SELECT id, code, name, username, status, portal_enabled FROM dealers ORDER BY name ASC");
$packages = all("SELECT id, name, price, active FROM packages ORDER BY active DESC, price ASC, name ASC");

$filterDealerId = q_int('dealer_id', 0, 0, 2000000000);
$editId = q_int('edit', 0, 0, 2000000000);
$mapConnId = q_int('map', 0, 0, 2000000000);
$returnUrl = 'dealer_panel_sync.php' . ($filterDealerId > 0 ? '?dealer_id=' . $filterDealerId : '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$tablesReady) {
        flash('Please import database/panel_sync_setup.sql in phpMyAdmin first.', 'error');
        redirect('dealer_panel_sync.php');
    }

    $action = post('action');
    once_check($returnUrl);

    if ($action === 'save_connection') {
        $connId = ctype_digit(post('connection_id')) ? (int)post('connection_id') : 0;
        $requestedScope = post('connection_scope') === 'master' ? 'master' : 'dealer';
        if ($requestedScope === 'master' && !$hierarchyReady) {
            flash('Import database/phase3_master_panel_hierarchy.sql in phpMyAdmin before creating Main Client Master Panel connections.', 'error');
            redirect($returnUrl);
        }

        $dealerId = $requestedScope === 'master'
            ? null
            : (ctype_digit(post('dealer_id')) ? (int)post('dealer_id') : 0);
        $ispNetwork = post('isp_network');
        $panelType = post('panel_type');
        $label = mb_substr(trim(post('connection_label')), 0, 120);
        $loginUrl = trim(post('login_url'));
        $username = mb_substr(trim(post('username')), 0, 120);
        $password = (string)($_POST['password'] ?? '');
        $intervalHours = q_int('sync_interval_hours', 24, 1, 168);
        $isActive = post('is_active') ? 1 : 0;
        $autoSync = post('auto_sync_enabled') ? 1 : 0;

        $directCustUrl = trim(post('direct_customers_url'));
        $dealersUrl = trim(post('dealers_url'));
        $dealerCustUrl = trim(post('dealer_customers_url'));
        $userField = mb_substr(trim(post('username_field')), 0, 60);
        $passField = mb_substr(trim(post('password_field')), 0, 60);
        $authMode = post('auth_mode') === 'json' ? 'json' : 'form';
        $columnMapRaw = trim(post('column_map_json'));
        $columnMap = null;

        $errors = [];
        $existingConn = $connId > 0 ? one("SELECT * FROM external_panel_connections WHERE id = ?", [$connId]) : null;
        if ($connId > 0 && !$existingConn) {
            $errors[] = 'Connection record was not found.';
        }
        if ($requestedScope === 'dealer' && ($dealerId < 1 || !one("SELECT 1 FROM dealers WHERE id = ?", [$dealerId]))) {
            $errors[] = 'Select a valid dealer (or choose Main Client Master Panel scope).';
        }
        if (!isset($networks[$ispNetwork])) {
            $errors[] = 'Select a valid ISP / network.';
        }
        if (!isset($panelTypes[$panelType])) {
            $errors[] = 'Select a valid panel type.';
        }
        [$urlOk, $urlMsg] = panel_sync_validate_url($loginUrl);
        if (!$urlOk) {
            $errors[] = $urlMsg;
        }
        foreach (['Direct/Customers List URL' => $directCustUrl, 'Dealers List URL' => $dealersUrl, 'Per-Dealer Customers URL' => $dealerCustUrl] as $uLabel => $uVal) {
            if ($uVal === '') continue;
            if (!preg_match('~^(/|https?://)~i', $uVal)) {
                $errors[] = "{$uLabel} must be a full http(s) URL or a relative path starting with /.";
            } elseif (preg_match('~^https?://~i', $uVal)) {
                [$okSub, $msgSub] = panel_sync_validate_url(str_replace(['{external_dealer_id}', '{dealer_id}', '{username}'], ['1', '1', 'u'], $uVal));
                if (!$okSub) $errors[] = "{$uLabel}: {$msgSub}";
            }
        }
        if ($columnMapRaw !== '') {
            $decodedMap = json_decode($columnMapRaw, true);
            if (!is_array($decodedMap)) {
                $errors[] = 'Column Map JSON must be a valid JSON object (e.g. {"Subscriber":"external_user_id"}).';
            } else {
                $columnMap = [];
                foreach ($decodedMap as $k => $v) {
                    if (is_string($k) && is_string($v) && trim($k) !== '' && trim($v) !== '') {
                        $columnMap[trim($k)] = trim($v);
                    }
                }
            }
        }
        if ($username === '') {
            $errors[] = 'Master Panel username is required.';
        }
        if (!$existingConn && $password === '') {
            $errors[] = 'Master Panel password is required for a new connection.';
        }

        $scopeKey = $requestedScope === 'master' ? 'master' : ('dealer:' . $dealerId);
        if (!$errors) {
            $dup = $hierarchyReady
                ? one(
                    "SELECT id FROM external_panel_connections
                     WHERE scope_key = ? AND isp_network = ? AND panel_type = ? AND username = ? AND id <> ?",
                    [$scopeKey, $ispNetwork, $panelType, $username, $connId]
                )
                : one(
                    "SELECT id FROM external_panel_connections
                     WHERE dealer_id = ? AND isp_network = ? AND panel_type = ? AND username = ? AND id <> ?",
                    [$dealerId, $ispNetwork, $panelType, $username, $connId]
                );
            if ($dup) {
                $errors[] = 'A connection with the same scope, ISP network, panel type, and username already exists.';
            }
        }

        if ($errors) {
            foreach ($errors as $err) flash($err, 'error');
            redirect($connId > 0 ? "dealer_panel_sync.php?edit={$connId}" : $returnUrl);
        }

        $extra = [];
        if ($directCustUrl !== '') {
            $extra['direct_customers_url'] = $directCustUrl;
            $extra['customers_url'] = $directCustUrl;
        }
        if ($dealersUrl !== '') $extra['dealers_url'] = $dealersUrl;
        if ($dealerCustUrl !== '') $extra['dealer_customers_url'] = $dealerCustUrl;
        if ($userField !== '') $extra['username_field'] = $userField;
        if ($passField !== '') $extra['password_field'] = $passField;
        if ($authMode === 'json') $extra['auth_mode'] = 'json';
        if (!empty($columnMap)) $extra['column_map'] = $columnMap;
        $extraJson = $extra ? json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;

        if ($existingConn) {
            $passwordEnc = $password !== '' ? panel_sync_encrypt($password) : (string)$existingConn['password_enc'];
            if ($hierarchyReady) {
                q(
                    "UPDATE external_panel_connections
                     SET connection_scope = ?, dealer_id = ?, scope_key = ?, isp_network = ?, panel_type = ?, connection_label = ?,
                         login_url = ?, username = ?, password_enc = ?, extra_config_json = ?,
                         is_active = ?, auto_sync_enabled = ?, sync_interval_hours = ?
                     WHERE id = ?",
                    [
                        $requestedScope, $dealerId, $scopeKey, $ispNetwork, $panelType, $label !== '' ? $label : null,
                        $loginUrl, $username, $passwordEnc, $extraJson,
                        $isActive, $autoSync, $intervalHours, $connId,
                    ]
                );
            } else {
                q(
                    "UPDATE external_panel_connections
                     SET dealer_id = ?, isp_network = ?, panel_type = ?, connection_label = ?,
                         login_url = ?, username = ?, password_enc = ?, extra_config_json = ?,
                         is_active = ?, auto_sync_enabled = ?, sync_interval_hours = ?
                     WHERE id = ?",
                    [
                        $dealerId, $ispNetwork, $panelType, $label !== '' ? $label : null,
                        $loginUrl, $username, $passwordEnc, $extraJson,
                        $isActive, $autoSync, $intervalHours, $connId,
                    ]
                );
            }
            flash('External panel connection updated.', 'success');
        } else {
            $passwordEnc = panel_sync_encrypt($password);
            $nextSync = $autoSync ? date('Y-m-d H:i:s', time() + $intervalHours * 3600) : null;
            if ($hierarchyReady) {
                q(
                    "INSERT INTO external_panel_connections
                        (connection_scope, dealer_id, scope_key, isp_network, panel_type, connection_label, login_url, username, password_enc,
                         extra_config_json, is_active, auto_sync_enabled, sync_interval_hours, next_sync_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    [
                        $requestedScope, $dealerId, $scopeKey, $ispNetwork, $panelType, $label !== '' ? $label : null,
                        $loginUrl, $username, $passwordEnc, $extraJson,
                        $isActive, $autoSync, $intervalHours, $nextSync,
                    ]
                );
            } else {
                q(
                    "INSERT INTO external_panel_connections
                        (dealer_id, isp_network, panel_type, connection_label, login_url, username, password_enc,
                         extra_config_json, is_active, auto_sync_enabled, sync_interval_hours, next_sync_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    [
                        $dealerId, $ispNetwork, $panelType, $label !== '' ? $label : null,
                        $loginUrl, $username, $passwordEnc, $extraJson,
                        $isActive, $autoSync, $intervalHours, $nextSync,
                    ]
                );
            }
            flash('External panel connection saved. Run "Test Connection" to verify login.', 'success');
        }
        redirect($returnUrl);
    }

    if ($action === 'test_connection') {
        $connId = ctype_digit(post('connection_id')) ? (int)post('connection_id') : 0;
        [$ok, $msg] = panel_sync_test_connection($connId);
        flash(($ok ? 'Connection Test Passed: ' : 'Connection Test Failed: ') . $msg, $ok ? 'success' : 'error');
        redirect($returnUrl);
    }

    if ($action === 'manual_sync') {
        $connId = ctype_digit(post('connection_id')) ? (int)post('connection_id') : 0;
        [$ok, $msg] = panel_sync_run_connection($connId, 'manual');
        flash(($ok ? 'Sync Completed: ' : 'Sync Failed: ') . $msg, $ok ? 'success' : 'error');
        redirect($returnUrl);
    }

    if ($action === 'delete_connection') {
        $connId = ctype_digit(post('connection_id')) ? (int)post('connection_id') : 0;
        $conn = one("SELECT id, username FROM external_panel_connections WHERE id = ?", [$connId]);
        if ($conn) {
            q("DELETE FROM external_panel_connections WHERE id = ?", [$connId]);
            flash("Panel connection '{$conn['username']}' deleted (already synced dealers and customers were preserved).", 'success');
        } else {
            flash('Panel connection not found.', 'error');
        }
        redirect($returnUrl);
    }

    if ($action === 'save_package_map') {
        $connId = ctype_digit(post('connection_id')) ? (int)post('connection_id') : 0;
        $extPkg = mb_substr(trim(post('external_package_name')), 0, 150);
        $pkgId = ctype_digit(post('package_id')) ? (int)post('package_id') : 0;
        if ($connId < 1 || !one("SELECT 1 FROM external_panel_connections WHERE id = ?", [$connId])) {
            flash('Invalid panel connection.', 'error');
        } elseif ($extPkg === '' || $pkgId < 1 || !one("SELECT 1 FROM packages WHERE id = ?", [$pkgId])) {
            flash('Enter external package name and choose a local package.', 'error');
        } else {
            q(
                "INSERT INTO external_panel_package_maps (connection_id, external_package_name, package_id)
                 VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE package_id = VALUES(package_id), updated_at = NOW()",
                [$connId, $extPkg, $pkgId]
            );
            flash("Mapped '{$extPkg}' to local package.", 'success');
        }
        redirect('dealer_panel_sync.php?map=' . $connId . ($filterDealerId > 0 ? '&dealer_id=' . $filterDealerId : ''));
    }

    if ($action === 'delete_package_map') {
        $mapId = ctype_digit(post('map_id')) ? (int)post('map_id') : 0;
        $connId = ctype_digit(post('connection_id')) ? (int)post('connection_id') : 0;
        q("DELETE FROM external_panel_package_maps WHERE id = ? AND connection_id = ?", [$mapId, $connId]);
        flash('Package mapping removed.', 'success');
        redirect('dealer_panel_sync.php?map=' . $connId . ($filterDealerId > 0 ? '&dealer_id=' . $filterDealerId : ''));
    }

    if ($action === 'generate_extension_token') {
        $uid = (int)($_SESSION['user_id'] ?? 0);
        if ($uid < 1) {
            flash('Invalid admin session.', 'error');
        } else {
            $tok = bin2hex(random_bytes(32));
            q(
                "INSERT INTO api_tokens (user_id, token_hash, device, ip, last_used) VALUES (?, ?, ?, ?, NOW())",
                [$uid, hash('sha256', $tok), 'Browser Extension (NB Sync)', client_ip()]
            );
            $_SESSION['_ext_token_once'] = $tok;
            flash('Browser Extension token generated. Copy it now — it will only be shown once.', 'success');
        }
        redirect($returnUrl);
    }

    if ($action === 'revoke_extension_tokens') {
        $uid = (int)($_SESSION['user_id'] ?? 0);
        if ($uid > 0) {
            q("DELETE FROM api_tokens WHERE user_id = ? AND device = ?", [$uid, 'Browser Extension (NB Sync)']);
            unset($_SESSION['_ext_token_once']);
            flash('All Browser Extension tokens for your account have been revoked.', 'success');
        }
        redirect($returnUrl);
    }
}

$extTokenOnce = (string)($_SESSION['_ext_token_once'] ?? '');
unset($_SESSION['_ext_token_once']);
$extTokenStats = one(
    "SELECT COUNT(*) AS cnt, MAX(last_used) AS last_used FROM api_tokens WHERE user_id = ? AND device = ?",
    [(int)($_SESSION['user_id'] ?? 0), 'Browser Extension (NB Sync)']
) ?: ['cnt' => 0, 'last_used' => null];

$connections = [];
$syncedDealers = [];
$syncLogs = [];
$editConn = null;
$mapConn = null;
$packageMaps = [];
$discoveredUnmapped = [];
$dealerRatedPackages = [];
$stats = ['total' => 0, 'auto' => 0, 'direct_customers' => 0, 'synced_dealers' => 0, 'dealer_customers' => 0, 'failed' => 0];

if ($tablesReady) {
    $whereSql = $filterDealerId > 0 ? 'WHERE c.dealer_id = ?' : '';
    $whereArgs = $filterDealerId > 0 ? [$filterDealerId] : [];

    $connLinkStatsSql = $hierarchyReady
        ? "(SELECT COUNT(*) FROM external_panel_customer_links l WHERE l.connection_id = c.id AND l.owner_type = 'direct') AS direct_customers_count,
           (SELECT COUNT(*) FROM external_panel_dealer_links dl WHERE dl.connection_id = c.id) AS synced_dealers_count,
           (SELECT COUNT(*) FROM external_panel_customer_links l WHERE l.connection_id = c.id AND l.owner_type = 'dealer') AS dealer_customers_count"
        : "0 AS direct_customers_count, 0 AS synced_dealers_count,
           (SELECT COUNT(*) FROM external_panel_customer_links l WHERE l.connection_id = c.id) AS dealer_customers_count";

    $connections = all(
        "SELECT c.*, d.name AS dealer_name, d.code AS dealer_code,
                {$connLinkStatsSql},
                (SELECT COUNT(*) FROM external_panel_customer_links l WHERE l.connection_id = c.id) AS linked_customers
         FROM external_panel_connections c
         LEFT JOIN dealers d ON d.id = c.dealer_id
         {$whereSql}
         ORDER BY " . ($hierarchyReady ? "c.connection_scope ASC, " : '') . "COALESCE(d.name, '') ASC, c.id DESC",
        $whereArgs
    );

    $stats['total'] = (int)val("SELECT COUNT(*) FROM external_panel_connections");
    $stats['auto'] = (int)val("SELECT COUNT(*) FROM external_panel_connections WHERE is_active = 1 AND auto_sync_enabled = 1");
    $stats['failed'] = (int)val("SELECT COUNT(*) FROM external_panel_connections WHERE is_active = 1 AND last_sync_status = 'failed'");
    if ($hierarchyReady) {
        $stats['direct_customers'] = (int)val("SELECT COUNT(*) FROM external_panel_customer_links WHERE owner_type = 'direct'");
        $stats['synced_dealers']   = (int)val("SELECT COUNT(*) FROM external_panel_dealer_links");
        $stats['dealer_customers'] = (int)val("SELECT COUNT(*) FROM external_panel_customer_links WHERE owner_type = 'dealer'");

        $dealerLinkWhere = $filterDealerId > 0 ? 'WHERE dl.dealer_id = ?' : '';
        $syncedDealers = all(
            "SELECT dl.*, d.name AS local_dealer_name, d.code AS local_dealer_code, d.username AS local_dealer_username, d.status AS local_dealer_status,
                    c.isp_network, c.login_url,
                    (SELECT COUNT(*) FROM customers cust WHERE cust.dealer_id = dl.dealer_id) AS local_total_customers
             FROM external_panel_dealer_links dl
             JOIN dealers d ON d.id = dl.dealer_id
             JOIN external_panel_connections c ON c.id = dl.connection_id
             {$dealerLinkWhere}
             ORDER BY d.name ASC",
            $whereArgs
        );
    } else {
        $stats['dealer_customers'] = (int)val("SELECT COUNT(*) FROM external_panel_customer_links");
    }

    if ($editId > 0) {
        $editConn = one("SELECT * FROM external_panel_connections WHERE id = ?", [$editId]);
        if (!$editConn) {
            flash('Selected connection was not found.', 'error');
        }
    }

    if ($mapConnId > 0) {
        $mapConn = one(
            "SELECT c.*, d.name AS dealer_name
             FROM external_panel_connections c
             LEFT JOIN dealers d ON d.id = c.dealer_id
             WHERE c.id = ?",
            [$mapConnId]
        );
        if ($mapConn) {
            $packageMaps = all(
                "SELECT m.*, p.name AS local_package_name, p.price AS local_price
                 FROM external_panel_package_maps m
                 JOIN packages p ON p.id = m.package_id
                 WHERE m.connection_id = ?
                 ORDER BY m.external_package_name ASC",
                [$mapConnId]
            );
            if (!empty($mapConn['dealer_id'])) {
                foreach (all("SELECT package_id FROM dealer_package_rates WHERE dealer_id = ?", [(int)$mapConn['dealer_id']]) as $r) {
                    $dealerRatedPackages[(int)$r['package_id']] = true;
                }
            }
            $latestDetails = val(
                "SELECT details_json FROM external_panel_sync_logs
                 WHERE connection_id = ? AND details_json IS NOT NULL
                 ORDER BY id DESC LIMIT 1",
                [$mapConnId]
            );
            if ($latestDetails) {
                $decoded = json_decode((string)$latestDetails, true);
                if (!empty($decoded['unmapped_pkg']) && is_array($decoded['unmapped_pkg'])) {
                    $discoveredUnmapped = array_keys($decoded['unmapped_pkg']);
                }
            }
        }
    }

    $logWhere = $filterDealerId > 0 ? 'WHERE l.dealer_id = ?' : '';
    $syncLogs = all(
        "SELECT l.*, d.name AS dealer_name, c.isp_network, c.panel_type, c.username AS panel_username"
        . ($hierarchyReady ? ", c.connection_scope" : "") . "
         FROM external_panel_sync_logs l
         JOIN external_panel_connections c ON c.id = l.connection_id
         LEFT JOIN dealers d ON d.id = l.dealer_id
         {$logWhere}
         ORDER BY l.id DESC
         LIMIT 30",
        $whereArgs
    );
}

$formExtra = [];
if ($editConn && !empty($editConn['extra_config_json'])) {
    $decodedExtra = json_decode((string)$editConn['extra_config_json'], true);
    if (is_array($decodedExtra)) $formExtra = $decodedExtra;
}
$formScope = $editConn
    ? ($editConn['connection_scope'] ?? (!empty($editConn['dealer_id']) ? 'dealer' : 'master'))
    : ($hierarchyReady && $filterDealerId === 0 ? 'master' : 'dealer');
$formDealerId = $editConn ? (int)($editConn['dealer_id'] ?? 0) : ($filterDealerId > 0 ? $filterDealerId : 0);
$formNetwork = $editConn['isp_network'] ?? 'national_broadband';
$formPanelType = $editConn['panel_type'] ?? 'nb_master_panel';

page_header('External ISP Panel Sync', 'dealer_panel_sync', 'dealers.php');
?>

<style>
.ps-status { display:inline-flex;align-items:center;gap:5px;padding:3px 9px;border-radius:999px;font-size:11.5px;font-weight:700;white-space:nowrap; }
.ps-ok { background:var(--green-soft);color:var(--green); }
.ps-partial { background:var(--amber-soft);color:var(--amber); }
.ps-failed { background:var(--red-soft);color:var(--red); }
.ps-neutral { background:var(--gray-soft);color:var(--muted); }
.ps-running { background:#dbeafe;color:#1d4ed8; }
.ps-master { background:#eef2ff;color:#3730a3; }
.ps-actions { display:flex;flex-wrap:wrap;gap:6px;justify-content:flex-end; }
.ps-actions .btn { min-height:32px;padding:5px 10px;font-size:12.5px; }
.ps-url { max-width:240px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;display:inline-block;vertical-align:bottom; }
.ps-adv { margin-top:12px;border:1px solid var(--line-2);border-radius:10px;padding:10px 14px;background:#fafbfc; }
.ps-adv summary { cursor:pointer;font-weight:600;font-size:13.5px;color:var(--ink-2); }
.ps-setup-box { border-left:4px solid var(--amber);background:#fffbeb;padding:18px 20px;border-radius:14px;margin-bottom:20px;border-top:1px solid #fde68a;border-right:1px solid #fde68a;border-bottom:1px solid #fde68a; }
</style>

<div class="page-head">
  <div>
    <h1>External ISP Panel Integration</h1>
    <p class="sub">Master Panel Hierarchy Sync: Main Client Direct Customers → Sub-Dealers → Reported Counts → Dealer Customers (24h Auto-Sync).</p>
  </div>
  <div class="actions">
    <a class="btn" href="dealers.php"><?= icon('dealers') ?> All Dealers</a>
    <?php if (is_super_admin_session()): ?>
      <a class="btn" href="customers.php?owner=direct"><?= icon('users') ?> Direct Customers</a>
    <?php endif; ?>
    <?php if ($filterDealerId > 0): ?>
      <a class="btn" href="dealer_view.php?id=<?= $filterDealerId ?>"><?= icon('id') ?> Dealer Profile</a>
    <?php endif; ?>
  </div>
</div>

<?php if (!$tablesReady): ?>
  <div class="ps-setup-box">
    <h2 style="margin:0 0 8px;color:#92400e">Manual Database Setup Required (Phase 1)</h2>
    <p style="margin:0 0 8px;color:#78350f">
      Per system rules, no SQL tables are created automatically. Run <code>database/panel_sync_setup.sql</code> and then <code>database/phase3_master_panel_hierarchy.sql</code> in <b>phpMyAdmin</b> on <code><?= e($GLOBALS['CONFIG']['db_name'] ?? 'isp_billing_db') ?></code>.
    </p>
    <a href="dealer_panel_sync.php" class="btn primary"><?= icon('refresh') ?> Re-check Database Tables</a>
  </div>
<?php else: ?>

<?php if (!$hierarchyReady): ?>
  <div class="ps-setup-box">
    <h2 style="margin:0 0 8px;color:#92400e">Phase 3 SQL Update Required for Master Panel Hierarchy</h2>
    <p style="margin:0 0 8px;color:#78350f">
      Your Phase 1 tables exist, but Phase 3 Master Panel hierarchy columns &amp; <code>external_panel_dealer_links</code> are not imported yet.
      To enable <b>Main Client Master Panel → Direct Customers → Sub-Dealers → Dealer Customers</b>, import <code>database/phase3_master_panel_hierarchy.sql</code> in <b>phpMyAdmin</b> on <code><?= e($GLOBALS['CONFIG']['db_name'] ?? 'isp_billing_db') ?></code>.
    </p>
    <a href="dealer_panel_sync.php" class="btn primary"><?= icon('refresh') ?> Re-check Hierarchy Tables</a>
  </div>
<?php endif; ?>

<!-- Summary Cards -->
<div class="stats">
  <div class="stat brand">
    <span class="label">Panel Connections</span>
    <span class="value"><?= number_format($stats['total']) ?></span>
    <span class="foot"><?= number_format($stats['auto']) ?> auto-sync (24h)</span>
  </div>
  <div class="stat green">
    <span class="label">Direct Synced Customers</span>
    <span class="value"><?= number_format($stats['direct_customers']) ?></span>
    <span class="foot">Main client (unassigned)</span>
  </div>
  <div class="stat">
    <span class="label">Synced Sub-Dealers</span>
    <span class="value"><?= number_format($stats['synced_dealers']) ?></span>
    <span class="foot">Linked from Master Panel</span>
  </div>
  <div class="stat">
    <span class="label">Dealer Synced Customers</span>
    <span class="value"><?= number_format($stats['dealer_customers']) ?></span>
    <span class="foot">Strictly isolated per dealer</span>
  </div>
  <div class="stat <?= $stats['failed'] > 0 ? 'red' : '' ?>">
    <span class="label">Failed Connections</span>
    <span class="value"><?= number_format($stats['failed']) ?></span>
    <span class="foot">Check credentials / structure</span>
  </div>
</div>

<!-- Package Mapping Card (when ?map=connection_id) -->
<?php if ($mapConn): ?>
<div class="card pad" style="border-left:4px solid var(--brand)">
  <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:14px">
    <div>
      <h2 style="margin:0">Package Mapping — <?= e(!empty($mapConn['dealer_name']) ? $mapConn['dealer_name'] : 'Main Client Master Panel') ?> (<?= e($mapConn['username']) ?>)</h2>
      <div class="small muted">Map external ISP panel package names to local packages. Direct customers assign directly; dealer customers require a matching rate in Dealer Rates.</div>
    </div>
    <a class="btn" href="<?= e($returnUrl) ?>">Close Mapping</a>
  </div>

  <?php if ($discoveredUnmapped): ?>
    <div class="notice" style="margin-bottom:14px">
      <?= icon('tag') ?>
      <div>
        <b>Unmapped packages seen in last sync:</b>
        <?= implode(', ', array_map(fn($n) => '<code>' . e($n) . '</code>', $discoveredUnmapped)) ?>
      </div>
    </div>
  <?php endif; ?>

  <form method="post" action="<?= e($returnUrl) ?>" class="grid grid-3" style="gap:12px;align-items:end;margin-bottom:16px">
    <?= csrf_field() ?><?= once_field() ?>
    <input type="hidden" name="action" value="save_package_map">
    <input type="hidden" name="connection_id" value="<?= (int)$mapConn['id'] ?>">
    <div class="field" style="margin:0">
      <label for="extPkgName">External Panel Package Name *</label>
      <input type="text" id="extPkgName" name="external_package_name" list="discoveredPkgList" placeholder="e.g. 20 Mbps Fiber" required>
      <datalist id="discoveredPkgList">
        <?php foreach ($discoveredUnmapped as $unm): ?><option value="<?= e($unm) ?>"><?php endforeach; ?>
      </datalist>
    </div>
    <div class="field" style="margin:0">
      <label for="localPkgId">Local Package *</label>
      <select id="localPkgId" name="package_id" required>
        <option value="">— Select Local Package —</option>
        <?php foreach ($packages as $p): ?>
          <option value="<?= (int)$p['id'] ?>">
            <?= e($p['name']) ?> (<?= cur() ?> <?= money($p['price']) ?>)<?= !empty($mapConn['dealer_id']) ? (isset($dealerRatedPackages[(int)$p['id']]) ? ' ✓ Dealer Rate Set' : ' — No Dealer Rate') : '' ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <button type="submit" class="btn primary" style="width:100%"><?= icon('check') ?> Save Mapping</button>
    </div>
  </form>

  <?php if ($packageMaps): ?>
  <div class="table-wrap">
    <table>
      <thead><tr><th>External Package Name</th><th>Mapped Local Package</th><?php if (!empty($mapConn['dealer_id'])): ?><th>Dealer Rate Status</th><?php endif; ?><th class="num">Action</th></tr></thead>
      <tbody>
        <?php foreach ($packageMaps as $pm): ?>
        <tr>
          <td><code><?= e($pm['external_package_name']) ?></code></td>
          <td><b><?= e($pm['local_package_name']) ?></b> <span class="small muted">(<?= cur() ?> <?= money($pm['local_price']) ?>)</span></td>
          <?php if (!empty($mapConn['dealer_id'])): ?>
          <td>
            <?php if (isset($dealerRatedPackages[(int)$pm['package_id']])): ?>
              <span class="ps-status ps-ok">Dealer rate active</span>
            <?php else: ?>
              <a class="ps-status ps-partial" href="dealer_rates.php?dealer_id=<?= (int)$mapConn['dealer_id'] ?>">Set rate in Dealer Rates →</a>
            <?php endif; ?>
          </td>
          <?php endif; ?>
          <td class="num">
            <form method="post" action="<?= e($returnUrl) ?>" class="inline" data-confirm="Remove package mapping?">
              <?= csrf_field() ?><?= once_field() ?>
              <input type="hidden" name="action" value="delete_package_map">
              <input type="hidden" name="connection_id" value="<?= (int)$mapConn['id'] ?>">
              <input type="hidden" name="map_id" value="<?= (int)$pm['id'] ?>">
              <button type="submit" class="btn danger" style="min-height:30px;padding:4px 10px;font-size:12px">Remove</button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php else: ?>
    <div class="small muted">No package mappings configured for this connection yet.</div>
  <?php endif; ?>
</div>
<?php endif; ?>

<!-- Add / Edit Connection Form -->
<div class="card pad">
  <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:14px">
    <div>
      <h2 style="margin:0"><?= $editConn ? 'Edit External Panel Connection' : 'Add Master Panel / Dealer Panel Connection' ?></h2>
      <div class="small muted">Choose <b>Main Client Master Panel</b> to sync Direct Customers + Sub-Dealers + Dealer Customers top-down, or link a single dealer panel.</div>
    </div>
    <?php if ($editConn): ?>
      <a class="btn" href="<?= e($returnUrl) ?>">Cancel Edit</a>
    <?php endif; ?>
  </div>

  <form method="post" action="<?= e($returnUrl) ?>">
    <?= csrf_field() ?><?= once_field() ?>
    <input type="hidden" name="action" value="save_connection">
    <input type="hidden" name="connection_id" value="<?= $editConn ? (int)$editConn['id'] : 0 ?>">

    <div class="grid grid-3" style="gap:0 16px">
      <div class="field">
        <label for="psScope">Connection Scope <span style="color:var(--red)">*</span></label>
        <select id="psScope" name="connection_scope" required>
          <?php if ($hierarchyReady): ?>
            <option value="master" <?= $formScope === 'master' ? 'selected' : '' ?>>Main Client Master Panel (Full Hierarchy)</option>
          <?php endif; ?>
          <option value="dealer" <?= $formScope !== 'master' ? 'selected' : '' ?>>Single Dealer Panel</option>
        </select>
        <div class="hint"><?= $hierarchyReady ? 'Master Panel imports Direct Customers, Sub-Dealers, Counts & Dealer Customers.' : 'Import phase3 SQL to unlock Master Panel scope.' ?></div>
      </div>

      <div class="field" id="psDealerWrap">
        <label for="psDealer">Dealer <span style="color:var(--red)">*</span></label>
        <select id="psDealer" name="dealer_id">
          <option value="">— Select Dealer —</option>
          <?php foreach ($dealers as $dlr): ?>
            <option value="<?= (int)$dlr['id'] ?>" <?= $formDealerId === (int)$dlr['id'] ? 'selected' : '' ?>>
              <?= e($dlr['name']) ?> (<?= e($dlr['code']) ?>)
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="field">
        <label for="psNetwork">ISP / Network <span style="color:var(--red)">*</span></label>
        <select id="psNetwork" name="isp_network" required>
          <?php foreach ($networks as $nKey => $nLabel): ?>
            <option value="<?= e($nKey) ?>" <?= $formNetwork === $nKey ? 'selected' : '' ?>><?= e($nLabel) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="field">
        <label for="psPanelType">Panel Selection <span style="color:var(--red)">*</span></label>
        <select id="psPanelType" name="panel_type" required>
          <?php foreach ($panelTypes as $pKey => $pMeta): ?>
            <option value="<?= e($pKey) ?>" data-network="<?= e($pMeta['network']) ?>" <?= $formPanelType === $pKey ? 'selected' : '' ?>>
              <?= e($pMeta['label']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="field span-2">
        <label for="psUrl">Master Panel Login URL <span style="color:var(--red)">*</span></label>
        <input type="text" id="psUrl" name="login_url" value="<?= e($editConn['login_url'] ?? '') ?>" placeholder="https://portal.example-isp.com/login" required maxlength="500">
        <div class="hint">Exact URL where the Master Panel login form is hosted (http:// or https://).</div>
      </div>

      <div class="field">
        <label for="psLabel">Connection Label <span class="muted">(optional)</span></label>
        <input type="text" id="psLabel" name="connection_label" value="<?= e($editConn['connection_label'] ?? '') ?>" placeholder="e.g. National Broadband Main Account" maxlength="120">
      </div>

      <div class="field">
        <label for="psUser">Master Panel Username <span style="color:var(--red)">*</span></label>
        <input type="text" id="psUser" name="username" value="<?= e($editConn['username'] ?? '') ?>" autocomplete="off" required maxlength="120">
      </div>

      <div class="field">
        <label for="psPass">Master Panel Password <?= $editConn ? '<span class="muted">(leave blank to keep saved)</span>' : '<span style="color:var(--red)">*</span>' ?></label>
        <input type="password" id="psPass" name="password" autocomplete="new-password" placeholder="••••••••" <?= $editConn ? '' : 'required' ?>>
      </div>

      <div class="field">
        <label for="psInterval">Sync Interval (Hours)</label>
        <input type="number" id="psInterval" name="sync_interval_hours" min="1" max="168" value="<?= (int)($editConn['sync_interval_hours'] ?? 24) ?>">
        <div class="hint">Default: 24 hours automatic background sync.</div>
      </div>
    </div>

    <div style="display:flex;gap:20px;flex-wrap:wrap;margin:4px 0 8px">
      <label class="check">
        <input type="checkbox" name="auto_sync_enabled" value="1" <?= !$editConn || !empty($editConn['auto_sync_enabled']) ? 'checked' : '' ?>>
        Automatic 24-hour sync enabled
      </label>
      <label class="check">
        <input type="checkbox" name="is_active" value="1" <?= !$editConn || !empty($editConn['is_active']) ? 'checked' : '' ?>>
        Connection active
      </label>
    </div>

    <details class="ps-adv"<?= $formExtra ? ' open' : '' ?>>
      <summary>Advanced Panel Overrides (Optional — Hierarchy Endpoints, Login Fields &amp; Column Map)</summary>
      <div class="grid grid-3" style="gap:0 16px;margin-top:12px">
        <div class="field">
          <label for="psDirectUrl">Direct Customers URL / Path</label>
          <input type="text" id="psDirectUrl" name="direct_customers_url" value="<?= e($formExtra['direct_customers_url'] ?? $formExtra['customers_url'] ?? '') ?>" placeholder="/customers or https://.../users">
          <div class="hint">Verified endpoint for Main Client direct customers (or single dealer customers).</div>
        </div>
        <div class="field">
          <label for="psDealersUrl">Dealers / Sub-Dealers URL</label>
          <input type="text" id="psDealersUrl" name="dealers_url" value="<?= e($formExtra['dealers_url'] ?? '') ?>" placeholder="/dealers or https://.../resellers">
          <div class="hint">Verified endpoint listing dealers/sub-dealers + total counts.</div>
        </div>
        <div class="field">
          <label for="psDealerCustUrl">Per-Dealer Customers URL</label>
          <input type="text" id="psDealerCustUrl" name="dealer_customers_url" value="<?= e($formExtra['dealer_customers_url'] ?? '') ?>" placeholder="/dealers/{external_dealer_id}/customers">
          <div class="hint">Supports <code>{external_dealer_id}</code> or <code>{username}</code>.</div>
        </div>
        <div class="field">
          <label for="psUserField">Custom Username Input Name</label>
          <input type="text" id="psUserField" name="username_field" value="<?= e($formExtra['username_field'] ?? '') ?>" placeholder="Auto-detected if empty">
        </div>
        <div class="field">
          <label for="psPassField">Custom Password Input Name</label>
          <input type="text" id="psPassField" name="password_field" value="<?= e($formExtra['password_field'] ?? '') ?>" placeholder="Auto-detected if empty">
        </div>
        <div class="field">
          <label for="psAuthMode">Login Request Format</label>
          <select id="psAuthMode" name="auth_mode">
            <option value="form" <?= ($formExtra['auth_mode'] ?? 'form') !== 'json' ? 'selected' : '' ?>>Standard HTML Form POST</option>
            <option value="json" <?= ($formExtra['auth_mode'] ?? '') === 'json' ? 'selected' : '' ?>>JSON Payload POST</option>
          </select>
        </div>
        <div class="field span-3">
          <label for="psColMap">Customer Column Map JSON <span class="muted">(optional)</span></label>
          <input type="text" id="psColMap" name="column_map_json" value="<?= !empty($formExtra['column_map']) ? e(json_encode($formExtra['column_map'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) : '' ?>" placeholder='e.g. {"Subscriber":"external_user_id","Plan":"package_name"}'>
          <div class="hint">Map custom external headers to: external_user_id, name, phone, package_name, expiry_date, status, address, cnic.</div>
        </div>
      </div>
    </details>

    <div class="form-actions" style="margin-top:16px">
      <button type="submit" class="btn primary"><?= icon('check') ?> <?= $editConn ? 'Update Connection' : 'Save Connection' ?></button>
    </div>
  </form>
</div>

<!-- Panel Connections Table -->
<div class="card">
  <div class="card-head">
    <h2>Configured Master &amp; Dealer Panel Connections</h2>
    <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
      <form method="get" class="inline" style="display:flex;gap:8px;align-items:center">
        <select name="dealer_id" onchange="this.form.submit()" style="min-height:36px;font-size:13px">
          <option value="0">All Connections (Master + Dealers)</option>
          <?php foreach ($dealers as $dlr): ?>
            <option value="<?= (int)$dlr['id'] ?>" <?= $filterDealerId === (int)$dlr['id'] ? 'selected' : '' ?>><?= e($dlr['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </form>
      <span class="count"><?= count($connections) ?></span>
    </div>
  </div>

  <?php if (!$connections): ?>
    <div class="empty">No external panel connections configured yet. Use the form above to add a Master Panel connection.</div>
  <?php else: ?>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Scope / Owner</th>
          <th>ISP / Panel</th>
          <th>Master Panel Login</th>
          <th>Last Sync / Next Sync</th>
          <th>Status</th>
          <th class="num">Hierarchy Synced</th>
          <th class="num">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($connections as $c):
          $cScope = $c['connection_scope'] ?? (!empty($c['dealer_id']) ? 'dealer' : 'master');
          $cExtra = !empty($c['extra_config_json']) ? json_decode((string)$c['extra_config_json'], true) : [];
          $hasCustUrl = is_array($cExtra) && (trim((string)($cExtra['direct_customers_url'] ?? $cExtra['customers_url'] ?? '')) !== '' || trim((string)($cExtra['dealers_url'] ?? '')) !== '');
          $driverVerified = !empty($panelTypes[$c['panel_type']]['driver_verified']);
          $syncCls = match ($c['last_sync_status']) {
              'success' => 'ps-ok',
              'partial' => 'ps-partial',
              'failed'  => 'ps-failed',
              'running' => 'ps-running',
              default   => 'ps-neutral',
          };
          $testCls = match ($c['last_test_status']) {
              'ok'     => 'ps-ok',
              'failed' => 'ps-failed',
              default  => 'ps-neutral',
          };
        ?>
        <tr>
          <td>
            <?php if ($cScope === 'master'): ?>
              <span class="ps-status ps-master">Main Client Master Panel</span>
              <?php if (!empty($c['connection_label'])): ?><div class="small muted" style="margin-top:4px"><?= e($c['connection_label']) ?></div><?php endif; ?>
            <?php else: ?>
              <a href="dealer_view.php?id=<?= (int)$c['dealer_id'] ?>" style="font-weight:700"><?= e($c['dealer_name'] ?: ('Dealer #' . (int)$c['dealer_id'])) ?></a>
              <div class="small muted"><?= e($c['dealer_code'] ?? '') ?><?= !empty($c['connection_label']) ? ' · ' . e($c['connection_label']) : '' ?></div>
            <?php endif; ?>
          </td>
          <td>
            <div style="font-weight:600"><?= e($networks[$c['isp_network']] ?? $c['isp_network']) ?></div>
            <div class="small muted"><?= e($panelTypes[$c['panel_type']]['label'] ?? $c['panel_type']) ?></div>
            <?php if (!$driverVerified && !$hasCustUrl): ?>
              <div style="margin-top:4px"><span class="ps-status ps-partial">Pending live structure</span></div>
            <?php elseif ($hasCustUrl): ?>
              <div style="margin-top:4px"><span class="ps-status ps-ok">Endpoints configured</span></div>
            <?php endif; ?>
          </td>
          <td>
            <div><code><?= e($c['username']) ?></code></div>
            <div class="small muted ps-url" title="<?= e($c['login_url']) ?>"><?= e($c['login_url']) ?></div>
          </td>
          <td>
            <div class="small"><b>Last:</b> <?= $c['last_sync_at'] ? fdt($c['last_sync_at']) : 'Never' ?></div>
            <div class="small muted"><b>Next:</b> <?= !empty($c['auto_sync_enabled']) && !empty($c['is_active']) ? ($c['next_sync_at'] ? fdt($c['next_sync_at']) : 'Due now') : 'Auto-sync off' ?></div>
          </td>
          <td>
            <div style="display:flex;flex-direction:column;gap:4px;align-items:flex-start">
              <span class="ps-status <?= $syncCls ?>">Sync: <?= e(ucfirst($c['last_sync_status'])) ?></span>
              <span class="ps-status <?= $testCls ?>">Test: <?= e(ucfirst($c['last_test_status'])) ?></span>
              <?php if (empty($c['is_active'])): ?><span class="ps-status ps-neutral">Disabled</span><?php endif; ?>
            </div>
            <?php if (!empty($c['last_error'])): ?>
              <div class="small" style="color:var(--red);margin-top:4px;max-width:260px"><?= e(mb_substr((string)$c['last_error'], 0, 110)) ?></div>
            <?php endif; ?>
          </td>
          <td class="num">
            <?php if ($cScope === 'master'): ?>
              <div class="small"><b><?= number_format((int)$c['direct_customers_count']) ?></b> Direct</div>
              <div class="small"><b><?= number_format((int)$c['synced_dealers_count']) ?></b> Dealers</div>
              <div class="small muted"><b><?= number_format((int)$c['dealer_customers_count']) ?></b> Dealer Cust.</div>
            <?php else: ?>
              <b><?= number_format((int)$c['linked_customers']) ?></b>
            <?php endif; ?>
          </td>
          <td class="num">
            <div class="ps-actions">
              <form method="post" action="<?= e($returnUrl) ?>" class="inline">
                <?= csrf_field() ?><?= once_field() ?>
                <input type="hidden" name="action" value="test_connection">
                <input type="hidden" name="connection_id" value="<?= (int)$c['id'] ?>">
                <button type="submit" class="btn">Test Connection</button>
              </form>
              <form method="post" action="<?= e($returnUrl) ?>" class="inline"
                    data-confirm="Run Sync Now?"
                    data-text="This will connect to the panel and import/update customers without touching existing bills or mixing ownership."
                    data-yes="Yes, sync now">
                <?= csrf_field() ?><?= once_field() ?>
                <input type="hidden" name="action" value="manual_sync">
                <input type="hidden" name="connection_id" value="<?= (int)$c['id'] ?>">
                <button type="submit" class="btn primary">Sync Now</button>
              </form>
              <a class="btn" href="dealer_panel_sync.php?map=<?= (int)$c['id'] ?><?= $filterDealerId > 0 ? '&dealer_id=' . $filterDealerId : '' ?>">Pkg Map</a>
              <a class="btn" href="dealer_panel_sync.php?edit=<?= (int)$c['id'] ?><?= $filterDealerId > 0 ? '&dealer_id=' . $filterDealerId : '' ?>">Edit</a>
              <form method="post" action="<?= e($returnUrl) ?>" class="inline"
                    data-confirm="Delete this panel connection?"
                    data-text="Connection credentials and sync logs will be removed. Already synced dealers and customers will stay in your database."
                    data-yes="Yes, delete" data-tone="danger">
                <?= csrf_field() ?><?= once_field() ?>
                <input type="hidden" name="action" value="delete_connection">
                <input type="hidden" name="connection_id" value="<?= (int)$c['id'] ?>">
                <button type="submit" class="btn danger">Delete</button>
              </form>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</div>

<?php if ($hierarchyReady): ?>
<!-- Synced Sub-Dealers & Customer Counts -->
<div class="card">
  <div class="card-head">
    <h2>Master Panel Synced Dealers &amp; Customer Counts</h2>
    <span class="count"><?= count($syncedDealers) ?> dealers</span>
  </div>
  <?php if (!$syncedDealers): ?>
    <div class="empty">No sub-dealers synced from a Master Panel yet.</div>
  <?php else: ?>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Local Dealer</th>
          <th>External Dealer ID / Username</th>
          <th>Source ISP</th>
          <th class="num">Reported Count</th>
          <th class="num">Synced Count</th>
          <th class="num">Total Local Dealer Cust.</th>
          <th>Status</th>
          <th>Last Synced</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($syncedDealers as $sd):
          $rep = (int)$sd['reported_customer_count'];
          $syn = (int)$sd['synced_customer_count'];
          $matched = $rep === $syn;
        ?>
        <tr>
          <td>
            <a href="dealer_view.php?id=<?= (int)$sd['dealer_id'] ?>" style="font-weight:700"><?= e($sd['local_dealer_name']) ?></a>
            <div class="small muted"><?= e($sd['local_dealer_code']) ?> · <?= e(ucfirst($sd['local_dealer_status'])) ?></div>
          </td>
          <td>
            <code><?= e($sd['external_dealer_id']) ?></code>
            <?php if (!empty($sd['external_dealer_username'])): ?><div class="small muted"><?= e($sd['external_dealer_username']) ?></div><?php endif; ?>
          </td>
          <td class="small"><?= e($networks[$sd['isp_network']] ?? $sd['isp_network']) ?></td>
          <td class="num"><b><?= number_format($rep) ?></b></td>
          <td class="num">
            <?php if (is_super_admin_session()): ?>
              <a href="customers.php?owner=dealer&dealer_id=<?= (int)$sd['dealer_id'] ?>"><b><?= number_format($syn) ?></b></a>
            <?php else: ?>
              <b><?= number_format($syn) ?></b>
            <?php endif; ?>
          </td>
          <td class="num"><?= number_format((int)$sd['local_total_customers']) ?></td>
          <td>
            <span class="ps-status <?= $matched ? 'ps-ok' : 'ps-partial' ?>"><?= $matched ? 'Matched' : 'Count Differs' ?></span>
          </td>
          <td class="nowrap small muted"><?= fdt($sd['last_synced_at']) ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</div>
<?php endif; ?>

<!-- Browser Extension Import Bridge (CAPTCHA-safe Manual Browser Session Reader) -->
<?php
  $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
  $hostHeader = $_SERVER['HTTP_HOST'] ?? 'localhost';
  $basePath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/isp_billing/dealer_panel_sync.php')), '/');
  $portalBaseUrl = $scheme . '://' . $hostHeader . $basePath;
?>
<div class="card pad">
  <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:14px;flex-wrap:wrap;margin-bottom:14px">
    <div>
      <h2 style="margin:0">Browser Extension Import (Manual Login &amp; CAPTCHA Safe)</h2>
      <div class="small muted">Read customer tables from an already logged-in National Broadband tab in Chrome/Edge without bypassing CAPTCHA, storing passwords, collecting CNICs, or transmitting cookies.</div>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
      <form method="post" action="<?= e($returnUrl) ?>" class="inline">
        <?= csrf_field() ?><?= once_field() ?>
        <input type="hidden" name="action" value="generate_extension_token">
        <button type="submit" class="btn primary"><?= icon('plus') ?> Generate Extension Token</button>
      </form>
      <?php if ((int)$extTokenStats['cnt'] > 0): ?>
      <form method="post" action="<?= e($returnUrl) ?>" class="inline" onsubmit="return confirm('Revoke all Browser Extension tokens for your admin account?');">
        <?= csrf_field() ?><?= once_field() ?>
        <input type="hidden" name="action" value="revoke_extension_tokens">
        <button type="submit" class="btn danger">Revoke Tokens (<?= (int)$extTokenStats['cnt'] ?>)</button>
      </form>
      <?php endif; ?>
    </div>
  </div>

  <?php if ($extTokenOnce !== ''): ?>
    <div class="notice" style="margin-bottom:14px;background:#ecfdf5;border-color:#a7f3d0;color:#065f46">
      <?= icon('check') ?>
      <div style="width:100%">
        <b>Copy Extension Token (shown once only):</b>
        <div style="display:flex;gap:8px;align-items:center;margin-top:6px;flex-wrap:wrap">
          <input type="text" id="psExtTokenVal" value="<?= e($extTokenOnce) ?>" readonly style="flex:1;min-width:260px;font-family:monospace;font-size:12.5px">
          <button type="button" class="btn" onclick="var el=document.getElementById('psExtTokenVal');el.select();navigator.clipboard&&navigator.clipboard.writeText(el.value);this.textContent='Copied';">Copy Token</button>
        </div>
      </div>
    </div>
  <?php endif; ?>

  <div class="grid grid-2" style="gap:14px">
    <div style="background:#f8fafc;border:1px solid var(--line-2);border-radius:10px;padding:12px 14px">
      <div style="font-weight:700;margin-bottom:6px;font-size:13.5px">Portal Connection Settings for Extension</div>
      <div class="small" style="margin-bottom:4px"><b>Portal URL:</b> <code><?= e($portalBaseUrl) ?></code></div>
      <div class="small" style="margin-bottom:4px"><b>Extension Folder:</b> <code>extensions/nb-customer-sync</code></div>
      <div class="small muted">Active Extension Tokens: <b><?= (int)$extTokenStats['cnt'] ?></b><?= !empty($extTokenStats['last_used']) ? ' · Last used: ' . e(fdt($extTokenStats['last_used'])) : '' ?></div>
    </div>
    <div style="background:#f8fafc;border:1px solid var(--line-2);border-radius:10px;padding:12px 14px">
      <div style="font-weight:700;margin-bottom:6px;font-size:13.5px">How to Use</div>
      <ol class="small muted" style="margin:0;padding-left:18px;line-height:1.55">
        <li>Chrome/Edge mein <code>chrome://extensions</code> khol kar <b>Developer mode</b> ON karein aur <b>Load unpacked</b> se <code>extensions/nb-customer-sync</code> load karein.</li>
        <li>Extension mein <b>Portal URL</b> aur generate kiya hua <b>Token</b> paste kar ke connections load karein.</li>
        <li>National Broadband panel khud login + CAPTCHA complete karke customer list page open karein, phir <b>Inspect Columns</b> aur manual <b>Fetch Customers</b> chalayein.</li>
      </ol>
    </div>
  </div>
</div>

<!-- Sync & Error Logs -->
<div class="card">
  <div class="card-head">
    <h2>Recent Sync &amp; Error Logs</h2>
    <span class="count">Latest <?= count($syncLogs) ?></span>
  </div>
  <?php if (!$syncLogs): ?>
    <div class="empty">No connection tests or sync runs recorded yet.</div>
  <?php else: ?>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Time</th>
          <th>Scope / Panel</th>
          <th>Trigger</th>
          <th>Status</th>
          <?php if ($hierarchyReady): ?>
          <th class="num">Direct</th>
          <th class="num">Dealers</th>
          <th class="num">Dlr Cust</th>
          <?php endif; ?>
          <th class="num">Imported</th>
          <th class="num">Updated</th>
          <th class="num">Skipped</th>
          <th class="num">Errors</th>
          <th>Message / Error Log</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($syncLogs as $log):
          $lCls = match ($log['status']) {
              'success' => 'ps-ok',
              'partial' => 'ps-partial',
              'failed'  => 'ps-failed',
              'running' => 'ps-running',
              default   => 'ps-neutral',
          };
        ?>
        <tr>
          <td class="nowrap small"><?= fdt($log['started_at']) ?></td>
          <td>
            <div style="font-weight:600"><?= e(!empty($log['dealer_name']) ? $log['dealer_name'] : 'Main Client Master Panel') ?></div>
            <div class="small muted"><?= e($networks[$log['isp_network']] ?? $log['isp_network']) ?> · <code><?= e($log['panel_username']) ?></code></div>
          </td>
          <td><span class="badge pending"><?= e(strtoupper($log['trigger_type'])) ?></span></td>
          <td><span class="ps-status <?= $lCls ?>"><?= e(ucfirst($log['status'])) ?></span></td>
          <?php if ($hierarchyReady): ?>
          <td class="num"><?= (int)($log['direct_fetched'] ?? 0) ?></td>
          <td class="num"><?= (int)($log['dealers_fetched'] ?? 0) ?><?= !empty($log['dealers_imported']) ? ' <span class="small muted">(+' . (int)$log['dealers_imported'] . ')</span>' : '' ?></td>
          <td class="num"><?= (int)($log['dealer_customers_fetched'] ?? 0) ?></td>
          <?php endif; ?>
          <td class="num"><?= (int)$log['imported_count'] ?></td>
          <td class="num"><?= (int)$log['updated_count'] ?></td>
          <td class="num"><?= (int)$log['skipped_count'] ?></td>
          <td class="num"><?= (int)$log['error_count'] ?></td>
          <td class="small" style="max-width:340px">
            <?php if (!empty($log['error_message'])): ?>
              <span style="color:<?= $log['status'] === 'failed' ? 'var(--red)' : 'var(--ink-2)' ?>"><?= e($log['error_message']) ?></span>
            <?php else: ?>
              <span class="muted">Completed cleanly</span>
            <?php endif; ?>
            <?php if (!empty($log['details_json'])): ?>
              <details style="margin-top:4px">
                <summary class="small" style="cursor:pointer;color:var(--brand);font-weight:600">View diagnostics / warnings</summary>
                <pre style="white-space:pre-wrap;font-size:11px;background:#f8fafc;border:1px solid var(--line-2);border-radius:8px;padding:8px;margin:4px 0 0;max-height:180px;overflow:auto"><?= e($log['details_json']) ?></pre>
              </details>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</div>

<?php endif; ?>

<script>
(function() {
  var scopeSel = document.getElementById('psScope');
  var dealerWrap = document.getElementById('psDealerWrap');
  var dealerSel = document.getElementById('psDealer');
  function toggleScope() {
    if (!scopeSel || !dealerWrap || !dealerSel) return;
    var isMaster = scopeSel.value === 'master';
    dealerWrap.style.opacity = isMaster ? '0.5' : '1';
    dealerSel.disabled = isMaster;
    dealerSel.required = !isMaster;
  }
  if (scopeSel) {
    scopeSel.addEventListener('change', toggleScope);
    toggleScope();
  }

  var netSel = document.getElementById('psNetwork');
  var panelSel = document.getElementById('psPanelType');
  if (netSel && panelSel) {
    netSel.addEventListener('change', function() {
      var net = netSel.value;
      for (var i = 0; i < panelSel.options.length; i++) {
        if (panelSel.options[i].dataset.network === net) {
          panelSel.value = panelSel.options[i].value;
          break;
        }
      }
    });
  }
})();
</script>

<?php page_footer(); ?>
