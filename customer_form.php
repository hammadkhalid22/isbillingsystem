<?php
require __DIR__ . '/lib.php';
require_login();
check_csrf();
$id = (int)get('id', '0');
$isNew = $id === 0;
$c = $isNew ? ['name' => '', 'user_id' => '', 'phone' => '', 'phone2' => '', 'phone3' => '', 'cnic' => '', 'address' => '', 'package_id' => null, 'area_id' => null,
               'dealer_id' => null, 'start_date' => today(), 'expiry_date' => at_expiry_time(add_month(date('Y-m-d H:00:00'))), 'status' => 'active', 'reminders_off' => 0, 'notes' => ''] : get_customer($id, true);
$nbDefinitions = customer_nb_import_field_definitions();
$nbColumns = customer_nb_import_columns();
foreach ($nbColumns as $column => $_) $c[$column] = $c[$column] ?? null;
$packageDealerId = is_dealer_session() ? current_dealer_id() : (int)($c['dealer_id'] ?? 0);
$packages = $packageDealerId
    ? all("SELECT p.*, dpr.selling_price FROM packages p JOIN dealer_package_rates dpr ON dpr.package_id = p.id AND dpr.dealer_id = ?
           WHERE (p.active = 1 OR p.id = ?) ORDER BY p.price", [$packageDealerId, (int)($c['package_id'] ?? 0)])
    : all("SELECT * FROM packages " . ($isNew ? "WHERE active = 1 " : "") . "ORDER BY price");
$areas = all("SELECT * FROM areas ORDER BY name");

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    once_check($isNew ? 'customers.php' : "customer.php?id=$id");
    $d = [];
    foreach (['name', 'user_id', 'phone', 'phone2', 'phone3', 'cnic', 'address', 'start_date', 'status', 'notes'] as $k) $d[$k] = post($k);
    $d['package_id'] = ctype_digit(post('package_id')) ? (int)post('package_id') : null;
    $d['area_id'] = ctype_digit(post('area_id')) ? (int)post('area_id') : null;
    if ($d['area_id'] && !one("SELECT 1 FROM areas WHERE id = ?", [$d['area_id']])) $d['area_id'] = null;
    $d['status'] = in_array($d['status'], ['active', 'inactive'], true) ? $d['status'] : 'active';
    $d['expiry_date'] = parse_dt(post('expiry_date'));
    $d['reminders_off'] = post('reminders_off') ? 1 : 0;
    $errors = [];
    foreach ($nbColumns as $column => $_) {
        $definition = $nbDefinitions[$column];
        $raw = post($column);
        if ($definition['kind'] === 'datetime') $d[$column] = $raw === '' ? null : parse_dt($raw);
        elseif ($definition['kind'] === 'boolean') $d[$column] = $raw === '' ? null : (in_array($raw, ['0', '1'], true) ? (int)$raw : null);
        elseif ($definition['kind'] === 'number') $d[$column] = $raw === '' ? null : $raw;
        else $d[$column] = mb_substr($raw, 0, (int)$definition['max']);
        if ($definition['kind'] === 'number' && $raw !== '' && !preg_match('/^\d+(?:\.\d{1,2})?$/', $raw)) $errors[] = $definition['label'] . ' must be a non-negative number with at most two decimals.';
        if ($definition['kind'] === 'datetime' && $raw !== '' && $d[$column] === null) $errors[] = $definition['label'] . ' is invalid.';
        if ($definition['kind'] === 'boolean' && $raw !== '' && !in_array($raw, ['0', '1'], true)) $errors[] = $definition['label'] . ' must be Yes or No.';
    }
    $customerDealerId = is_dealer_session() ? current_dealer_id() : (int)($c['dealer_id'] ?? 0);
    if ($d['name'] === '') $errors[] = 'Customer name is required.';
    if ($d['package_id'] !== null && !one("SELECT 1 FROM packages WHERE id = ?", [$d['package_id']])) $errors[] = 'Selected package was not found.';
    if (is_dealer_session() && $d['package_id'] === null) $errors[] = 'Select one of your assigned packages.';
    if ($customerDealerId && $d['package_id'] !== null) {
        $dealerPackage = one(
            "SELECT selling_price FROM dealer_package_rates WHERE dealer_id = ? AND package_id = ?",
            [$customerDealerId, $d['package_id']]
        );
        if (!$dealerPackage) {
            $errors[] = 'This package is not assigned to this dealer.';
        } elseif (is_dealer_session() && $dealerPackage['selling_price'] === null) {
            $errors[] = 'Set your selling price for this package in My Packages before adding the customer.';
        }
    }
    if ($d['user_id'] !== '') {
        if (!preg_match('/^[\w.@\-]{1,60}$/u', $d['user_id'])) $errors[] = 'User ID may only contain letters, numbers and . _ - @ (no spaces).';
        elseif ($dup = one("SELECT id, name FROM customers WHERE user_id = ? AND id <> ?", [$d['user_id'], $id])) {
            $errors[] = is_dealer_session() ? 'This User ID is already in use.' : "User ID \"{$d['user_id']}\" already belongs to customer #{$dup['id']} ({$dup['name']}).";
        }
    }
    $phoneDigits = normalize_pakistan_mobile($d['phone']);
    if ($phoneDigits === '') $errors[] = 'Phone number must be an 11-digit Pakistani mobile (e.g. 0311-1332222).';
    else $d['phone'] = $phoneDigits;
    foreach (['phone2' => 'Phone 2', 'phone3' => 'Phone 3'] as $k => $lbl) {
        if ($d[$k] === '') continue;
        $numberDigits = normalize_pakistan_mobile($d[$k]);
        if ($numberDigits === '') $errors[] = "$lbl must be an 11-digit Pakistani mobile (e.g. 0311-1332222).";
        else $d[$k] = $numberDigits;
    }
    if ($d['phone2'] === '' && $d['phone3'] !== '') { $d['phone2'] = $d['phone3']; $d['phone3'] = ''; }
    if (!$d['expiry_date']) $errors[] = 'Expiry date and time are required.';
    if ($d['cnic'] !== '') {
        $cd = normalize_pakistan_cnic($d['cnic']);
        if ($cd === '') $errors[] = 'CNIC must contain exactly 13 digits (22331-2233449-3).';
        else {
            $d['cnic'] = substr($cd, 0, 5) . '-' . substr($cd, 5, 7) . '-' . substr($cd, 12);
            $dup = one("SELECT id, name FROM customers WHERE REPLACE(REPLACE(cnic, '-', ''), ' ', '') = ? AND id <> ?", [$cd, $id]);
            if ($dup) $errors[] = is_dealer_session() ? 'This CNIC is already in use.' : "This CNIC already belongs to customer #{$dup['id']} ({$dup['name']}).";
        }
    }
    if ($d['start_date'] !== '' && !valid_date($d['start_date'])) $d['start_date'] = '';
    if ($errors) {
        foreach ($errors as $er) flash($er, 'error');
        $c = array_merge($c, $d, ['expiry_date' => $d['expiry_date'] ?? '']);
        $GLOBALS['__once'] = null;   // form dobara dikhega, naya token milega
    } else {
        $vals = [$d['name'], $d['user_id'] !== '' ? $d['user_id'] : null, $d['phone'], $d['phone2'] ?: null, $d['phone3'] ?: null, $d['cnic'] ?: null, $d['address'], $d['package_id'], $d['area_id'],
                 $d['start_date'] ?: null, $d['expiry_date'], $d['status'], $d['reminders_off'], $d['notes']];
        if ($isNew) {
            if (is_dealer_session()) {
                $insertColumns = ['name','user_id','phone','phone2','phone3','cnic','address','package_id','dealer_id','area_id','start_date','expiry_date','status','reminders_off','notes'];
                $insertValues = [$d['name'], $d['user_id'] !== '' ? $d['user_id'] : null, $d['phone'], $d['phone2'] ?: null, $d['phone3'] ?: null, $d['cnic'] ?: null, $d['address'], $d['package_id'], $customerDealerId, $d['area_id'], $d['start_date'] ?: null, $d['expiry_date'], $d['status'], $d['reminders_off'], $d['notes']];
            } else {
                $insertColumns = ['name','user_id','phone','phone2','phone3','cnic','address','package_id','area_id','start_date','expiry_date','status','reminders_off','notes'];
                $insertValues = $vals;
            }
            foreach ($nbColumns as $column => $_) { $insertColumns[] = $column; $insertValues[] = $d[$column] === '' ? null : $d[$column]; }
            $quotedColumns = implode(', ', array_map(static fn($column) => '`' . $column . '`', $insertColumns));
            $placeholders = implode(', ', array_fill(0, count($insertColumns), '?'));
            q('INSERT INTO customers (' . $quotedColumns . ') VALUES (' . $placeholders . ')', $insertValues);
            $id = (int)db()->lastInsertId();
            if (post('make_bill') && !is_dealer_session()) {
                $cust = get_customer($id);
                $amt = is_numeric(post('bill_amount')) ? (float)post('bill_amount') : (float)($cust['package_price'] ?? 0);
                $method = in_array(post('method'), PAYMENT_METHODS, true) ? post('method') : 'Cash';
                $from = ($d['start_date'] ?: today()) . ' ' . date('H:i:s', strtotime($d['expiry_date']));
                $bid = create_bill($cust, $amt, $from, $d['expiry_date']);
                $recv = max(0, (float)post('received', '0'));
                $pid = $recv > 0 ? add_payment($id, $recv, $method) : 0;
                if (post('notify')) {
                    $r = $pid ? notify_payment($pid) : notify_bill($bid);
                    if ($r && !$r[0]) flash('WhatsApp message was not sent: ' . $r[1], 'error');
                }
                $left = customer_due($id);
                flash('Customer added. Bill ' . bill_no($bid) . ' · ' . cur() . ' ' . money($amt) . ($recv > 0 ? ' · received ' . money($recv) : '') . ($left > 0.5 ? ' · due ' . money($left) : ''));
            } else flash('Customer added.');
        } else {
            $vals[] = $id;
            if (is_dealer_session()) {
                q("UPDATE customers SET name=?, user_id=?, phone=?, phone2=?, phone3=?, cnic=?, address=?, package_id=?, area_id=?, start_date=?, expiry_date=?, status=?, reminders_off=?, notes=? WHERE id=? AND dealer_id=?", array_merge($vals, [$customerDealerId]));
            } elseif (is_super_admin_session()) {
                q("UPDATE customers SET name=?, user_id=?, phone=?, phone2=?, phone3=?, cnic=?, address=?, package_id=?, area_id=?, start_date=?, expiry_date=?, status=?, reminders_off=?, notes=? WHERE id=?", $vals);
            } else {
                q("UPDATE customers SET name=?, user_id=?, phone=?, phone2=?, phone3=?, cnic=?, address=?, package_id=?, area_id=?, start_date=?, expiry_date=?, status=?, reminders_off=?, notes=? WHERE id=? AND dealer_id IS NULL", $vals);
            }
            if ($nbColumns) {
                $sets = [];
                $nbValues = [];
                foreach ($nbColumns as $column => $_) { $sets[] = '`' . $column . '` = ?'; $nbValues[] = $d[$column] === '' ? null : $d[$column]; }
                $nbValues[] = $id;
                $nbOwnerSql = is_dealer_session() ? ' AND dealer_id = ?' : (is_super_admin_session() ? '' : ' AND dealer_id IS NULL');
                if (is_dealer_session()) $nbValues[] = $customerDealerId;
                q('UPDATE customers SET ' . implode(', ', $sets) . ' WHERE id = ?' . $nbOwnerSql, $nbValues);
            }
            flash('Customer updated.');
        }
        // Expiry reminder window ke andar ho to save hote hi reminder chala jata — admin ne roka ho to rok do
        $kind = instant_kind($d['expiry_date'], $d['status']);
        if ($kind && !$d['reminders_off'] && post('hold_now')) {
            hold_message(get_customer($id), $kind);
            flash(($kind === 'reminder' ? 'Reminder' : 'Expiry message') . ' is on hold and will not be sent now. You can send it any time from the customer page.');
        }
        if ($isNew && post('old_history') && !is_dealer_session()) redirect("history.php?id=$id&new=1");
        redirect("customer.php?id=$id");
    }
}
$s = settings();
page_header($isNew ? 'New Customer' : 'Edit Customer', $isNew ? 'add' : 'customers', $isNew ? 'customers.php' : "customer.php?id=$id");
?>
<div class="page-head hide-mobile">
  <div><h1><?= $isNew ? 'New Customer' : 'Edit: ' . e($c['name']) ?></h1></div>
  <a class="btn" href="<?= $isNew ? 'customers.php' : "customer.php?id=$id" ?>"><?= icon('back') ?> Back</a>
