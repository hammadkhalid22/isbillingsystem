<?php
require __DIR__ . '/lib.php';
require_login();
check_csrf();
$id = (int)get('id', '0');
$c = get_customer($id);
$s = settings();
$packages = all("SELECT * FROM packages ORDER BY active DESC, price");
$suggest = next_expiry($c['expiry_date']);
$prevDue = customer_due($id);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    once_check("customer.php?id=$id");
    $newExp = parse_dt(post('new_expiry'));
    $pkg = one("SELECT * FROM packages WHERE id = ?", [(int)post('package_id')]);
    $nextPackageId = (int)($pkg['id'] ?? $c['package_id'] ?? 0);
    $amount = (float)post('amount', '0');
    $recv = max(0, (float)post('received', '0'));
    $month = preg_match('/^\d{4}-\d{2}$/', post('bill_month')) ? post('bill_month') : null;
    if (!$newExp) { flash('Enter a valid new expiry date and time.', 'error'); redirect("renew.php?id=$id"); }
    if ($amount < 0) { flash('Enter a valid amount.', 'error'); redirect("renew.php?id=$id"); }
    if (!empty($c['dealer_id']) && (!$nextPackageId || !dealer_has_package((int)$c['dealer_id'], $nextPackageId))) {
        flash('This package is not assigned to the customer’s dealer.', 'error');
        redirect("renew.php?id=$id");
    }
    // Double renew se bachao: isi expiry tak ka bill pehle se bana ho to dobara mat banao
    $same = one("SELECT id FROM bills WHERE customer_id = ? AND period_to = ? ORDER BY id DESC LIMIT 1", [$id, $newExp]);
    if ($same) {
        flash('Already renewed — a bill up to ' . fdt($newExp) . ' already exists (' . bill_no($same['id']) . '), so nothing was added twice.', 'error');
        redirect("bill.php?id={$same['id']}");
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        // customer row ko lock karo: do request ek saath aayen to ek ke baad ek chalen
        one("SELECT id FROM customers WHERE id = ? FOR UPDATE", [$id]);
        if (one("SELECT 1 FROM bills WHERE customer_id = ? AND period_to = ?", [$id, $newExp])) {
            $pdo->rollBack();
            flash('Already renewed — this renewal was just saved by another click.', 'error');
            redirect("customer.php?id=$id");
        }
        q("UPDATE customers SET expiry_date = ?, package_id = ?, status = 'active' WHERE id = ?", [$newExp, $nextPackageId, $id]);
        $c2 = get_customer($id);
        $method = in_array(post('method'), PAYMENT_METHODS, true) ? post('method') : 'Cash';
        $bid = create_bill($c2, $amount, add_month($newExp, -1), $newExp, post('notes'), $month);
        $pid = $recv > 0 ? add_payment($id, $recv, $method) : 0;
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $left = customer_due($id);
    flash('Renewed! New expiry ' . fdt($newExp) . ' · Bill ' . bill_no($bid) . ($recv > 0 ? ' · received ' . cur() . ' ' . money($recv) : '') . ' · ' . fmt_due($left));
    if (post('notify')) {
        $r = $pid ? notify_payment($pid) : notify_bill($bid);
        if ($r && !$r[0]) flash('WhatsApp message was not sent: ' . $r[1], 'error');
    }
    redirect("bill.php?id=$bid");
}

$st = customer_state($c);
page_header('Renew — ' . $c['name'], 'customers', "customer.php?id=$id");
?>
<div class="page-head">
  <div class="hero"><span class="avatar <?= $st ?>"><?= initials($c['name']) ?></span>
    <div><h1>Renew / Bill</h1><p class="sub"><?= e($c['name']) ?><?= $c['user_id'] ? ' · ' . e($c['user_id']) : '' ?> · <?= e(format_pakistan_mobile((string)$c['phone'])) ?></p></div></div>
