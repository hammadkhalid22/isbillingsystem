<?php
/* Customer se payment lena (poori ya thori). Payment purane bill se pehle jama hoti hai. */
require __DIR__ . '/lib.php';
require_login();
check_csrf();
$id = (int)get('id', '0');
$c = get_customer($id);
$s = settings();
$due = customer_due($id);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    once_check("customer.php?id=$id");
    $amount = (float)post('amount', '0');
    if ($amount <= 0) { flash('Enter a valid amount.', 'error'); redirect("payment.php?id=$id"); }
    $paidAt = parse_dt(post('paid_at')) ?: now();
    $method = in_array(post('method'), PAYMENT_METHODS, true) ? post('method') : 'Cash';
    $pid = add_payment($id, $amount, $method, $paidAt, post('notes'));
    flash('Payment ' . receipt_no($pid) . ' saved · ' . fmt_due(customer_due($id)));
    if (post('notify')) { $r = notify_payment($pid); if ($r && !$r[0]) flash('WhatsApp message was not sent: ' . $r[1], 'error'); }
    if (post('send_slip') && wa_configured($s, $c)) { [$ok, $info, $mode, $note] = send_slip($id, $pid); flash($ok ? ($mode === 'image' ? 'Slip (image) sent on WhatsApp.' : 'Slip sent on WhatsApp as text.') : 'Slip not sent: ' . $info, $ok ? 'success' : 'error'); if ($ok && $note !== '') flash($note, 'error'); }
    redirect("receipt.php?id=$pid");
}
$open = all("SELECT * FROM bills WHERE customer_id = ? AND status <> 'paid' ORDER BY COALESCE(period_from, created_at), id", [$id]);
page_header('Payment — ' . $c['name'], 'customers', "customer.php?id=$id");
?>
<div class="page-head">
  <div class="hero"><span class="avatar <?= customer_state($c) ?>"><?= initials($c['name']) ?></span>
    <div><h1>Receive payment</h1><p class="sub"><?= e($c['name']) ?><?= $c['user_id'] ? ' · ' . e($c['user_id']) : '' ?> · <?= e(format_pakistan_mobile((string)$c['phone'])) ?></p></div></div>
</div>
<div class="grid grid-2">
  <form method="post" class="card pad" data-confirm-js="payConfirm" data-yes="Yes, receive">
    <?= csrf_field() ?><?= once_field() ?>
    <div class="due-box <?= $due > 0.5 ? 'due' : ($due < -0.5 ? 'adv' : 'clear') ?>">
      <div><div class="small muted">Total due</div><div class="big"><?= $due < -0.5 ? cur() . ' ' . money(-$due) . ' advance' : cur() . ' ' . money(max(0, $due)) ?></div></div>
    </div>
    <div class="field"><label>Amount received (<?= cur() ?>)</label><input type="number" step="1" min="1" name="amount" id="amount" value="<?= $due > 0.5 ? round($due) : '' ?>" inputmode="numeric" required autofocus>
      <div class="hint" id="after"></div></div>
    <div class="grid grid-2" style="gap:0 14px">
      <div class="field"><label>Method</label><select name="method" id="method"><?php foreach (PAYMENT_METHODS as $m): ?><option><?= $m ?></option><?php endforeach; ?></select></div>
      <div class="field"><label>Date &amp; time</label><input type="datetime-local" name="paid_at" value="<?= dt_input(now()) ?>"></div>
    </div>
    <div class="field"><label>Notes</label><input type="text" name="notes" placeholder="Optional"></div>
    <?php if (wa_configured($s, $c)): ?><div class="field"><label class="check"><input type="checkbox" name="send_slip" value="1" checked> Send slip on WhatsApp</label>
      <label class="check" style="margin-top:8px"><input type="checkbox" name="notify" value="1"> Also send a text receipt</label></div><?php endif; ?>
    <button class="btn primary block"><?= icon('check') ?> Save payment</button>
  </form>
  <div class="card">
    <div class="card-head"><h2>Unpaid bills</h2><span class="count"><?= count($open) ?></span></div>
    <p class="small muted" style="margin:-6px 18px 10px">The payment goes to the oldest bill first.</p>
    <div class="list">
      <?php foreach ($open as $b): ?>
      <div class="item"><a class="item-link" href="bill.php?id=<?= $b['id'] ?>"><span class="avatar <?= $b['status'] ?>"><?= icon('bill') ?></span>
        <span class="item-main"><span class="item-title"><?= month_label($b['bill_month']) ?> <?= bill_badge($b['status']) ?></span>
          <span class="item-meta"><?= bill_no($b['id']) ?> · bill <?= cur() ?> <?= money($b['amount']) ?><?= $b['paid_amount'] > 0 ? ' · paid ' . money($b['paid_amount']) : '' ?></span></span>
        <span class="item-side"><span class="amt" style="color:var(--red)"><?= cur() ?> <?= money($b['amount'] - $b['paid_amount']) ?></span><span class="item-meta">due</span></span></a></div>
      <?php endforeach; ?>
      <?php if (!$open): ?><div class="empty">No unpaid bills. The payment will be kept as advance.</div><?php endif; ?>
    </div>
  </div>
</div>
<?php page_footer('<script>(function(){var due=' . json_encode(round($due, 2)) . ',cur=' . json_encode($s['currency']) . ',who=' . json_encode($c['name']) . ',a=document.getElementById("amount"),h=document.getElementById("after");
function m(n){return cur+" "+Math.round(n).toLocaleString("en-US");}
function left(){return due-(parseFloat(a.value)||0);}
function txt(x){return x>0.5?"Will remain due: "+m(x):(x<-0.5?"Advance: "+m(-x)+" (deducted from the next bill)":"Account will be fully cleared");}
function u(){h.textContent=txt(left());}
window.payConfirm=function(){return{title:"Receive "+m(parseFloat(a.value)||0)+" from "+who+"?",text:"Method: "+document.getElementById("method").value+"\\n"+txt(left())};};
a.addEventListener("input",u);u();})();</script>'); ?>
