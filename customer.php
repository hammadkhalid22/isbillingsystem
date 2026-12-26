<?php
require __DIR__ . '/lib.php';
require_login();
check_csrf();
$id = (int)get('id', '0');
$c = get_customer($id, true);
$nbDefinitions = customer_nb_import_field_definitions();
$nbColumns = customer_nb_import_columns();
$s = settings();
$isDealer = is_dealer_session();
$ownerSql = $isDealer ? ' AND dealer_id = ?' : (is_super_admin_session() ? '' : ' AND dealer_id IS NULL');
$ownerArgs = $isDealer ? [current_dealer_id()] : [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    once_check("customer.php?id=$id");
    switch (post('action')) {
        case 'add_promise':
            if ($isDealer) {
                http_response_code(403);
                exit('Only administrators can add payment promises.');
            }
            $amountText = post('promise_amount');
            $amountNormalized = ltrim($amountText, '0');
            if ($amountNormalized === '') $amountNormalized = '0';
            $promiseDate = post('promised_date');
            $promiseNote = post('promise_note');
            if (!preg_match('/^\d+$/D', $amountText) || (float)$amountText <= 0 ||
                strlen($amountNormalized) > 10 || (strlen($amountNormalized) === 10 && strcmp($amountNormalized, '9999999999') > 0)) {
                flash('Enter a valid promise amount greater than zero.', 'error');
                redirect("customer.php?id=$id");
            }
            if (!valid_date($promiseDate) || $promiseDate < today()) {
                flash('Choose today or a future promise date.', 'error');
                redirect("customer.php?id=$id");
            }
            if (mb_strlen($promiseNote) > 255) {
                flash('The promise note must be 255 characters or fewer.', 'error');
                redirect("customer.php?id=$id");
            }
            $startingPaymentId = (int)val("SELECT COALESCE(MAX(id), 0) FROM payments WHERE customer_id = ?", [$id]);
            q("INSERT INTO payment_promises (customer_id, amount, promised_date, note, starting_payment_id, created_by)
               VALUES (?,?,?,?,?,?)",
              [$id, number_format((float)$amountText, 2, '.', ''), $promiseDate, $promiseNote ?: null,
               $startingPaymentId, $_SESSION['full_name'] ?? '']);
            flash('Payment promise saved. The customer balance has not changed.');
            redirect("customer.php?id=$id");
        case 'delete':
            q("DELETE FROM customers WHERE id = ?{$ownerSql}", array_merge([$id], $ownerArgs));
            flash("Customer '{$c['name']}' and all their bills were deleted.");
            redirect('customers.php');
        case 'remind':
            $kind = customer_state($c) === 'expired' ? 'expired' : 'reminder';
            [$text, $params] = build_message($c, $s, $kind);
            [$ok, $info] = send_and_log($s, $c, $kind, $text, $params, 'manual');
            flash($ok ? 'WhatsApp accepted the message request. Recipient delivery is not confirmed.' : "Message not sent: $info", $ok ? 'success' : 'error');
            break;
        case 'hold':
        case 'unhold':
            $kind = post('kind') === 'expired' ? 'expired' : 'reminder';
            if (post('action') === 'hold') { hold_message($c, $kind); flash(($kind === 'reminder' ? 'Reminder' : 'Expiry message') . ' put on hold.'); }
            else { unhold_message($c, $kind); flash(($kind === 'reminder' ? 'Reminder' : 'Expiry message') . ' resumed — it will be sent automatically on time.'); }
            break;
        case 'rem_off':
            q("UPDATE customers SET reminders_off = ? WHERE id = ?{$ownerSql}", array_merge([$c['reminders_off'] ? 0 : 1, $id], $ownerArgs));
            flash($c['reminders_off'] ? 'Automatic reminders turned ON for this customer.' : 'Automatic reminders turned OFF for this customer.');
            break;
        case 'toggle':
            q("UPDATE customers SET status = ? WHERE id = ?{$ownerSql}", array_merge([$c['status'] === 'active' ? 'inactive' : 'active', $id], $ownerArgs));
            flash($c['status'] === 'active' ? 'Connection turned off (inactive).' : 'Customer is active again.');
            break;
    }
    redirect("customer.php?id=$id");
}

