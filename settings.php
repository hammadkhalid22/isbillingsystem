<?php
require __DIR__ . '/lib.php';
require_login();
check_csrf();
$isSuperAdmin = ($_SESSION['user_role'] ?? '') === 'super_admin';
$checkboxes = ['auto_reminders', 'send_payment_msg', 'send_bill_msg'];
$skip = ['cron_key', 'last_auto_run', 'schema_version'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (post('action') === 'enable_baileys') {
        require_roles(['super_admin', 'admin'], (string)($_SESSION['user_role'] ?? ''));
        once_check('settings.php');
        set_setting('wa_provider', 'baileys');
        flash('Baileys enabled for this installation. Connect your WhatsApp number below.');
    } elseif (post('action') === 'disconnect_baileys') {
        require_roles(['super_admin', 'admin'], (string)($_SESSION['user_role'] ?? ''));
        once_check('settings.php');
        if (settings()['wa_provider'] !== 'baileys') {
            flash('Switch the WhatsApp provider to Baileys before disconnecting this account.', 'error');
        } else {
            [$ok, , $info] = wa_bridge_request('POST', '/disconnect', ['account' => 'system']);
            $message = $ok
                ? 'WhatsApp disconnected. Connect again and scan the QR code to relink it.'
                : ($info === 'Not found.' ? 'Restart the WhatsApp bridge to enable this disconnect button.' : 'WhatsApp disconnect failed: ' . $info);
            flash($message, $ok ? 'success' : 'error');
        }
    } elseif (post('action') === 'test') {
        require_super_admin((string)($_SESSION['user_role'] ?? ''));
        once_check('settings.php');
        $testSettings = settings();
        $s = $testSettings;
        $phone = post('test_phone');
        $text = "Test message from {$s['company_name']} billing system. The WhatsApp API is working!";
        [$ok, $info] = wa_send($s, $phone, $text, 'test');
        q("INSERT INTO messages (customer_name, phone, kind, body, status, response) VALUES (?,?,?,?,?,?)",
          ['(test)', $phone, 'test', $text, $ok ? 'sent' : 'failed', $info]);
        flash($ok ? "Test message sent! $info" : "Test failed: $info", $ok ? 'success' : 'error');
    } elseif (post('action') === 'test_email') {
        require_super_admin();
        once_check('settings.php');
        $testEmail = strtolower(trim(post('test_email')));
        if (!valid_user_email($testEmail)) {
            flash('Enter a valid address to test email delivery.', 'error');
        } else {
            try {
                send_smtp_test_email($testEmail);
                flash('SMTP test email sent. Check the inbox and spam folder.');
            } catch (PHPMailer\PHPMailer\Exception | RuntimeException $e) {
                error_log('SMTP test email failed: ' . $e->getMessage());
                flash('SMTP test failed: ' . $e->getMessage(), 'error');
            }
        }
    } else {
        if (!$isSuperAdmin && array_intersect(array_keys($_POST), SUPER_ADMIN_SETTING_KEYS)) require_super_admin();
        once_check('settings.php');
        if ($isSuperAdmin) {
            $smtpHost = trim(post('smtp_host'));
            $smtpPort = filter_var(post('smtp_port'), FILTER_VALIDATE_INT);
            $smtpEncryption = post('smtp_encryption');
            $smtpUsername = strtolower(trim(post('smtp_username')));
            $smtpFromEmail = strtolower(trim(post('smtp_from_email')));
            $smtpFromName = trim(post('smtp_from_name'));
            if (!preg_match('/^[A-Za-z0-9.-]{1,253}$/', $smtpHost) || $smtpPort === false || $smtpPort < 1 || $smtpPort > 65535 ||
                !in_array($smtpEncryption, ['tls', 'ssl'], true) || !valid_user_email($smtpUsername) ||
                !valid_user_email($smtpFromEmail) || $smtpFromName === '' || preg_match('/[\r\n]/', $smtpFromName)) {
                flash('Check the SMTP host, port, encryption, sender email and sender name.', 'error');
                redirect('settings.php');
            }
        }
        foreach (array_keys(DEFAULT_SETTINGS) as $k) {
            if (in_array($k, $skip, true)) continue;
            if (!$isSuperAdmin && in_array($k, SUPER_ADMIN_SETTING_KEYS, true)) continue;
            if (in_array($k, $checkboxes, true)) set_setting($k, post($k) ? '1' : '0');
            elseif ($k === 'wa_provider') {
                $provider = post($k);
                if (!in_array($provider, ['billsystem', 'meta', 'ultramsg', 'greenapi', 'twilio', 'baileys', 'none'], true)) {
                    flash('Choose a supported WhatsApp provider.', 'error');
                    redirect('settings.php');
                }
                set_setting($k, $provider);
            }
            elseif ($k === 'smtp_password') { $smtpPassword = preg_replace('/\s+/', '', post($k)); if ($smtpPassword !== '') set_setting($k, $smtpPassword); }
            elseif ($k === 'slip_style') { if (isset(SLIP_STYLES[post($k)])) set_setting($k, post($k)); }
            elseif ($k === 'expiry_time') { $t = substr(post($k), 0, 5); if ($t === '' || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t)) set_setting($k, $t); }
            elseif (isset($_POST[$k])) set_setting($k, str_replace("\r\n", "\n", post($k)));
        }
        if ($isSuperAdmin && isset($_POST['clear_smtp_password'])) set_setting('smtp_password', '');
        flash('Settings saved.');
    }
    redirect('settings.php');
}
$S = settings();
$waBridgeStatus = null;
$waBridgeError = '';
if (in_array((string)($_SESSION['user_role'] ?? ''), ['super_admin', 'admin'], true) && $S['wa_provider'] === 'baileys') {
    [$bridgeOk, $bridgeData, $waBridgeError] = wa_bridge_request('GET', '/status');
    if ($bridgeOk) $waBridgeStatus = $bridgeData;
}
$waDisconnectSupported = !empty($waBridgeStatus['capabilities']['disconnect']);
page_header('Settings', 'settings', 'menu.php');
$v = fn($k) => e($S[$k] ?? '');
$chk = fn($k) => $S[$k] === '1' ? 'checked' : '';
?>
<div class="page-head"><div><h1>Settings</h1><p class="sub"><?= $isSuperAdmin ? 'WhatsApp API, reminders and company' : 'WhatsApp connection, reminders and company' ?></p></div></div>
<form method="post">
<?= csrf_field() ?><?= once_field() ?>
<?php if ($isSuperAdmin): ?>
<div class="card pad">
  <h2 style="margin-bottom:4px">WhatsApp API</h2>
  <p class="small muted" style="margin:0 0 14px">Status:
    <?php if ($S['wa_provider'] === 'baileys'): ?>
      <?= !empty($waBridgeStatus['connected']) ? '<span class="badge sent">Connected</span>' : '<span class="badge failed">Not connected</span>' ?>
    <?php else: ?>
      <?= wa_configured($S) ? '<span class="badge sent">Configured</span>' : '<span class="badge failed">Not set</span>' ?>
    <?php endif; ?>
  </p>
  <div class="field" style="max-width:380px"><label>Provider</label>
    <select name="wa_provider" id="wa_provider">
      <?php foreach (['billsystem' => 'BillSystem.pk (api.billsystem.pk)', 'meta' => 'Meta WhatsApp Cloud API', 'ultramsg' => 'UltraMsg', 'greenapi' => 'Green API', 'twilio' => 'Twilio', 'baileys' => 'Baileys (Local)', 'none' => '— None —'] as $k => $l): ?>
      <option value="<?= $k ?>" <?= $S['wa_provider'] === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?>
    </select></div>

  <div class="provider-box" data-p="billsystem"><div class="grid grid-2" style="gap:0 18px">
    <div class="field"><label>API Key *</label><input type="password" name="bs_api_key" value="<?= $v('bs_api_key') ?>" autocomplete="off"></div>
    <div class="field"><label>Sender (your device's number) *</label><input type="text" name="bs_sender" value="<?= $v('bs_sender') ?>" placeholder="923001234567" inputmode="tel"></div>
    <div class="field"><label>Footer (optional)</label><input type="text" name="bs_footer" value="<?= $v('bs_footer') ?>" placeholder="e.g. <?= e($S['company_name']) ?>"></div>
    <div class="field"><label>Endpoint</label><input type="text" name="bs_endpoint" value="<?= $v('bs_endpoint') ?>"></div>
  </div><p class="hint">Numbers are converted to the 92 format automatically (03001234567 → 923001234567). Request: POST JSON with api_key, sender, number, message, footer.</p></div>

  <div class="provider-box" data-p="meta"><div class="grid grid-2" style="gap:0 18px">
    <div class="field"><label>Access token</label><input type="password" name="meta_token" value="<?= $v('meta_token') ?>"></div>
    <div class="field"><label>Phone number ID</label><input type="text" name="meta_phone_id" value="<?= $v('meta_phone_id') ?>"></div>
    <div class="field"><label>API version</label><input type="text" name="meta_api_version" value="<?= $v('meta_api_version') ?>"></div>
    <div class="field"><label>Template language</label><input type="text" name="meta_lang" value="<?= $v('meta_lang') ?>"></div>
    <div class="field"><label>Reminder template</label><input type="text" name="meta_tpl_reminder" value="<?= $v('meta_tpl_reminder') ?>"></div>
    <div class="field"><label>Expired template</label><input type="text" name="meta_tpl_expired" value="<?= $v('meta_tpl_expired') ?>"></div>
    <div class="field"><label>Bill template</label><input type="text" name="meta_tpl_bill" value="<?= $v('meta_tpl_bill') ?>"></div>
    <div class="field"><label>Payment template</label><input type="text" name="meta_tpl_payment" value="<?= $v('meta_tpl_payment') ?>"></div>
  </div></div>
  <div class="provider-box" data-p="ultramsg"><div class="grid grid-2" style="gap:0 18px">
    <div class="field"><label>Instance ID</label><input type="text" name="ultramsg_instance" value="<?= $v('ultramsg_instance') ?>"></div>
    <div class="field"><label>Token</label><input type="password" name="ultramsg_token" value="<?= $v('ultramsg_token') ?>"></div></div></div>
  <div class="provider-box" data-p="greenapi"><div class="grid grid-3" style="gap:0 18px">
    <div class="field"><label>API URL</label><input type="text" name="greenapi_url" value="<?= $v('greenapi_url') ?>"></div>
    <div class="field"><label>idInstance</label><input type="text" name="greenapi_instance" value="<?= $v('greenapi_instance') ?>"></div>
    <div class="field"><label>apiTokenInstance</label><input type="password" name="greenapi_token" value="<?= $v('greenapi_token') ?>"></div></div></div>
  <div class="provider-box" data-p="twilio"><div class="grid grid-3" style="gap:0 18px">
    <div class="field"><label>Account SID</label><input type="text" name="twilio_sid" value="<?= $v('twilio_sid') ?>"></div>
    <div class="field"><label>Auth token</label><input type="password" name="twilio_token" value="<?= $v('twilio_token') ?>"></div>
    <div class="field"><label>From</label><input type="text" name="twilio_from" value="<?= $v('twilio_from') ?>"></div></div></div>
  <div class="provider-box" data-p="baileys">
    <p class="hint">Baileys runs through this installation's local Node.js bridge. Connect its dedicated WhatsApp number by scanning the QR code.</p>
    <div class="form-actions" style="justify-content:flex-start">
      <a class="btn" href="whatsapp_connect.php"><?= icon('chat') ?> Connect WhatsApp / Show QR</a>
      <?php if (!empty($waBridgeStatus['connected']) && $waDisconnectSupported): ?><button class="btn sm danger" type="submit" name="action" value="disconnect_baileys" formnovalidate data-confirm="Disconnect this WhatsApp account?" data-text="This will unlink the connected WhatsApp from this installation. You will need to scan the QR code to reconnect." data-yes="Disconnect"><?= icon('logout') ?> Disconnect WhatsApp</button>
      <?php elseif (!empty($waBridgeStatus['connected'])): ?><button class="btn sm danger" type="button" disabled title="Restart the WhatsApp bridge to enable this action."><?= icon('logout') ?> Disconnect WhatsApp</button><span class="hint">Restart the WhatsApp bridge to enable disconnect.</span><?php endif; ?>
    </div>
    <?php if ($waBridgeStatus && !empty($waBridgeStatus['phone'])): ?><span class="small muted">Linked number: <?= e($waBridgeStatus['phone']) ?></span><?php endif; ?>
    <?php if ($waBridgeError !== '' && $S['wa_provider'] === 'baileys'): ?><p class="hint" style="margin-top:8px"><?= e($waBridgeError) ?></p><?php endif; ?>
  </div>
</div>
<div class="card pad">
  <h2 style="margin-bottom:6px">Email OTP (Gmail SMTP)</h2>
  <p class="small muted">Status: <?= ($S['smtp_password'] ?? '') !== '' ? '<span class="badge sent">App Password saved</span>' : '<span class="badge failed">App Password not set</span>' ?></p>
  <p class="hint">Use a Google App Password, not your normal Gmail password. The saved password is never shown again.</p>
  <div class="grid grid-2" style="gap:0 18px">
    <div class="field"><label>SMTP host</label><input type="text" name="smtp_host" value="<?= $v('smtp_host') ?>" required></div>
    <div class="field"><label>SMTP port</label><input type="number" name="smtp_port" min="1" max="65535" value="<?= $v('smtp_port') ?>" required></div>
    <div class="field"><label>Encryption</label><select name="smtp_encryption"><option value="tls" <?= $S['smtp_encryption'] === 'tls' ? 'selected' : '' ?>>TLS / STARTTLS</option><option value="ssl" <?= $S['smtp_encryption'] === 'ssl' ? 'selected' : '' ?>>SSL</option></select></div>
    <div class="field"><label>Gmail account</label><input type="email" name="smtp_username" value="<?= $v('smtp_username') ?>" maxlength="254" required autocomplete="email"></div>
    <div class="field"><label>From email</label><input type="email" name="smtp_from_email" value="<?= $v('smtp_from_email') ?>" maxlength="254" required></div>
    <div class="field"><label>Sender name</label><input type="text" name="smtp_from_name" value="<?= $v('smtp_from_name') ?>" maxlength="100" required></div>
<div class="field">
    <label>Google App Password</label>
    <input type="password" name="smtp_password" value="" autocomplete="new-password" placeholder="Leave blank to keep saved password">
</div>
    <div class="field"><label class="check"><input type="checkbox" name="clear_smtp_password" value="1"> Clear saved App Password</label></div>
  </div>
</div>
<?php else: ?>
<div class="card pad">
  <h2>WhatsApp integration</h2>
  <?php if ($S['wa_provider'] === 'baileys'): ?>
    <p>Status: <?= !empty($waBridgeStatus['connected']) ? '<span class="badge sent">Connected</span>' : '<span class="badge failed">Not connected</span>' ?></p>
    <p class="hint">This installation uses your own linked WhatsApp account. Keep the WhatsApp bridge running for messages and reminders.</p>
    <div class="form-actions">
      <a class="btn" href="whatsapp_connect.php"><?= icon('chat') ?> Connect WhatsApp / Show QR</a>
      <?php if (!empty($waBridgeStatus['connected']) && $waDisconnectSupported): ?><button class="btn sm danger" type="submit" name="action" value="disconnect_baileys" formnovalidate data-confirm="Disconnect this WhatsApp account?" data-text="This will unlink the connected WhatsApp from this installation. You will need to scan the QR code to reconnect." data-yes="Disconnect"><?= icon('logout') ?> Disconnect WhatsApp</button>
      <?php elseif (!empty($waBridgeStatus['connected'])): ?><button class="btn sm danger" type="button" disabled title="Restart the WhatsApp bridge to enable this action."><?= icon('logout') ?> Disconnect WhatsApp</button><span class="hint">Restart the WhatsApp bridge to enable disconnect.</span><?php endif; ?>
    </div>
    <?php if ($waBridgeStatus && !empty($waBridgeStatus['phone'])): ?><p class="small muted">Linked number: <?= e($waBridgeStatus['phone']) ?></p><?php endif; ?>
    <?php if ($waBridgeError !== ''): ?><p class="hint"><?= e($waBridgeError) ?></p><?php endif; ?>
  <?php else: ?>
    <p class="hint">Enable Baileys on this separate client installation to link this client's own WhatsApp number.</p>
    <div class="form-actions"><button class="btn wa" type="submit" name="action" value="enable_baileys"><?= icon('chat') ?> Set up this installation's WhatsApp</button></div>
  <?php endif; ?>
</div>
<?php endif; ?>

<div class="grid grid-2">
  <div class="card pad">
    <h2 style="margin-bottom:14px">Reminders</h2>
    <div class="field"><label class="check"><input type="checkbox" name="auto_reminders" value="1" <?= $chk('auto_reminders') ?>> Auto reminders ON</label></div>
    <div class="field"><label>Reminder days before expiry</label><input type="number" min="1" max="30" name="reminder_days" value="<?= $v('reminder_days') ?>" style="max-width:120px"></div>
    <div class="field"><label class="check"><input type="checkbox" name="send_bill_msg" value="1" <?= $chk('send_bill_msg') ?>> Message when an unpaid bill is created</label></div>
    <div class="field"><label class="check"><input type="checkbox" name="send_payment_msg" value="1" <?= $chk('send_payment_msg') ?>> Receipt message when a payment is received</label></div>
    <p class="hint">The reminder goes <?= (int)$S['reminder_days'] ?> days before the expiry, at the same time of day, and the expiry message goes exactly at the expiry time (checked every minute).</p>
  </div>
  <div class="card pad">
    <h2 style="margin-bottom:14px">Company</h2>
    <div class="field"><label>Company name</label><input type="text" name="company_name" value="<?= $v('company_name') ?>"></div>
    <div class="field"><label>Phone</label><input type="text" name="company_phone" value="<?= $v('company_phone') ?>"></div>
    <div class="field"><label>Address</label><input type="text" name="company_address" value="<?= $v('company_address') ?>"></div>
  </div>
  <?php if ($isSuperAdmin): ?>
  <div class="card pad">
    <h2 style="margin-bottom:14px">Thermal slip</h2>
    <div class="field"><label>Printer width</label><select name="slip_width" style="max-width:220px">
      <option value="80" <?= $S['slip_width'] !== '58' ? 'selected' : '' ?>>80 mm (large)</option><option value="58" <?= $S['slip_width'] === '58' ? 'selected' : '' ?>>58 mm (small)</option></select></div>
    <div class="field"><label>Expiry time on renew</label><input type="time" name="expiry_time" value="<?= $v('expiry_time') ?>" style="max-width:180px">
      <div class="hint">Renew and new customers get this expiry time automatically (e.g. 11:59 AM). Leave empty to keep the old expiry time.</div></div>
    <div class="field"><label>WhatsApp slip design</label>
      <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
        <select name="slip_style" id="slip_style" style="max-width:300px"><?php foreach (SLIP_STYLES as $k => $l): ?><option value="<?= $k ?>" <?= ($S['slip_style'] ?? 'classic') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <a class="btn" id="slip_prev" target="_blank" rel="noopener" href="slip_preview.php?style=<?= e($S['slip_style'] ?? 'classic') ?>"><?= icon('bill') ?> Preview</a></div>
      <div class="hint">The image sent on WhatsApp. Printing on the thermal printer stays the same.</div></div>
    <div class="field"><label>Slip footer text</label><input type="text" name="slip_footer" value="<?= $v('slip_footer') ?>"></div>
    <?php if ($isSuperAdmin): ?><div class="field"><label>Public link of this system (optional)</label><input type="text" name="public_url" value="<?= $v('public_url') ?>" placeholder="https://billing.mysite.com">
      <div class="hint">Fills itself on the live server. The slip goes as an <b>image</b> only from an online domain; on localhost it goes as a <b>text slip</b>. A localhost link does not work.</div></div>
    <?php $ck = settings()['cron_key'] ?? ''; $cb = slip_base_url(settings()) ?: rtrim(settings()['public_url'], '/'); if ($ck !== ''): ?>
    <div class="field"><label>Cron job link (hosting)</label><input type="text" readonly onclick="this.select()" value="<?= e(($cb ?: 'https://your-site.com/isp_billing') . '/cron.php?key=' . $ck) ?>">
      <div class="hint">Hosting panel &gt; Cron Jobs &gt; every 5 minutes: <code>curl -s "this link" &gt;/dev/null</code> — reminders go even when no browser is open.</div></div>
    <?php endif; ?>
    <?php endif; ?>
  </div>
  <?php endif; ?>
</div>

<?php if ($isSuperAdmin): ?>
<div class="card pad">
  <h2 style="margin-bottom:6px">Message templates</h2>
  <p class="hint" style="margin-bottom:14px">These words are replaced automatically: <code>{name}</code> <code>{package}</code> <code>{expiry_date}</code> <code>{days}</code> <code>{amount}</code> <code>{bill_no}</code> <code>{company}</code> <code>{phone}</code>
    · Amounts: <code>{due}</code> total due · <code>{bill_amount}</code> this bill · <code>{previous_due}</code> previous balance · <code>{paid}</code> payment received.
    Reminder/expiry: <code>{balance}</code> previous balance · <code>{monthly_bill}</code> next month's bill (package) · <code>{total}</code> both together (same as <code>{amount}</code>).</p>
  <div class="grid grid-2" style="gap:0 18px">
    <div class="field"><label>Reminder (<?= (int)$S['reminder_days'] ?> days before)</label><textarea name="msg_reminder" rows="6"><?= $v('msg_reminder') ?></textarea></div>
    <div class="field"><label>At expiry time</label><textarea name="msg_expired" rows="6"><?= $v('msg_expired') ?></textarea></div>
    <div class="field"><label>Bill created (unpaid)</label><textarea name="msg_bill" rows="6"><?= $v('msg_bill') ?></textarea></div>
    <div class="field"><label>Payment receipt (paid)</label><textarea name="msg_payment" rows="6"><?= $v('msg_payment') ?></textarea></div>
  </div>
</div>
<?php endif; ?>
<div class="form-actions" style="margin-bottom:18px"><button class="btn primary"><?= icon('check') ?> Save settings</button></div>
</form>

<?php if ($isSuperAdmin): ?><form method="post" class="card pad" style="max-width:560px">
  <?= csrf_field() ?><?= once_field() ?><input type="hidden" name="action" value="test">
  <h2 style="margin-bottom:6px">Test message</h2>
  <p class="hint" style="margin-bottom:12px">Save the settings first, then send a test to your own number.</p>
  <div class="actions"><input type="tel" name="test_phone" placeholder="03001234567" inputmode="tel" required style="flex:1;min-width:180px"><button class="btn wa"><?= icon('chat') ?> Send test</button></div>
</form>
<?php endif; ?>
<?php if ($isSuperAdmin): ?>
<form method="post" class="card pad" style="max-width:560px">
  <?= csrf_field() ?><?= once_field() ?><input type="hidden" name="action" value="test_email">
  <h2 style="margin-bottom:6px">Test email delivery</h2>
  <p class="hint" style="margin-bottom:12px">Save SMTP settings first, then send a test email to an inbox you can check.</p>
  <div class="actions"><input type="email" name="test_email" placeholder="your-email@example.com" required style="flex:1;min-width:180px"><button class="btn primary">Send test email</button></div>
</form>
<?php endif; ?>
<?php page_footer('<script>(function(){var sel=document.getElementById("wa_provider");if(sel){function show(){document.querySelectorAll(".provider-box").forEach(function(b){b.classList.toggle("show",b.dataset.p===sel.value);});}sel.addEventListener("change",show);show();}var ss=document.getElementById("slip_style"),sp=document.getElementById("slip_prev");if(ss&&sp)ss.addEventListener("change",function(){sp.href="slip_preview.php?style="+encodeURIComponent(ss.value);});})();</script>'); ?>
