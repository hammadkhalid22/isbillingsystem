<?php
require __DIR__ . '/lib.php';
require_login();
check_csrf();
$s = settings();
$retryTextKinds = ['reminder', 'expired', 'manual', 'bill', 'payment', 'dealer_payment', 'test'];
$retryCustomerKinds = ['reminder', 'expired', 'manual', 'bill', 'payment', 'slip'];
$dealerMessageKinds = ['dealer_payment', 'dealer_invoice', 'automated_invoice'];
$nonCustomerMessageKinds = array_merge($dealerMessageKinds, ['test']);
$messageLogInput = $_GET['log'] ?? 'customers';
$messageLog = is_scalar($messageLogInput) && $messageLogInput === 'dealers' ? 'dealers' : 'customers';
$dealerKindMarks = implode(',', array_fill(0, count($dealerMessageKinds), '?'));
$customerKindMarks = implode(',', array_fill(0, count($nonCustomerMessageKinds), '?'));
$customerLogSql = "COALESCE(kind, '') NOT IN ($customerKindMarks)";
$dealerLogSql = "kind IN ($dealerKindMarks)";
$messageLogSql = $messageLog === 'dealers' ? $dealerLogSql : $customerLogSql;
$messageLogParams = $messageLog === 'dealers' ? $dealerMessageKinds : $nonCustomerMessageKinds;
$customerMessageTotal = (int)val("SELECT COUNT(*) FROM messages WHERE $customerLogSql", $nonCustomerMessageKinds);
$dealerMessageTotal = (int)val("SELECT COUNT(*) FROM messages WHERE $dealerLogSql", $dealerMessageKinds);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'run') {
    once_check('messages.php');
    $r = run_reminders($s);
    if ($r['note']) flash("{$r['note']} ({$r['skipped']} customers' messages are pending — you can send them yourself below.)", 'error');
    else flash("Reminders: {$r['sent']} sent, {$r['failed']} failed.", $r['failed'] ? 'error' : 'success');
    redirect('messages.php?log=' . $messageLog);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'resend') {
    require_roles(['admin', 'super_admin'], (string)($_SESSION['user_role'] ?? ''));
    once_check('messages.php');
    $messageInput = $_POST['message_id'] ?? null;
    $messageId = is_scalar($messageInput) && ctype_digit((string)$messageInput) ? (int)$messageInput : 0;
    $message = $messageId > 0 ? one("SELECT * FROM messages WHERE id = ?", [$messageId]) : null;
    if (!$message || $message['status'] !== 'failed') {
        flash('This message is no longer failed. Refresh the log and try again.', 'error');
        redirect('messages.php?log=' . $messageLog . '&status=failed#message-log');
    }

    $kind = (string)$message['kind'];
    $isTextSlip = $kind === 'slip' && !str_starts_with((string)$message['body'], '[Slip image]');
    if (!in_array($kind, $retryTextKinds, true) && !$isTextSlip) {
        flash('This failed item is not a text message. Use its invoice or attachment workflow to retry it.', 'error');
        redirect('messages.php?log=' . $messageLog . '&status=failed#message-log');
    }

    $accountId = 'system';
    if (in_array($kind, $retryCustomerKinds, true)) {
        $customerId = (int)($message['customer_id'] ?? 0);
        $customer = $customerId > 0
            ? one("SELECT id, dealer_id FROM customers WHERE id = ?", [$customerId])
            : null;
        if (!$customer) {
            flash('The linked customer is unavailable, so the original WhatsApp account cannot be selected safely.', 'error');
            redirect('messages.php?log=' . $messageLog . '&status=failed#message-log');
        }
        $accountId = wa_account_id($customer);
    }

    $claim = q("UPDATE messages SET status = 'sending' WHERE id = ? AND status = 'failed'", [$messageId]);
    if ($claim->rowCount() !== 1) {
        flash('This message is already being retried or is no longer failed.', 'error');
        redirect('messages.php?log=' . $messageLog . '&status=failed#message-log');
    }

    try {
        [$sent, $info] = wa_send($s, (string)$message['phone'], (string)$message['body'], null, [], $accountId);
    } catch (Throwable $e) {
        $retryInfo = 'Retry failed because of an internal WhatsApp sending error.';
        error_log('WhatsApp message retry failed for message #' . $messageId . ': ' . $e->getMessage());
        $response = 'Retry ' . now() . ': ' . $retryInfo;
        if (trim((string)$message['response']) !== '') $response .= "\nPrevious attempts: " . trim((string)$message['response']);
        q("UPDATE messages SET status = 'failed', response = ? WHERE id = ? AND status = 'sending'",
            [mb_substr($response, 0, 6000), $messageId]);
        flash($retryInfo . ' Check the server error log.', 'error');
        redirect('messages.php?log=' . $messageLog . '&status=failed#message-log');
    }

    $response = 'Retry ' . now() . ': ' . $info;
    if (trim((string)$message['response']) !== '') $response .= "\nPrevious attempts: " . trim((string)$message['response']);
    q("UPDATE messages SET status = ?, response = ? WHERE id = ? AND status = 'sending'",
        [$sent ? 'sent' : 'failed', mb_substr($response, 0, 6000), $messageId]);
    flash($sent ? 'WhatsApp message resent successfully.' : 'Resend failed: ' . mb_strimwidth($info, 0, 220, '…'), $sent ? 'success' : 'error');
    redirect('messages.php?log=' . $messageLog . '&status=failed#message-log');
}
$due = due_customers($s);
$upcoming = upcoming_messages($s, 25);
$messageStatusOptions = ['sent', 'failed', 'skipped'];
$allMessageTotal = $messageLog === 'dealers' ? $dealerMessageTotal : $customerMessageTotal;
$statusInput = $_GET['status'] ?? '';
$statusFilter = is_scalar($statusInput) ? trim((string)$statusInput) : '';
if (!in_array($statusFilter, $messageStatusOptions, true)) $statusFilter = '';
$kindInput = $_GET['kind'] ?? '';
$kindFilter = is_scalar($kindInput) ? trim((string)$kindInput) : '';
$searchInput = $_GET['q'] ?? '';
$messageSearch = is_scalar($searchInput) ? mb_substr(trim((string)$searchInput), 0, 100) : '';
$messageKinds = array_map('strval', array_column(
    all("SELECT DISTINCT kind FROM messages WHERE $messageLogSql AND kind IS NOT NULL AND kind <> '' ORDER BY kind", $messageLogParams),
    'kind'
));
if ($kindFilter !== '' && !in_array($kindFilter, $messageKinds, true)) $kindFilter = '';
$messageStatusCounts = ['sent' => 0, 'failed' => 0, 'skipped' => 0];
foreach (all("SELECT status, COUNT(*) AS total FROM messages WHERE $messageLogSql GROUP BY status", $messageLogParams) as $statusRow) {
    if (array_key_exists((string)$statusRow['status'], $messageStatusCounts)) {
        $messageStatusCounts[(string)$statusRow['status']] = (int)$statusRow['total'];
    }
}
$messageWhere = [$messageLogSql];
$messageParams = $messageLogParams;
if ($statusFilter !== '') {
    $messageWhere[] = 'status = ?';
    $messageParams[] = $statusFilter;
}
if ($kindFilter !== '') {
    $messageWhere[] = 'kind = ?';
    $messageParams[] = $kindFilter;
}
if ($messageSearch !== '') {
    $messageWhere[] = '(customer_name LIKE ? OR phone LIKE ? OR body LIKE ? OR response LIKE ?)';
    $searchPattern = '%' . $messageSearch . '%';
    array_push($messageParams, $searchPattern, $searchPattern, $searchPattern, $searchPattern);
}
$messageWhereSql = $messageWhere ? ' WHERE ' . implode(' AND ', $messageWhere) : '';
$messageTotal = (int)val("SELECT COUNT(*) FROM messages{$messageWhereSql}", $messageParams);
$messagePage = q_int('page', 1, 1, 100000);
$messagePager = page_window($messageTotal, $messagePage, 20);
$messagePager['total'] = $messageTotal;
$rows = all(
    "SELECT * FROM messages{$messageWhereSql} ORDER BY id DESC LIMIT {$messagePager['per_page']} OFFSET {$messagePager['offset']}",
    $messageParams
);
$waReady = wa_configured($s);
$on = $s['auto_reminders'] === '1' && $waReady;
page_header('Reminders', 'messages', 'menu.php');
?>
<main class="messages-page">
<div class="page-head messages-head">
  <div><h1>WhatsApp Reminders</h1>
    <p class="sub"><span class="messages-auto-state <?= $on ? 'is-on' : 'is-off' ?>"><?= $on ? 'Automation on' : 'Automation off' ?></span>
      <span><?= (int)$s['reminder_days'] ?> days before expiry and at expiry</span>
      <span>Last check: <?= $s['last_auto_run'] ? fdt($s['last_auto_run']) : 'Not yet' ?></span></p></div>
  <form class="inline" method="post" data-confirm="Send due reminders now?" data-text="<?= count($due) ?> message(s) will be sent on WhatsApp." data-yes="Yes, send"><?= csrf_field() ?><?= once_field() ?><input type="hidden" name="action" value="run"><button class="btn wa"><?= icon('chat') ?> Send due now</button></form>