</div>
<form method="post" class="card pad" style="max-width:860px">
  <?= csrf_field() ?><?= once_field() ?>
  <div class="grid grid-2" style="gap:0 18px">
    <div class="field"><label>Name *</label><input type="text" name="name" value="<?= e($c['name']) ?>" required></div>
    <div class="field"><label>User ID</label><input type="text" name="user_id" value="<?= e($c['user_id'] ?? '') ?>" placeholder="e.g. ali123 (internet login / MikroTik ID)" autocapitalize="none" spellcheck="false" maxlength="60">
      <div class="hint">Must be unique. You can search customers by this ID.</div></div>
    <div class="field"><label>Phone (WhatsApp) *</label><input type="tel" name="phone" value="<?= e(format_pakistan_mobile((string)$c['phone'])) ?>" placeholder="0311-1332222" inputmode="numeric" autocomplete="tel" maxlength="20" pattern="03[0-9]{2}-[0-9]{7}" data-format-input="pk-mobile" required>
      <div class="hint">11 digits; dashes are added automatically. Bills and receipts go to this number.</div></div>
    <div class="field"><label>Phone 2 <span class="muted">(optional)</span></label><input type="tel" name="phone2" value="<?= e(format_pakistan_mobile((string)($c['phone2'] ?? ''))) ?>" placeholder="0311-1332222" inputmode="numeric" maxlength="20" pattern="03[0-9]{2}-[0-9]{7}" data-format-input="pk-mobile"></div>
    <div class="field"><label>Phone 3 <span class="muted">(optional)</span></label><input type="tel" name="phone3" value="<?= e(format_pakistan_mobile((string)($c['phone3'] ?? ''))) ?>" placeholder="0311-1332222" inputmode="numeric" maxlength="20" pattern="03[0-9]{2}-[0-9]{7}" data-format-input="pk-mobile">
      <div class="hint">Reminder &amp; expiry messages go to all numbers.</div></div>
    <div class="field"><label>CNIC</label><input type="text" name="cnic" value="<?= e(format_pakistan_cnic((string)$c['cnic'])) ?>" placeholder="22331-2233449-3" inputmode="numeric" maxlength="15" pattern="[0-9]{5}-[0-9]{7}-[0-9]" data-format-input="pk-cnic">
      <div class="hint">13 digits; dashes are added automatically.</div></div>
    <div class="field"><label>Package</label>
      <select name="package_id" id="package_id" <?= is_dealer_session() ? 'required' : '' ?>><option value="" data-price="">— select —</option>
        <?php foreach ($packages as $p): ?>
        <?php
          $dealerSellingPrice = $packageDealerId && $p['selling_price'] !== null ? (float)$p['selling_price'] : null;
          $displayRate = $packageDealerId ? ($dealerSellingPrice ?? 0) : (float)$p['price'];
          $dataPrice = $packageDealerId
              ? ($dealerSellingPrice === null ? '' : number_format($dealerSellingPrice, 2, '.', ''))
              : (string)(int)$displayRate;
        ?>
        <option value="<?= $p['id'] ?>" data-price="<?= e($dataPrice) ?>"
                <?= is_dealer_session() && $dealerSellingPrice === null ? 'disabled' : '' ?>
                <?= (int)$c['package_id'] === (int)$p['id'] ? 'selected' : '' ?>>
          <?= e($p['name']) ?><?= $p['description'] ? ' — ' . e($p['description']) : '' ?> —
          <?= $packageDealerId
              ? ($dealerSellingPrice === null
                  ? 'Selling price not set'
                  : cur() . ' ' . number_format($dealerSellingPrice, 2) . (is_dealer_session() ? ' (your selling price)' : ' (dealer selling price)'))
              : cur() . ' ' . money($displayRate) ?>
          <?= !$p['active'] ? ' (inactive)' : '' ?></option>
        <?php endforeach; ?>
      </select>
      <?php if (is_dealer_session()): ?><div class="hint">Only your assigned packages are available. Set package prices on <a href="dealer_packages.php">My Packages</a>.</div><?php endif; ?>
    </div>
    <div class="field"><label>Area</label>
      <select name="area_id"><option value="">— no area —</option>
        <?php foreach ($areas as $a): ?><option value="<?= $a['id'] ?>" <?= (int)($c['area_id'] ?? 0) === (int)$a['id'] ? 'selected' : '' ?>><?= e($a['name']) ?></option><?php endforeach; ?>
      </select>
      <?php if (!is_dealer_session()): ?><div class="hint"><a href="areas.php">+ Add / manage areas</a></div><?php endif; ?></div>
    <div class="field span-2"><label>Address</label><input type="text" name="address" value="<?= e($c['address']) ?>"></div>
  </div>

  <div class="form-section">
    <h3>Connection</h3>
    <div class="grid grid-3" style="gap:0 18px">
      <div class="field"><label>Start date</label><input type="date" name="start_date" value="<?= e($c['start_date']) ?>"></div>
      <div class="field"><label>Expiry date &amp; time *</label><input type="datetime-local" name="expiry_date" id="expiry_date" value="<?= e(dt_input($c['expiry_date'])) ?>" required>
        <div class="quick">
          <button type="button" data-m="1">+1 month</button><button type="button" data-m="2">+2</button><button type="button" data-m="3">+3</button><button type="button" data-m="12">+1 year</button>
        </div></div>
      <div class="field"><label>Status</label><select name="status">
        <option value="active" <?= $c['status'] !== 'inactive' ? 'selected' : '' ?>>Active</option>
        <option value="inactive" <?= $c['status'] === 'inactive' ? 'selected' : '' ?>>Inactive (connection off)</option></select></div>
    </div>
    <div class="hint" style="margin:-4px 0 12px">The reminder goes <?= reminder_days() ?> days before this time, and the expiry message goes exactly at this date and time.</div>
  </div>

  <div class="form-section">
    <h3>WhatsApp reminder</h3>
    <div class="rem-box" id="rem_box">
      <div class="t"><?= icon('bell') ?><span id="rem_txt">Expiry is within <?= reminder_days() ?> days — the reminder will be sent as soon as you save.</span></div>
      <label class="check"><input type="checkbox" name="hold_now" value="1" id="hold_now" <?= $isNew ? 'checked' : '' ?>> Don't send the reminder now (hold it)</label>
      <div class="hint">Only this expiry's reminder is held. After renewal the next reminder goes normally. You can send it yourself from the customer page any time.</div>
    </div>
    <label class="check" style="margin-bottom:12px"><input type="checkbox" name="reminders_off" value="1" id="rem_off" <?= !empty($c['reminders_off']) ? 'checked' : '' ?>> Never send automatic reminders to this customer</label>
  </div>

  <?php if ($isNew && !is_dealer_session()): ?>
  <div class="form-section">
    <h3>Bill</h3>
    <label class="check" style="margin-bottom:8px"><input type="checkbox" name="old_history" value="1"> This is an existing customer — after saving I'll add previous months' cards / balance</label>
    <label class="check" style="margin-bottom:12px"><input type="checkbox" name="make_bill" value="1" id="make_bill" checked> Also create this month's bill</label>
    <div id="bill_box">
      <div class="grid grid-3" style="gap:0 18px">
        <div class="field"><label>Bill amount (<?= cur() ?>)</label><input type="number" step="1" min="0" name="bill_amount" id="bill_amount" inputmode="numeric"></div>
        <div class="field"><label>Received now (<?= cur() ?>)</label><input type="number" step="1" min="0" name="received" id="received" inputmode="numeric">
          <div class="hint">If less is received, the rest is added to the next bill. 0 = unpaid.</div></div>
        <div class="field"><label>Method</label><select name="method"><?php foreach (PAYMENT_METHODS as $m): ?><option><?= $m ?></option><?php endforeach; ?></select></div>
      </div>
      <?php if (wa_configured($s)): ?><label class="check" style="margin-bottom:12px"><input type="checkbox" name="notify" value="1" checked> Send bill / receipt on WhatsApp</label><?php endif; ?>
    </div>
  </div>
  <?php endif; ?>

  <?php if ($nbColumns): ?>
  <details class="report-details"><summary><div><h3>National Broadband details</h3><p>Optional imported source fields.</p></div></summary><div class="report-details-content"><div class="grid grid-2" style="gap:0 18px">
    <?php foreach ($nbColumns as $column => $_): $definition = $nbDefinitions[$column]; $value = $c[$column] ?? null; ?>
      <div class="field"><label><?= e($definition['label']) ?></label>
        <?php if ($definition['kind'] === 'boolean'): ?><select name="<?= e($column) ?>"><option value="" <?= $value === null ? 'selected' : '' ?>>Not recorded</option><option value="0" <?= $value !== null && (int)$value === 0 ? 'selected' : '' ?>>No</option><option value="1" <?= $value !== null && (int)$value === 1 ? 'selected' : '' ?>>Yes</option></select>
        <?php elseif ($definition['kind'] === 'datetime'): ?><input type="datetime-local" name="<?= e($column) ?>" value="<?= e(dt_input($value)) ?>">
        <?php else: ?><input type="<?= $definition['kind'] === 'number' ? 'number' : 'text' ?>" name="<?= e($column) ?>" value="<?= e($value ?? '') ?>" <?= isset($definition['max']) ? 'maxlength="' . (int)$definition['max'] . '"' : '' ?> <?= isset($definition['step']) ? 'step="' . e($definition['step']) . '" min="0"' : '' ?>><?php endif; ?>
      </div>
    <?php endforeach; ?>
  </div><p class="hint">These fields are optional and informational. Exempted does not alter bill generation.</p></div></details>
  <?php endif; ?>
  <div class="field"><label>Notes</label><textarea name="notes" style="min-height:60px"><?= e($c['notes']) ?></textarea></div>
  <div class="form-actions"><button class="btn primary"><?= icon('check') ?> Save</button></div>
