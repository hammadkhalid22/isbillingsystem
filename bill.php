<?php
require __DIR__ . '/lib.php';
require_login();
check_csrf();
$id = (int)get('id', '0');
$b = one("SELECT b.*, c.name AS customer_name, c.phone, c.cnic, c.address, c.user_id, ar.name AS area_name FROM bills b JOIN customers c ON c.id = b.customer_id LEFT JOIN areas ar ON ar.id = c.area_id WHERE b.id = ?", [$id]);
if (!$b) { http_response_code(404); exit('Bill not found.'); }
$s = settings();
$cid = (int)$b['customer_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    once_check("bill.php?id=$id");
    switch (post('action')) {
        case 'send':
            $r = send_bill_message($id);
            flash($r === null ? 'WhatsApp is not connected for this customer account. Check the linked WhatsApp in Settings.' : ($r[0] ? 'WhatsApp accepted the bill message request. Recipient delivery is not confirmed.' : 'Not sent: ' . $r[1]), $r && $r[0] ? 'success' : 'error');
            break;
        case 'edit':
            $amt = (float)post('amount', '0');
            $month = preg_match('/^\d{4}-\d{2}$/', post('bill_month')) ? post('bill_month') : $b['bill_month'];
            if ($amt >= 0) { q("UPDATE bills SET amount = ?, bill_month = ? WHERE id = ?", [$amt, $month, $id]); recompute_customer($cid); flash('Bill updated.'); }
            break;
        case 'delete':
            q("DELETE FROM bills WHERE id = ?", [$id]);
            recompute_customer($cid);
            flash('Bill deleted. Its payments have moved to other bills / advance.');
            redirect("customer.php?id=$cid");
    }
    redirect("bill.php?id=$id");
}
$pays = all("SELECT a.amount, p.id, p.paid_at, p.method FROM payment_allocations a JOIN payments p ON p.id = a.payment_id WHERE a.bill_id = ? ORDER BY p.paid_at", [$id]);
$due = customer_due($cid);
$left = (float)$b['amount'] - (float)$b['paid_amount'];
$other = $due - $left;   // other bills' balance (minus = advance)
$c = get_customer($cid);
[$waText] = build_message($c, $s, 'bill', ['bill' => $b]);
page_header('Bill ' . bill_no($id), 'bills', "customer.php?id=$cid");
?>

<style>
/* =====================================================================
   Modern Executive Invoice Design
   Font: Manrope (Universal Portal Font)
   ===================================================================== */
@import url('https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap');

.bill-page, .bill-page * {
  box-sizing: border-box;
}

.bill-page {
  font-family: 'Manrope', system-ui, -apple-system, sans-serif;
  max-width: 1340px;
  margin: 0 auto;
  color: #1e293b;
}

.bill-container {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 340px;
  gap: 24px;
  align-items: start;
  margin-bottom: 30px;
}

/* ---------- Invoice Sheet (Left / Main) ---------- */
.invoice-sheet {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 18px;
  box-shadow: 0 10px 30px -10px rgba(15, 23, 42, 0.08), 0 1px 3px rgba(15, 23, 42, 0.04);
  padding: 38px 42px;
  color: #1e293b;
  position: relative;
  overflow: hidden;
}

/* Sleek Corporate Top Accent Bar */
.inv-top-bar {
  height: 5px;
  background: linear-gradient(90deg, #2563eb 0%, #06b6d4 50%, #4f46e5 100%);
  margin: -38px -42px 28px -42px;
}

/* Header Masthead */
.inv-header {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 20px;
  padding-bottom: 24px;
  border-bottom: 1px solid #edf2f7;
  margin-bottom: 26px;
}

.inv-brand {
  display: flex;
  align-items: flex-start;
  gap: 16px;
}

.inv-brand-stack { min-width: 0; }
.inv-full-logo { display:block;width:min(330px,100%);height:auto;margin-bottom:8px; }

.inv-tagline-wrap {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 8px;
}

.inv-service-badge {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 2px 8px;
  border-radius: 6px;
  background: #eff6ff;
  border: 1px solid #dbeafe;
  color: #2563eb;
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.05em;
  text-transform: uppercase;
}

.inv-contact-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  font-size: 12.5px;
  color: #64748b;
  line-height: 1.4;
}

