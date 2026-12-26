<?php
require __DIR__ . '/lib.php';
require_login();
require_roles(['admin', 'super_admin'], (string)($_SESSION['user_role'] ?? ''));
check_csrf();
require_once __DIR__ . '/invoice_automation.php';

$isSuper = is_super_admin_session();
$keys = invoice_automation_settings();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = post('action');
    once_check('master_settings.php');
    if ($action === 'save_automation') {
        $customerDateRaw = trim(post('customer_invoice_date'));
        $customerDate = DateTimeImmutable::createFromFormat('!Y-m-d', $customerDateRaw);
        $customerDay = $customerDate && $customerDate->format('Y-m-d') === $customerDateRaw ? (int)$customerDate->format('j') : 0;
        $mode = post('customer_invoice_mode');
        if ($customerDay < 1 || $customerDay > 28 || !in_array($mode, ['fixed','expiry'], true)) {
            flash('Choose a customer monthly date from 1 to 28 and a valid customer invoice mode.', 'error');
            redirect('master_settings.php');
        }
        set_setting('auto_customer_invoices', post('auto_customer_invoices') ? '1' : '0');
        set_setting('customer_invoice_mode', $mode);
        set_setting('customer_invoice_day', (string)$customerDay);
        flash('Customer invoice automation settings saved.');
    } elseif ($action === 'save_portal_dealer_schedule') {
        $rawDate = post('portal_dealer_invoice_date');
        $selectedDate = $rawDate === '' ? null : DateTimeImmutable::createFromFormat('!Y-m-d', $rawDate);
        $selectedDay = $selectedDate && $selectedDate->format('Y-m-d') === $rawDate
            ? (int)$selectedDate->format('j')
            : 0;
        if ($rawDate !== '' && ($selectedDay < 1 || $selectedDay > 28)) {
            flash('Choose a Portal Dealer invoice day from 1 to 28, or use the saved per-dealer schedules.', 'error');
            redirect('master_settings.php');
        }
        set_setting('portal_dealer_invoice_day', $selectedDay > 0 ? (string)$selectedDay : '');
        flash($selectedDay === 0
            ? 'Portal dealer per-dealer schedules are now effective.'
            : 'Global Portal Dealer invoice day saved. It overrides per-dealer dates.');
    } elseif ($action === 'save_dealer_billing') {
        $postedModels = $_POST['billing_model'] ?? null;
        $postedDays = $_POST['portal_invoice_day'] ?? [];
        $dealersToUpdate = all("SELECT id FROM dealers ORDER BY id");
        if (!is_array($postedModels) || !is_array($postedDays) || count($postedModels) !== count($dealersToUpdate)) {
            flash('Dealer billing settings were incomplete. Refresh the page and try again.', 'error');
            redirect('master_settings.php');
        }
        $updates = [];
        foreach ($dealersToUpdate as $dealerRow) {
            $dealerId = (int)$dealerRow['id'];
            $modelValue = $postedModels[$dealerId] ?? null;
            if (!in_array($modelValue, ['manual','portal'], true)) {
                flash('Choose Manual or Portal billing for every dealer.', 'error');
                redirect('master_settings.php');
            }
            $invoiceDay = null;
            if ($modelValue === 'portal') {
                $rawDay = $postedDays[$dealerId] ?? null;
                $invoiceDay = is_scalar($rawDay) ? filter_var($rawDay, FILTER_VALIDATE_INT) : false;
                if ($invoiceDay < 1 || $invoiceDay > 28) {
                    flash('Choose a monthly invoice date from 1 to 28 for each Portal billing dealer.', 'error');
                    redirect('master_settings.php');
                }
            }
            $updates[] = [$modelValue, $invoiceDay, $dealerId];
        }
        $pdo = db();
        $pdo->beginTransaction();
        try {
            foreach ($updates as [$modelValue, $invoiceDay, $dealerId]) {
                q("UPDATE dealers SET billing_model = ?, portal_invoice_day = ? WHERE id = ?", [$modelValue, $invoiceDay, $dealerId]);
            }
            $pdo->commit();
            flash('Dealer billing models and portal invoice dates saved.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Dealer billing schedule save failed: ' . $e->getMessage());
            flash('Dealer billing settings could not be saved. No partial changes were kept.', 'error');
        }
    } elseif ($action === 'run_now' && $isSuper) {
        try {
            $result = automation_run(true, true);
            set_setting('last_automation_execution', now());
            flash('Manual automation run finished. Dealer invoices: ' . $result['dealer_generated'] . ', customer invoices: ' . $result['customer_generated'] . ', deliveries sent: ' . $result['delivery']['sent'] . ', failed: ' . $result['delivery']['failed'] . '.');
        } catch (Throwable $e) {
            error_log('Manual invoice automation run failed: ' . $e->getMessage());
            flash('Manual automation could not finish. Check the server error log.', 'error');
        }
    } elseif ($action === 'resend_delivery') {
        $deliveryInput = $_POST['delivery_id'] ?? null;
        $deliveryId = is_scalar($deliveryInput) && ctype_digit((string)$deliveryInput) ? (int)$deliveryInput : 0;
        if ($deliveryId < 1) {
            flash('Choose a valid failed invoice delivery to resend.', 'error');
            redirect('master_settings.php');
        }
        $deliveryJob = one("SELECT * FROM invoice_automation_deliveries WHERE id = ? AND status = 'failed'", [$deliveryId]);
        if (!$deliveryJob) {
            flash('This delivery is no longer failed. Refresh the page to see its current status.', 'error');
            redirect('master_settings.php');
        }
        $deliveryType = automation_resolve_delivery_type($deliveryJob);
        if ($deliveryType === 'customer') {
            $linkedInvoice = one(
                "SELECT b.id FROM bills b JOIN customers c ON c.id = b.customer_id WHERE b.id = ?",
                [(int)$deliveryJob['bill_id']]
            );
        } elseif (in_array($deliveryType, ['portal','manual_period'], true)) {
            $linkedInvoice = one(
                "SELECT id FROM dealer_invoices WHERE id = ? AND dealer_id = ?",
                [(int)$deliveryJob['dealer_invoice_id'], (int)$deliveryJob['dealer_id']]
            );
        } elseif ($deliveryType === 'dealer') {
            $linkedInvoice = one(
                "SELECT id FROM dealer_invoice_ledgers WHERE id = ? AND dealer_id = ?",
                [(int)$deliveryJob['ledger_id'], (int)$deliveryJob['dealer_id']]
            );
        } else {
            $linkedInvoice = null;
        }
        if (!$linkedInvoice) {
            flash('The linked invoice no longer exists, so it cannot be resent.', 'error');
            redirect('master_settings.php');
        }
        $queued = q(
            "UPDATE invoice_automation_deliveries
             SET status = 'pending', attempts = 0, next_attempt_at = NULL, last_error = NULL
             WHERE id = ? AND status = 'failed'",
            [$deliveryId]
        );
        if ($queued->rowCount() !== 1) {
            flash('This delivery is no longer failed. Refresh the page to see its current status.', 'error');
            redirect('master_settings.php');
        }
        try {
            $summary = automation_deliver_pending(1, null, null, $deliveryId);
            if ($summary['sent'] > 0) {
                flash('Invoice delivery is now confirmed as sent.');
            } elseif ($summary['failed'] > 0) {
                $failedDelivery = one("SELECT last_error FROM invoice_automation_deliveries WHERE id = ?", [$deliveryId]);
                flash('Resend failed: ' . (string)($failedDelivery['last_error'] ?? 'Check the server error log.'), 'error');
            } elseif ($summary['unsupported'] > 0) {
                flash('This WhatsApp provider cannot send invoice PDFs. Configure the supported document provider first.', 'error');
            } else {
                $currentDelivery = one("SELECT status FROM invoice_automation_deliveries WHERE id = ?", [$deliveryId]);
                flash(($currentDelivery && in_array($currentDelivery['status'], ['pending','sending'], true))
                    ? 'This invoice is queued and is currently being processed.'
                    : 'The invoice delivery could not be processed. Refresh the page and check its status.', 'error');
            }
        } catch (Throwable $e) {
            error_log('Invoice delivery resend failed for job ' . $deliveryId . ': ' . $e->getMessage());
            flash('Invoice resend could not finish. Check the server error log.', 'error');
        }
    } elseif ($action === 'retry_failed' && $isSuper) {
        q("UPDATE invoice_automation_deliveries SET status = 'pending', attempts = 0, next_attempt_at = NULL
           WHERE status IN ('failed','unsupported')");
        try {
            $summary = automation_deliver_pending(100);
            set_setting('last_automation_execution', now());
            flash('Failed invoice delivery retry finished. Sent: ' . $summary['sent'] . ', failed: ' . $summary['failed'] . '.');
        } catch (Throwable $e) {
            error_log('Invoice delivery retry failed: ' . $e->getMessage());
            flash('Invoice delivery retry could not finish. Check the server error log.', 'error');
        }
    } else {
        http_response_code(403);
        exit('Access denied.');
    }
    redirect('master_settings.php');
}

