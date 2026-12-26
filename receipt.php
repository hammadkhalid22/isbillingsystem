<?php
/* Payment receipt */
require __DIR__ . '/lib.php';
require_login();
check_csrf();
$id = (int)get('id', '0');
$p = one("SELECT p.*, c.name AS customer_name, c.phone, c.cnic, c.address, c.user_id FROM payments p JOIN customers c ON c.id = p.customer_id WHERE p.id = ?", [$id]);
if (!$p) { http_response_code(404); exit('Receipt not found.'); }
$s = settings();
$cid = (int)$p['customer_id'];
$c = get_customer($cid);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    once_check("receipt.php?id=$id");
    if (post('action') === 'delete') {
        q("DELETE FROM payments WHERE id = ?", [$id]);
        recompute_customer($cid);
        flash('Payment ' . receipt_no($id) . ' deleted.');
        redirect("customer.php?id=$cid");
    }
    if (post('action') === 'send') {
        $r = notify_payment($id);
        flash($r === null ? 'WhatsApp API is not set up, or payment messages are turned off in Settings.' : ($r[0] ? 'Receipt sent on WhatsApp.' : 'Not sent: ' . $r[1]), $r && $r[0] ? 'success' : 'error');
    }
    redirect("receipt.php?id=$id");
}
$alloc = all("SELECT a.amount, b.id AS bill_id, b.bill_month, b.amount AS bill_amount, b.paid_amount, b.status FROM payment_allocations a
              JOIN bills b ON b.id = a.bill_id WHERE a.payment_id = ? ORDER BY b.period_from, b.id", [$id]);
$used = array_sum(array_column($alloc, 'amount'));
$due = customer_due($cid);
[$waText] = build_message($c, $s, 'payment', ['paid' => $p['amount']]);
page_header('Receipt ' . receipt_no($id), 'bills', "customer.php?id=$cid");
?>
<div class="actions no-print" style="margin-bottom:14px">
  <a class="btn primary" href="slip.php?p=<?= $id ?>&amp;print=1"><?= icon('print') ?> Thermal slip print</a>
  <?php if (wa_configured($s, $c)): ?><form class="inline" method="post" action="slip.php?p=<?= $id ?>" data-confirm="Send slip on WhatsApp?" data-text="The payment slip will be sent to <?= e($p['customer_name']) ?> (<?= e(format_pakistan_mobile((string)$p['phone'])) ?>)." data-yes="Yes, send"><?= csrf_field() ?><?= once_field() ?><input type="hidden" name="action" value="send"><button class="btn wa"><?= icon('chat') ?> Slip on WhatsApp</button></form><?php endif; ?>
  <button class="btn" onclick="window.print()"><?= icon('print') ?> A4 Print / PDF</button>
  <?php if (wa_configured($s, $c)): ?><form class="inline" method="post" data-confirm="Send text receipt?" data-text="A text receipt will be sent to <?= e($p['customer_name']) ?> (<?= e(format_pakistan_mobile((string)$p['phone'])) ?>)." data-yes="Yes, send"><?= csrf_field() ?><?= once_field() ?><input type="hidden" name="action" value="send"><button class="btn"><?= icon('chat') ?> Send text receipt</button></form><?php endif; ?>
  <a class="btn" target="_blank" rel="noopener" href="<?= e(wa_link($p['phone'], $waText)) ?>"><?= icon('chat') ?> Open in WhatsApp</a>
  <a class="btn" href="statement.php?id=<?= $cid ?>"><?= icon('bill') ?> Statement</a>
</div>
<div class="card pad" style="max-width:640px">
  <div style="display:flex;justify-content:space-between;gap:14px;border-bottom:2px solid var(--brand);padding-bottom:14px;margin-bottom:14px">
    <div><div style="font-size:20px;font-weight:700;color:var(--brand)"><?= e($s['company_name']) ?></div>
      <?php if ($s['company_address']): ?><div class="small muted"><?= e($s['company_address']) ?></div><?php endif; ?>
      <?php if ($s['company_phone']): ?><div class="small muted">Phone: <?= e($s['company_phone']) ?></div><?php endif; ?></div>
    <div style="text-align:right"><div class="small muted">PAYMENT RECEIPT</div><b style="font-size:17px"><?= receipt_no($id) ?></b><div class="small muted"><?= fdt($p['paid_at']) ?></div></div>
  </div>
  <dl class="sumrows">
    <div><dt>Customer</dt><dd><?= e($p['customer_name']) ?> (#<?= $cid ?>)</dd></div>
    <?php if ($p['user_id']): ?><div><dt>User ID</dt><dd><?= e($p['user_id']) ?></dd></div><?php endif; ?>
    <div><dt>Phone</dt><dd><?= e(format_pakistan_mobile((string)$p['phone'])) ?></dd></div>
    <div><dt>Method</dt><dd><?= e($p['method']) ?></dd></div>
    <div><dt>Received by</dt><dd><?= e($p['received_by'] ?: '-') ?></dd></div>
    <?php if ($p['notes']): ?><div><dt>Notes</dt><dd><?= e($p['notes']) ?></dd></div><?php endif; ?>
  </dl>
  <h3 style="font-size:14px;margin:16px 0 6px;color:var(--ink-2)">Where this payment was applied</h3>
  <dl class="sumrows">
    <?php foreach ($alloc as $a): ?>
    <div><dt><a href="bill.php?id=<?= $a['bill_id'] ?>"><?= bill_no($a['bill_id']) ?></a> · <?= month_label($a['bill_month']) ?> <?= bill_badge($a['status']) ?></dt><dd><?= cur() ?> <?= money($a['amount']) ?></dd></div>
    <?php endforeach; ?>
    <?php if ($p['amount'] - $used > 0.5): ?><div><dt>Advance (deducted from the next bill)</dt><dd class="green"><?= cur() ?> <?= money($p['amount'] - $used) ?></dd></div><?php endif; ?>
  </dl>
  <div class="due-box clear" style="margin:16px 0 8px"><div><div class="small muted">Received</div><div class="big"><?= cur() ?> <?= money($p['amount']) ?></div></div>
    <div style="text-align:right"><div class="small muted">Balance now</div><div style="font-weight:700;font-size:17px;color:<?= $due > 0.5 ? 'var(--red)' : 'var(--green)' ?>"><?= fmt_due($due) ?></div></div></div>
  <p class="small muted" style="text-align:center;margin:12px 0 0">Thank you! This is a computer-generated receipt.</p>
</div>
<form class="inline no-print" method="post" data-confirm="Delete payment <?= receipt_no($id) ?>?" data-text="<?= cur() ?> <?= money($p['amount']) ?> from <?= e($p['customer_name']) ?> will be removed and the bills will be recalculated." data-yes="Yes, delete" data-tone="danger"><?= csrf_field() ?><?= once_field() ?><input type="hidden" name="action" value="delete"><button class="btn sm danger"><?= icon('trash') ?> Delete payment</button></form>
<?php page_footer(); ?>