.inv-chip {
  display: inline-flex;
  align-items: center;
  gap: 5px;
}

.inv-chip .ic {
  width: 14px;
  height: 14px;
  color: #94a3b8;
}

/* Invoice Number Cardlet (Right Header) */
.inv-meta-cardlet {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 14px;
  padding: 14px 20px;
  text-align: right;
  min-width: 200px;
  box-shadow: 0 1px 2px rgba(15, 23, 42, 0.03);
}

.inv-title-tag {
  font-family: 'Manrope', system-ui, -apple-system, sans-serif;
  font-size: 11px;
  font-weight: 800;
  letter-spacing: 0.12em;
  text-transform: uppercase;
  color: #2563eb;
  margin-bottom: 2px;
}

.inv-no {
  font-family: 'Manrope', system-ui, -apple-system, sans-serif;
  font-size: 25px;
  font-weight: 850;
  color: #0f172a;
  letter-spacing: -0.025em;
  line-height: 1.1;
  margin-bottom: 4px;
}

.inv-month {
  font-size: 12.5px;
  font-weight: 600;
  color: #64748b;
  margin-bottom: 8px;
}

.inv-badge-wrap {
  display: flex;
  justify-content: flex-end;
}

/* Info Grid (Billed To vs Service Details) */
.inv-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 28px;
  margin-bottom: 26px;
  background: #f8fafc;
  border: 1px solid #edf2f7;
  border-radius: 14px;
  padding: 22px 24px;
}

.inv-col-title {
  font-family: 'Manrope', system-ui, -apple-system, sans-serif;
  font-size: 11.5px;
  font-weight: 750;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  color: #64748b;
  margin-bottom: 12px;
  border-bottom: 1px dashed #e2e8f0;
  padding-bottom: 6px;
  display: flex;
  align-items: center;
  gap: 6px;
}

.inv-cust-name {
  font-size: 18px;
  font-weight: 800;
  color: #0f172a;
  letter-spacing: -0.015em;
  margin-bottom: 8px;
}

.inv-row {
  display: flex;
  gap: 8px;
  font-size: 13.5px;
  margin-bottom: 6px;
  line-height: 1.45;
}

.inv-lbl {
  color: #64748b;
  width: 90px;
  flex-shrink: 0;
  font-weight: 500;
}

.inv-val {
  color: #1e293b;
  font-weight: 600;
  word-break: break-word;
}

.code-tag {
  background: #eff6ff;
  border: 1px solid #dbeafe;
  color: #1d4ed8;
  padding: 2px 8px;
  border-radius: 6px;
  font-family: monospace;
  font-size: 12.5px;
  font-weight: 700;
}

.service-card {
  margin-top: 10px;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  padding: 10px 14px;
  font-size: 12.5px;
}

.service-card-head {
  display: flex;
  align-items: center;
  gap: 6px;
  font-weight: 700;
  color: #2563eb;
  margin-bottom: 4px;
}

.service-card-head .ic {
  width: 15px;
  height: 15px;
}

.service-card-dates {
  color: #334155;
  font-weight: 600;
  line-height: 1.4;
}

/* Itemized Table */
.inv-table-card {
  border: 1px solid #e2e8f0;
  border-radius: 14px;
  overflow: hidden;
  margin-bottom: 24px;
}

.inv-table {
  width: 100%;
  border-collapse: collapse;
}

.inv-table th {
  background: #f8fafc;
  color: #475569;
  font-size: 11px;
  font-weight: 750;
  text-transform: uppercase;
  letter-spacing: 0.07em;
  padding: 13px 18px;
  border-bottom: 1px solid #e2e8f0;
}

.inv-table td {
  padding: 15px 18px;
  font-size: 14px;
  border-bottom: 1px solid #f1f5f9;
  vertical-align: middle;
}

.inv-table tr:last-child td {
  border-bottom: 0;
}

