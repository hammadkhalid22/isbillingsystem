<?php
/* Customer ki card history: kitne card load hue, kitna jama, kitna baqi + purane mahino ki history daalna */
require __DIR__ . '/lib.php';
require_login();
check_csrf();
$id = (int)get('id', '0');
$c = get_customer($id);

/** Customer ki expiry wali tareekh/waqt us mahine mein (31 wale mahine aakhri din par) */
function card_start(string $ym, ?string $expiry): string {
    $day = $expiry ? (int)date('j', strtotime($expiry)) : 1;
    $time = $expiry ? date('H:i:s', strtotime($expiry)) : '12:00:00';
    $last = (int)date('t', strtotime("$ym-01"));
    return $ym . '-' . str_pad((string)min($day, $last), 2, '0', STR_PAD_LEFT) . " $time";
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'save') {
    once_check("history.php?id=$id");
    $months = $_POST['month'] ?? [];
    $amounts = $_POST['amount'] ?? [];
    $paids = $_POST['paid'] ?? [];
    $dates = $_POST['paid_date'] ?? [];
    $method = in_array(post('method'), PAYMENT_METHODS, true) ? post('method') : 'Cash';
    $opening = max(0, (float)post('opening', '0'));
    $have = array_flip(array_column(all("SELECT DISTINCT bill_month FROM bills WHERE customer_id = ?", [$id]), 'bill_month'));
    $rows = []; $skipped = []; $bad = 0;
    foreach ((array)$months as $i => $m) {
        $m = trim((string)$m);
        $amt = (float)($amounts[$i] ?? 0);
        $pd = max(0, (float)($paids[$i] ?? 0));
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m) || $m > date('Y-m') || $amt < 0) { $bad++; continue; }
        if (isset($have[$m]) || isset($rows[$m])) { $skipped[] = month_label($m); continue; }
        $dt = trim((string)($dates[$i] ?? ''));
        $rows[$m] = [$amt, $pd, valid_date($dt) ? $dt : null];
    }
    if (!$rows && $opening <= 0) {
        flash('Nothing was saved.' . ($skipped ? ' Already exist: ' . implode(', ', $skipped) . '.' : '') . ($bad ? " $bad month(s) were invalid or in the future." : ''), 'error');
        redirect("history.php?id=$id");
    }
    ksort($rows);
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $by = $_SESSION['full_name'] ?? '';
        $billSum = 0; $paidSum = 0;
        if ($opening > 0) {
            $first = $rows ? array_key_first($rows) : date('Y-m');
            $om = date('Y-m', strtotime("$first-01 -1 month"));
            $from = "$om-01 00:00:00";
            q("INSERT INTO bills (customer_id, package_name, amount, bill_month, period_from, period_to, status, notes, created_by, created_at)
               VALUES (?,?,?,?,?,?,'unpaid',?,?,?)", [$id, OPENING_NAME, $opening, $om, $from, $from, 'Previous balance (old history)', $by, $from]);
            $billSum += $opening;
        }
        foreach ($rows as $m => [$amt, $pd, $dt]) {
            $from = card_start($m, $c['expiry_date']);
            q("INSERT INTO bills (customer_id, package_name, amount, bill_month, period_from, period_to, status, notes, created_by, created_at)
               VALUES (?,?,?,?,?,?,'unpaid',?,?,?)", [$id, $c['package_name'] ?: 'Card', $amt, $m, $from, add_month($from), 'Old history', $by, $from]);
            $billSum += $amt;
            if ($pd > 0) {
                $at = $dt ? "$dt " . date('H:i:s', strtotime($from)) : $from;
                q("INSERT INTO payments (customer_id, amount, method, paid_at, notes, received_by, created_at) VALUES (?,?,?,?,?,?,?)",
                  [$id, $pd, $method, $at, 'Old history · ' . month_label($m), $by, $at]);
                $paidSum += $pd;
            }
        }
        recompute_customer($id);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    $msg = count($rows) . ' card(s)' . ($opening > 0 ? ' + previous balance' : '') . ' added · billed ' . cur() . ' ' . money($billSum) . ' · received ' . cur() . ' ' . money($paidSum)
         . ' · now: ' . fmt_due(customer_due($id));
    if ($skipped) $msg .= ' · skipped (already existed): ' . implode(', ', $skipped);
    flash($msg);
    redirect("history.php?id=$id");
}

$bills = all("SELECT * FROM bills WHERE customer_id = ? ORDER BY COALESCE(period_from, created_at), id", [$id]);
$cardBills = array_values(array_filter($bills, fn($b) => $b['package_name'] !== OPENING_NAME));
$billed = array_sum(array_column($bills, 'amount'));
$paidTotal = (float)val("SELECT COALESCE(SUM(amount),0) FROM payments WHERE customer_id = ?", [$id]);
$due = customer_due($id);
$existing = array_values(array_unique(array_column($bills, 'bill_month')));
$firstExisting = $existing ? min($existing) : date('Y-m');
// Default: pehla card start date ke mahine se (warna 6 mahine pehle), aur pehle mojood bill se pehle tak
$defFirst = $c['start_date'] && substr($c['start_date'], 0, 7) < $firstExisting ? substr($c['start_date'], 0, 7) : date('Y-m', strtotime("$firstExisting-01 -6 month"));
$defCount = max(1, (int)((strtotime("$firstExisting-01") - strtotime("$defFirst-01")) / 86400 / 30.4 + .5));
if (!$existing) $defCount = max(1, $defCount + 1);
$isNewFlow = get('new') === '1';

page_header('Card history · ' . $c['name'], 'customers', "customer.php?id=$id");
?>
<div class="page-head">
  <div class="hero"><span class="avatar <?= customer_state($c) ?>"><?= initials($c['name']) ?></span>
    <div><h1>Card history</h1><p class="sub"><a href="customer.php?id=<?= $id ?>"><?= e($c['name']) ?></a> · <?= e(format_pakistan_mobile((string)$c['phone'])) ?><?= $c['package_name'] ? ' · ' . e($c['package_name']) : '' ?></p></div></div>
  <div class="actions"><a class="btn" href="statement.php?id=<?= $id ?>"><?= icon('bill') ?> Statement</a><a class="btn" href="customer.php?id=<?= $id ?>"><?= icon('back') ?> Customer</a></div>
</div>

<?php if ($isNewFlow): ?><div class="notice"><?= icon('clock') ?><div>Customer saved. Now enter the <b>previous months' cards</b> and the money received below — the system will work out the balance.</div></div><?php endif; ?>

<div class="stats">
  <div class="stat brand"><span class="label">Cards loaded</span><span class="value"><?= count($cardBills) ?></span><span class="foot"><?= $cardBills ? 'since ' . month_label($cardBills[0]['bill_month']) : 'none yet' ?></span></div>
  <div class="stat"><span class="label">Total billed</span><span class="value"><?= cur() ?> <?= money($billed) ?></span><span class="foot">all months</span></div>
  <div class="stat green"><span class="label">Total paid</span><span class="value"><?= cur() ?> <?= money($paidTotal) ?></span><span class="foot"><?= $billed > 0 ? round(min($paidTotal, $billed) / $billed * 100) : 0 ?>% collected</span></div>
  <div class="stat <?= $due > 0.5 ? 'red' : 'green' ?>"><span class="label"><?= $due < -0.5 ? 'Advance' : 'Balance due' ?></span><span class="value"><?= cur() ?> <?= money(abs($due)) ?></span><span class="foot"><?= $due > 0.5 ? 'to collect' : ($due < -0.5 ? 'customer credit' : 'account clear') ?></span></div>
</div>

<div class="card">
  <div class="card-head"><h2>Cards by month</h2><span class="count"><?= count($bills) ?></span></div>
  <?php if ($bills): ?>
  <div class="table-wrap"><table>
    <tr><th>Month</th><th class="hide-mobile">Package</th><th class="num">Card</th><th class="num">Paid</th><th class="num">Due</th><th>Status</th></tr>
    <?php $run = 0; foreach ($bills as $b): $left = (float)$b['amount'] - (float)$b['paid_amount']; ?>
    <tr><td><a href="bill.php?id=<?= $b['id'] ?>"><b><?= month_label($b['bill_month']) ?></b></a></td>
      <td class="hide-mobile"><?= e(pkg_label($b['package_name'])) ?></td>
      <td class="num"><?= money($b['amount']) ?></td>
      <td class="num" style="color:var(--green)"><?= money($b['paid_amount']) ?></td>
      <td class="num" style="color:<?= $left > 0.5 ? 'var(--red)' : 'var(--muted)' ?>"><?= money($left) ?></td>
      <td><?= bill_badge($b['status']) ?></td></tr>
    <?php endforeach; ?>
    <tr><td><b>Total</b></td><td class="hide-mobile"></td><td class="num"><b><?= money($billed) ?></b></td><td class="num"><b style="color:var(--green)"><?= money(array_sum(array_column($bills, 'paid_amount'))) ?></b></td>
      <td class="num"><b style="color:var(--red)"><?= money(array_sum(array_map(fn($b) => (float)$b['amount'] - (float)$b['paid_amount'], $bills))) ?></b></td><td></td></tr>
  </table></div>
  <?php else: ?><div class="empty">No cards / bills yet. Add the old history below.</div><?php endif; ?>
</div>

<form method="post" class="card pad" id="hf" data-confirm-js="histConfirm" data-yes="Yes, save">
  <?= csrf_field() ?><?= once_field() ?><input type="hidden" name="action" value="save">
  <h2 style="margin-bottom:4px">Add old history</h2>
  <p class="small muted" style="margin:0 0 14px">For an existing customer (e.g. with you for 7 months): when the first card was loaded, how many cards and how much money was received. No WhatsApp message is sent.</p>
  <div class="grid grid-3" style="gap:0 16px">
    <div class="field"><label>First card month</label><input type="month" id="g_first" value="<?= e($defFirst) ?>" max="<?= date('Y-m') ?>"></div>
    <div class="field"><label>Number of cards (months)</label><input type="number" id="g_count" min="1" max="60" value="<?= $defCount ?>" inputmode="numeric"></div>
    <div class="field"><label>Amount per card (<?= cur() ?>)</label><input type="number" id="g_amt" min="0" step="1" value="<?= (int)($c['package_price'] ?? 0) ?>" inputmode="numeric"></div>
    <div class="field"><label>How much was received?</label><select id="g_mode">
      <option value="all">All cards paid in full</option><option value="total">A total amount (one figure)</option><option value="none">Nothing received</option><option value="manual">I'll enter each month</option></select></div>
    <div class="field" id="g_total_f" style="display:none"><label>Total received (<?= cur() ?>)</label><input type="number" id="g_total" min="0" step="1" inputmode="numeric">
      <div class="hint">Applied starting from the oldest month.</div></div>
    <div class="field"><label>Method</label><select name="method"><?php foreach (PAYMENT_METHODS as $m): ?><option><?= $m ?></option><?php endforeach; ?></select></div>
  </div>
  <div class="form-actions" style="margin:0 0 14px"><button type="button" class="btn" id="g_make"><?= icon('refresh') ?> Build table</button></div>

  <div class="table-wrap"><table class="hist-table" id="ht">
    <thead><tr><th>Month</th><th class="num">Card (<?= cur() ?>)</th><th class="num">Received (<?= cur() ?>)</th><th class="hide-mobile">Received on</th><th></th></tr></thead>
    <tbody></tbody></table></div>
  <div class="form-actions" style="margin:10px 0 4px"><button type="button" class="btn sm" id="g_add"><?= icon('plus') ?> Add a month</button></div>

  <div class="field" style="max-width:320px;margin-top:12px"><label>Older balance before this history (<?= cur() ?>)</label><input type="number" name="opening" id="g_open" min="0" step="1" value="0" inputmode="numeric">
    <div class="hint">Any amount owed from before these months. Otherwise 0.</div></div>

  <div class="hist-sum">
    <div><small>New cards</small><b id="s_n">0</b></div>
    <div><small>Billed</small><b id="s_b">0</b></div>
    <div><small>Received</small><b id="s_p" style="color:var(--green)">0</b></div>
    <div><small>Balance after saving</small><b id="s_d" style="color:var(--red)">0</b></div>
  </div>
  <div class="form-actions"><button class="btn primary" id="g_save"><?= icon('check') ?> Save history</button></div>
</form>
<?php
$js = json_encode(['existing' => $existing, 'due' => $due, 'now' => date('Y-m'), 'cur' => settings()['currency']]);
page_footer('<script>
(function () {
  var D = ' . $js . ', tb = document.querySelector("#ht tbody"), $ = function (i) { return document.getElementById(i); };
  function addM(ym, n) { var y = +ym.slice(0, 4), m = +ym.slice(5, 7) - 1 + n; y += Math.floor(m / 12); m = ((m % 12) + 12) % 12; return y + "-" + String(m + 1).padStart(2, "0"); }
  function fmt(v) { return Math.round(v).toLocaleString("en-US"); }
  function row(ym, amt, paid) {
    var tr = document.createElement("tr");
    tr.innerHTML = "<td><input type=month name=month[] required max=" + D.now + "></td>" +
      "<td class=num><input type=number name=amount[] min=0 step=1 inputmode=numeric style=\\"max-width:120px;text-align:right\\"></td>" +
      "<td class=num><input type=number name=paid[] min=0 step=1 inputmode=numeric style=\\"max-width:120px;text-align:right\\"></td>" +
      "<td class=hide-mobile><input type=date name=paid_date[]></td>" +
      "<td><button type=button class=\\"icon-btn rm\\" title=\\"Remove\\" aria-label=\\"Remove\\">&times;</button></td>";
    tr.querySelector("[name=\\"month[]\\"]").value = ym; tr.querySelector("[name=\\"amount[]\\"]").value = amt; tr.querySelector("[name=\\"paid[]\\"]").value = paid;
    tb.appendChild(tr); return tr;
  }
  function make() {
    tb.innerHTML = ""; var first = $("g_first").value, n = Math.max(1, Math.min(60, +$("g_count").value || 1)), amt = +$("g_amt").value || 0, mode = $("g_mode").value;
    if (!first) { $("g_first").focus(); return; }
    var left = +$("g_total").value || 0;
    for (var i = 0; i < n; i++) {
      var ym = addM(first, i); if (ym > D.now) break;
      var ex = D.existing.indexOf(ym) >= 0, p = 0;
      if (!ex) { if (mode === "all") p = amt; else if (mode === "total") { p = Math.min(amt, left); left -= p; } }
      var tr = row(ym, amt, mode === "manual" ? "" : p); if (ex) tr.classList.add("exists");
    }
    if (mode === "total" && left > 0) { var trs = tb.querySelectorAll("tr:not(.exists)"); if (trs.length) { var last = trs[trs.length - 1].querySelector("[name=\\"paid[]\\"]"); last.value = (+last.value || 0) + left; } }
    sum();
  }
  function sum() {
    var n = 0, b = 0, p = 0;
    tb.querySelectorAll("tr").forEach(function (tr) {
      var ym = tr.querySelector("[name=\\"month[]\\"]").value, ex = D.existing.indexOf(ym) >= 0; tr.classList.toggle("exists", ex);
      if (ex || !ym) return; n++; b += +tr.querySelector("[name=\\"amount[]\\"]").value || 0; p += +tr.querySelector("[name=\\"paid[]\\"]").value || 0;
    });
    var op = +$("g_open").value || 0, d = D.due + b + op - p;
    $("s_n").textContent = n; $("s_b").textContent = D.cur + " " + fmt(b + op); $("s_p").textContent = D.cur + " " + fmt(p);
    $("s_d").textContent = (d < -0.5 ? "Advance " : "") + D.cur + " " + fmt(Math.abs(d)); $("s_d").style.color = d > 0.5 ? "var(--red)" : "var(--green)";
  }
  $("g_mode").addEventListener("change", function () { $("g_total_f").style.display = this.value === "total" ? "" : "none"; make(); });
  ["g_first", "g_count", "g_amt", "g_total"].forEach(function (i) { $(i).addEventListener("change", make); });
  $("g_make").addEventListener("click", make);
  $("g_add").addEventListener("click", function () { var last = tb.querySelector("tr:last-child [name=\\"month[]\\"]"); var ym = last && last.value ? addM(last.value, 1) : ($("g_first").value || D.now);
    if (ym > D.now) ym = D.now; row(ym, $("g_amt").value || 0, $("g_mode").value === "all" ? ($("g_amt").value || 0) : 0); sum(); });
  tb.addEventListener("input", sum); $("g_open").addEventListener("input", sum);
  tb.addEventListener("click", function (e) { var b = e.target.closest(".rm"); if (b) { b.closest("tr").remove(); sum(); } });
  window.histConfirm = function () {
    var n = +$("s_n").textContent, op = +$("g_open").value || 0;
    if (!n && !op) { cfAsk({ title: "Nothing to save", text: "The table has no new month. Build the table first.", yes: "OK" }); return false; }
    return { title: "Save " + n + " card(s)" + (op ? " + previous balance" : "") + "?", text: "Billed: " + $("s_b").textContent + "  ·  Received: " + $("s_p").textContent + "\\nBalance after saving: " + $("s_d").textContent };
  };
  make();
})();
</script>');