$keys = invoice_automation_settings();

function master_invoice_message_number(array $message): string {
    $body = (string)($message['body'] ?? '');
    if (preg_match('/\\[PDF invoice\\s+([A-Za-z0-9._-]+)\\]/i', $body, $matches)) return $matches[1];
    if (preg_match('/(?:supplemental\\s+dealer|dealer|customer)\\s+invoice\\s+([A-Za-z0-9._-]+)/i', $body, $matches)) {
        return $matches[1];
    }
    return '';
}

$deliveryJobs = all(
    "SELECT job.id, job.invoice_type, job.bill_id, job.dealer_id, job.ledger_id, job.dealer_invoice_id,
            job.status, job.attempts, job.last_attempt_at, job.delivered_at, job.last_error,
            job.created_at, job.next_attempt_at, bill.id AS linked_bill_id,
            dl.id AS linked_ledger_id, di.id AS linked_dealer_invoice_id,
            COALESCE(di.dealer_name_snapshot, dl.dealer_name_snapshot, c.name, d.name, '(record unavailable)') AS recipient_name,
            COALESCE(di.dealer_phone_snapshot, dl.dealer_phone_snapshot, c.phone, d.phone, '') AS recipient_phone,
            COALESCE(di.invoice_number, dl.invoice_number) AS document_number
     FROM invoice_automation_deliveries job
     LEFT JOIN bills bill ON bill.id = job.bill_id
     LEFT JOIN customers c ON c.id = bill.customer_id
     LEFT JOIN dealers d ON d.id = job.dealer_id
     LEFT JOIN dealer_invoice_ledgers dl ON job.invoice_type = 'dealer' AND dl.id = job.ledger_id
     LEFT JOIN dealer_invoices di ON job.dealer_invoice_id = di.id AND job.dealer_id = di.dealer_id
       AND COALESCE(job.invoice_type, '') IN ('portal','manual_period','')
     ORDER BY COALESCE(job.last_attempt_at, job.delivered_at, job.created_at) DESC, job.id DESC"
);
$messageGroups = [];
foreach (all(
    "SELECT id, customer_name, phone, kind, body, status, response, created_at
     FROM messages
     WHERE kind IN ('dealer_invoice','automated_invoice') AND status IN ('sent','failed')
     ORDER BY id DESC LIMIT 500"
) as $message) {
    $isDealerMessage = $message['kind'] === 'dealer_invoice'
        || strpos((string)$message['customer_name'], '(dealer invoice) ') === 0;
    $type = $isDealerMessage ? 'dealer' : 'customer';
    $documentNumber = master_invoice_message_number($message);
    $key = $documentNumber !== '' ? $type . ':' . $documentNumber : 'message:' . (int)$message['id'];
    $candidate = [
        'delivery_id' => -(int)$message['id'],
        'status' => $message['status'],
        'created_at' => $message['created_at'],
        'response' => (string)($message['response'] ?? ''),
        'recipient_name' => $isDealerMessage
            ? trim(substr((string)$message['customer_name'], strlen('(dealer invoice) ')))
            : (string)$message['customer_name'],
        'recipient_phone' => (string)$message['phone'],
        'document_number' => $documentNumber,
        'invoice_type' => $type,
    ];
    $current = $messageGroups[$key] ?? null;
    if ($current === null
        || ($candidate['status'] === 'sent' && $current['status'] !== 'sent')
        || ($candidate['status'] === $current['status'] && $candidate['created_at'] > $current['created_at'])) {
        $messageGroups[$key] = $candidate;
    }
}

