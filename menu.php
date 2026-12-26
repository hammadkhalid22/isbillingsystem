<?php
require __DIR__ . '/lib.php';
require_login();
page_header('More', 'more');
?>
<div class="card menu-list">
  <a href="analytics.php"><?= icon('chart') ?> Analytics</a>
  <a href="report.php"><?= icon('bill') ?> Reports</a>
  <a href="dealer_rates.php"><?= icon('tag') ?> Dealer Rates</a>
  <a href="dealer_settlement.php"><?= icon('bill') ?> <?= is_dealer_session() ? 'My Account Statement' : 'Dealer Settlements' ?></a>
  <?php if (!is_dealer_session()): ?><a href="dealer_allocations.php"><?= icon('box') ?> Allocations</a><?php endif; ?>
  <?php if (panel_sync_access_allowed()): ?><a href="dealer_panel_sync.php"><?= icon('refresh') ?> ISP Panel Sync</a><?php endif; ?>
  <a href="bills.php?tab=payments"><?= icon('cash') ?> Payments (received)</a>
  <a href="messages.php"><?= icon('bell') ?> WhatsApp Reminders</a>
  <a href="packages.php"><?= icon('box') ?> Packages</a>
  <a href="dealers.php"><?= icon('dealers') ?> Dealers</a>
  <a href="areas.php"><?= icon('pin') ?> Areas</a>
  <a href="settings.php"><?= icon('gear') ?> Settings / WhatsApp API</a>
  <?php if (!is_dealer_session()): ?><a href="master_settings.php"><?= icon('gear') ?> Master Settings</a><?php endif; ?>
  <?php if (!is_dealer_session()): ?><a href="profile.php"><?= icon('user') ?> My Profile</a><?php endif; ?>
  <?php if (($_SESSION['user_role'] ?? '') === 'super_admin'): ?><a href="create_admin.php"><?= icon('user') ?> Create Client Admin</a><?php endif; ?>
  <a href="export.php?type=customers"><?= icon('download') ?> Customers Excel (CSV)</a>
  <a href="export.php?type=bills"><?= icon('download') ?> Bills Excel (CSV)</a>
  <a href="export.php?type=payments"><?= icon('download') ?> Payments Excel (CSV)</a>
  <a href="logout.php"><?= icon('logout') ?> Logout (<?= e($_SESSION['full_name']) ?>)</a>
</div>
<?php page_footer(); ?>
