<?php
require __DIR__ . '/lib.php';
require_login();
if (!is_dealer_session()) require_roles(['admin', 'super_admin'], (string)($_SESSION['user_role'] ?? ''));

$scope = dashboard_customer_scope();
$scopeSql = $scope['sql'];
$scopeParams = $scope['params'];
$s = settings();
$now = now();
$days = reminder_days();
$soon = date('Y-m-d H:i:s', time() + $days * 86400);

$counts = one("SELECT COUNT(*) AS total,
    COALESCE(SUM(c.status = 'active' AND (c.expiry_date IS NULL OR c.expiry_date > ?)),0) AS active,
    COALESCE(SUM(c.status = 'active' AND c.expiry_date <= ?),0) AS expired,
    COALESCE(SUM(c.status = 'active' AND c.expiry_date > ? AND c.expiry_date <= ?),0) AS expiring
    FROM customers c WHERE 1=1{$scopeSql}", array_merge([$now, $now, $now, $soon], $scopeParams));
$status = one("SELECT
    COALESCE(SUM(CASE WHEN c.status = 'active' AND (c.expiry_date IS NULL OR c.expiry_date > ?) THEN 1 ELSE 0 END),0) AS current_count,
    COALESCE(SUM(CASE WHEN c.status = 'active' AND c.expiry_date > ? AND c.expiry_date <= ? THEN 1 ELSE 0 END),0) AS expiring_count,
    COALESCE(SUM(CASE WHEN c.status = 'active' AND c.expiry_date <= ? THEN 1 ELSE 0 END),0) AS expired_count,
    COALESCE(SUM(c.status = 'inactive'),0) AS inactive_count
    FROM customers c WHERE 1=1{$scopeSql}", array_merge([$soon, $now, $soon, $now], $scopeParams));
$unpaid = one("SELECT COUNT(DISTINCT b.customer_id) AS n, COUNT(*) AS bills,
                      COALESCE(SUM(b.amount - b.paid_amount),0) AS amt
               FROM bills b JOIN customers c ON c.id = b.customer_id
               WHERE b.status <> 'paid'{$scopeSql}", $scopeParams);
$billCounts = one("SELECT COUNT(*) AS total, COALESCE(SUM(b.status <> 'paid'),0) AS unpaid
                   FROM bills b JOIN customers c ON c.id = b.customer_id WHERE 1=1{$scopeSql}", $scopeParams);
$paymentTotals = one("SELECT COUNT(*) AS n, COALESCE(SUM(p.amount),0) AS amount
                      FROM payments p JOIN customers c ON c.id = p.customer_id WHERE 1=1{$scopeSql}", $scopeParams);
$incomeMonth = val("SELECT COALESCE(SUM(p.amount),0) FROM payments p
                    JOIN customers c ON c.id = p.customer_id
                    WHERE p.paid_at >= ? AND p.paid_at <= ?{$scopeSql}", array_merge([date('Y-m-01 00:00:00'), $now], $scopeParams));
$incomeToday = val("SELECT COALESCE(SUM(p.amount),0) FROM payments p
                    JOIN customers c ON c.id = p.customer_id
                    WHERE p.paid_at >= ? AND p.paid_at <= ?{$scopeSql}", array_merge([today() . ' 00:00:00', $now], $scopeParams));
$billedMonth = val("SELECT COALESCE(SUM(b.amount),0) FROM bills b
                    JOIN customers c ON c.id = b.customer_id
                    WHERE b.bill_month = ?{$scopeSql}", array_merge([date('Y-m')], $scopeParams));
$pendingMonth = val("SELECT COALESCE(SUM(b.amount - b.paid_amount),0) FROM bills b
                     JOIN customers c ON c.id = b.customer_id
                     WHERE b.bill_month = ?{$scopeSql}", array_merge([date('Y-m')], $scopeParams));

$chart = [];
for ($i = 5; $i >= 0; $i--) {
    $month = date('Y-m', strtotime(date('Y-m-01') . " -$i months"));
    $chart[] = [
        'month' => $month,
        'label' => date('M', strtotime($month . '-01')),
        'total' => (float)val("SELECT COALESCE(SUM(p.amount),0) FROM payments p
                              JOIN customers c ON c.id = p.customer_id
                              WHERE p.paid_at <= ? AND DATE_FORMAT(p.paid_at,'%Y-%m') = ?{$scopeSql}",
                              array_merge([$now, $month], $scopeParams)),
    ];
}
$chartMax = max(array_merge(array_column($chart, 'total'), [1]));
$base = "FROM customers c LEFT JOIN packages p ON p.id = c.package_id
         LEFT JOIN areas ar ON ar.id = c.area_id WHERE 1=1{$scopeSql}";
$dueExpr = "COALESCE((SELECT SUM(b.amount - b.paid_amount) FROM bills b WHERE b.customer_id = c.id), 0)";
$expiring = all("SELECT c.*, p.name AS package_name, p.price AS package_price, ar.name AS area_name, {$dueExpr} AS due
                 {$base} AND c.status = 'active' AND c.expiry_date > ? AND c.expiry_date <= ?
                 ORDER BY c.expiry_date LIMIT 20", array_merge($scopeParams, [$now, $soon]));
$expired = all("SELECT c.*, p.name AS package_name, p.price AS package_price, ar.name AS area_name, {$dueExpr} AS due
                {$base} AND c.status = 'active' AND c.expiry_date <= ?
                ORDER BY c.expiry_date DESC LIMIT 20", array_merge($scopeParams, [$now]));
$unpaidBills = all("SELECT c.id, c.name, c.phone, SUM(b.amount - b.paid_amount) AS due,
                           COUNT(*) AS n, MIN(b.bill_month) AS oldest
                    FROM bills b JOIN customers c ON c.id = b.customer_id
                    WHERE b.status <> 'paid'{$scopeSql}
                    GROUP BY c.id, c.name, c.phone ORDER BY due DESC LIMIT 8", $scopeParams);
$recentCustomers = all("SELECT c.id, c.name, c.phone, c.created_at, p.name AS package_name
                        {$base} ORDER BY c.created_at DESC, c.id DESC LIMIT 8", $scopeParams);
$recentBills = all("SELECT b.id, b.customer_id, c.name AS customer_name, b.amount, b.paid_amount,
                           b.status, b.bill_month, b.created_at
                    FROM bills b JOIN customers c ON c.id = b.customer_id
                    WHERE 1=1{$scopeSql} ORDER BY b.created_at DESC, b.id DESC LIMIT 8", $scopeParams);
$recentPayments = all("SELECT p.id, p.customer_id, c.name AS customer_name, p.amount, p.method, p.paid_at
                       FROM payments p JOIN customers c ON c.id = p.customer_id
                       WHERE 1=1{$scopeSql} ORDER BY p.paid_at DESC, p.id DESC LIMIT 8", $scopeParams);

$roleLabel = is_dealer_session() ? 'Dealer portal · your customers'
    : (($_SESSION['user_role'] ?? '') === 'super_admin' ? 'System-wide overview' : 'Direct customers only');
$defaultPw = false;
if (!is_dealer_session()) {
    $u = one("SELECT password_hash FROM users WHERE id = ?", [(int)$_SESSION['user_id']]);
    $defaultPw = $u && password_verify('admin123', $u['password_hash']);
}
$formatDashboardMoney = static function ($amount): string {
    $number = (float)$amount;
    $magnitude = abs($number);
    if ($magnitude >= 1000000000) {
        $number /= 1000000000;
        $suffix = 'B';
    } elseif ($magnitude >= 1000000) {
        $number /= 1000000;
        $suffix = 'M';
    } else {
        return money($number);
    }
    return rtrim(rtrim(number_format($number, 2, '.', ''), '0'), '.') . $suffix;
};
$formatFullDashboardMoney = static function ($amount) use ($s): string {
    return e((string)$s['currency'] . ' ' . money($amount));
};

page_header('Dashboard', 'dashboard');
?>
<div class="page-head dashboard-head">
  <div>
    <div class="page-breadcrumb">Dashboard <span>/</span> Overview</div>
    <h1>Welcome, <?= e(explode(' ', (string)($_SESSION['full_name'] ?? 'User'))[0]) ?></h1>
    <p class="sub"><?= date('l, d F Y · h:i A') ?> <span class="dashboard-scope"><?= e($roleLabel) ?></span></p>
  </div>
  <div class="actions hide-mobile">
    <?php if (!is_dealer_session()): ?><a class="btn" href="messages.php"><?= icon('bell') ?> Reminders</a><?php endif; ?>
    <a class="btn primary" href="customer_form.php"><?= icon('plus') ?> New Customer</a>
  </div>
</div>

<?php if (!is_dealer_session() && !empty($_SESSION['fails_since'])): ?><div class="notice" style="background:var(--red-soft);border-color:#f3c4c4;color:#842029"><?= icon('user') ?><div><b>Warning:</b> since your last login there were <b><?= (int)$_SESSION['fails_since'] ?></b> wrong password attempts on your account.</div></div><?php endif; ?>
<?php if (!is_dealer_session() && !empty($_SESSION['prev_login'])): ?><p class="small muted" style="margin:-8px 0 14px">Last login: <?= fdt($_SESSION['prev_login']['created_at']) ?> · IP <?= e($_SESSION['prev_login']['ip']) ?></p><?php endif; ?>
<?php if ($defaultPw): ?><div class="notice"><?= icon('user') ?><div>You are still using the default password (admin123). <a href="profile.php">Change password</a>.</div></div><?php endif; ?>
<?php if (!is_dealer_session() && !wa_configured($s)): ?><div class="notice"><?= icon('chat') ?><div>WhatsApp API is not set up — automatic reminders are not being sent. Add the API key and sender number in <a href="settings.php">Settings</a>.</div></div><?php endif; ?>

<section class="dashboard-stats stats" aria-label="Dashboard summary">
  <a class="stat brand dash-stat" href="customers.php"><span class="dash-stat-icon"><?= icon('users') ?></span><span class="label">Total customers</span><span class="value"><?= (int)$counts['total'] ?></span><span class="foot">All customers in this view</span></a>
  <a class="stat green dash-stat" href="customers.php?filter=active"><span class="dash-stat-icon"><?= icon('check') ?></span><span class="label">Active customers</span><span class="value"><?= (int)$counts['active'] ?></span><span class="foot">Includes customers expiring soon</span></a>
  <a class="stat amber dash-stat" href="customers.php?filter=expiring"><span class="dash-stat-icon"><?= icon('clock') ?></span><span class="label">Expiring soon</span><span class="value"><?= (int)$counts['expiring'] ?></span><span class="foot">Within <?= (int)$days ?> days</span></a>
  <a class="stat red dash-stat" href="customers.php?filter=expired"><span class="dash-stat-icon"><?= icon('refresh') ?></span><span class="label">Expired customers</span><span class="value"><?= (int)$counts['expired'] ?></span><span class="foot">Active records past expiry</span></a>
  <a class="stat red dash-stat" href="customers.php?filter=unpaid"><span class="dash-stat-icon"><?= icon('cash') ?></span><span class="label">Outstanding balance</span><span class="value dashboard-money" title="<?= $formatFullDashboardMoney($unpaid['amt']) ?>" aria-label="<?= $formatFullDashboardMoney($unpaid['amt']) ?>"><?= cur() ?> <?= e($formatDashboardMoney($unpaid['amt'])) ?></span><span class="foot"><?= (int)$unpaid['n'] ?> customers · <?= (int)$unpaid['bills'] ?> unpaid bills</span></a>
  <div class="stat dash-stat"><span class="dash-stat-icon"><?= icon('bill') ?></span><span class="label">Total bills</span><span class="value"><?= (int)$billCounts['total'] ?></span><span class="foot"><span title="<?= $formatFullDashboardMoney($billedMonth) ?>"><?= cur() ?> <?= e($formatDashboardMoney($billedMonth)) ?></span> billed this month · <?= (int)$billCounts['unpaid'] ?> unpaid</span></div>
  <div class="stat green dash-stat"><span class="dash-stat-icon"><?= icon('cash') ?></span><span class="label">Payments received</span><span class="value dashboard-money" title="<?= $formatFullDashboardMoney($paymentTotals['amount']) ?>" aria-label="<?= $formatFullDashboardMoney($paymentTotals['amount']) ?>"><?= cur() ?> <?= e($formatDashboardMoney($paymentTotals['amount'])) ?></span><span class="foot"><?= (int)$paymentTotals['n'] ?> payment records · all time</span></div>
  <div class="stat brand dash-stat"><span class="dash-stat-icon"><?= icon('chart') ?></span><span class="label"><?= e(date('F')) ?> collection</span><span class="value dashboard-money" title="<?= $formatFullDashboardMoney($incomeMonth) ?>" aria-label="<?= $formatFullDashboardMoney($incomeMonth) ?>"><?= cur() ?> <?= e($formatDashboardMoney($incomeMonth)) ?></span><span class="foot">Today <span title="<?= $formatFullDashboardMoney($incomeToday) ?>"><?= cur() ?> <?= e($formatDashboardMoney($incomeToday)) ?></span> · pending <span title="<?= $formatFullDashboardMoney($pendingMonth) ?>"><?= cur() ?> <?= e($formatDashboardMoney($pendingMonth)) ?></span></span></div>
</section>

<section class="dashboard-charts" aria-label="Customer and collection charts">
  <div class="card">
    <div class="card-head"><h2><?= icon('chart') ?> Monthly collection</h2><?php if (!is_dealer_session()): ?><a class="small" href="report.php">Reports →</a><?php else: ?><span class="count">Last 6 months</span><?php endif; ?></div>
    <div class="card-body">
      <div class="dashboard-bars" role="img" aria-label="Monthly payments received for the last six months">
        <?php foreach ($chart as $m): $barHeight = $chartMax > 0 ? (int)round($m['total'] / $chartMax * 148) : 0; ?>
        <div class="dashboard-bar">
          <div class="dashboard-bar-amount" title="<?= $formatFullDashboardMoney($m['total']) ?>"><?= cur() ?> <?= e($formatDashboardMoney($m['total'])) ?></div>
          <div class="dashboard-bar-track"><div class="dashboard-bar-fill" style="height:<?= $barHeight ?>px" title="<?= e($m['label'] . ': ' . cur() . ' ' . money($m['total'])) ?>"></div></div>
          <div class="dashboard-bar-label"><?= e($m['label']) ?></div>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
  <div class="card">
    <div class="card-head"><h2><?= icon('users') ?> Customer status</h2><span class="count"><?= (int)$counts['total'] ?> total</span></div>
    <div class="card-body dashboard-status">
      <?php
      $statusSegments = [
          ['label' => 'Current', 'value' => (int)$status['current_count'], 'class' => 'current'],
          ['label' => 'Expiring soon', 'value' => (int)$status['expiring_count'], 'class' => 'expiring'],
          ['label' => 'Expired', 'value' => (int)$status['expired_count'], 'class' => 'expired'],
          ['label' => 'Inactive', 'value' => (int)$status['inactive_count'], 'class' => 'inactive'],
      ];
      ?>
      <div class="dashboard-status-track" role="img" aria-label="Customer status distribution">
        <?php foreach ($statusSegments as $segment): $segmentWidth = (int)$counts['total'] > 0 ? $segment['value'] / (int)$counts['total'] * 100 : 0; ?>
        <span class="dashboard-status-segment <?= e($segment['class']) ?>" style="width:<?= number_format($segmentWidth, 2, '.', '') ?>%" title="<?= e($segment['label'] . ': ' . $segment['value']) ?>"></span>
        <?php endforeach; ?>
      </div>
      <div class="dashboard-status-legend">
        <?php foreach ($statusSegments as $segment): ?>
        <div><span class="dashboard-status-dot <?= e($segment['class']) ?>"></span><span><?= e($segment['label']) ?></span><b><?= $segment['value'] ?></b></div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
</section>

<section class="dashboard-activity" aria-label="Recent customer, bill and payment activity">
  <div class="card">
    <div class="card-head"><h2><?= icon('users') ?> Recent customers</h2><a class="small" href="customers.php">View customers</a></div>
    <div class="dashboard-activity-list">
      <?php foreach ($recentCustomers as $c): ?>
      <a class="dashboard-activity-row" href="customer.php?id=<?= (int)$c['id'] ?>">
        <span class="avatar"><?= initials($c['name']) ?></span>
        <span class="dashboard-activity-main"><b><?= e($c['name']) ?></b><small><?= e($c['package_name'] ?: 'No package') ?> · <?= e(format_pakistan_mobile((string)$c['phone'])) ?></small></span>
        <span class="dashboard-activity-date"><?= fdt($c['created_at']) ?></span>
      </a>
      <?php endforeach; ?>
      <?php if (!$recentCustomers): ?><div class="empty">No customers in this view yet.</div><?php endif; ?>
    </div>
  </div>
  <div class="card">
    <div class="card-head"><h2><?= icon('bill') ?> Recent bills</h2><span class="count"><?= count($recentBills) ?></span></div>
    <div class="dashboard-activity-list">
      <?php foreach ($recentBills as $b): ?>
      <div class="dashboard-activity-row">
        <span class="dashboard-activity-icon"><?= icon('bill') ?></span>
        <span class="dashboard-activity-main"><b>Bill #<?= (int)$b['id'] ?> · <?= e($b['customer_name']) ?></b><small><?= e($b['bill_month'] ?: 'No billing month') ?> · <?= e(fdt($b['created_at'])) ?></small></span>
        <span class="dashboard-activity-value" title="<?= $formatFullDashboardMoney($b['amount']) ?>"><?= cur() ?> <?= e($formatDashboardMoney($b['amount'])) ?><small class="badge <?= e($b['status']) ?>"><?= e(ucfirst($b['status'])) ?></small></span>
      </div>
      <?php endforeach; ?>
      <?php if (!$recentBills): ?><div class="empty">No bills in this view yet.</div><?php endif; ?>
    </div>
  </div>
  <div class="card">
    <div class="card-head"><h2><?= icon('cash') ?> Recent payments</h2><span class="count"><?= count($recentPayments) ?></span></div>
    <div class="dashboard-activity-list">
      <?php foreach ($recentPayments as $p): ?>
      <div class="dashboard-activity-row">
        <span class="dashboard-activity-icon payment"><?= icon('cash') ?></span>
        <span class="dashboard-activity-main"><b><?= e($p['customer_name']) ?></b><small><?= e($p['method'] ?: 'Payment') ?> · <?= e(fdt($p['paid_at'])) ?></small></span>
        <span class="dashboard-activity-value payment-amount" title="<?= $formatFullDashboardMoney($p['amount']) ?>">+<?= cur() ?> <?= e($formatDashboardMoney($p['amount'])) ?></span>
      </div>
      <?php endforeach; ?>
      <?php if (!$recentPayments): ?><div class="empty">No payments in this view yet.</div><?php endif; ?>
    </div>
  </div>
</section>

<section class="dashboard-lists" aria-label="Customer renewals and outstanding balances">
  <div class="card">
    <div class="card-head"><h2><?= icon('clock') ?> Expiring soon</h2><span class="count"><?= count($expiring) ?></span></div>
    <div class="list"><?php foreach ($expiring as $c) echo customer_row($c, !is_dealer_session()); ?>
      <?php if (!$expiring): ?><div class="empty">No expiries in the next <?= (int)$days ?> days.</div><?php endif; ?></div>
  </div>
  <div class="card">
    <div class="card-head"><h2><?= icon('refresh') ?> Expired — renew now</h2><span class="count"><?= count($expired) ?></span></div>
    <div class="list"><?php foreach ($expired as $c) echo customer_row($c, !is_dealer_session()); ?>
      <?php if (!$expired): ?><div class="empty">No expired customers.</div><?php endif; ?></div>
  </div>
  <div class="card">
    <div class="card-head"><h2><?= icon('cash') ?> Outstanding balances</h2><span class="count"><?= count($unpaidBills) ?> customers</span></div>
    <div class="list">
      <?php foreach ($unpaidBills as $b): ?>
      <div class="item"><a class="item-link" href="customer.php?id=<?= (int)$b['id'] ?>"><span class="avatar unpaid"><?= initials($b['name']) ?></span>
        <span class="item-main"><span class="item-title"><?= e($b['name']) ?></span><span class="item-meta"><?= (int)$b['n'] ?> unpaid bill(s) · since <?= e(!empty($b['oldest']) ? month_label((string)$b['oldest']) : 'unknown period') ?></span></span>
        <span class="item-side"><span class="amt" title="<?= $formatFullDashboardMoney($b['due']) ?>" style="color:var(--red)"><?= cur() ?> <?= e($formatDashboardMoney($b['due'])) ?></span></span></a>
        <?php if (!is_dealer_session()): ?><a class="icon-btn renew" href="payment.php?id=<?= (int)$b['id'] ?>" title="Receive payment"><?= icon('cash') ?></a><?php endif; ?>
      </div>
      <?php endforeach; ?>
      <?php if (!$unpaidBills): ?><div class="empty">All accounts are clear.</div><?php endif; ?>
    </div>
  </div>
</section>
<?php page_footer(); ?>