.pkg-title {
  font-weight: 750;
  color: #0f172a;
  font-size: 15px;
}

.pkg-desc {
  font-size: 12.5px;
  color: #64748b;
  margin-top: 2px;
}

/* Financial Breakdown */
.inv-calc-grid {
  display: grid;
  grid-template-columns: minmax(0, 1.1fr) minmax(0, 1fr);
  gap: 24px;
  align-items: start;
  margin-bottom: 24px;
}

.inv-notes-box {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 14px;
  padding: 18px 20px;
  font-size: 13px;
  color: #475569;
  line-height: 1.5;
}

.inv-notes-box h4 {
  font-family: 'Manrope', system-ui, -apple-system, sans-serif;
  font-size: 12.5px;
  font-weight: 750;
  text-transform: uppercase;
  letter-spacing: 0.05em;
  color: #0f172a;
  margin: 0 0 6px;
}

.inv-notes-box p {
  margin: 0 0 6px;
}

.inv-notes-box p:last-child {
  margin-bottom: 0;
}

.inv-totals-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 14px;
  overflow: hidden;
}

.inv-totals-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 10px 18px;
  font-size: 13.5px;
  border-bottom: 1px dashed #f1f5f9;
}

.inv-totals-row:last-of-type {
  border-bottom: 0;
}

.inv-totals-row span {
  color: #64748b;
}

.inv-totals-row b {
  font-weight: 700;
  color: #1e293b;
}