</form>
<?php page_footer('<script>
(function () {
  var REM_DAYS = ' . reminder_days() . ', CATCH_H = ' . EXPIRED_CATCHUP_HOURS . ';
  var ex = document.getElementById("expiry_date"), box = document.getElementById("rem_box"), off = document.getElementById("rem_off"), txt = document.getElementById("rem_txt"), stSel = document.querySelector("select[name=status]");
  function remCheck() {
    var t = ex.value ? new Date(ex.value).getTime() : NaN, left = (t - Date.now()) / 1000, show = false, msg = "";
    if (!isNaN(t) && stSel.value === "active" && !off.checked) {
      if (left > 0 && left <= REM_DAYS * 86400) { show = true; var d = Math.floor(left / 86400), h = Math.floor(left % 86400 / 3600);
        msg = "Expiry is in " + (d ? d + " day(s) " : "") + h + " hour(s) — the reminder will be sent as soon as you save."; }
      else if (left <= 0 && left > -CATCH_H * 3600) { show = true; msg = "Expiry has already passed — the \"expired\" message will be sent as soon as you save."; }
    }
    box.classList.toggle("show", show); if (msg) txt.textContent = msg;
  }
  ["input", "change"].forEach(function (ev) { ex.addEventListener(ev, remCheck); });
  off.addEventListener("change", remCheck); stSel.addEventListener("change", remCheck);
  document.querySelectorAll(".quick button").forEach(function (b) { b.addEventListener("click", function () { setTimeout(remCheck, 0); }); });
  remCheck();
})();
(function () {
  var FIX_T = ' . json_encode(expiry_time()) . ';
  var exp = document.getElementById("expiry_date"), pkg = document.getElementById("package_id"), amt = document.getElementById("bill_amount"), mb = document.getElementById("make_bill");
  function pad(n){return String(n).padStart(2,"0");}
  document.querySelectorAll(".quick button").forEach(function (b) {
    b.addEventListener("click", function () {
      var d = new Date(); var day = d.getDate(); d.setDate(1); d.setMonth(d.getMonth() + parseInt(b.dataset.m, 10));
      var last = new Date(d.getFullYear(), d.getMonth() + 1, 0).getDate(); d.setDate(Math.min(day, last));
      var t = FIX_T || (exp.value ? exp.value.slice(11, 16) : pad(new Date().getHours()) + ":00");
      exp.value = d.getFullYear() + "-" + pad(d.getMonth() + 1) + "-" + pad(d.getDate()) + "T" + t;
    });
  });
  var rc = document.getElementById("received");
  function syncAmt(){ if (amt) { var o = pkg.options[pkg.selectedIndex]; amt.value = o && o.dataset.price ? o.dataset.price : ""; if (rc) rc.value = amt.value; } }
  pkg.addEventListener("change", syncAmt); syncAmt();
  if (amt && rc) amt.addEventListener("input", function(){ rc.value = amt.value; });
  if (mb) mb.addEventListener("change", function(){ document.getElementById("bill_box").style.display = mb.checked ? "" : "none"; });
})();
</script>'); ?>
