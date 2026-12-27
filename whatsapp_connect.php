<?php
require __DIR__ . '/lib.php';
require_login();
require_roles(['super_admin', 'admin'], (string)($_SESSION['user_role'] ?? ''));
header('Cache-Control: no-store, private');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    once_check('whatsapp_connect.php');
    if (post('action') === 'reconnect') {
        [$ok, , $info] = wa_bridge_request('POST', '/reconnect', ['account' => 'system']);
        flash($ok
            ? 'WhatsApp session reset. The bridge is preparing a new QR code; scan it with your phone.'
            : 'Could not reset WhatsApp session: ' . $info, $ok ? 'success' : 'error');
    }
    redirect('whatsapp_connect.php');
}

[$bridgeOk, $bridge, $bridgeError] = wa_bridge_request('GET', '/status');
$state = $bridgeOk ? (string)($bridge['state'] ?? 'unknown') : 'offline';
$setupIncomplete = strpos($bridgeError, 'setup is incomplete') !== false;
$bridgeAuthFailed = strpos($bridgeError, 'authentication failed') !== false;
$refresh = !$setupIncomplete && !$bridgeAuthFailed && (!$bridgeOk || $state !== 'connected');
if ($refresh) header('Refresh: 5');

page_header('Connect WhatsApp', 'settings', 'settings.php');
?>
<div class="page-head">
  <div><h1>Connect WhatsApp</h1><p class="sub">Link this installation's dedicated WhatsApp account.</p></div>
</div>
<div class="card pad" style="max-width:720px">
  <?php if (!$bridgeOk): ?>
    <div class="notice <?= $setupIncomplete ? 'error' : '' ?>"><?= icon('info') ?><div>
      <?php if ($setupIncomplete): ?>
        <b>WhatsApp bridge setup is required.</b><br><?= e($bridgeError) ?><br>An operator must install the persistent bridge once. The bridge token is provisioned privately and is never entered here.
      <?php elseif ($bridgeAuthFailed): ?>
        <b>WhatsApp bridge authentication failed.</b><br><?= e($bridgeError) ?><br>An operator should rerun the bridge setup for this installation. Do not copy or enter a token in the browser.
      <?php else: ?>
        <b>Connecting to the WhatsApp bridge…</b><br><?= e($bridgeError) ?><br>This page will retry automatically. If it stays offline, the installation needs its persistent Node.js bridge service.
      <?php endif; ?>
    </div></div>
  <?php elseif (!empty($bridge['connected'])): ?>
    <div class="notice" style="background:#ecfdf5;border-color:#bbf7d0;color:#166534"><?= icon('check') ?><div><b>WhatsApp connected.</b><?= !empty($bridge['phone']) ? ' Linked number: ' . e($bridge['phone']) . '.' : '' ?><br>The bridge must remain running for portal messages and reminders to send.</div></div>
  <?php elseif (!empty($bridge['qr'])): ?>
    <div class="notice"><?= icon('info') ?><div><b>Scan this QR with your dedicated WhatsApp phone.</b><br>On the phone: WhatsApp → Linked devices → Link a device. QR refreshes automatically.</div></div>
    <div style="text-align:center"><img src="<?= e($bridge['qr']) ?>" alt="WhatsApp linking QR code" width="300" height="300" style="max-width:100%;height:auto"></div>
  <?php elseif ($state === 'logged_out'): ?>
    <div class="notice"><?= icon('info') ?><div><b>WhatsApp logged out this linked device.</b><br><?= e((string)($bridge['error'] ?? 'Remove the old device and reset the local session before scanning again.')) ?></div></div>
    <form method="post" style="margin-top:16px"><?= csrf_field() ?><?= once_field() ?><input type="hidden" name="action" value="reconnect"><button class="btn primary" type="submit">Reset session and get a new QR code</button></form>
  <?php else: ?>
    <div class="notice"><?= icon('info') ?><div>WhatsApp bridge status: <b><?= e(ucfirst(str_replace('_', ' ', $state))) ?></b>. Waiting for a QR code. This page checks again automatically.</div></div>
    <?php if (!empty($bridge['error'])): ?><p class="hint"><?= e($bridge['error']) ?></p><?php endif; ?>
  <?php endif; ?>
  <div class="form-actions"><a class="btn" href="settings.php">Back to Settings</a></div>
</div>
<?php page_footer(); ?>
