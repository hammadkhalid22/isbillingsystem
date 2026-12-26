<?php
/* Customer ki poori billing history (statement / khata) */
require __DIR__ . '/lib.php';
require_login();
$id = (int)get('id', '0');
$c = get_customer($id);
$s = settings();
$rows = customer_ledger($id);
$billed = array_sum(array_column($rows, 'debit'));
$paid = array_sum(array_column($rows, 'credit'));
$due = $billed - $paid;
page_header('Statement — ' . $c['name'], 'customers', "customer.php?id=$id");
?>
<div class="actions no-print" style="margin-bottom:14px">
  <button class="btn" onclick="window.print()"><?= icon('print') ?> Print / PDF</button>
  <?php if ($due > 0.5): ?><a class="btn primary" href="payment.php?id=<?= $id ?>"><?= icon('cash') ?> Receive payment</a><?php endif; ?>
  <a class="btn" href="customer.php?id=<?= $id ?>"><?= icon('user') ?> Customer</a>
</div>
<div class="card pad">
  <div style="display:flex;justify-content:space-between;gap:14px;flex-wrap:wrap;border-bottom:2px solid var(--brand);padding-bottom:14px;margin-bottom:14px">
    <div><div class="small muted">ACCOUNT STATEMENT</div><div style="font-size:20px;font-weight:700"><?= e($c['name']) ?></div>
      <div class="small muted">#<?= $id ?><?= $c['user_id'] ? ' · User ID ' . e($c['user_id']) : '' ?> · <?= e(format_pakistan_mobile((string)$c['phone'])) ?><?= $c['cnic'] ? ' · ' . e(format_pakistan_cnic((string)$c['cnic'])) : '' ?><?= $c['area_name'] ? ' · ' . e($c['area_name']) : '' ?></div>
      <div class="small muted"><?= e($c['package_name'] ?: '') ?> · Expiry <?= fdt($c['expiry_date']) ?></div></div>
    <div style="text-align:right"><div style="font-weight:700;color:var(--brand)"><?= e($s['company_name']) ?></div><div class="small muted">Date: <?= date('d-m-Y h:i A') ?></div></div>
  </div>
  <div class="stats" style="margin-bottom:14px">
    <div class="stat"><span class="label">Total billed</span><span class="value"><?= cur() ?> <?= money($billed) ?></span></div>
    <div class="stat green"><span class="label">Total paid</span><span class="value"><?= cur() ?> <?= money($paid) ?></span></div>
    <div class="stat <?= $due > 0.5 ? 'red' : 'green' ?>"><span class="label"><?= $due < -0.5 ? 'Advance' : 'Balance due' ?></span><span class="value"><?= cur() ?> <?= money(abs($due)) ?></span></div>
  </div>
  <div class="list show-mobile" style="margin:0 -14px">
    <?php foreach ($rows as $r): $isBill = $r['type'] === 'bill'; ?>
    <div class="item"><a class="item-link" href="<?= $isBill ? 'bill.php' : 'receipt.php' ?>?id=<?= $r['id'] ?>">
      <span class="avatar <?= $isBill ? $r['status'] : 'paid' ?>"><?= icon($isBill ? 'bill' : 'cash') ?></span>
      <span class="item-main"><span class="item-title"><?= $r['ref'] ?> <?= $isBill ? bill_badge($r['status']) : '' ?></span>
        <span class="item-meta"><?= fdate($r['date']) ?> · <?= e($r['desc']) ?></span></span>
      <span class="item-side"><span class="amt" style="color:<?= $isBill ? 'var(--red)' : 'var(--green)' ?>"><?= $isBill ? '' : '+' ?><?= money($isBill ? $r['debit'] : $r['credit']) ?></span>
        <span class="item-meta">Bal <?= $r['balance'] < -0.5 ? '(' . money(-$r['balance']) . ')' : money($r['balance']) ?></span></span></a></div>
    <?php endforeach; ?>
  </div>
  <div class="table-wrap hide-mobile"><table class="ledger">
    <tr><th>Date</th><th>Ref</th><th>Details</th><th class="num">Bill</th><th class="num">Paid</th><th class="num">Balance</th></tr>
    <?php foreach ($rows as $r): ?>
    <tr class="<?= $r['type'] ?>">
      <td class="nowrap"><?= fdate($r['date']) ?><div class="small muted"><?= date('h:i A', strtotime($r['date'])) ?></div></td>
      <td class="nowrap"><a href="<?= $r['type'] === 'bill' ? 'bill.php' : 'receipt.php' ?>?id=<?= $r['id'] ?>"><?= $r['ref'] ?></a></td>
      <td><?= e($r['desc']) ?> <?= $r['status'] ? bill_badge($r['status']) : '' ?></td>
      <td class="num d"><?= $r['debit'] ? money($r['debit']) : '' ?></td>
      <td class="num c"><?= $r['credit'] ? money($r['credit']) : '' ?></td>
      <td class="num bal"><?= $r['balance'] < -0.5 ? '(' . money(-$r['balance']) . ')' : money($r['balance']) ?></td>
    </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="6" class="empty">No bills or payments yet.</td></tr><?php endif; ?>
  </table></div>
  <p class="small muted" style="margin:12px 0 0">( ) in the balance = advance credit. Payments always go to the oldest unpaid bill first.</p>
</div>
<?php page_footer(); ?>
