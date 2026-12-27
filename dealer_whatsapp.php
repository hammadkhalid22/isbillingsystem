<?php
require __DIR__ . '/lib.php';
require_login();
if (!is_dealer_session() || is_dealer_impersonation()) {
    http_response_code(403);
    exit('This WhatsApp connection belongs to the dealer account.');
}
check_csrf();

$dealerId = current_dealer_id();
if ($dealerId === null || $dealerId < 1) {
    http_response_code(403);
    exit('Dealer customer scope is unavailable.');
}
$accountId = 'dealer-' . $dealerId;
$s = settings();
$testResult = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    once_check('dealer_whatsapp.php');
    $phone = normalize_phone(post('phone'));
    if (strlen($phone) < 10 || strlen($phone) > 15) {
        $testResult = [false, 'Enter a valid international phone number.'];
    } else {
        $message = 'WhatsApp connection test from ' . $s['company_name'] . ' dealer portal.';
        $testResult = wa_send($s, $phone, $message, 'test', [], $accountId);
    }
}

[$bridgeOk, $bridge, $bridgeError] = wa_bridge_status($accountId);
$connected = $bridgeOk && !empty($bridge['connected']);
page_header('Dealer WhatsApp', 'dealer_whatsapp');
?>
<div class="page-head"><div><h1>My WhatsApp</h1><p class="sub">Connect your own WhatsApp number. Messages to your customers will use this number, not the client admin's number.</p></div></div>
<div class="card" style="max-width:760px">
  <?php if (!$bridgeOk): ?>
    <div class="notice error"><?= icon('chat') ?><div><?= e($bridgeError) ?><?php if (strpos($bridgeError, 'setup is incomplete') !== false): ?> An operator must install the persistent bridge before dealers can connect.<?php else: ?> The page will keep checking while the bridge starts.<?php endif; ?></div></div>
  <?php elseif ($connected): ?>
    <div class="notice success"><div><b>WhatsApp connected.</b> Linked number: <?= e($bridge['phone'] ?? '') ?></div></div>
    <p>Customer reminders and slips for your assigned customers will use this linked number.</p>
    <?php if ($testResult): ?><div class="notice <?= $testResult[0] ? 'success' : 'error' ?>"><div><?= e($testResult[0] ? 'Test message sent.' : $testResult[1]) ?></div></div><?php endif; ?>
    <form method="post" class="grid grid-2" style="max-width:620px">
      <?= csrf_field() ?><?= once_field() ?>
      <div class="field"><label>Test recipient phone</label><input name="phone" type="tel" inputmode="tel" required placeholder="e.g. 923001234567"></div>
      <div class="field" style="align-self:end"><button class="btn primary"><?= icon('chat') ?> Send test message</button></div>
    </form>
  <?php else: ?>
    <div class="notice"><div><b>Status:</b> <?= e(ucwords(str_replace('_', ' ', (string)($bridge['state'] ?? 'starting')))) ?>. Open WhatsApp on your phone, choose Linked devices, then scan this QR code.</div></div>
    <?php if (!empty($bridge['error'])): ?><div class="notice error"><div><?= e($bridge['error']) ?></div></div><?php endif; ?>
    <?php if (!empty($bridge['qr'])): ?>
      <div style="text-align:center;margin:20px"><img src="<?= e($bridge['qr']) ?>" alt="Dealer WhatsApp QR code" width="300" height="300" style="max-width:100%;height:auto;background:#fff;padding:12px;border-radius:8px"></div>
    <?php else: ?>
      <p>Waiting for a QR code from the local bridge…</p>
    <?php endif; ?>
  <?php endif; ?>
</div>
<?php if (!$connected): ?><script>setTimeout(() => location.reload(), 3000);</script><?php endif; ?>
<?php page_footer(); ?>