$ledger = customer_ledger($id);
$paid = array_sum(array_column($ledger, 'credit'));
$due = customer_due($id);
$recent = array_slice(array_reverse($ledger), 0, 12);
$msgs = all("SELECT * FROM messages WHERE customer_id = ? ORDER BY id DESC LIMIT 30", [$id]);
$st = customer_state($c);
[$preview] = build_message($c, $s, $st === 'expired' ? 'expired' : 'reminder');
$waReady = wa_configured($s, $c);
$remAt = $c['expiry_date'] ? date('Y-m-d H:i:s', strtotime($c['expiry_date']) - reminder_days() * 86400) : null;
$cards = one("SELECT COUNT(*) AS n, MIN(bill_month) AS first, COALESCE(SUM(amount),0) AS billed FROM bills WHERE customer_id = ? AND package_name <> ?", [$id, OPENING_NAME]);
$promises = $isDealer ? [] : all(
    "SELECT pp.*, COALESCE(pa.paid_amount, 0) AS paid_amount
     FROM payment_promises pp
     LEFT JOIN (
       SELECT promise_id, SUM(amount) AS paid_amount
       FROM promise_payment_allocations
       GROUP BY promise_id
     ) pa ON pa.promise_id = pp.id
     WHERE pp.customer_id = ?
     ORDER BY pp.promised_date DESC, pp.id DESC",
    [$id]
);
$remRows = [['reminder', 'Reminder', $remAt], ['expired', 'Expiry message', $c['expiry_date']]];
$stLabel = ['sent' => ['Sent', 'sent'], 'held' => ['On hold', 'held'], 'off' => ['Off', 'off'], 'pending' => ['Scheduled', 'pending']];
$connectionNbFields = ['nb_mac_address', 'nb_device_model'];
$hasNbDetails = false;
foreach ($nbColumns as $column => $_) {
    if (in_array($column, $connectionNbFields, true)) continue;
    $value = $c[$column] ?? null;
    if ($value !== null && $value !== '') { $hasNbDetails = true; break; }
}
$recentBills = array_values(array_filter($recent, fn($row) => $row['type'] === 'bill'));
$recentPayments = array_values(array_filter($recent, fn($row) => $row['type'] === 'payment'));
$totalBills = count(array_filter($ledger, fn($row) => $row['type'] === 'bill'));
$totalPayments = count(array_filter($ledger, fn($row) => $row['type'] === 'payment'));
$isDealerCustomer = !empty($c['dealer_id']);
$packagePrice = $isDealerCustomer ? $c['dealer_selling_price'] : $c['package_price'];
$packagePriceSet = $packagePrice !== null && $packagePrice !== '';
$daysRemaining = $c['expiry_date'] ? human_left($c['expiry_date']) : 'No expiry date';
$automaticRemindersOn = !$c['reminders_off'] && $c['status'] === 'active' && !empty($c['expiry_date']);