</div>
<form method="post" class="card pad" style="max-width:760px" id="renewForm" data-confirm-js="renewConfirm" data-yes="Yes, renew">
  <?= csrf_field() ?><?= once_field() ?>
  <div class="grid grid-2" style="gap:0 14px">
    <div class="expiry-box <?= $st ?>"><?= icon('clock') ?>
      <div><div class="small muted">Current expiry</div><div class="big"><?= fdt($c['expiry_date']) ?></div>
        <div class="small <?= $st ?>-t"><?= $c['expiry_date'] ? human_left($c['expiry_date']) : '' ?></div></div></div>
    <div class="expiry-box" style="background:var(--brand-soft)"><?= icon('refresh') ?>
      <div><div class="small muted">New expiry (<?= expiry_time() !== '' ? 'same date next month, at ' . date('h:i A', strtotime(expiry_time())) : 'same date &amp; time, next month' ?>)</div><div class="big" id="new_label"><?= fdt($suggest) ?></div></div></div>
  </div>

  <div class="grid grid-2" style="gap:0 18px">
    <div class="field"><label>New expiry date &amp; time</label><input type="datetime-local" name="new_expiry" id="new_expiry" value="<?= dt_input($suggest) ?>" required>
      <div class="quick"><button type="button" data-m="1">+1 month</button><button type="button" data-m="2">+2</button><button type="button" data-m="3">+3</button><button type="button" data-m="6">+6</button></div></div>
    <div class="field"><label>Package</label><select name="package_id" id="package_id">
      <?php foreach ($packages as $p): ?>
      <option value="<?= $p['id'] ?>" data-price="<?= (int)$p['price'] ?>" <?= (int)$c['package_id'] === (int)$p['id'] ? 'selected' : '' ?>><?= e($p['name']) ?> — <?= cur() ?> <?= money($p['price']) ?></option>
      <?php endforeach; ?></select></div>
    <div class="field"><label>This month's bill (<?= cur() ?>)</label><input type="number" step="1" min="0" name="amount" id="amount" inputmode="numeric" required></div>
    <div class="field"><label>Bill month</label><input type="month" name="bill_month" id="bill_month" value="<?= date('Y-m', strtotime(add_month($suggest, -1))) ?>">
      <div class="hint">The monthly report counts the bill in this month.</div></div>
  </div>

  <dl class="sumrows card pad" style="background:#fafbfc;box-shadow:none">
    <div><dt>Previous balance</dt><dd class="<?= $prevDue > 0.5 ? 'red' : ($prevDue < -0.5 ? 'green' : '') ?>"><?= $prevDue < -0.5 ? '− ' . cur() . ' ' . money(-$prevDue) . ' (advance)' : cur() . ' ' . money(max(0, $prevDue)) ?></dd></div>
    <div><dt>This month's bill</dt><dd id="s_bill">—</dd></div>
    <div class="total"><dt>Total payable</dt><dd id="s_total">—</dd></div>
  </dl>

  <div class="grid grid-2" style="gap:0 18px">
    <div class="field"><label>Received now (<?= cur() ?>)</label><input type="number" step="1" min="0" name="received" id="received" inputmode="numeric">
      <div class="quick"><button type="button" id="q_full">Full</button><button type="button" id="q_bill">This month only</button><button type="button" id="q_zero">Nothing now</button></div>
      <div class="hint" id="s_after"></div></div>
    <div class="field"><label>Method</label><select name="method" id="method"><?php foreach (PAYMENT_METHODS as $m): ?><option><?= $m ?></option><?php endforeach; ?></select></div>
  </div>
  <?php if (wa_configured($s, $c)): ?><div class="field"><label class="check"><input type="checkbox" name="notify" value="1" checked> Send bill / receipt to the customer on WhatsApp</label></div><?php endif; ?>
  <div class="field"><label>Notes</label><input type="text" name="notes" placeholder="Optional"></div>
  <div class="form-actions"><button class="btn primary"><?= icon('check') ?> Renew &amp; create bill</button>
    <a class="btn" href="customer.php?id=<?= $id ?>">Cancel</a></div>