$deliveryRecords = [];
$matchedMessageKeys = [];
foreach ($deliveryJobs as $job) {
    $type = $job['invoice_type'] === 'customer'
        || ((string)$job['invoice_type'] === '' && (int)$job['bill_id'] > 0 && (int)$job['dealer_id'] === 0)
        ? 'customer'
        : 'dealer';
    $canResend = $type === 'customer'
        ? (int)$job['linked_bill_id'] > 0
        : ((in_array((string)$job['invoice_type'], ['','portal','manual_period'], true)
                && (int)$job['dealer_invoice_id'] > 0
                && (int)$job['linked_dealer_invoice_id'] > 0)
            || ((string)$job['invoice_type'] === 'dealer'
                && (int)$job['ledger_id'] > 0
                && (int)$job['linked_ledger_id'] > 0));
    $documentNumber = (string)($job['document_number'] ?? '');
    if ($type === 'customer' && (int)$job['bill_id'] > 0) $documentNumber = bill_no((int)$job['bill_id']);
    $key = $documentNumber !== '' ? $type . ':' . $documentNumber : '';
    $status = (string)$job['status'];
    $lastActivity = (string)($job['last_attempt_at'] ?: ($job['delivered_at'] ?: $job['created_at']));
    $details = (string)($job['last_error'] ?? '');
    if ($key !== '' && isset($messageGroups[$key])) {
        $message = $messageGroups[$key];
        $matchedMessageKeys[$key] = true;
        if ($message['status'] === 'sent') {
            $status = 'sent';
            $lastActivity = $message['created_at'];
            $details = 'WhatsApp delivery confirmed in the message log.';
        } elseif (!in_array($status, ['sent','pending','sending','unsupported'], true)) {
            $status = 'failed';
            $lastActivity = $message['created_at'];
            $details = $message['response'];
        }
    }
    $deliveryRecords[] = [
        'delivery_id' => (int)$job['id'],
        'can_resend' => $canResend,
        'status' => $status,
        'recipient_name' => (string)$job['recipient_name'],
        'recipient_phone' => (string)$job['recipient_phone'],
        'document_number' => $documentNumber,
        'invoice_type' => $type,
        'attempts' => (int)$job['attempts'],
        'last_activity' => $lastActivity,
        'details' => $details,
    ];
}
foreach ($messageGroups as $key => $message) {
    if (isset($matchedMessageKeys[$key])) continue;
    $deliveryRecords[] = [
        'delivery_id' => (int)$message['delivery_id'],
        'can_resend' => false,
        'status' => $message['status'],
        'recipient_name' => $message['recipient_name'],
        'recipient_phone' => $message['recipient_phone'],
        'document_number' => $message['document_number'],
        'invoice_type' => $message['invoice_type'],
        'attempts' => 1,
        'last_activity' => $message['created_at'],
        'details' => $message['status'] === 'sent'
            ? 'WhatsApp delivery confirmed in the message log.'
            : $message['response'],
    ];
}
$uniqueDeliveryRecords = [];
foreach ($deliveryRecords as $deliveryRecord) {
    $identity = $deliveryRecord['document_number'] !== ''
        ? $deliveryRecord['invoice_type'] . ':' . $deliveryRecord['document_number']
        : 'delivery:' . (int)$deliveryRecord['delivery_id'];
    $existing = $uniqueDeliveryRecords[$identity] ?? null;
    if ($existing === null
        || ($deliveryRecord['status'] === 'sent' && $existing['status'] !== 'sent')
        || ($deliveryRecord['status'] !== 'sent' && $existing['status'] !== 'sent'
            && $deliveryRecord['last_activity'] > $existing['last_activity'])) {
        $uniqueDeliveryRecords[$identity] = $deliveryRecord;
    }
}
$deliveryRecords = array_values($uniqueDeliveryRecords);
usort($deliveryRecords, function (array $a, array $b): int {
    return strcmp((string)$b['last_activity'], (string)$a['last_activity']);
});
$deliveryCounts = ['pending' => 0, 'failed' => 0, 'unsupported' => 0, 'sent' => 0];
foreach ($deliveryRecords as $deliveryRecord) {
    $status = $deliveryRecord['status'] === 'sending' ? 'pending' : $deliveryRecord['status'];
    if (isset($deliveryCounts[$status])) $deliveryCounts[$status]++;
}
$lastRun = (string)(one("SELECT svalue FROM settings WHERE skey = 'last_automation_execution'")['svalue'] ?? '');
$portalGlobalDay = filter_var($keys['portal_dealer_invoice_day'] ?? '', FILTER_VALIDATE_INT);
if ($portalGlobalDay === false || $portalGlobalDay < 1 || $portalGlobalDay > 28) $portalGlobalDay = 0;
$dealerSchedules = all("SELECT id, name, code, status, portal_enabled, billing_model, portal_invoice_day FROM dealers ORDER BY name, id");
$nextDealerDates = [];
$portalDealerCount = 0;
foreach ($dealerSchedules as $dealerSchedule) {
    if ($dealerSchedule['billing_model'] !== 'portal') continue;
    $portalDealerCount++;
    $day = automation_portal_invoice_schedule_day($dealerSchedule, $keys);
    $nextDate = automation_portal_next_invoice_date($day, today());
    if ($nextDate !== null) $nextDealerDates[] = $nextDate;
}
$nextDealer = $portalDealerCount === 0
    ? 'No Portal Billing dealers'
    : ($nextDealerDates ? min($nextDealerDates) . ' (effective portal schedule)' : 'No valid portal invoice schedules');