page_header($c['name'], 'customers', 'customers.php');
?>
<style>
  .customer-detail-page { display: grid; gap: 18px; max-width: 1600px; margin: 0 auto; }
  .customer-detail-page .profile-hero { padding: 22px 24px; align-items: center; gap: 20px; margin: 0; border: 1px solid var(--line); border-radius: 18px; background: linear-gradient(115deg, #fff 58%, #f3f6ff); box-shadow: 0 8px 26px rgba(15, 23, 42, .045); }
  .customer-detail-page .profile-identity { display: flex; align-items: center; gap: 16px; min-width: 250px; }
  .customer-detail-page .profile-avatar { width: 64px; height: 64px; border-radius: 18px; background: linear-gradient(145deg, #4f46e5, #0891b2); color: #fff; font-size: 21px; box-shadow: 0 8px 18px rgba(79, 70, 229, .2); }
  .customer-detail-page .profile-name { display: flex; align-items: center; flex-wrap: wrap; gap: 8px 10px; }
  .customer-detail-page .profile-name h1 { font-size: 26px; letter-spacing: -.035em; }
  .customer-detail-page .profile-meta { display: flex; align-items: center; flex-wrap: wrap; gap: 7px 14px; margin-top: 7px; color: var(--muted); font-size: 13px; }
  .customer-detail-page .profile-meta a { color: inherit; }
  .customer-detail-page .profile-meta-item { display: inline-flex; align-items: center; gap: 5px; }
  .customer-detail-page .profile-actions { justify-content: flex-end; gap: 7px; }
  .customer-detail-page .profile-actions .btn { white-space: nowrap; }
  .customer-detail-page .profile-actions .btn.primary { box-shadow: 0 5px 12px rgba(79, 70, 229, .18); }
  .customer-detail-page .profile-stat-grid { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 12px; }
  .customer-detail-page .profile-stat-grid.dealer-stats { grid-template-columns: repeat(4, minmax(0, 1fr)); }
  .customer-detail-page .profile-stat { position: relative; display: flex; min-width: 0; min-height: 146px; flex-direction: column; align-items: flex-start; overflow: hidden; padding: 16px; border: 1px solid var(--line); border-radius: 15px; background: #fff; box-shadow: 0 3px 12px rgba(15, 23, 42, .035); }
  .customer-detail-page .profile-stat::after { position: absolute; top: -25px; right: -24px; width: 76px; height: 76px; border-radius: 50%; background: #f1f3ff; content: ""; }
  .customer-detail-page .profile-stat-label { position: relative; z-index: 1; min-height: 2.6em; color: var(--muted); font-size: 12px; font-weight: 600; line-height: 1.35; }
  .customer-detail-page .profile-stat-value { position: relative; z-index: 1; margin-top: 5px; color: var(--ink); font-size: clamp(16px, 1.35vw, 20px); font-weight: 750; line-height: 1.25; overflow-wrap: anywhere; }
  .customer-detail-page .profile-stat-value.expiry-date { font-size: clamp(15px, 1.25vw, 19px); letter-spacing: -.02em; white-space: nowrap; }
  .customer-detail-page .profile-stat-note { position: relative; z-index: 1; margin-top: 4px; color: var(--muted); font-size: 11.5px; line-height: 1.4; }
  .customer-detail-page .profile-stat-note.expiry-time { display: inline-flex; align-items: center; gap: 5px; padding: 3px 8px; border-radius: 20px; background: #f1f5f9; color: var(--ink-2); font-size: 11px; font-weight: 600; }
  .customer-detail-page .profile-stat-note.expiry-time .ic { width: 13px; height: 13px; }
  .customer-detail-page .profile-stat.due .profile-stat-value { color: var(--red); }
  .customer-detail-page .profile-stat.credit .profile-stat-value,
  .customer-detail-page .profile-stat.paid .profile-stat-value { color: var(--green); }
  .customer-detail-page .profile-stat.expiring .profile-stat-value { color: var(--amber); }
  .customer-detail-page .profile-layout { display: grid; grid-template-columns: minmax(0, 1.08fr) minmax(340px, .92fr); align-items: start; gap: 18px; }
  .customer-detail-page .profile-stack { display: grid; gap: 18px; min-width: 0; }
  .customer-detail-page .customer-panel { min-width: 0; margin: 0; padding: 20px; border-radius: 16px; }
  .customer-detail-page .panel-heading { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; margin-bottom: 16px; }
  .customer-detail-page .panel-heading h2 { font-size: 16px; font-weight: 700; letter-spacing: -.015em; }
  .customer-detail-page .panel-description { margin: 4px 0 0; color: var(--muted); font-size: 12px; }
  .customer-detail-page .profile-facts { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0 18px; }
  .customer-detail-page .profile-fact { min-width: 0; padding: 11px 0; border-bottom: 1px solid var(--line-2); }
  .customer-detail-page .profile-fact:nth-last-child(-n+2) { border-bottom-color: transparent; }
  .customer-detail-page .profile-fact.wide { grid-column: 1 / -1; }
  .customer-detail-page .profile-fact-label { display: block; margin-bottom: 3px; color: var(--muted); font-size: 11px; font-weight: 600; letter-spacing: .025em; text-transform: uppercase; }
  .customer-detail-page .profile-fact-value { display: block; color: var(--ink); font-size: 13px; font-weight: 550; overflow-wrap: anywhere; }
  .customer-detail-page .profile-fact-value a { color: var(--brand-2); }
  .customer-detail-page .connection-status { display: inline-flex; align-items: center; gap: 6px; }
  .customer-detail-page .status-dot { width: 7px; height: 7px; border-radius: 50%; background: var(--green); }
  .customer-detail-page .status-dot.inactive { background: var(--muted); }
  .customer-detail-page .panel-controls { display: flex; flex-wrap: wrap; gap: 8px; padding-top: 15px; border-top: 1px solid var(--line-2); }
  .customer-detail-page .whatsapp-panel { border-color: #dceee4; background: linear-gradient(155deg, #fff 65%, #f5fbf7); }
  .customer-detail-page .whatsapp-panel .panel-heading { align-items: center; }
  .customer-detail-page .whatsapp-mark { display: grid; width: 38px; height: 38px; flex: 0 0 auto; place-items: center; border-radius: 12px; background: #e8f7ee; color: #16834a; }
  .customer-detail-page .whatsapp-heading { display: flex; align-items: center; gap: 11px; }
  .customer-detail-page .whatsapp-heading .panel-heading { margin: 0; }
  .customer-detail-page .reminder-controls { margin: -4px 0 14px; }
  .customer-detail-page .rem-state { align-items: center; padding: 11px 0; }
  .customer-detail-page .reminder-description { color: var(--ink-2); font-size: 12px; }
  .customer-detail-page .reminder-toggle { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-top: 12px; padding: 11px 12px; border: 1px solid #e3eee7; border-radius: 11px; background: rgba(255,255,255,.8); }
  .customer-detail-page .msg-label { margin: 0 0 7px; color: var(--muted); font-size: 11px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; }
  .customer-detail-page pre.msg { max-height: 310px; overflow: auto; border-color: #dceee4; background: #f4fbf6; font-size: 12px; line-height: 1.65; }
  .customer-detail-page .whatsapp-actions { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 13px; }
  .customer-detail-page .connection-details { margin: 0; padding: 0; border: 1px solid var(--line); border-radius: 15px; background: #fff; box-shadow: 0 3px 12px rgba(15, 23, 42, .035); }
  .customer-detail-page .connection-details summary { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 17px 20px; cursor: pointer; list-style: none; }
  .customer-detail-page .connection-details summary::-webkit-details-marker { display: none; }
  .customer-detail-page .connection-details summary::after { color: var(--muted); content: "+"; font-size: 20px; line-height: 1; }
  .customer-detail-page .connection-details[open] summary::after { content: "−"; }
  .customer-detail-page .connection-details[open] summary { border-bottom: 1px solid var(--line-2); }
  .customer-detail-page .nb-content { padding: 4px 20px 16px; }
  .customer-detail-page .nb-content .profile-facts { grid-template-columns: repeat(3, minmax(0, 1fr)); }
  .customer-detail-page .lower-layout { display: grid; grid-template-columns: minmax(0, 1.15fr) minmax(320px, .85fr); align-items: start; gap: 18px; }
  .customer-detail-page .history-group + .history-group { margin-top: 18px; }
  .customer-detail-page .history-subhead { display: flex; align-items: center; justify-content: space-between; margin-bottom: 7px; color: var(--ink-2); font-size: 12px; font-weight: 700; }
  .customer-detail-page .history-subhead .count { color: var(--muted); font-size: 11px; font-weight: 500; }
  .customer-detail-page .history-list { border: 1px solid var(--line-2); border-radius: 11px; overflow: hidden; }
  .customer-detail-page .history-entry { display: flex; align-items: center; gap: 11px; min-width: 0; padding: 11px 12px; color: inherit; }
  .customer-detail-page .history-entry + .history-entry { border-top: 1px solid var(--line-2); }
  .customer-detail-page a.history-entry:hover { background: #f8faff; text-decoration: none; }
  .customer-detail-page .history-icon { display: grid; width: 34px; height: 34px; flex: 0 0 auto; place-items: center; border-radius: 10px; background: #eef2ff; color: #4f46e5; }
  .customer-detail-page .history-main { display: flex; min-width: 0; flex: 1; flex-direction: column; }
  .customer-detail-page .history-title { display: flex; align-items: center; flex-wrap: wrap; gap: 5px 8px; color: var(--ink); font-size: 12px; font-weight: 650; }
  .customer-detail-page .history-meta { overflow: hidden; color: var(--muted); font-size: 11px; text-overflow: ellipsis; white-space: nowrap; }
  .customer-detail-page .history-side { flex: 0 0 auto; text-align: right; }
  .customer-detail-page .history-amount { color: var(--ink); font-size: 12px; font-weight: 700; white-space: nowrap; }
  .customer-detail-page .history-amount.payment { color: var(--green); }
  .customer-detail-page .empty-note { padding: 16px; color: var(--muted); font-size: 12px; text-align: center; }
  .customer-detail-page .messages-list .item { padding: 10px 0; }
  .customer-detail-page .messages-list .item-link { align-items: flex-start; padding: 4px 0; }
  .customer-detail-page .messages-list .item-main { min-width: 0; }
  .customer-detail-page .messages-list .item-meta { white-space: normal; }
  .customer-detail-page .promise-form { margin-bottom: 15px; }
  .customer-detail-page .promise-form .grid-3 { gap: 0 12px; }
  @media (max-width: 1200px) {
    .customer-detail-page .profile-stat-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
    .customer-detail-page .profile-layout { grid-template-columns: minmax(0, 1fr) minmax(310px, .9fr); }
  }
  @media (max-width: 860px) {
    .customer-detail-page { gap: 14px; }
    .customer-detail-page .profile-hero { align-items: flex-start; padding: 18px; }
    .customer-detail-page .profile-layout,
    .customer-detail-page .lower-layout { grid-template-columns: minmax(0, 1fr); gap: 14px; }
    .customer-detail-page .profile-actions { justify-content: flex-start; }
    .customer-detail-page .customer-panel { padding: 17px; }
    .customer-detail-page .nb-content .profile-facts { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  }
  @media (max-width: 560px) {
    .customer-detail-page { gap: 12px; }
    .customer-detail-page .profile-hero { padding: 15px; }
    .customer-detail-page .profile-identity { min-width: 0; gap: 12px; }
    .customer-detail-page .profile-avatar { width: 50px; height: 50px; border-radius: 15px; font-size: 17px; }
    .customer-detail-page .profile-name h1 { font-size: 21px; }
    .customer-detail-page .profile-meta { gap: 6px 10px; font-size: 12px; }
    .customer-detail-page .profile-hero { flex-direction: column; }
    .customer-detail-page .profile-actions { width: 100%; }
    .customer-detail-page .profile-actions .btn { flex: 1 1 calc(50% - 6px); justify-content: center; }
    .customer-detail-page .profile-stat-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 9px; }
    .customer-detail-page .profile-stat-grid.dealer-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .customer-detail-page .profile-stat { min-height: 132px; padding: 13px; }
    .customer-detail-page .profile-stat-value { font-size: 16px; }
    .customer-detail-page .profile-stat-value.expiry-date { font-size: 15px; }
    .customer-detail-page .customer-panel { padding: 15px; }
    .customer-detail-page .profile-facts,
    .customer-detail-page .nb-content .profile-facts { grid-template-columns: minmax(0, 1fr); }
    .customer-detail-page .profile-fact:nth-last-child(-n+2) { border-bottom-color: var(--line-2); }
    .customer-detail-page .profile-fact:last-child { border-bottom-color: transparent; }
    .customer-detail-page .profile-fact.wide { grid-column: auto; }
    .customer-detail-page .connection-details summary { padding: 15px; }
    .customer-detail-page .nb-content { padding: 2px 15px 12px; }
    .customer-detail-page .history-entry { gap: 8px; padding: 10px 8px; }
    .customer-detail-page .history-side .history-meta { max-width: 88px; }
    .customer-detail-page .promise-form .grid-3 { grid-template-columns: minmax(0, 1fr); }
  }
</style>

<main class="customer-detail-page">
  <section class="page-head profile-hero">
    <div class="profile-identity">
      <span class="avatar profile-avatar"><?= initials($c['name']) ?></span>
      <div>
        <div class="profile-name">
          <h1><?= e($c['name']) ?></h1>
          <span class="badge <?= $c['status'] === 'active' ? 'active' : 'inactive' ?>"><?= $c['status'] === 'active' ? 'Active' : 'Inactive' ?></span>
          <?php if ($st === 'expiring' || $st === 'expired'): ?><?= badge($st) ?><?php endif; ?>
        </div>
        <div class="profile-meta">
          <span class="profile-meta-item">Customer #<?= (int)$c['id'] ?></span>
          <?php if ($c['user_id']): ?><span class="profile-meta-item">Username <b><?= e($c['user_id']) ?></b></span><?php endif; ?>
          <span class="profile-meta-item"><?php foreach (customer_phones($c) as $index => $phone): ?><?= $index ? ' · ' : '' ?><a href="tel:<?= e($phone) ?>"><?= e(format_pakistan_mobile($phone)) ?></a><?php endforeach; ?></span>
          <?php if ($c['area_name']): ?><span class="profile-meta-item"><?= icon('pin') ?> <a href="customers.php?area=<?= (int)$c['area_id'] ?>"><?= e($c['area_name']) ?></a></span><?php endif; ?>
          <span class="profile-meta-item">
            <?php if ($isDealerCustomer): ?>
              <?= icon('dealers') ?> <a href="dealer_view.php?id=<?= (int)$c['dealer_id'] ?>"><?= e($c['dealer_name'] ?: ('Dealer #' . (int)$c['dealer_id'])) ?></a>
            <?php else: ?>
              <?= icon('user') ?> Main Client Direct
            <?php endif; ?>
          </span>
        </div>
      </div>
    </div>
    <div class="actions profile-actions">
      <?php if (!$isDealer): ?>
      <a class="btn primary" href="renew.php?id=<?= $id ?>"><?= icon('refresh') ?> Renew / Bill</a>
      <a class="btn" href="payment.php?id=<?= $id ?>"><?= icon('cash') ?> Receive payment</a>
      <a class="btn" href="statement.php?id=<?= $id ?>"><?= icon('bill') ?> Statement</a>
      <a class="btn" href="history.php?id=<?= $id ?>"><?= icon('clock') ?> Card history</a>
      <a class="btn" href="slip.php?c=<?= $id ?>"><?= icon('print') ?> Print slip</a>
      <?php endif; ?>
      <a class="btn" href="customer_form.php?id=<?= $id ?>"><?= icon('edit') ?> Edit customer</a>
    </div>
  </section>

  <section class="profile-stat-grid <?= $isDealer ? 'dealer-stats' : '' ?>" aria-label="Customer account summary">
    <?php if (!$isDealer): ?>
    <div class="profile-stat <?= $due > 0.5 ? 'due' : ($due < -0.5 ? 'credit' : '') ?>">
      <div class="profile-stat-label"><?= $due < -0.5 ? 'Advance credit' : 'Outstanding balance' ?></div>
      <div class="profile-stat-value"><?= cur() ?> <?= money(abs($due)) ?></div>
      <div class="profile-stat-note"><?= $due < -0.5 ? 'Available customer credit' : ($due > 0.5 ? 'Payment is due' : 'Account is settled') ?></div>
    </div>
    <?php endif; ?>
    <div class="profile-stat">
      <div class="profile-stat-label">Current package</div>
      <div class="profile-stat-value"><?= e($c['package_name'] ?: 'Not assigned') ?></div>
      <?php if (!$c['package_name'] && !empty($c['nb_package_name'])): ?><div class="profile-stat-note">Imported: <?= e($c['nb_package_name']) ?></div><?php endif; ?>
    </div>
    <div class="profile-stat">
      <div class="profile-stat-label">Monthly package price</div>
      <div class="profile-stat-value"><?= $packagePriceSet ? cur() . ' ' . money((float)$packagePrice) : 'Not set' ?></div>
      <?php if ($isDealerCustomer): ?><div class="profile-stat-note">Dealer selling price</div><?php endif; ?>
    </div>
    <div class="profile-stat <?= $st === 'expiring' || $st === 'expired' ? 'expiring' : '' ?>">
      <div class="profile-stat-label">Expiry date</div>
      <div class="profile-stat-value expiry-date"><?= $c['expiry_date'] ? e(date('d M Y', strtotime($c['expiry_date']))) : 'Not set' ?></div>
      <?php if ($c['expiry_date']): ?><div class="profile-stat-note expiry-time"><?= icon('clock') ?> <?= e(date('h:i A', strtotime($c['expiry_date']))) ?></div><?php else: ?><div class="profile-stat-note">No expiry date set</div><?php endif; ?>
    </div>
    <div class="profile-stat <?= $st === 'expiring' || $st === 'expired' ? 'expiring' : '' ?>">
      <div class="profile-stat-label">Remaining time</div>
      <div class="profile-stat-value"><?= $c['expiry_date'] ? e($daysRemaining) : '—' ?></div>
      <div class="profile-stat-note"><?= $st === 'expired' ? 'Service has expired' : 'Until service expiry' ?></div>
    </div>
    <?php if (!$isDealer): ?>
    <div class="profile-stat paid">
      <div class="profile-stat-label">Total paid</div>
      <div class="profile-stat-value"><?= cur() ?> <?= money($paid) ?></div>
      <div class="profile-stat-note">Payments recorded to date</div>
    </div>
    <?php endif; ?>
  </section>

  <div class="profile-layout">
    <div class="profile-stack">
      <section class="card customer-panel">
        <div class="panel-heading"><div><h2>Basic information</h2><p class="panel-description">Customer identity and contact details</p></div></div>
        <div class="profile-facts">
          <div class="profile-fact"><span class="profile-fact-label">Full name</span><span class="profile-fact-value"><?= e($c['name']) ?></span></div>
          <div class="profile-fact"><span class="profile-fact-label">Username / User ID</span><span class="profile-fact-value"><?= $c['user_id'] ? e($c['user_id']) : '—' ?></span></div>
          <div class="profile-fact"><span class="profile-fact-label">Phone</span><span class="profile-fact-value"><a href="tel:<?= e(format_pakistan_mobile((string)$c['phone'])) ?>"><?= e($c['phone'] ? format_pakistan_mobile((string)$c['phone']) : '—') ?></a></span></div>
          <div class="profile-fact"><span class="profile-fact-label">Secondary phone</span><span class="profile-fact-value"><?php $secondaryPhones = array_values(array_filter([$c['phone2'] ?? '', $c['phone3'] ?? ''])); if ($secondaryPhones): ?><?= implode(' · ', array_map(fn($phone) => '<a href="tel:' . e($phone) . '">' . e(format_pakistan_mobile((string)$phone)) . '</a>', $secondaryPhones)) ?><?php else: ?>—<?php endif; ?></span></div>
          <?php if (!empty($c['cnic'])): ?><div class="profile-fact"><span class="profile-fact-label">CNIC</span><span class="profile-fact-value"><?= e(format_pakistan_cnic((string)$c['cnic'])) ?></span></div><?php endif; ?>
          <div class="profile-fact"><span class="profile-fact-label">Area</span><span class="profile-fact-value"><?php if ($c['area_name']): ?><a href="customers.php?area=<?= (int)$c['area_id'] ?>"><?= e($c['area_name']) ?></a><?php elseif (!empty($c['nb_area_assigned'])): ?><?= e($c['nb_area_assigned']) ?> <span class="muted">(no matching local area)</span><?php else: ?>—<?php endif; ?></span></div>
          <div class="profile-fact wide"><span class="profile-fact-label">Address</span><span class="profile-fact-value"><?= e($c['address'] ?: '—') ?></span></div>
          <?php if ($c['notes']): ?><div class="profile-fact wide"><span class="profile-fact-label">Notes</span><span class="profile-fact-value"><?= e($c['notes']) ?></span></div><?php endif; ?>
        </div>
      </section>

      <section class="card customer-panel">
        <div class="panel-heading"><div><h2>Package &amp; connection</h2><p class="panel-description">Service plan and connection details</p></div></div>
        <div class="profile-facts">
          <div class="profile-fact"><span class="profile-fact-label">Package name</span><span class="profile-fact-value"><?= e($c['package_name'] ?: '—') ?><?php if (!$c['package_name'] && !empty($c['nb_package_name'])): ?><br><span class="muted">Source package: <?= e($c['nb_package_name']) ?> (no matching local package)</span><?php endif; ?></span></div>
          <div class="profile-fact"><span class="profile-fact-label">Package price</span><span class="profile-fact-value"><?= $packagePriceSet ? cur() . ' ' . money((float)$packagePrice) : ($isDealerCustomer ? 'Selling price not set' : '—') ?></span></div>
          <div class="profile-fact"><span class="profile-fact-label">Start date</span><span class="profile-fact-value"><?= e(fdate($c['start_date'])) ?></span></div>
          <div class="profile-fact"><span class="profile-fact-label">Expiry date</span><span class="profile-fact-value"><?= e(fdt($c['expiry_date'])) ?></span></div>
          <div class="profile-fact"><span class="profile-fact-label">Connection status</span><span class="profile-fact-value connection-status"><span class="status-dot <?= $c['status'] === 'active' ? '' : 'inactive' ?>"></span><?= $c['status'] === 'active' ? 'Active' : 'Inactive' ?><?= $st === 'expiring' ? ' · Expiring soon' : ($st === 'expired' ? ' · Expired' : '') ?></span></div>
          <?php foreach ($connectionNbFields as $column): $value = $c[$column] ?? null; if ($value === null || $value === '' || !isset($nbColumns[$column])) continue; $definition = $nbDefinitions[$column]; ?>
          <div class="profile-fact"><span class="profile-fact-label"><?= e($definition['label'] === 'MAC Address' ? 'MAC address' : $definition['label']) ?></span><span class="profile-fact-value"><?= e((string)$value) ?></span></div>
          <?php endforeach; ?>
          <?php if (!$isDealer): ?><div class="profile-fact"><span class="profile-fact-label">Cards loaded</span><span class="profile-fact-value"><a href="history.php?id=<?= $id ?>"><?= (int)$cards['n'] ?> card<?= (int)$cards['n'] === 1 ? '' : 's' ?><?= $cards['first'] ? ' · since ' . e(month_label($cards['first'])) : '' ?></a></span></div><?php endif; ?>
        </div>
        <?php if (!$isDealer): ?>
        <div class="panel-controls">
          <form class="inline" method="post" data-confirm="<?= $c['status'] === 'active' ? 'Turn off ' : 'Activate ' ?><?= e($c['name']) ?>?"
                data-text="<?= $c['status'] === 'active' ? 'The connection will be marked inactive and no reminders will be sent.' : 'The customer will become active again.' ?>" data-yes="<?= $c['status'] === 'active' ? 'Yes, turn off' : 'Yes, activate' ?>" <?= $c['status'] === 'active' ? 'data-tone="danger"' : '' ?>>
            <?= csrf_field() ?><?= once_field() ?><input type="hidden" name="action" value="toggle">
            <button class="btn sm"><?= $c['status'] === 'active' ? 'Turn connection off' : 'Activate connection' ?></button>
          </form>
          <form class="inline" method="post" data-confirm="Delete <?= e($c['name']) ?>?" data-text="This customer and ALL their bills and payments will be deleted permanently." data-yes="Yes, delete" data-tone="danger">
            <?= csrf_field() ?><?= once_field() ?><input type="hidden" name="action" value="delete"><button class="btn sm danger"><?= icon('trash') ?> Delete customer</button>
          </form>
        </div>
        <?php endif; ?>
      </section>
    </div>

    <section class="card customer-panel whatsapp-panel">
      <div class="panel-heading">
        <div class="whatsapp-heading"><span class="whatsapp-mark"><?= icon('chat') ?></span><div><h2>WhatsApp reminders</h2><p class="panel-description">Message schedule and customer preview</p></div></div>
        <span class="badge <?= $automaticRemindersOn ? 'sent' : 'off' ?>"><?= $automaticRemindersOn ? 'Automatic ON' : ($c['reminders_off'] ? 'Automatic OFF' : 'Not scheduled') ?></span>
      </div>
      <?php if ($c['expiry_date'] && $c['status'] === 'active'): ?>
      <div class="reminder-controls">
        <?php foreach ($remRows as [$k, $lbl, $at]): $ms = msg_state($id, $k, $c['expiry_date'], (bool)$c['reminders_off']);
              if ($k === 'reminder' && $ms === 'pending' && $at < now() && strtotime($c['expiry_date']) <= time()) continue; ?>
        <div class="rem-state">
          <span><span class="reminder-description"><?= e($lbl) ?> date</span><br><b><?= e(fdt($at)) ?></b> <span class="badge <?= $stLabel[$ms][1] ?>"><?= $stLabel[$ms][0] ?></span></span>
          <?php if ($ms === 'pending' || $ms === 'held'): ?>
          <form class="inline" method="post"><?= csrf_field() ?><?= once_field() ?><input type="hidden" name="action" value="<?= $ms === 'held' ? 'unhold' : 'hold' ?>"><input type="hidden" name="kind" value="<?= $k ?>">
            <button class="btn sm"><?= $ms === 'held' ? 'Resume' : 'Hold' ?></button></form>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
        <form method="post" class="reminder-toggle"><?= csrf_field() ?><?= once_field() ?><input type="hidden" name="action" value="rem_off">
          <span class="small"><?= $c['reminders_off'] ? 'Automatic reminders are paused' : 'Automatic reminders are enabled' ?></span>
          <button class="btn sm"><?= $c['reminders_off'] ? 'Resume all' : 'Turn off' ?></button>
        </form>
      </div>
      <?php else: ?>
      <p class="panel-description"><?= $c['status'] !== 'active' ? 'Reminders are unavailable while this connection is inactive.' : 'Set an expiry date to schedule automatic reminders.' ?></p>
      <?php endif; ?>
      <p class="msg-label">Message preview</p>
      <pre class="msg"><?= e($preview) ?></pre>
      <div class="whatsapp-actions">
        <?php if ($waReady): ?><form class="inline" method="post" data-confirm="Send WhatsApp message to <?= e($c['name']) ?>?" data-text="The message shown above will be sent now to <?= e(implode(', ', array_map(static fn($phone) => format_pakistan_mobile((string)$phone), customer_phones($c)))) ?>." data-yes="Yes, send"><?= csrf_field() ?><?= once_field() ?><input type="hidden" name="action" value="remind"><button class="btn wa"><?= icon('chat') ?> Send now</button></form><?php endif; ?>
        <a class="btn" target="_blank" rel="noopener" href="<?= e(wa_link($c['phone'], $preview)) ?>"><?= icon('chat') ?> Open in WhatsApp</a>
      </div>
    </section>
  </div>

  <?php if ($hasNbDetails): ?>
  <details class="connection-details">
    <summary><span><b>National Broadband information</b><span class="panel-description" style="display:block">Imported registration, service and contractor details</span></span></summary>
    <div class="nb-content">
      <div class="profile-facts">
        <?php foreach ($nbColumns as $column => $_): if (in_array($column, $connectionNbFields, true)) continue; $value = $c[$column] ?? null; if ($value === null || $value === '') continue; $definition = $nbDefinitions[$column]; ?>
        <div class="profile-fact <?= $column === 'nb_comments' ? 'wide' : '' ?>">
          <span class="profile-fact-label"><?= e($definition['label']) ?></span>
          <span class="profile-fact-value"><?php if ($definition['kind'] === 'boolean'): ?><?= (int)$value ? 'Yes' : 'No' ?><?php elseif ($definition['kind'] === 'datetime'): ?><?= e(fdt($value)) ?><?php else: ?><?= e((string)$value) ?><?= $definition['kind'] === 'number' ? ' Mbps' : '' ?><?php endif; ?></span>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
  </details>
  <?php endif; ?>

  <?php if (!$isDealer): ?>
  <div class="lower-layout">
    <div class="profile-stack">
      <section class="card customer-panel" id="payment-promises">
        <div class="panel-heading"><div><h2>Payment promises</h2><p class="panel-description">Follow-up commitments do not change the account balance.</p></div></div>
        <form method="post" class="promise-form">
          <?= csrf_field() ?><?= once_field() ?>
          <input type="hidden" name="action" value="add_promise">
          <div class="grid grid-3">
            <div class="field"><label>Promised amount (<?= cur() ?>)</label><input type="number" name="promise_amount" min="1" max="9999999999" step="1" inputmode="numeric" required></div>
            <div class="field"><label>Promise date</label><input type="date" name="promised_date" min="<?= e(today()) ?>" value="<?= e(today()) ?>" required></div>
            <div class="field"><label>Note <span class="muted">(optional)</span></label><input type="text" name="promise_note" maxlength="255" placeholder="Optional follow-up note"></div>
          </div>
          <div class="form-actions"><button class="btn primary"><?= icon('check') ?> Save promise</button></div>
        </form>
        <div class="list">
          <?php foreach ($promises as $promise):
            $promiseAmount = (float)$promise['amount'];
            $promisePaid = min($promiseAmount, (float)$promise['paid_amount']);
            $promiseRemaining = max(0, $promiseAmount - $promisePaid);
            if ($promiseRemaining <= 0.005) $promiseStatus = ['Fulfilled', 'sent'];
            elseif ($promise['promised_date'] < today()) $promiseStatus = ['Overdue', 'failed'];
            elseif ($promise['promised_date'] === today()) $promiseStatus = ['Due today', 'expiring'];
            elseif ($promisePaid > 0.005) $promiseStatus = ['Partially paid', 'partial'];
            else $promiseStatus = ['Upcoming', 'pending'];
          ?>
          <div class="item">
            <span class="avatar <?= e($promiseStatus[1]) ?>"><?= icon('clock') ?></span>
            <span class="item-main">
              <span class="item-title"><?= cur() ?> <?= money($promiseAmount) ?> · <?= fdate($promise['promised_date']) ?> <span class="badge <?= e($promiseStatus[1]) ?>"><?= e($promiseStatus[0]) ?></span></span>
              <span class="item-meta">Paid toward promise: <?= cur() ?> <?= money($promisePaid) ?> · Remaining: <?= cur() ?> <?= money($promiseRemaining) ?></span>
              <?php if ($promise['note']): ?><span class="item-meta"><?= e($promise['note']) ?></span><?php endif; ?>
            </span>
          </div>
          <?php endforeach; ?>
          <?php if (!$promises): ?><div class="empty-note">No payment promises recorded yet.</div><?php endif; ?>
        </div>
      </section>

      <section class="card customer-panel">
        <div class="panel-heading">
          <div><h2>Billing &amp; payment history</h2><p class="panel-description">Latest account activity, grouped by transaction type</p></div>
          <a class="small" href="statement.php?id=<?= $id ?>">Full statement →</a>
        </div>
        <div class="history-group">
          <div class="history-subhead"><span>Billing history</span><span class="count"><?= $totalBills ?> total</span></div>
          <div class="history-list">
            <?php foreach ($recentBills as $r): ?>
            <a class="history-entry" href="bill.php?id=<?= (int)$r['id'] ?>">
              <span class="history-icon"><?= icon('bill') ?></span>
              <span class="history-main"><span class="history-title">Bill <?= e($r['ref']) ?> <?= bill_badge($r['status']) ?></span><span class="history-meta"><?= e(fdt($r['date'])) ?> · <?= e($r['desc']) ?></span></span>
              <span class="history-side"><span class="history-amount"><?= cur() ?> <?= money($r['debit']) ?></span><span class="history-meta">Balance <?= $r['balance'] < -0.5 ? '(' . money(-$r['balance']) . ')' : money($r['balance']) ?></span></span>
            </a>
            <?php endforeach; ?>
            <?php if (!$recentBills): ?><div class="empty-note"><?= $totalBills ? 'No bills in the latest activity.' : 'No bills yet.' ?><?php if (!$totalBills): ?> <a href="renew.php?id=<?= $id ?>">Create a bill</a><?php endif; ?></div><?php endif; ?>
          </div>
        </div>
        <div class="history-group">
          <div class="history-subhead"><span>Payment history</span><span class="count"><?= $totalPayments ?> total</span></div>
          <div class="history-list">
            <?php foreach ($recentPayments as $r): ?>
            <a class="history-entry" href="receipt.php?id=<?= (int)$r['id'] ?>">
              <span class="history-icon"><?= icon('cash') ?></span>
              <span class="history-main"><span class="history-title">Payment <?= e($r['ref']) ?></span><span class="history-meta"><?= e(fdt($r['date'])) ?> · <?= e($r['desc']) ?></span></span>
              <span class="history-side"><span class="history-amount payment">+ <?= cur() ?> <?= money($r['credit']) ?></span><span class="history-meta">Balance <?= $r['balance'] < -0.5 ? '(' . money(-$r['balance']) . ')' : money($r['balance']) ?></span></span>
            </a>
            <?php endforeach; ?>
            <?php if (!$recentPayments): ?><div class="empty-note"><?= $totalPayments ? 'No payments in the latest activity.' : 'No payments recorded yet.' ?></div><?php endif; ?>
          </div>
        </div>
      </section>
    </div>

    <section class="card customer-panel">
      <div class="panel-heading"><div><h2>Customer messages</h2><p class="panel-description">Recent WhatsApp delivery activity</p></div><span class="badge pending"><?= count($msgs) ?></span></div>
      <div class="list messages-list">
        <?php foreach ($msgs as $m): ?>
        <div class="item"><div class="item-link" style="cursor:default"><span class="item-main">
          <span class="item-title"><?= e(ucfirst($m['kind'])) ?> <span class="badge <?= e($m['status']) ?>"><?= $m['status'] === 'skipped' ? 'on hold' : e($m['status']) ?></span></span>
          <span class="item-meta"><?= e(mb_strimwidth(str_replace("\n", ' ', $m['body']), 0, 110, '…')) ?></span>
          <?php if ($m['status'] === 'failed'): ?><span class="item-meta" style="color:var(--red)"><?= e(mb_strimwidth((string)$m['response'], 0, 120, '…')) ?></span><?php endif; ?></span>
          <span class="item-side"><span class="item-meta"><?= e(fdt($m['created_at'])) ?></span></span></div></div>
        <?php endforeach; ?>
        <?php if (!$msgs): ?><div class="empty-note">No messages sent yet.</div><?php endif; ?>
      </div>
    </section>
  </div>
  <?php endif; ?>
</main>
<?php page_footer(); ?>
