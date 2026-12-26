<?php
require __DIR__ . '/lib.php';
require_once __DIR__ . '/dealer_finance.php';
require_login();
check_csrf();

$isDealer = is_dealer_session();
if (!$isDealer) require_roles(['admin', 'super_admin']);
$dealerId = $isDealer ? (int)current_dealer_id() : q_int('dealer_id', 0, 0, 2000000000);
if ($isDealer && $dealerId < 1) {
    http_response_code(403);
    exit('Dealer account scope is unavailable.');
}

$invoiceSource = dealer_settlement_invoice_source_sql();

$dealers = !$isDealer && $dealerId === 0 ? all("SELECT id, name, code FROM dealers ORDER BY name") : [];
$selectedDealer = $dealerId > 0 ? one("SELECT d.id, d.name, d.code, l.currency_snapshot FROM dealers d LEFT JOIN dealer_invoice_ledgers l ON l.dealer_id = d.id WHERE d.id = ?", [$dealerId]) : null;
if ($dealerId > 0 && !$selectedDealer) {
    http_response_code(404);
    exit('Dealer not found.');
}

function settlement_paid_map(array $paidRows, array $invoices): array {
    $paid = [];
    foreach ($paidRows as $row) $paid[$row['invoice_type'] . ':' . (int)$row['invoice_id']] = (int)round((float)$row['paid'] * 100);

    // Legacy invoice records can be hidden once every item has been transferred to the
    // dealer's cumulative ledger. Keep their historical payments visible on that ledger.
    $visibleLegacy = [];
    $ledgerId = 0;
    foreach ($invoices as $invoice) {
        if ($invoice['invoice_type'] === 'legacy') $visibleLegacy[(int)$invoice['id']] = true;
        elseif ($invoice['invoice_type'] === 'ledger') $ledgerId = (int)$invoice['id'];
    }
    if ($ledgerId > 0) {
        foreach ($paidRows as $row) {
            if ($row['invoice_type'] !== 'legacy' || isset($visibleLegacy[(int)$row['invoice_id']])) continue;
            $untransferred = (int)val(
                "SELECT COUNT(*) FROM dealer_invoice_items li
                 JOIN dealer_invoices legacy ON legacy.id = li.invoice_id
                 WHERE li.invoice_id = ? AND (
                   SELECT COUNT(*) FROM dealer_invoice_items li2
                   WHERE li2.invoice_id = li.invoice_id AND li2.package_id <=> li.package_id
                     AND li2.package_name_snapshot = li.package_name_snapshot
                     AND li2.quantity = li.quantity
                     AND li2.wholesale_rate_snapshot = li.wholesale_rate_snapshot
                     AND li2.package_total_snapshot = li.package_total_snapshot
                 ) > (
                   SELECT COUNT(*) FROM dealer_invoice_ledger_items lli
                   WHERE lli.ledger_id = ? AND lli.purchase_date = legacy.invoice_date
                     AND lli.package_id <=> li.package_id
                     AND lli.package_name_snapshot = li.package_name_snapshot
                     AND lli.quantity = li.quantity
                     AND lli.wholesale_rate_snapshot = li.wholesale_rate_snapshot
                     AND lli.package_total_snapshot = li.package_total_snapshot
                 )",
                [(int)$row['invoice_id'], $ledgerId]
            );
            if ($untransferred > 0) continue;
            $paid['ledger:' . $ledgerId] = ($paid['ledger:' . $ledgerId] ?? 0) + (int)round((float)$row['paid'] * 100);
            unset($paid['legacy:' . (int)$row['invoice_id']]);
        }
    }
    return $paid;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'record_payment') {
    if ($isDealer) {
        http_response_code(403);
        exit('Administrator access is required to record dealer payments.');
    }
    once_check('dealer_settlement.php' . ($dealerId > 0 ? '?dealer_id=' . $dealerId : ''));
    $postedDealer = $_POST['dealer_id'] ?? null;
    $postDealerId = is_scalar($postedDealer) && ctype_digit((string)$postedDealer) ? (int)$postedDealer : 0;
    if ($isDealer) $postDealerId = $dealerId;
    $rawAmount = post('amount');
    $amountValid = preg_match('/^(?:0|[1-9]\d{0,11})(?:\.\d{1,2})?$/D', $rawAmount) === 1;
    $amount = $amountValid ? (int)round((float)$rawAmount * 100) : 0;
    $method = post('method');
    $reference = mb_substr(trim(post('reference')), 0, 100);
    $notes = mb_substr(trim(post('notes')), 0, 1000);
    $paidAtRaw = post('paid_at');
    $paidAt = $paidAtRaw === '' ? now() : parse_dt($paidAtRaw);
    if ($postDealerId < 1 || !$amountValid || $amount < 1 || !in_array($method, ['Cash', 'Bank Transfer', 'Cheque', 'Online', 'Other'], true) || !$paidAt) {
        flash('Choose a dealer and enter a valid positive amount, method, and payment date.', 'error');
        redirect('dealer_settlement.php' . ($dealerId > 0 ? '?dealer_id=' . $dealerId : ''));
    }

    $pdo = db();
    $paymentSaved = false;
    $pdo->beginTransaction();
    try {
        $lockedDealer = one('SELECT id, name, phone FROM dealers WHERE id = ? FOR UPDATE', [$postDealerId]);
        if (!$lockedDealer) throw new RuntimeException('The selected dealer was not found.');

        $invoices = all("SELECT id, invoice_number, dealer_id, invoice_date, grand_total, currency_snapshot, invoice_type
                         FROM {$invoiceSource} AS invoice_rows
                         WHERE dealer_id = ? ORDER BY invoice_date ASC, id ASC, invoice_type ASC", [$postDealerId]);
        $paidRows = all(
            "SELECT a.invoice_type, a.invoice_id, COALESCE(SUM(a.amount), 0) AS paid
             FROM dealer_payment_allocations a
             JOIN dealer_payments p ON p.id = a.dealer_payment_id
             WHERE p.dealer_id = ? GROUP BY a.invoice_type, a.invoice_id",
            [$postDealerId]
        );
        $paidByInvoice = settlement_paid_map($paidRows, $invoices);

        $remaining = $amount;
        q(
            'INSERT INTO dealer_payments (dealer_id, amount, paid_at, method, reference, notes, received_by) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$postDealerId, number_format($amount / 100, 2, '.', ''), $paidAt, $method, $reference !== '' ? $reference : null, $notes !== '' ? $notes : null, (int)($_SESSION['user_id'] ?? 0)]
        );
        $paymentId = (int)$pdo->lastInsertId();
        foreach ($invoices as $invoice) {
            if ($remaining <= 0) break;
            $key = $invoice['invoice_type'] . ':' . (int)$invoice['id'];
            $due = max(0, (int)round((float)$invoice['grand_total'] * 100) - ($paidByInvoice[$key] ?? 0));
            $allocation = min($remaining, $due);
            if ($allocation < 1) continue;
            q('INSERT INTO dealer_payment_allocations (dealer_payment_id, invoice_type, invoice_id, amount) VALUES (?, ?, ?, ?)',
              [$paymentId, $invoice['invoice_type'], (int)$invoice['id'], number_format($allocation / 100, 2, '.', '')]);
            $remaining -= $allocation;
        }
        $invoiceTotalCents = array_sum(array_map(
            static fn($invoice) => (int)round((float)$invoice['grand_total'] * 100),
            $invoices
        ));
        $receivedTotalCents = (int)round((float)val(
            'SELECT COALESCE(SUM(amount), 0) FROM dealer_payments WHERE dealer_id = ?',
            [$postDealerId]
        ) * 100);
        $outstandingCents = max(0, $invoiceTotalCents - $receivedTotalCents);
        $advanceCents = max(0, $receivedTotalCents - $invoiceTotalCents);
        $pdo->commit();
        $paymentSaved = true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Dealer payment recording failed: ' . $e->getMessage());
        flash('The dealer payment could not be saved. Please refresh and retry.', 'error');
    }

    if ($paymentSaved) {
        try {
            $sendSettings = settings();
            $currency = cur();
            $paymentMessage = "Assalam-o-Alaikum {$lockedDealer['name']},\n"
                . "Aap ki payment receive ho chuki hai (Receipt #{$paymentId}).\n"
                . 'Receive hui raqam: ' . $currency . ' ' . money($amount / 100) . "\n";
            if ($outstandingCents > 0) {
                $paymentMessage .= 'Aap ka baqaya balance: ' . $currency . ' ' . money($outstandingCents / 100) . "\n"
                    . 'Yeh baqaya aglay mahine ke bill ke total payable mein shamil hoga.';
            } else {
                $paymentMessage .= 'Aap ka mojooda balance clear hai.';
                if ($advanceCents > 0) {
                    $paymentMessage .= "\nAdvance credit: " . $currency . ' ' . money($advanceCents / 100)
                        . ' aglay bill mein adjust hoga.';
                }
            }
            $paymentMessage .= "\n— " . $sendSettings['company_name'];

            $messageSent = false;
            $messageInfo = '';
            try {
                [$messageSent, $messageInfo] = wa_send(
                    $sendSettings,
                    (string)$lockedDealer['phone'],
                    $paymentMessage,
                    'dealer_payment',
                    [],
                    'system'
                );
            } catch (Throwable $e) {
                $messageInfo = 'WhatsApp send failed (' . get_class($e) . ').';
                error_log('Dealer payment WhatsApp send failed for payment #' . $paymentId . ': ' . $e->getMessage());
            }

            $messageLogged = false;
            try {
                q(
                    'INSERT INTO messages (customer_name, phone, kind, body, status, response) VALUES (?, ?, ?, ?, ?, ?)',
                    [
                        '(dealer payment) ' . $lockedDealer['name'],
                        (string)$lockedDealer['phone'],
                        'dealer_payment',
                        $paymentMessage,
                        $messageSent ? 'sent' : 'failed',
                        $messageInfo,
                    ]
                );
                $messageLogged = true;
            } catch (Throwable $e) {
                error_log('Dealer payment WhatsApp log failed for payment #' . $paymentId . ': ' . $e->getMessage());
            }

            if ($messageSent && $messageLogged) {
                flash('Dealer payment saved and WhatsApp confirmation sent.', 'success');
            } elseif ($messageSent) {
                flash('Payment saved and WhatsApp confirmation sent, but its delivery record could not be saved. Do not record the payment again.', 'error');
            } else {
                flash('Payment saved, but the WhatsApp confirmation was not sent. Check the dealer phone and WhatsApp connection; do not record the payment again.', 'error');
            }
        } catch (Throwable $e) {
            error_log('Dealer payment WhatsApp confirmation setup failed for payment #' . $paymentId . ': ' . $e->getMessage());
            flash('Payment saved, but the WhatsApp confirmation could not be completed. Do not record the payment again; check the WhatsApp connection.', 'error');
        }
    }
    redirect('dealer_settlement.php?dealer_id=' . $postDealerId);
}

$invoices = $dealerId > 0 ? all(
    "SELECT id, invoice_number, dealer_id, invoice_date, dealer_name_snapshot, dealer_code_snapshot,
            grand_total, currency_snapshot, invoice_type
     FROM {$invoiceSource} AS invoice_rows WHERE dealer_id = ? ORDER BY invoice_date, id, invoice_type",
    [$dealerId]
) : [];
$paymentRows = $dealerId > 0 ? all(
    'SELECT id, amount, paid_at, method, reference, notes FROM dealer_payments WHERE dealer_id = ? ORDER BY paid_at DESC, id DESC',
    [$dealerId]
) : [];
$allocatedRows = $dealerId > 0 ? all(
    'SELECT a.invoice_type, a.invoice_id, SUM(a.amount) AS paid
     FROM dealer_payment_allocations a JOIN dealer_payments p ON p.id = a.dealer_payment_id
     WHERE p.dealer_id = ? GROUP BY a.invoice_type, a.invoice_id', [$dealerId]
) : [];
$paidCents = settlement_paid_map($allocatedRows, $invoices);
$paidByInvoice = array_map(static fn($cents) => $cents / 100, $paidCents);
$totalInvoiced = 0.0;
$totalReceived = array_sum(array_map(static fn($row) => (float)$row['amount'], $paymentRows));
foreach ($invoices as &$invoice) {
    $key = $invoice['invoice_type'] . ':' . (int)$invoice['id'];
    $paid = $paidByInvoice[$key] ?? 0.0;
    $invoice['paid_amount'] = $paid;
    $invoice['due_amount'] = max(0, (float)$invoice['grand_total'] - $paid);
    $invoice['payment_status'] = $invoice['due_amount'] <= 0.005 ? 'Paid' : ($paid > 0.005 ? 'Partially Paid' : 'Unpaid');
    $totalInvoiced += (float)$invoice['grand_total'];
}
unset($invoice);
$outstanding = max(0, $totalInvoiced - $totalReceived);
$advance = max(0, $totalReceived - $totalInvoiced);
$statementRows = [];
foreach ($invoices as $invoice) $statementRows[] = ['date' => $invoice['invoice_date'], 'sort_id' => (int)$invoice['id'], 'type' => 'invoice', 'invoice_type' => $invoice['invoice_type'], 'invoice' => $invoice, 'amount' => (float)$invoice['grand_total']];
foreach ($paymentRows as $payment) $statementRows[] = ['date' => substr((string)$payment['paid_at'], 0, 10), 'sort_id' => (int)$payment['id'], 'type' => 'payment', 'payment' => $payment, 'amount' => (float)$payment['amount']];
usort($statementRows, static fn($a, $b) => [$a['date'], $a['type'] === 'invoice' ? 0 : 1, $a['sort_id']] <=> [$b['date'], $b['type'] === 'invoice' ? 0 : 1, $b['sort_id']]);
$runningBalance = 0.0;
page_header('Dealer Settlements', 'dealer_settlement');
?>
<style>
.settlement-picker { position:relative;z-index:1;box-sizing:border-box;display:grid;grid-template-columns:minmax(0,1fr) auto;align-items:end;gap:12px;width:100%;max-width:900px;padding:18px;margin:0 0 18px;justify-content:start;overflow:visible; }
.settlement-picker:focus-within { z-index:100; }
.settlement-picker .field { flex:1 1 280px;min-width:0;margin:0; }
.settlement-picker select { box-sizing:border-box;width:100%;min-width:0; }
.dealer-search { position:relative;width:100%; }
.dealer-search-input { box-sizing:border-box;width:100%;min-height:48px;padding:11px 42px 11px 14px;border:1px solid #cfd9e6;border-radius:12px;background:#fff;color:#172b45;font:inherit;transition:border-color .16s,box-shadow .16s; }
.dealer-search-input::placeholder { color:#8492a6; }
.dealer-search-input:focus { outline:0;border-color:#5b5ce2;box-shadow:0 0 0 4px rgba(79,70,229,.12); }
.dealer-search::after { position:absolute;top:50%;right:16px;width:8px;height:8px;border-right:2px solid #607087;border-bottom:2px solid #607087;content:"";pointer-events:none;transform:translateY(-70%) rotate(45deg); }
.dealer-search-list { position:absolute;z-index:30;top:calc(100% + 7px);right:0;left:0;display:none;max-height:270px;overflow-y:auto;padding:6px;border:1px solid #dce4ee;border-radius:12px;background:#fff;box-shadow:0 16px 38px rgba(24,42,67,.16); }
.dealer-search.open { z-index:110; }
.dealer-search.open .dealer-search-list { display:block; }
.dealer-search-option { display:block;width:100%;padding:11px 12px;border:0;border-radius:8px;background:#fff;color:#26374d;text-align:left;font:inherit;font-size:14px;cursor:pointer; }
.dealer-search-option:hover,.dealer-search-option.active { background:#f0f4ff;color:#3730a3; }
.dealer-search-empty { padding:12px;color:#718096;font-size:13px; }
.dealer-select-native { position:absolute!important;width:1px!important;height:1px!important;margin:-1px!important;padding:0!important;overflow:hidden!important;clip:rect(0,0,0,0)!important;white-space:nowrap!important;border:0!important; }
.settlement-picker .btn { flex:0 0 auto;min-height:44px;white-space:nowrap; }
.settlement-summary { display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;margin-bottom:18px; }
.settlement-summary .card { min-width:0;padding:18px;overflow-wrap:anywhere; }
.settlement-summary .big { margin-top:5px;font-size:clamp(17px,2vw,25px);font-weight:750;line-height:1.25;font-variant-numeric:tabular-nums;overflow-wrap:anywhere; }
.settlement-payment-form { max-width:none;margin:0 0 18px;padding:20px; }
.settlement-payment-form h2 { margin:0 0 5px;font-size:17px; }
.settlement-payment-form .settlement-fields { display:grid;grid-template-columns:1fr 1.25fr .9fr 1.7fr auto;align-items:end;gap:12px;margin-top:16px; }
.settlement-payment-form .field { min-width:0;margin:0; }
.settlement-payment-form input,.settlement-payment-form select { box-sizing:border-box;min-width:0;width:100%;height:42px;padding:9px 12px;border:1px solid var(--line,#d7dee8);border-radius:9px;background:#fff;color:var(--ink,#1f2937);font:inherit; }
.settlement-payment-form input:focus,.settlement-payment-form select:focus { outline:0;border-color:var(--brand,#4f46e5);box-shadow:0 0 0 3px rgba(79,70,229,.12); }
.settlement-payment-form .btn { min-height:42px;padding:9px 15px;white-space:nowrap; }
.settlement-summary ~ section.card { min-width:0;max-width:100%; }
.settlement-summary ~ section.card .table-wrap { width:100%;max-width:100%;overflow-x:auto;overscroll-behavior-inline:contain;-webkit-overflow-scrolling:touch; }
.settlement-summary ~ section.card table { min-width:680px; }
.settlement-summary ~ section.card:nth-of-type(2) table { min-width:820px; }
.settlement-summary ~ section.card:nth-of-type(3) table { min-width:640px; }
.settlement-summary ~ section.card .card-head h2 { min-width:0;overflow-wrap:anywhere; }
@media (max-width:1100px) {
  .settlement-payment-form .settlement-fields { grid-template-columns:repeat(3,minmax(0,1fr)); }
  .settlement-payment-form .btn { justify-self:start; }
}
@media (max-width:760px) {
  .settlement-picker { grid-template-columns:minmax(0,1fr);align-items:stretch;gap:14px;padding:16px; }
  .settlement-picker .field { flex:1 1 auto;width:100%; }
  .settlement-picker .btn { align-self:stretch;justify-content:center;width:100%; }
  .settlement-payment-form { padding:16px; }
  .settlement-payment-form .settlement-fields { grid-template-columns:repeat(2,minmax(0,1fr));gap:12px; }
  .settlement-payment-form .notes-field { grid-column:1/-1; }
  .settlement-payment-form .btn { width:100%;justify-content:center; }
}
@media (max-width:560px) {
  .settlement-summary { grid-template-columns:repeat(2,minmax(0,1fr));gap:8px; }
  .settlement-summary .card { padding:12px; }
  .settlement-summary .small { font-size:11px;line-height:1.35; }
  .settlement-summary .big { font-size:clamp(15px,4.5vw,19px); }
  .settlement-payment-form h2 { font-size:16px;line-height:1.35; }
}
@media (max-width:380px) {
  .settlement-summary { grid-template-columns:minmax(0,1fr); }
  .settlement-payment-form .settlement-fields { grid-template-columns:1fr; }
  .settlement-payment-form .notes-field { grid-column:auto; }
}
</style>
<div class="page-head"><div><h1><?= $isDealer ? 'My Account Statement' : 'Dealer Settlements' ?></h1><p class="sub">Dealer invoices and dealer remittances. Customer payments are tracked separately.</p></div></div>
<?php if (!$isDealer): ?>
<?php if ($dealerId === 0): ?><form class="card settlement-picker" method="get" action="dealer_settlement.php"><div class="field"><label for="dealer_id_search">Choose dealer</label><select id="dealer_id" name="dealer_id" required><option value="">Select a dealer account</option><?php foreach ($dealers as $d): ?><option value="<?= (int)$d['id'] ?>"><?= e($d['name']) ?></option><?php endforeach; ?></select></div><button class="btn primary"><?= icon('dealers') ?> Open account</button></form><?php endif; ?>
<?php endif; ?>
<?php if ($dealerId > 0): ?>
<div class="settlement-summary"><div class="card"><div class="small muted">Total invoiced</div><div class="big"><?= cur() ?> <?= money($totalInvoiced) ?></div></div><div class="card"><div class="small muted">Total received</div><div class="big"><?= cur() ?> <?= money($totalReceived) ?></div></div><div class="card"><div class="small muted">Outstanding payable</div><div class="big"><?= cur() ?> <?= money($outstanding) ?></div></div><div class="card"><div class="small muted">Advance / credit</div><div class="big"><?= cur() ?> <?= money($advance) ?></div></div></div>
<?php if (!$isDealer): ?><form method="post" class="card settlement-payment-form"><?= csrf_field() ?><?= once_field() ?><input type="hidden" name="action" value="record_payment"><input type="hidden" name="dealer_id" value="<?= $dealerId ?>"><h2>Record dealer payment · <?= e($selectedDealer['name']) ?></h2><p class="small muted" style="margin:0">Applied to the oldest unpaid invoices first; any extra becomes advance credit.</p><div class="settlement-fields"><div class="field"><label>Amount (<?= cur() ?>)</label><input type="number" name="amount" min="0.01" max="999999999999.99" step="0.01" required></div><div class="field"><label>Payment date</label><input type="datetime-local" name="paid_at" value="<?= dt_input(now()) ?>" required></div><div class="field"><label>Method</label><select name="method" required><?php foreach (['Cash','Bank Transfer','Cheque','Online','Other'] as $method): ?><option><?= e($method) ?></option><?php endforeach; ?></select></div><div class="field notes-field"><label>Notes</label><input name="notes" maxlength="1000" placeholder="Add a note (optional)"></div><button class="btn primary"><?= icon('check') ?> Save payment</button></div></form><?php endif; ?>
<section class="card" style="margin-bottom:18px"><div class="card-head"><h2>Invoices and payment status</h2><span class="count"><?= count($invoices) ?></span></div><div class="table-wrap"><table><thead><tr><th>Date</th><th>Invoice</th><th>Type</th><th class="num">Amount</th><th class="num">Paid</th><th class="num">Balance</th><th>Status</th></tr></thead><tbody><?php foreach ($invoices as $invoice): ?><tr><td><?= e($invoice['invoice_date']) ?></td><td><?= e($invoice['invoice_number']) ?></td><td><?= strncmp((string)$invoice['invoice_number'], 'DMS-', 4) === 0 ? 'Manual allocation supplement' : ($invoice['invoice_type'] === 'ledger' ? 'Cumulative' : ($invoice['invoice_type'] === 'manual_period' ? 'Manual monthly' : ($invoice['invoice_type'] === 'portal' ? 'Portal monthly' : 'Historical'))) ?></td><td class="num"><?= cur() ?> <?= money((float)$invoice['grand_total']) ?></td><td class="num"><?= cur() ?> <?= money((float)$invoice['paid_amount']) ?></td><td class="num"><?= cur() ?> <?= money((float)$invoice['due_amount']) ?></td><td><?= e($invoice['payment_status']) ?></td></tr><?php endforeach; ?><?php if (!$invoices): ?><tr><td colspan="7" class="muted">No dealer invoices recorded.</td></tr><?php endif; ?></tbody></table></div></section>
<section class="card"><div class="card-head"><h2>Account statement</h2></div><div class="table-wrap"><table><thead><tr><th>Date</th><th>Entry</th><th>Reference / notes</th><th class="num">Debit</th><th class="num">Credit</th><th class="num">Running balance</th></tr></thead><tbody><?php foreach ($statementRows as $entry): ?><?php $runningBalance += $entry['type'] === 'invoice' ? $entry['amount'] : -$entry['amount']; ?><tr><td><?= e($entry['date']) ?></td><?php if ($entry['type'] === 'invoice'): ?><td>Invoice <?= e($entry['invoice']['invoice_number']) ?></td><td><?= strncmp((string)$entry['invoice']['invoice_number'], 'DMS-', 4) === 0 ? 'Supplemental allocation charges only; opening balance not repeated' : ($entry['invoice']['invoice_type'] === 'ledger' ? 'Cumulative invoice' : ($entry['invoice']['invoice_type'] === 'manual_period' ? 'Manual monthly charges; previous outstanding carried in invoice summary' : ($entry['invoice']['invoice_type'] === 'portal' ? 'Portal monthly invoice' : 'Historical invoice'))) ?></td><td class="num"><?= cur() ?> <?= money($entry['amount']) ?></td><td class="num">—</td><?php else: ?><td>Payment #<?= (int)$entry['payment']['id'] ?> · <?= e($entry['payment']['method']) ?></td><td><?= e(trim(($entry['payment']['reference'] ?? '') . ' ' . ($entry['payment']['notes'] ?? '')) ?: '—') ?></td><td class="num">—</td><td class="num"><?= cur() ?> <?= money($entry['amount']) ?></td><?php endif; ?><td class="num"><?= cur() ?> <?= money($runningBalance) ?><?= $runningBalance < -0.005 ? ' credit' : '' ?></td></tr><?php endforeach; ?><?php if (!$statementRows): ?><tr><td colspan="6" class="muted">No invoice or payment activity yet.</td></tr><?php endif; ?></tbody></table></div></section>
<section class="card" style="margin-top:18px"><div class="card-head"><h2>Payment history</h2><span class="count"><?= count($paymentRows) ?></span></div><div class="table-wrap"><table><thead><tr><th>Date</th><th>Method</th><th>Reference</th><th>Notes</th><th class="num">Amount</th></tr></thead><tbody><?php foreach ($paymentRows as $payment): ?><tr><td><?= e($payment['paid_at']) ?></td><td><?= e($payment['method']) ?></td><td><?= e($payment['reference'] ?: '—') ?></td><td><?= e($payment['notes'] ?: '—') ?></td><td class="num"><?= cur() ?> <?= money((float)$payment['amount']) ?></td></tr><?php endforeach; ?><?php if (!$paymentRows): ?><tr><td colspan="5" class="muted">No dealer payments recorded.</td></tr><?php endif; ?></tbody></table></div></section>
<?php endif; ?>
<script>
(function () {
  const select = document.getElementById('dealer_id');
  if (!select) return;
  const wrapper = document.createElement('div');
  wrapper.className = 'dealer-search';
  const input = document.createElement('input');
  input.id = 'dealer_id_search';
  input.className = 'dealer-search-input';
  input.type = 'search';
  input.placeholder = 'Search dealer by name';
  input.autocomplete = 'off';
  input.setAttribute('role', 'combobox');
  input.setAttribute('aria-autocomplete', 'list');
  input.setAttribute('aria-expanded', 'false');
  input.setAttribute('aria-label', 'Search dealer by name');
  const list = document.createElement('div');
  list.className = 'dealer-search-list';
  list.id = 'dealer-search-options';
  list.setAttribute('role', 'listbox');
  input.setAttribute('aria-controls', list.id);
  select.parentNode.insertBefore(wrapper, select);
  wrapper.append(input, list);
  wrapper.appendChild(select);
  select.classList.add('dealer-select-native');
  select.removeAttribute('required');
  input.required = true;
  let activeIndex = -1;
  let matches = [];
  let hasQuery = false;
  const selectedLabel = () => select.options[select.selectedIndex]?.textContent.trim() || '';
  const close = (restore = true) => {
    wrapper.classList.remove('open');
    input.setAttribute('aria-expanded', 'false');
    activeIndex = -1;
    if (restore) input.value = selectedLabel();
  };
  const render = query => {
    list.replaceChildren();
    const needle = query.trim().toLocaleLowerCase();
    matches = Array.from(select.options).filter(option => option.value && option.textContent.trim().toLocaleLowerCase().includes(needle));
    if (!matches.length) {
      const empty = document.createElement('div');
      empty.className = 'dealer-search-empty';
      empty.textContent = 'No dealers found';
      list.appendChild(empty);
      return;
    }
    matches.forEach((option, index) => {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'dealer-search-option';
      button.setAttribute('role', 'option');
      button.setAttribute('aria-selected', option.value === select.value ? 'true' : 'false');
      button.textContent = option.textContent.trim();
      button.addEventListener('mousedown', event => event.preventDefault());
      button.addEventListener('click', () => {
        select.value = option.value;
        input.value = option.textContent.trim();
        input.setCustomValidity('');
        select.dispatchEvent(new Event('change', { bubbles: true }));
        close(false);
      });
      list.appendChild(button);
    });
  };
  const open = query => {
    render(query);
    wrapper.classList.add('open');
    input.setAttribute('aria-expanded', 'true');
  };
  input.value = selectedLabel();
  input.addEventListener('focus', () => { hasQuery = false; input.select(); open(''); });
  input.addEventListener('input', () => { hasQuery = true; select.value = ''; input.setCustomValidity('Choose a dealer from the list.'); open(input.value); });
  input.addEventListener('keydown', event => {
    if (event.key === 'Escape') { event.preventDefault(); close(); return; }
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      event.preventDefault();
      if (!wrapper.classList.contains('open')) open(input.value);
      activeIndex = Math.max(0, Math.min(matches.length - 1, activeIndex + (event.key === 'ArrowDown' ? 1 : -1)));
      list.querySelectorAll('.dealer-search-option').forEach((option, index) => option.classList.toggle('active', index === activeIndex));
      list.querySelector('.dealer-search-option.active')?.scrollIntoView({ block: 'nearest' });
    } else if (event.key === 'Enter' && wrapper.classList.contains('open') && activeIndex >= 0 && matches[activeIndex]) {
      event.preventDefault();
      const option = matches[activeIndex];
      select.value = option.value;
      input.value = option.textContent.trim();
      input.setCustomValidity('');
      select.dispatchEvent(new Event('change', { bubbles: true }));
      close(false);
    } else if (event.key === 'Enter' && wrapper.classList.contains('open') && hasQuery && matches.length) {
      event.preventDefault();
      select.value = matches[0].value;
      input.value = matches[0].textContent.trim();
      input.setCustomValidity('');
      select.dispatchEvent(new Event('change', { bubbles: true }));
      close(false);
    }
  });
  input.addEventListener('blur', () => window.setTimeout(() => {
    if (!wrapper.contains(document.activeElement)) close();
  }, 100));
})();
</script>
<?php page_footer(); ?>