$nextCustomer = 'Disabled';
if ($keys['auto_customer_invoices'] === '1') {
    if ($keys['customer_invoice_mode'] === 'expiry') {
        $nextCustomer = 'Daily from ' . today() . ', on matching customer expiry dates';
    } else {
        $customerDay = max(1, min(28, (int)$keys['customer_invoice_day']));
        $customerDateValue = date('Y-m-') . str_pad((string)$customerDay, 2, '0', STR_PAD_LEFT);
        $customerNextTimestamp = strtotime(date('Y-m-') . str_pad((string)$customerDay, 2, '0', STR_PAD_LEFT));
        if ($customerNextTimestamp < strtotime(today())) $customerNextTimestamp = strtotime(date('Y-m-', strtotime('first day of next month')) . str_pad((string)$customerDay, 2, '0', STR_PAD_LEFT));
        $nextCustomer = date('Y-m-d', $customerNextTimestamp) . ' (next month’s customer bills)';
    }
}
page_header('Master Settings', 'master_settings');
?>
<style>
.master-settings { display:grid;gap:16px;max-width:1100px; }
.master-card { padding:clamp(14px,2.5vw,22px);min-width:0; }
.master-card h2 { margin:0 0 5px;font-size:18px; }
.master-card .master-desc { margin:0 0 16px;color:var(--muted,#64748b);font-size:13px; }
.master-row { display:grid;grid-template-columns:minmax(0,1fr) 180px;gap:16px;align-items:center;padding:12px 0;border-top:1px solid var(--line,#e5eaf0); }
.master-row:first-of-type { border-top:0; }
.master-check { display:flex;align-items:center;gap:10px;font-weight:650; }
.master-check input { width:18px;height:18px;accent-color:var(--brand,#4f46e5); }
.master-input { width:100%;min-width:0;min-height:44px; }
.master-stats { display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px; }
.master-stat { padding:15px;min-width:0; }
.master-stat b { display:block;font-size:22px;margin-top:4px; }
.master-actions { display:flex;flex-wrap:wrap;gap:10px;align-items:center; }
.master-stat-button { width:100%;text-align:left;color:inherit;font:inherit;cursor:pointer;transition:transform .15s ease,box-shadow .15s ease; }
.master-stat-button:hover,.master-stat-button:focus-visible { transform:translateY(-2px);box-shadow:0 8px 20px rgba(15,23,42,.10);outline:2px solid var(--brand,#4f46e5);outline-offset:2px; }
.delivery-dialog { width:min(900px,calc(100vw - 28px));max-width:900px;max-height:calc(100vh - 28px);padding:0;border:0;border-radius:18px;color:var(--ink,#1f2937);box-shadow:0 24px 80px rgba(15,23,42,.28); }
.delivery-dialog::backdrop { background:rgba(15,23,42,.58);backdrop-filter:blur(3px); }
.delivery-dialog-head { position:sticky;top:0;z-index:1;display:flex;align-items:flex-start;justify-content:space-between;gap:16px;padding:20px 22px;background:#fff;border-bottom:1px solid var(--line,#e5eaf0); }
.delivery-dialog-head h2 { margin:0;font-size:19px; }
.delivery-dialog-head p { margin:5px 0 0;color:var(--muted,#64748b);font-size:13px; }
.delivery-dialog-body { display:grid;gap:10px;max-height:calc(100vh - 125px);overflow:auto;padding:16px;background:#f8fafc; }
.delivery-entry { display:grid;grid-template-columns:minmax(150px,1fr) minmax(150px,1fr) auto;gap:10px 18px;align-items:center;padding:14px 16px;border:1px solid var(--line,#e5eaf0);border-radius:12px;background:#fff; }
.delivery-entry-title { font-weight:700;overflow-wrap:anywhere; }
.delivery-entry-meta { margin-top:4px;color:var(--muted,#64748b);font-size:12px;overflow-wrap:anywhere; }
.delivery-entry-details { grid-column:1/-1;color:#475569;font-size:12px;line-height:1.45;overflow-wrap:anywhere; }
.delivery-entry-actions { grid-column:1/-1;display:flex;justify-content:flex-end; }
.delivery-status-badge { display:inline-flex;align-items:center;padding:5px 9px;border-radius:999px;background:#f1f5f9;color:#475569;font-size:11px;font-weight:750;white-space:nowrap; }
.delivery-status-badge.sent { background:#ecfdf3;color:#15803d; }
.delivery-status-badge.failed { background:#fef2f2;color:#b91c1c; }
.delivery-status-badge.pending { background:#fffbeb;color:#a16207; }
.delivery-status-badge.unsupported { background:#fff7ed;color:#c2410c; }
.delivery-empty { padding:28px 16px;text-align:center;color:var(--muted,#64748b); }
.delivery-close { flex:0 0 auto;min-width:40px;min-height:40px;border:1px solid var(--line,#e5eaf0);border-radius:10px;background:#fff;color:inherit;font-size:21px;cursor:pointer; }
.dealer-schedule-table-wrap { width:100%;overflow-x:auto;-webkit-overflow-scrolling:touch; }
.dealer-schedule-table { width:100%;border-collapse:collapse; }
.dealer-schedule-table th,.dealer-schedule-table td { padding:10px 12px;vertical-align:middle;border-bottom:1px solid var(--line,#e5eaf0); }
.dealer-schedule-table th { color:var(--muted,#64748b);font-size:11px;font-weight:700;text-align:left;white-space:nowrap; }
.dealer-schedule-table td { font-size:13px; }
.dealer-schedule-table .dealer-name-cell { min-width:170px;font-weight:650; }
.dealer-schedule-table .dealer-code-cell { color:var(--muted,#64748b);font-variant-numeric:tabular-nums;white-space:nowrap; }
.dealer-schedule-table .master-input { min-height:38px;padding:7px 9px;font-size:13px; }
.dealer-schedule-table .model-select { min-width:150px; }
.dealer-schedule-table .day-select { min-width:98px; }
.schedule-badge { display:inline-flex;align-items:center;padding:4px 8px;border-radius:999px;font-size:11px;font-weight:700;white-space:nowrap; }
.schedule-badge.manual { background:#eef2ff;color:#4338ca; }
.schedule-badge.portal { background:#ecfeff;color:#0e7490; }
.schedule-badge.enabled { background:#ecfdf3;color:#15803d; }
.schedule-badge.disabled { background:#f1f5f9;color:#64748b; }
.schedule-badge.active { background:#ecfdf3;color:#15803d; }
.schedule-badge.inactive { background:#fff7ed;color:#c2410c; }
.billing-model-control { display:flex;align-items:center;gap:7px; }
.schedule-status { color:#334155;font-size:12px;white-space:nowrap; }
.portal-schedule-controls { display:grid;grid-template-columns:minmax(220px,280px) auto;gap:14px;align-items:end;justify-content:start;margin-top:14px; }
.portal-schedule-controls label { display:block;margin-bottom:6px;font-size:12px;font-weight:700; }
.dealer-billing-details { padding:0;overflow:hidden; }
.dealer-billing-details > summary { display:flex;align-items:center;justify-content:space-between;gap:16px;padding:18px 22px;list-style:none;cursor:pointer; }
.dealer-billing-details > summary::-webkit-details-marker { display:none; }
.dealer-billing-details > summary::after { content:"+";flex:0 0 auto;color:var(--brand,#4f46e5);font-size:24px;font-weight:500;line-height:1; }
.dealer-billing-details[open] > summary::after { content:"−"; }
.dealer-billing-title { display:block;color:var(--ink,#1f2937);font-size:16px;font-weight:750; }
.dealer-billing-hint { display:block;margin-top:4px;color:var(--muted,#64748b);font-size:12px; }
.dealer-billing-content { padding:0 22px 20px;border-top:1px solid var(--line,#e5eaf0); }
.dealer-billing-content > .master-desc { margin-top:14px; }
@media(max-width:720px) {
  .dealer-schedule-table-wrap { overflow:visible; }
  .dealer-schedule-table,.dealer-schedule-table tbody { display:block;width:100%; }
  .dealer-schedule-table thead { position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0; }
  .dealer-schedule-table tbody { display:grid;gap:10px; }
  .dealer-schedule-table tr { display:grid;grid-template-columns:1fr 1fr;gap:8px 12px;padding:12px;border:1px solid var(--line,#e5eaf0);border-radius:12px;background:#fff; }
  .dealer-schedule-table td { display:flex;flex-direction:column;gap:4px;min-width:0;padding:0;border:0;font-size:12px; }
  .dealer-schedule-table td::before { content:attr(data-label);color:var(--muted,#64748b);font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.03em; }
  .dealer-schedule-table .dealer-name-cell { grid-column:1/-1;min-width:0;font-size:14px; }
  .dealer-schedule-table .model-cell { grid-column:1/-1; }
}
@media(max-width:700px) { .master-stats { grid-template-columns:repeat(2,minmax(0,1fr)); } .master-row { grid-template-columns:1fr;gap:8px; } .delivery-entry { grid-template-columns:1fr auto; } .delivery-entry > :nth-child(2) { grid-column:1; } .delivery-dialog-head { padding:16px; } .delivery-dialog-body { padding:12px; } }
@media(max-width:420px) { .master-stats { grid-template-columns:1fr;gap:9px; } .master-stat { padding:12px 14px; } .master-actions form,.master-actions .btn { width:100%; } }
@media(max-width:700px) { .portal-schedule-controls { grid-template-columns:1fr; } }
@media(max-width:600px) {
  .dealer-billing-details > summary { padding:16px; }
  .dealer-billing-content { padding:0 16px 16px; }
}
</style>
<div class="page-head"><div><h1>Master Settings</h1><p class="sub">Invoice automation schedules, delivery health and execution controls.</p></div></div>
<section class="master-stats" style="margin-top:16px">
  <?php foreach (['pending'=>'Pending','failed'=>'Failed','unsupported'=>'Unsupported','sent'=>'Sent'] as $statusKey=>$statusLabel): ?>
    <button class="card master-stat master-stat-button" type="button" data-open-deliveries="<?= e($statusKey) ?>"><span class="small muted"><?= e($statusLabel) ?></span><b><?= $deliveryCounts[$statusKey] ?></b><span class="small muted">View deliveries</span></button>
  <?php endforeach; ?>
</section>
<dialog class="delivery-dialog" id="deliveryStatusDialog" aria-labelledby="deliveryDialogTitle">
  <div class="delivery-dialog-head"><div><h2 id="deliveryDialogTitle">Invoice deliveries</h2><p id="deliveryDialogSubtitle">Latest invoice delivery details</p></div><button class="delivery-close" type="button" aria-label="Close" data-close-deliveries>&times;</button></div>
  <div class="delivery-dialog-body" id="deliveryDialogBody">
    <?php foreach (['pending','failed','unsupported','sent'] as $deliveryStatus): ?>
      <?php
        $statusRows = array_values(array_filter($deliveryRecords, function (array $record) use ($deliveryStatus): bool {
            return ($record['status'] === 'sending' ? 'pending' : $record['status']) === $deliveryStatus;
        }));
      ?>
      <?php foreach (array_slice($statusRows, 0, 100) as $delivery): ?>
        <article class="delivery-entry" data-delivery-entry="<?= e($deliveryStatus) ?>" hidden>
          <div><div class="delivery-entry-title"><?= e($delivery['recipient_name'] ?: 'Recipient unavailable') ?></div><div class="delivery-entry-meta"><?= e($delivery['recipient_phone'] ?: 'No phone recorded') ?></div></div>
          <div><div class="delivery-entry-title"><?= e($delivery['document_number'] ?: 'Invoice reference unavailable') ?></div><div class="delivery-entry-meta"><?= e(ucfirst($delivery['invoice_type'])) ?> invoice · <?= (int)$delivery['attempts'] ?> attempt(s)</div></div>
          <span class="delivery-status-badge <?= e($deliveryStatus) ?>"><?= e(ucfirst($deliveryStatus)) ?></span>
          <div class="delivery-entry-details"><b>Last activity:</b> <?= e($delivery['last_activity'] ?: '—') ?><?php if ($delivery['details'] !== ''): ?><br><b>Details:</b> <?= e(mb_strimwidth($delivery['details'], 0, 260, '…')) ?><?php endif; ?></div>
          <?php if ($deliveryStatus === 'failed'): ?>
            <div class="delivery-entry-actions">
              <?php if ((int)$delivery['delivery_id'] > 0 && $delivery['can_resend']): ?>
                <form method="post" class="inline" data-resend-confirm="<?= e('Send ' . ($delivery['document_number'] ?: 'this invoice') . ' to ' . ($delivery['recipient_name'] ?: 'the recipient') . ' via WhatsApp?') ?>">
                  <?= csrf_field() ?><?= once_field() ?>
                  <input type="hidden" name="action" value="resend_delivery">
                  <input type="hidden" name="delivery_id" value="<?= (int)$delivery['delivery_id'] ?>">
                  <button class="btn sm wa" type="submit">Resend</button>
                </form>
              <?php elseif ((int)$delivery['delivery_id'] > 0): ?>
                <button class="btn sm" type="button" disabled title="The linked invoice record is unavailable.">Invoice unavailable</button>
              <?php else: ?>
                <button class="btn sm" type="button" disabled title="This failed message has no linked invoice delivery job.">Resend unavailable</button>
              <?php endif; ?>
            </div>
          <?php endif; ?>
        </article>
      <?php endforeach; ?>
    <?php endforeach; ?>
    <div class="delivery-empty" id="deliveryDialogEmpty" hidden>No deliveries in this status.</div>
  </div>
</dialog>
<script>
(function () {
  var dialog = document.getElementById('deliveryStatusDialog');
  var title = document.getElementById('deliveryDialogTitle');
  var subtitle = document.getElementById('deliveryDialogSubtitle');
  var empty = document.getElementById('deliveryDialogEmpty');
  if (!dialog) return;
  dialog.querySelectorAll('[data-resend-confirm]').forEach(function (form) {
    form.addEventListener('submit', function (event) {
      if (!window.confirm(form.getAttribute('data-resend-confirm'))) event.preventDefault();
    });
  });
  if (typeof dialog.showModal !== 'function') return;
  document.querySelectorAll('[data-open-deliveries]').forEach(function (button) {
    button.addEventListener('click', function () {
      var status = button.getAttribute('data-open-deliveries');
      var entries = dialog.querySelectorAll('[data-delivery-entry]');
      var visible = 0;
      entries.forEach(function (entry) {
        entry.hidden = entry.getAttribute('data-delivery-entry') !== status;
        if (!entry.hidden) visible++;
      });
      title.textContent = status.charAt(0).toUpperCase() + status.slice(1) + ' invoice deliveries';
      subtitle.textContent = visible + ' recent delivery record(s)';
      empty.hidden = visible > 0;
      dialog.showModal();
    });
  });
  dialog.querySelector('[data-close-deliveries]').addEventListener('click', function () {
    dialog.close();
  });
})();
</script>
<form method="post" class="card master-card" style="margin-bottom:16px">
  <?= csrf_field() ?><?= once_field() ?><input type="hidden" name="action" value="save_portal_dealer_schedule">
  <h2>Portal Dealer Invoice Schedule</h2>
  <p class="master-desc">Monthly schedule for Portal Billing dealers only. Leave blank to use saved per-dealer dates; Manual Allocation is unchanged.</p>
  <div class="portal-schedule-controls">
    <div><label for="portal_dealer_invoice_date">Monthly invoice date</label><input class="master-input" type="date" id="portal_dealer_invoice_date" name="portal_dealer_invoice_date" min="<?= e(date('Y-m-01')) ?>" max="<?= e(date('Y-m-28')) ?>" value="<?= e($portalGlobalDay > 0 ? date('Y-m-') . str_pad((string)$portalGlobalDay, 2, '0', STR_PAD_LEFT) : '') ?>"></div>
    <button class="btn primary" type="submit">Save schedule</button>
  </div>
</form>
<form method="post" class="master-settings">
  <?= csrf_field() ?><?= once_field() ?><input type="hidden" name="action" value="save_automation">
  <section class="card master-card"><h2>Customer invoice automation</h2><p class="master-desc">Creates a bill for the next billing period and sends its invoice PDF. It does not change customer expiry dates. This schedule remains independent from dealer billing.</p>
    <div class="master-row"><label class="master-check"><input type="checkbox" name="auto_customer_invoices" value="1" <?= $keys['auto_customer_invoices'] === '1' ? 'checked' : '' ?>> Enable automatic customer invoices</label><div><label for="customer_invoice_mode">Scheduling mode</label><select class="master-input" id="customer_invoice_mode" name="customer_invoice_mode"><option value="fixed" <?= $keys['customer_invoice_mode'] === 'fixed' ? 'selected' : '' ?>>Fixed monthly date</option><option value="expiry" <?= $keys['customer_invoice_mode'] === 'expiry' ? 'selected' : '' ?>>Customer expiry date</option></select></div></div>
    <div class="master-row"><label for="customer_invoice_date">Fixed monthly generation date</label><div><input class="master-input" type="date" id="customer_invoice_date" name="customer_invoice_date" min="<?= e(date('Y-m-01')) ?>" max="<?= e(date('Y-m-28')) ?>" value="<?= e($customerDateValue ?? (date('Y-m-') . str_pad((string)max(1, min(28, (int)$keys['customer_invoice_day'])), 2, '0', STR_PAD_LEFT))) ?>" required><div class="small muted">This customer schedule remains independent.</div></div></div>
    <p class="small muted" style="margin:8px 0 0">Scheduled: <?= e($nextCustomer) ?> · Last customer run: <?= e($keys['last_customer_invoice_run'] ?: 'Never') ?></p>
  </section>
  <div class="master-actions"><button class="btn primary">Customer Invoice</button></div>
</form>
<details class="card master-card dealer-billing-details" style="margin-bottom:16px">
  <summary><span><span class="dealer-billing-title">Dealer billing models and schedules</span><span class="dealer-billing-hint">Choose Manual Allocation or Portal Billing and manage dealer-specific fallback dates.</span></span></summary>
  <div class="dealer-billing-content">
  <p class="master-desc">Manual Allocation dealers are processed by the five-minute runner when quantities increase. Portal Billing dealers use the global schedule above when set; otherwise their saved per-dealer invoice day applies. Portal login access is separate from billing model.</p>
  <?php if (!$dealerSchedules): ?><div class="empty">No dealers have been created.</div><?php else: ?>
  <form method="post" id="dealerBillingForm">
    <?= csrf_field() ?><?= once_field() ?><input type="hidden" name="action" value="save_dealer_billing">
    <div class="dealer-schedule-table-wrap">
      <table class="dealer-schedule-table">
        <thead><tr><th>Dealer Name</th><th>Dealer Code</th><th>Portal Access</th><th>Billing Model</th><th>Per-dealer Invoice Day</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach ($dealerSchedules as $dealerSchedule): $dealerScheduleId = (int)$dealerSchedule['id']; $model = $dealerSchedule['billing_model'] === 'portal' ? 'portal' : 'manual'; $scheduleDay = (int)($dealerSchedule['portal_invoice_day'] ?? 1); if ($scheduleDay < 1 || $scheduleDay > 28) $scheduleDay = 1; ?>
          <tr data-dealer-schedule>
            <td class="dealer-name-cell" data-label="Dealer Name"><?= e($dealerSchedule['name']) ?></td>
            <td class="dealer-code-cell" data-label="Dealer Code"><?= e($dealerSchedule['code']) ?></td>
            <td data-label="Portal Access"><span class="schedule-badge <?= !empty($dealerSchedule['portal_enabled']) ? 'enabled' : 'disabled' ?>"><?= !empty($dealerSchedule['portal_enabled']) ? 'Enabled' : 'Disabled' ?></span></td>
            <td class="model-cell" data-label="Billing Model"><div class="billing-model-control"><select class="master-input model-select" id="billing_model_<?= $dealerScheduleId ?>" name="billing_model[<?= $dealerScheduleId ?>]" data-model-control><option value="manual" <?= $model === 'manual' ? 'selected' : '' ?>>Manual Allocation</option><option value="portal" <?= $model === 'portal' ? 'selected' : '' ?>>Portal Billing</option></select><span class="schedule-badge <?= $model === 'portal' ? 'portal' : 'manual' ?>" data-model-badge><?= $model === 'portal' ? 'Portal' : 'Manual' ?></span></div></td>
            <td data-label="Per-dealer Invoice Day"><select class="master-input day-select" name="portal_invoice_day[<?= $dealerScheduleId ?>]" data-portal-day <?= $model === 'portal' ? '' : 'disabled' ?>><?php for ($day=1;$day<=28;$day++): ?><option value="<?= $day ?>" <?= $scheduleDay === $day ? 'selected' : '' ?>>Day <?= $day ?></option><?php endfor; ?></select><span class="small muted" data-manual-day-note <?= $model === 'manual' ? '' : 'hidden' ?>>Not used for Manual Allocation</span><span class="small muted" data-portal-day-note <?= $model === 'portal' ? '' : 'hidden' ?>><?= $portalGlobalDay > 0 ? 'Saved fallback; global day ' . (int)$portalGlobalDay . ' is effective.' : 'Effective while no global day is selected.' ?></span></td>
            <td class="schedule-status" data-label="Status"><span class="schedule-badge <?= $dealerSchedule['status'] === 'active' ? 'active' : 'inactive' ?>"><?= e(ucfirst($dealerSchedule['status'])) ?></span></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="master-actions" style="margin-top:14px"><button class="btn primary" type="submit">Save dealer billing schedules</button><span class="small muted">Manual Allocation dealers are checked automatically every five minutes.</span></div>
  </form>
  <?php endif; ?>
  <p class="small muted" style="margin:12px 0 0">Next portal invoice date: <?= e($nextDealer) ?></p>
  </div>
</details>
<script>
document.querySelectorAll('[data-dealer-schedule]').forEach(function (row) {
  var model = row.querySelector('[data-model-control]');
  var daySelect = row.querySelector('[data-portal-day]');
  var manualNote = row.querySelector('[data-manual-day-note]');
  var portalDayNote = row.querySelector('[data-portal-day-note]');
  var badge = row.querySelector('[data-model-badge]');
  function updateScheduleField() {
    var portal = model.value === 'portal';
    daySelect.disabled = !portal;
    manualNote.hidden = portal;
    portalDayNote.hidden = !portal;
    badge.textContent = portal ? 'Portal' : 'Manual';
    badge.classList.toggle('portal', portal);
    badge.classList.toggle('manual', !portal);
  }
  model.addEventListener('change', updateScheduleField);
  updateScheduleField();
});
</script>
<p class="small muted">Last automation execution: <?= e($lastRun ?: 'Never') ?> · Next customer run: <?= e($nextCustomer) ?> · Next dealer run: <?= e($nextDealer) ?></p>
<?php if ($isSuper): ?><div class="master-actions"><form method="post"><?= csrf_field() ?><?= once_field() ?><input type="hidden" name="action" value="run_now"><button class="btn">Run automation now</button></form><form method="post"><?= csrf_field() ?><?= once_field() ?><input type="hidden" name="action" value="retry_failed"><button class="btn">Retry failed deliveries</button></form></div><?php endif; ?>
<?php page_footer(); ?>