</form>
<?php page_footer('<script>
(function () {
  var base = "' . dt_input($c['expiry_date'] ? at_expiry_time($c['expiry_date']) : now()) . '", prev = ' . json_encode(round($prevDue, 2)) . ', cur = ' . json_encode(settings()['currency']) . ', who = ' . json_encode($c['name']) . ';
  var ne = document.getElementById("new_expiry"), lbl = document.getElementById("new_label"), pkg = document.getElementById("package_id"),
      amt = document.getElementById("amount"), rc = document.getElementById("received"), bm = document.getElementById("bill_month");
  function pad(n){return String(n).padStart(2,"0");}
  function money(n){ return cur + " " + Math.round(n).toLocaleString("en-US"); }
  function fmt(v){ if(!v) return "-"; var d=new Date(v); var h=d.getHours(), ap=h>=12?"PM":"AM"; h=h%12||12;
    return pad(d.getDate())+"-"+pad(d.getMonth()+1)+"-"+d.getFullYear()+" "+pad(h)+":"+pad(d.getMinutes())+" "+ap; }
  function addMonths(v, m){ var d=new Date(v); var day=d.getDate(); d.setDate(1); d.setMonth(d.getMonth()+m);
    var last=new Date(d.getFullYear(), d.getMonth()+1, 0).getDate(); d.setDate(Math.min(day,last));
    if (d <= new Date() && m < 120) return addMonths(v, m + 1);
    return d.getFullYear()+"-"+pad(d.getMonth()+1)+"-"+pad(d.getDate())+"T"+pad(d.getHours())+":"+pad(d.getMinutes()); }
  function setMonth(){ if (!ne.value) return; var d = new Date(ne.value); d.setDate(1); d.setMonth(d.getMonth()-1); bm.value = d.getFullYear()+"-"+pad(d.getMonth()+1); }
  function total(){ return Math.max(0, prev + (parseFloat(amt.value)||0)); }
  function after(){ return prev + (parseFloat(amt.value)||0) - (parseFloat(rc.value)||0); }
  function summary(){
    document.getElementById("s_bill").textContent = money(parseFloat(amt.value)||0);
    document.getElementById("s_total").textContent = money(total());
    var a = after();
    document.getElementById("s_after").textContent = a > 0.5 ? "Will remain due: " + money(a) + " (added to the next bill)" : (a < -0.5 ? "Advance: " + money(-a) + " (deducted from the next bill)" : "Account will be fully cleared");
  }
  window.renewConfirm = function () {
    var a = after(), r = parseFloat(rc.value)||0;
    return { title: "Renew " + who + "?",
      text: "New expiry: " + fmt(ne.value) + "\\nBill: " + money(parseFloat(amt.value)||0) + "  ·  Received now: " + money(r) + (r > 0 ? " (" + document.getElementById("method").value + ")" : "") +
            "\\n" + (a > 0.5 ? "Remaining due: " + money(a) : (a < -0.5 ? "Advance: " + money(-a) : "Account will be cleared")) };
  };
  document.querySelectorAll(".quick button[data-m]").forEach(function(b){ b.addEventListener("click", function(){ ne.value = addMonths(base, parseInt(b.dataset.m,10)); lbl.textContent = fmt(ne.value); setMonth(); }); });
  ne.addEventListener("input", function(){ lbl.textContent = fmt(ne.value); setMonth(); });
  document.getElementById("q_full").onclick = function(){ rc.value = Math.round(total()); summary(); };
  document.getElementById("q_bill").onclick = function(){ rc.value = amt.value; summary(); };
  document.getElementById("q_zero").onclick = function(){ rc.value = 0; summary(); };
  function syncAmt(){ var o = pkg.options[pkg.selectedIndex]; if (o) amt.value = o.dataset.price; rc.value = Math.round(total()); summary(); }
  pkg.addEventListener("change", syncAmt); amt.addEventListener("input", function(){ rc.value = Math.round(total()); summary(); }); rc.addEventListener("input", summary);
  syncAmt();
})();
</script>'); ?>