.text-green { color: #15803d !important; }
.text-red { color: #b91c1c !important; }

/* Grand Total Highlight Box */
.inv-grand-total {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 16px 20px;
  background: #f8fafc;
  border-top: 2px solid #e2e8f0;
}

.inv-grand-total.due {
  background: #fef2f2;
  border-top-color: #fecaca;
}

.inv-grand-total.clear {
  background: #ecfdf3;
  border-top-color: #bbf7d0;
}

.gt-lbl {
  font-family: 'Manrope', system-ui, -apple-system, sans-serif;
  font-size: 11.5px;
  font-weight: 800;
  text-transform: uppercase;
  letter-spacing: 0.07em;
  color: #0f172a;
}

.gt-sub {
  font-size: 12px;
  color: #64748b;
  margin-top: 2px;
}

.gt-val {
  font-family: 'Manrope', system-ui, -apple-system, sans-serif;
  font-size: 27px;
  font-weight: 850;
  letter-spacing: -0.025em;
  color: #0f172a;
}

.inv-grand-total.due .gt-val { color: #b91c1c; }
.inv-grand-total.clear .gt-val { color: #15803d; }

/* Payment Receipts Table */
.inv-receipts-card {
  margin-top: 24px;
  border-top: 1px solid #e2e8f0;
  padding-top: 20px;
}

.inv-receipts-card h3 {
  font-family: 'Manrope', system-ui, -apple-system, sans-serif;
  font-size: 15px;
  font-weight: 750;
  color: #0f172a;
  margin: 0 0 12px;
  display: flex;
  align-items: center;
  gap: 8px;
}

.rcpt-table {
  width: 100%;
  border-collapse: collapse;
}

.rcpt-table th {
  background: #f8fafc;
  color: #64748b;
  font-size: 11px;
  font-weight: 700;
  text-transform: uppercase;
  padding: 10px 14px;
  border-bottom: 1px solid #e2e8f0;
}

.rcpt-table td {
  padding: 11px 14px;
  font-size: 13.5px;
  border-bottom: 1px solid #f1f5f9;
}

.rcpt-pill {
  display: inline-block;
  padding: 2px 8px;
  border-radius: 999px;
  background: #e2e8f0;
  color: #334155;
  font-size: 12px;
  font-weight: 600;
}

.inv-footer {
  text-align: center;
  color: #94a3b8;
  font-size: 12px;
  margin-top: 28px;
  padding-top: 18px;
  border-top: 1px solid #f1f5f9;
}

/* ---------- Action & Side Panel (Right Column) ---------- */
.bill-side-panel {
  display: flex;
  flex-direction: column;
  gap: 18px;
}

.side-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 14px;
  box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
  overflow: hidden;
}

.side-card-head {
  padding: 14px 18px;
  background: #f8fafc;
  border-bottom: 1px solid #edf2f7;
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.side-card-head h3 {
  font-family: 'Manrope', system-ui, -apple-system, sans-serif;
  font-size: 13.5px;
  font-weight: 750;
  letter-spacing: 0.03em;
  color: #0f172a;
  margin: 0;
}

.side-card-body {
  padding: 16px 18px;
}

/* Action Buttons in Side Panel */
.action-stack {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.action-btn {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 10px;
  width: 100%;
  padding: 11px 16px;
  border-radius: 10px;
  font-size: 13.5px;
  font-weight: 650;
  cursor: pointer;
  border: 1px solid transparent;
  transition: all 0.15s ease;
  text-decoration: none !important;
}

.action-btn .ic {
  width: 18px;
  height: 18px;
  flex-shrink: 0;
}

.action-btn.primary {
  background: #2563eb;
  color: #ffffff;
  box-shadow: 0 4px 12px -2px rgba(37, 99, 235, 0.4);
}
.action-btn.primary:hover {
  background: #1d4ed8;
  transform: translateY(-1px);
}

.action-btn.pay {
  background: #15803d;
  color: #ffffff;
  box-shadow: 0 4px 12px -2px rgba(21, 128, 61, 0.4);
}
.action-btn.pay:hover {
  background: #166534;
  transform: translateY(-1px);
}

.action-btn.wa {
  background: #16a34a;
  color: #ffffff;
  box-shadow: 0 4px 12px -2px rgba(22, 163, 74, 0.35);
}
.action-btn.wa:hover {
  background: #15803d;
  transform: translateY(-1px);
}

.action-btn.wa-outline {
  background: #ffffff;
  border-color: #86efac;
  color: #15803d;
}
.action-btn.wa-outline:hover {
  background: #f0fdf4;
  border-color: #4ade80;
}

.action-btn.secondary {
  background: #ffffff;
  border-color: #cbd5e1;
  color: #334155;
}
.action-btn.secondary:hover {
  background: #f8fafc;
  border-color: #94a3b8;
  color: #0f172a;
}

/* Customer Mini Snapshot */
.cust-snapshot {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-bottom: 14px;
}

.cust-snapshot .avatar {
  width: 44px;
  height: 44px;
  border-radius: 12px;
  font-family: 'Manrope', system-ui, -apple-system, sans-serif;
  font-size: 16px;
  font-weight: 750;
  display: grid;
  place-items: center;
  background: #eff6ff;
  color: #2563eb;
  flex-shrink: 0;
}

.cs-name {
  font-size: 15px;
  font-weight: 750;
  color: #0f172a;
  line-height: 1.25;
}

.cs-meta {
  font-size: 12.5px;
  color: #64748b;
  margin-top: 2px;
}

.snap-balance-box {
  border-radius: 10px;
  padding: 12px 14px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  margin-bottom: 12px;
}

.snap-balance-box.due {
  background: #fef2f2;
  border-color: #fecaca;
}

.snap-balance-box.clear {
  background: #ecfdf3;
  border-color: #bbf7d0;
}

.snap-balance-box.adv {
  background: #eff6ff;
  border-color: #bfdbfe;
}

.sbb-lbl {
  font-family: 'Manrope', system-ui, -apple-system, sans-serif;
  font-size: 11px;
  font-weight: 750;
  text-transform: uppercase;
  color: #64748b;
  margin-bottom: 2px;
}

.sbb-val {
  font-family: 'Manrope', system-ui, -apple-system, sans-serif;
  font-size: 20px;
  font-weight: 850;
  color: #0f172a;
}

.snap-balance-box.due .sbb-val { color: #b91c1c; }
.snap-balance-box.clear .sbb-val { color: #15803d; }
.snap-balance-box.adv .sbb-val { color: #2563eb; }

.sbb-hint {
  font-size: 11.5px;
  color: #64748b;
  margin-top: 2px;
}

.cust-prof-link {
  display: block;
  text-align: center;
  font-size: 13px;
  font-weight: 600;
  color: #2563eb;
  padding: 4px 0;
}
.cust-prof-link:hover {
  text-decoration: underline;
}

/* Edit / Delete Accordion */
.side-card summary {
  list-style: none;
}
.side-card summary::-webkit-details-marker {
  display: none;
}
.side-card summary h3::after {
  content: " ▾";
  font-size: 14px;
  color: #94a3b8;
  margin-left: 4px;
}

/* =====================================================================
   Responsive & Print Optimizations
   ===================================================================== */
@media (max-width: 991px) {
  .bill-container {
    grid-template-columns: minmax(0, 1fr);
  }
  .invoice-sheet {
    padding: 24px 20px;
  }
  .inv-top-bar {
    margin: -24px -20px 20px -20px;
  }
  .inv-header {
    flex-direction: column;
    gap: 16px;
  }
  .inv-meta-cardlet {
    width: 100%;
    text-align: left;
  }
  .inv-badge-wrap {
    justify-content: flex-start;
  }
  .inv-grid {
    grid-template-columns: minmax(0, 1fr);
    gap: 18px;
    padding: 16px;
  }
  .inv-calc-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}

@media print {
  @page {
    size: A4 portrait;
    margin: 10mm 12mm;
  }
  html, body {
    background: #ffffff !important;
    color: #000000 !important;
    font-size: 13px !important;
  }
  .no-print,
  .main-sidebar,
  .main-header,
  .main-footer,
  .tabbar,
  .bill-side-panel {
    display: none !important;
  }
  .content-wrapper,
  .content,
  .main,
  .container-fluid {
    margin: 0 !important;
    padding: 0 !important;
    background: #ffffff !important;
    width: 100% !important;
    max-width: 100% !important;
  }
  .bill-page {
    max-width: 100% !important;
    margin: 0 !important;
  }
  .bill-container {
    display: block !important;
    width: 100% !important;
    margin: 0 !important;
  }
  .invoice-sheet {
    border: 0 !important;
    box-shadow: none !important;
    padding: 0 !important;
    width: 100% !important;
    max-width: 100% !important;
    border-radius: 0 !important;
  }
  .inv-top-bar {
    margin: 0 0 20px 0 !important;
    -webkit-print-color-adjust: exact;
    print-color-adjust: exact;
  }
  .inv-table th,
  .rcpt-table th,
  .inv-grid,
  .inv-notes-box,
  .inv-meta-cardlet {
    background: #f8fafc !important;
    -webkit-print-color-adjust: exact;
    print-color-adjust: exact;
  }
  .inv-grand-total {
    -webkit-print-color-adjust: exact;
    print-color-adjust: exact;
  }
  .inv-full-logo {
    -webkit-print-color-adjust: exact;
    print-color-adjust: exact;
  }
  .badge {
    -webkit-print-color-adjust: exact;
    print-color-adjust: exact;
  }
}
</style>

<div class="bill-page">
  <div class="bill-container">

    <!-- ==================== LEFT: Executive Invoice Sheet ==================== -->
    <div class="invoice-sheet" id="invoiceSheet">
      
      <!-- Top Decorative Accent Bar -->
      <div class="inv-top-bar"></div>

      <!-- 1. Header (Company Info & Invoice Meta) -->
      <div class="inv-header">
        <div class="inv-brand">
          <div class="inv-brand-stack">
            <img class="inv-full-logo" src="assets/brand/my-internet-services-horizontal.svg?v=2" alt="My Internet Services">
            <div class="inv-tagline-wrap">
              <span class="inv-service-badge">&#x2713; Licensed Internet &amp; Fiber Network Provider</span>
            </div>
            <div class="inv-contact-chips">
              <?php if ($s['company_phone']): ?>
              <span class="inv-chip"><?= icon('phone') ?> <?= e($s['company_phone']) ?></span>
              <?php endif; ?>
              <?php if ($s['company_address']): ?>
              <span class="inv-chip"><?= icon('pin') ?> <?= e($s['company_address']) ?></span>
              <?php endif; ?>
            </div>
          </div>
        </div>

        <div class="inv-meta-cardlet">
          <div class="inv-title-tag">TAX INVOICE</div>
          <div class="inv-no"><?= bill_no($id) ?></div>
          <div class="inv-month"><?= month_label($b['bill_month']) ?></div>
          <div class="inv-badge-wrap"><?= bill_badge($b['status']) ?></div>
        </div>
      </div>

      <!-- 2. Customer & Service Info Grid -->
      <div class="inv-grid">
        <!-- Col 1: Billed To -->
        <div>
          <div class="inv-col-title"><?= icon('user') ?> Billed To</div>
          <!-- Clean Customer Name without #1 attached -->
          <div class="inv-cust-name"><?= e($b['customer_name']) ?></div>
          <div class="inv-row">
            <span class="inv-lbl">Phone:</span>
            <span class="inv-val"><a href="tel:<?= e(format_pakistan_mobile((string)$b['phone'])) ?>"><?= e(format_pakistan_mobile((string)$b['phone'])) ?></a></span>
          </div>
          <?php if ($b['user_id']): ?>
          <div class="inv-row">
            <span class="inv-lbl">User ID:</span>
            <span class="inv-val"><span class="code-tag"><?= e($b['user_id']) ?></span></span>
          </div>
          <?php endif; ?>
          <?php if ($b['area_name']): ?>
          <div class="inv-row">
            <span class="inv-lbl">Area:</span>
            <span class="inv-val"><?= e($b['area_name']) ?></span>
          </div>
          <?php endif; ?>
          <?php if ($b['cnic']): ?>
          <div class="inv-row">
            <span class="inv-lbl">CNIC:</span>
            <span class="inv-val"><?= e(format_pakistan_cnic((string)$b['cnic'])) ?></span>
          </div>
          <?php endif; ?>
          <?php if ($b['address']): ?>
          <div class="inv-row">
            <span class="inv-lbl">Address:</span>
            <span class="inv-val"><?= e($b['address']) ?></span>
          </div>
          <?php endif; ?>
        </div>

        <!-- Col 2: Service & Invoice Metadata -->
        <div>
          <div class="inv-col-title"><?= icon('box') ?> Service Details</div>
          <div class="inv-row">
            <span class="inv-lbl">Invoice Date:</span>
            <span class="inv-val"><?= fdate($b['created_at']) ?></span>
          </div>
          <div class="inv-row">
            <span class="inv-lbl">Package:</span>
            <span class="inv-val"><b><?= e(pkg_label($b['package_name']) ?: '-') ?></b></span>
          </div>
          <div class="inv-row">
            <span class="inv-lbl">Billing Cycle:</span>
            <span class="inv-val"><?= month_label($b['bill_month']) ?></span>
          </div>

          <?php if ($b['period_to']): ?>
          <div class="service-card">
            <div class="service-card-head"><?= icon('clock') ?> Active Service Validity</div>
            <div class="service-card-dates"><?= fdt($b['period_from']) ?><br>&rarr; <?= fdt($b['period_to']) ?></div>
          </div>
          <?php endif; ?>
        </div>
      </div>

      <!-- 3. Itemized Charges Table -->
      <div class="inv-table-card">
        <table class="inv-table">
          <thead>
            <tr>
              <th style="width:48px">#</th>
              <th>Package / Service Description</th>
              <th>Billing Month</th>
              <th class="num" style="width:140px">Amount</th>
            </tr>
          </thead>
          <tbody>
            <tr>
              <td>1</td>
              <td>
                <div class="pkg-title"><?= e(pkg_label($b['package_name']) ?: 'High-Speed Broadband Service') ?></div>
                <div class="pkg-desc">Optical Fiber Internet Subscription &amp; Network Bandwidth</div>
              </td>
              <td><?= month_label($b['bill_month']) ?></td>
              <td class="num font-bold"><b><?= cur() ?> <?= money($b['amount']) ?></b></td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- 4. Financial Summary & Notes -->
      <div class="inv-calc-grid">
        <div class="inv-notes-box">
          <h4>Payment Instructions &amp; Policy</h4>
          <p>Please clear your monthly bill on or before the due date to ensure continuous high-speed connectivity.</p>
          <?php if ($s['company_phone']): ?>
          <p style="margin-top:8px">For billing inquiries or payment confirmation, contact <b><?= e($s['company_phone']) ?></b>.</p>
          <?php endif; ?>
        </div>

        <div class="inv-totals-card">
          <div class="inv-totals-row">
            <span>This Bill Amount:</span>
            <b><?= cur() ?> <?= money($b['amount']) ?></b>
          </div>
          <div class="inv-totals-row text-green">
            <span>Paid against this bill:</span>
            <b>− <?= cur() ?> <?= money($b['paid_amount']) ?></b>
          </div>
          <div class="inv-totals-row <?= $left > 0.5 ? 'text-red' : '' ?>">
            <span>This bill's balance:</span>
            <b><?= cur() ?> <?= money($left) ?></b>
          </div>
          <div class="inv-totals-row">
            <span><?= $other < -0.5 ? 'Advance (Credit):' : 'Previous / Other Balance:' ?></span>
            <b><?= $other < -0.5 ? '− ' : '' ?><?= cur() ?> <?= money(abs($other)) ?></b>
          </div>

          <div class="inv-grand-total <?= $due > 0.5 ? 'due' : 'clear' ?>">
            <div>
              <div class="gt-lbl">TOTAL PAYABLE (TODAY)</div>
              <div class="gt-sub"><?= $due > 0.5 ? 'Payment Pending' : 'All Accounts Cleared' ?></div>
            </div>
            <div class="gt-val"><?= cur() ?> <?= money(max(0, $due)) ?></div>
          </div>
        </div>
      </div>

      <!-- 5. Linked Payment Receipts -->
      <?php if ($pays): ?>
      <div class="inv-receipts-card">
        <h3><?= icon('check') ?> Payment Receipts for this Bill</h3>
        <table class="rcpt-table">
          <thead>
            <tr>
              <th>Receipt #</th>
              <th>Date &amp; Time</th>
              <th>Method</th>
              <th class="num">Amount Paid</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($pays as $p): ?>
            <tr>
              <td><a href="receipt.php?id=<?= $p['id'] ?>" style="font-weight:700"><?= receipt_no($p['id']) ?></a></td>
              <td><?= fdt($p['paid_at']) ?></td>
              <td><span class="rcpt-pill"><?= e($p['method'] ?: 'Cash') ?></span></td>
              <td class="num text-green font-bold">+ <?= cur() ?> <?= money($p['amount']) ?></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>

      <!-- 6. Bottom Sign-off -->
      <div class="inv-footer">
        Thank you for choosing <?= e($s['company_name']) ?>! This is a computer-generated invoice and requires no physical signature.
      </div>

    </div>

    <!-- ==================== RIGHT: Action Panel (no-print) ==================== -->
    <div class="bill-side-panel no-print">

      <!-- Card 1: Primary Action Buttons -->
      <div class="side-card">
        <div class="side-card-head">
          <h3>Invoice Actions</h3>
        </div>
        <div class="side-card-body">
          <div class="action-stack">
            <!-- 1. Print / PDF Button -->
            <button class="action-btn primary" onclick="window.print()">
              <?= icon('print') ?> <span>Print / Save as PDF</span>
            </button>

            <!-- 2. Receive Payment (if due) -->
            <?php if ($due > 0.5): ?>
            <a class="action-btn pay" href="payment.php?id=<?= $cid ?>">
              <?= icon('cash') ?> <span>Receive Payment (<?= cur() ?> <?= money($due) ?>)</span>
            </a>
            <?php endif; ?>

            <!-- 3. WhatsApp API Auto-Send -->
            <?php if (wa_configured($s, $c)): ?>
            <form method="post" data-confirm="Send this bill on WhatsApp?" data-text="Bill <?= bill_no($id) ?> will be sent to <?= e($b['customer_name']) ?> (<?= e(format_pakistan_mobile((string)$b['phone'])) ?>)." data-yes="Yes, send">
              <?= csrf_field() ?><?= once_field() ?>
              <input type="hidden" name="action" value="send">
              <button class="action-btn wa" style="width:100%">
                <?= icon('chat') ?> <span>Send via WhatsApp API</span>
              </button>
            </form>
            <?php endif; ?>

            <!-- 4. Direct WhatsApp Link -->
            <a class="action-btn wa-outline" target="_blank" rel="noopener" href="<?= e(wa_link($b['phone'], $waText)) ?>">
              <?= icon('chat') ?> <span>Open in WhatsApp</span>
            </a>

            <!-- 5. Full Statement -->
            <a class="action-btn secondary" href="statement.php?id=<?= $cid ?>">
              <?= icon('bill') ?> <span>Customer Statement</span>
            </a>
          </div>
        </div>
      </div>

      <!-- Card 2: Customer Account Snapshot -->
      <div class="side-card">
        <div class="side-card-head">
          <h3>Customer Snapshot</h3>
        </div>
        <div class="side-card-body">
          <div class="cust-snapshot">
            <span class="avatar"><?= initials($b['customer_name']) ?></span>
            <div>
              <div class="cs-name"><?= e($b['customer_name']) ?></div>
              <div class="cs-meta">Customer #<?= $cid ?><?= $b['user_id'] ? ' · <b>' . e($b['user_id']) . '</b>' : '' ?></div>
            </div>
          </div>

          <div class="snap-balance-box <?= $due > 0.5 ? 'due' : ($due < -0.5 ? 'adv' : 'clear') ?>">
            <div class="sbb-lbl"><?= $due < -0.5 ? 'Advance Balance' : 'Total Outstanding Balance' ?></div>
            <div class="sbb-val"><?= cur() ?> <?= money(abs($due)) ?></div>
            <div class="sbb-hint">
              <?= $due > 0.5 ? 'Total due across all bills' : ($due < -0.5 ? 'Advance credit on account' : 'All accounts fully clear') ?>
            </div>
          </div>

          <a class="cust-prof-link" href="customer.php?id=<?= $cid ?>">
            View Full Customer Profile &rarr;
          </a>
        </div>
      </div>

      <!-- Card 3: Edit / Delete Bill (Collapsible Accordion) -->
      <details class="side-card">
        <summary class="side-card-head" style="cursor:pointer">
          <h3>Edit / Delete Bill</h3>
        </summary>
        <div class="side-card-body" style="border-top:1px solid #f1f5f9;padding-top:14px">
          <form method="post" data-confirm="Save changes to bill <?= bill_no($id) ?>?" data-text="Payments will be re-applied to the bills (oldest first)." data-yes="Yes, save">
            <?= csrf_field() ?><?= once_field() ?>
            <input type="hidden" name="action" value="edit">
            <div style="margin-bottom:10px">
              <label style="font-size:12px;font-weight:600;color:#64748b;margin-bottom:4px;display:block">Bill Amount (<?= cur() ?>)</label>
              <input type="number" name="amount" value="<?= (int)$b['amount'] ?>" min="0" step="1" required style="width:100%">
            </div>
            <div style="margin-bottom:12px">
              <label style="font-size:12px;font-weight:600;color:#64748b;margin-bottom:4px;display:block">Billing Month</label>
              <input type="month" name="bill_month" value="<?= e($b['bill_month']) ?>" required style="width:100%">
            </div>
            <button class="btn primary sm block" style="margin-bottom:12px">Update Bill</button>
          </form>

          <form method="post" data-confirm="Delete bill <?= bill_no($id) ?>?" data-text="<?= cur() ?> <?= money($b['amount']) ?> (<?= month_label($b['bill_month']) ?>) will be removed. Its payments will move to other bills / advance." data-yes="Yes, delete" data-tone="danger">
            <?= csrf_field() ?><?= once_field() ?>
            <input type="hidden" name="action" value="delete">
            <button class="btn sm danger block"><?= icon('trash') ?> Delete this Bill</button>
          </form>
        </div>
      </details>

    </div>

  </div>
</div>

<?php page_footer(); ?>