</div>
<?php if (!$waReady): ?><div class="notice"><?= icon('chat') ?><div>WhatsApp API is not set up. Add the API key and sender number in <a href="settings.php">Settings</a>.</div></div><?php endif; ?>

<div class="grid grid-2 messages-schedule">
  <div class="card">
    <div class="card-head"><h2>Due now</h2><span class="count"><?= count($due) ?></span></div>
    <div class="list">
      <?php foreach ($due as [$c, $kind, $phones]): [$text] = build_message($c, $s, $kind); ?>
      <div class="item"><a class="item-link" href="customer.php?id=<?= $c['id'] ?>"><span class="dot <?= $kind ?>"></span>
        <span class="item-main"><span class="item-title"><?= e($c['name']) ?> <span class="badge <?= $kind === 'reminder' ? 'expiring' : 'expired' ?>"><?= $kind ?></span></span>
          <span class="item-meta">Expiry <?= fdt($c['expiry_date']) ?> · to <?= e(implode(', ', $phones)) ?></span></span></a>
        <a class="icon-btn" style="color:var(--wa)" target="_blank" rel="noopener" href="<?= e(wa_link($c['phone'], $text)) ?>" title="Open in WhatsApp"><?= icon('chat') ?></a></div>
      <?php endforeach; ?>
      <?php if (!$due): ?><div class="empty">All messages have been sent.</div><?php endif; ?>
    </div>
  </div>
  <div class="card">
    <div class="card-head"><h2>Upcoming (schedule)</h2><span class="count"><?= count($upcoming) ?></span></div>
    <div class="list timeline">
      <?php foreach ($upcoming as [$at, $kind, $c, $ms]): ?>
      <div class="item"><a class="item-link" href="customer.php?id=<?= $c['id'] ?>"><span class="dot <?= $kind ?>"></span>
        <span class="item-main"><span class="item-title"><?= e($c['name']) ?><?= $ms === 'held' ? ' <span class="badge held">On hold</span>' : ($ms === 'off' ? ' <span class="badge off">Reminders off</span>' : '') ?></span><span class="item-meta"><?= $kind === 'reminder' ? 'Reminder' : 'Expiry message' ?></span></span>
        <span class="item-side"><span class="when"><?= fdt($at) ?></span><span class="item-meta"><?= human_left($at) ?></span></span></a></div>
      <?php endforeach; ?>
      <?php if (!$upcoming): ?><div class="empty">No scheduled messages.</div><?php endif; ?>
    </div>
  </div>
</div>

<section class="card messages-log" id="message-log">
  <div class="card-head messages-log-head"><div><h2><?= $messageLog === 'dealers' ? 'Dealer Message Log' : 'Customer Message Log' ?></h2><p>See WhatsApp messages for <?= $messageLog === 'dealers' ? 'dealers' : 'customers' ?>.</p></div><span class="count"><?= number_format($messageTotal) ?> total</span></div>
  <nav class="messages-log-tabs" aria-label="Message log type">
    <a class="<?= $messageLog === 'customers' ? 'active' : '' ?>" href="messages.php?log=customers#message-log" <?= $messageLog === 'customers' ? 'aria-current="page"' : '' ?>>Customers <span><?= number_format($customerMessageTotal) ?></span></a>
    <a class="<?= $messageLog === 'dealers' ? 'active' : '' ?>" href="messages.php?log=dealers#message-log" <?= $messageLog === 'dealers' ? 'aria-current="page"' : '' ?>>Dealers <span><?= number_format($dealerMessageTotal) ?></span></a>
  </nav>
  <div class="messages-status-summary" aria-label="Message delivery status">
    <a class="<?= $statusFilter === '' ? 'active' : '' ?>" href="messages.php?log=<?= e($messageLog) ?>#message-log"><span>All</span><strong><?= number_format($allMessageTotal) ?></strong></a>
    <?php foreach (['sent' => 'Sent', 'failed' => 'Failed', 'skipped' => 'On hold'] as $statusKey => $statusLabel): ?>
    <a class="<?= $statusFilter === $statusKey ? 'active' : '' ?> status-<?= e($statusKey) ?>" href="messages.php?log=<?= e($messageLog) ?>&amp;status=<?= e($statusKey) ?>#message-log"><span><?= e($statusLabel) ?></span><strong><?= number_format($messageStatusCounts[$statusKey]) ?></strong></a>
    <?php endforeach; ?>
  </div>
  <form class="messages-filters" method="get" action="messages.php#message-log">
    <input type="hidden" name="log" value="<?= e($messageLog) ?>">
    <label class="messages-search">Search<input type="search" name="q" value="<?= e($messageSearch) ?>" placeholder="Name, phone or message"></label>
    <label>Status<select name="status"><option value="">All statuses</option><?php foreach (['sent' => 'Sent', 'failed' => 'Failed', 'skipped' => 'On hold'] as $statusKey => $statusLabel): ?><option value="<?= e($statusKey) ?>" <?= $statusFilter === $statusKey ? 'selected' : '' ?>><?= e($statusLabel) ?></option><?php endforeach; ?></select></label>
    <label>Type<select name="kind"><option value="">All types</option><?php foreach ($messageKinds as $kind): ?><option value="<?= e($kind) ?>" <?= $kindFilter === $kind ? 'selected' : '' ?>><?= e(ucwords(str_replace('_', ' ', $kind))) ?></option><?php endforeach; ?></select></label>
    <button class="btn primary" type="submit">Apply</button>
    <?php if ($messageSearch !== '' || $statusFilter !== '' || $kindFilter !== ''): ?><a class="btn" href="messages.php?log=<?= e($messageLog) ?>#message-log">Clear</a><?php endif; ?>
  </form>
  <div class="list">
    <?php foreach ($rows as $m): ?>
    <?php $statusLabel = $m['status'] === 'skipped' ? 'On hold' : ucfirst((string)$m['status']); ?>
    <?php
      $retryTextSlip = $m['kind'] === 'slip' && !str_starts_with((string)$m['body'], '[Slip image]');
      $canRetryText = $m['status'] === 'failed'
        && !is_dealer_session()
        && (in_array((string)$m['kind'], $retryTextKinds, true) || $retryTextSlip)
        && (!in_array((string)$m['kind'], $retryCustomerKinds, true) || (int)($m['customer_id'] ?? 0) > 0);
      $isInvoiceMessage = in_array((string)$m['kind'], ['dealer_invoice', 'automated_invoice'], true);
    ?>
    <article class="item messages-log-item">
      <div class="item-main">
        <div class="messages-log-title">
          <?php if ($m['customer_id']): ?><a class="messages-customer-link" href="customer.php?id=<?= (int)$m['customer_id'] ?>"><?= e($m['customer_name']) ?></a><?php else: ?><strong><?= e($m['customer_name']) ?></strong><?php endif; ?>
          <span class="badge <?= e($m['status'] === 'skipped' ? 'skipped' : $m['status']) ?>"><?= e($statusLabel) ?></span>
          <span class="messages-kind"><?= e(ucwords(str_replace('_', ' ', (string)$m['kind']))) ?></span>
        </div>
        <p class="messages-log-preview"><?= e(mb_strimwidth(str_replace(["\r", "\n"], ' ', (string)$m['body']), 0, 150, '…')) ?></p>
        <?php if ($m['status'] === 'failed' && trim((string)$m['response']) !== ''): ?><p class="messages-log-error"><?= e(mb_strimwidth((string)$m['response'], 0, 180, '…')) ?></p><?php endif; ?>
      </div>
      <time class="messages-log-date" datetime="<?= e(date(DATE_ATOM, strtotime((string)$m['created_at']))) ?>"><?= e(fdt($m['created_at'])) ?></time>
      <?php if ($m['status'] === 'failed' && !is_dealer_session()): ?>
        <div class="messages-log-action">
          <?php if ($canRetryText): ?>
            <form method="post" data-confirm="Resend this exact message to <?= e((string)$m['phone']) ?>?" data-text="This will send a WhatsApp message now." data-yes="Resend">
              <?= csrf_field() ?><?= once_field() ?>
              <input type="hidden" name="action" value="resend">
              <input type="hidden" name="message_id" value="<?= (int)$m['id'] ?>">
              <button class="btn sm wa" type="submit">Resend</button>
            </form>
          <?php elseif ($isInvoiceMessage): ?>
            <a class="btn sm" href="master_settings.php">Invoice retry</a>
          <?php else: ?>
            <span class="messages-retry-unavailable" title="This item is an attachment or its linked customer is unavailable.">Unavailable</span>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </article>
    <?php endforeach; ?>
    <?php if (!$rows): ?><div class="empty"><?= $messageTotal === 0 && ($messageSearch !== '' || $statusFilter !== '' || $kindFilter !== '') ? 'No messages match these filters.' : 'No messages yet.' ?></div><?php endif; ?>
  </div>
</section>
<?php if ($messageTotal > 0): ?><div class="messages-pagination">
  <p>Showing <strong><?= number_format($messagePager['offset'] + 1) ?>–<?= number_format(min($messageTotal, $messagePager['offset'] + $messagePager['per_page'])) ?></strong> of <strong><?= number_format($messageTotal) ?></strong> messages</p>
  <?= render_pagination($messagePager, 'page', 'Message log pages') ?>
</div><?php endif; ?>
</main>
<?php page_footer(); ?>
