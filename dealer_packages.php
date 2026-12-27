<?php
require __DIR__ . '/lib.php';
require_login();
if (!is_dealer_session()) {
    http_response_code(403);
    exit('Dealer portal access required.');
}
check_csrf();

$dealerId = current_dealer_id();
$rows = all(
    "SELECT dpr.id, dpr.package_id, dpr.custom_rate, dpr.selling_price,
            p.name AS package_name, p.description AS package_description
     FROM dealer_package_rates dpr
     JOIN packages p ON p.id = dpr.package_id
     WHERE dpr.dealer_id = ?
     ORDER BY p.price ASC, p.name ASC",
    [$dealerId]
);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'save_selling_prices') {
    once_check('dealer_packages.php');
    $submitted = $_POST['selling_price'] ?? null;
    $assigned = [];
    foreach ($rows as $row) {
        $assigned[(int)$row['id']] = $row;
    }

    $error = '';
    $prices = [];
    if (!is_array($submitted)) {
        $error = 'Package prices are missing. Refresh the page and try again.';
    } else {
        foreach ($submitted as $rateKey => $input) {
            $rateKey = (string)$rateKey;
            if (!ctype_digit($rateKey) || !isset($assigned[(int)$rateKey])) {
                $error = 'One or more packages are not assigned to your account.';
                break;
            }
        }
    }

    if ($error === '') {
        foreach ($assigned as $rateId => $row) {
            if (!array_key_exists($rateId, $submitted)) {
                $error = 'Package prices are incomplete. Refresh the page and try again.';
                break;
            }
            $input = $submitted[$rateId];
            $raw = is_scalar($input) ? trim((string)$input) : null;
            if ($raw === null) {
                $error = 'Enter a valid selling price.';
                break;
            }
            if ($raw === '') {
                $prices[$rateId] = null;
                continue;
            }
            if (!preg_match('/^\d+(?:\.\d{1,2})?$/D', $raw)) {
                $error = 'Selling prices must be non-negative amounts with up to two decimal places.';
                break;
            }
            [$whole, $fraction] = array_pad(explode('.', $raw, 2), 2, '');
            $whole = ltrim($whole, '0');
            $whole = $whole === '' ? '0' : $whole;
            if (strlen($whole) > 10) {
                $error = 'Selling prices cannot exceed 9,999,999,999.99.';
                break;
            }
            $prices[$rateId] = $whole . '.' . str_pad($fraction, 2, '0');
        }
    }

    if ($error !== '') {
        flash($error, 'error');
    } else {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            foreach ($prices as $rateId => $price) {
                q(
                    "UPDATE dealer_package_rates
                     SET selling_price = ?, updated_at = NOW()
                     WHERE id = ? AND dealer_id = ?",
                    [$price, $rateId, $dealerId]
                );
            }
            $pdo->commit();
            flash('Package selling prices saved.', 'success');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
    redirect('dealer_packages.php');
}

page_header('My Packages', 'dealer_packages');
?>

<style>
.dealer-packages-note { margin:0 0 18px;padding:13px 16px;border:1px solid #bfdbfe;border-radius:10px;background:#eff6ff;color:#1e40af;font-size:13px; }
.dealer-price-input { width:160px;text-align:right;font-weight:700; }
.dealer-margin { font-weight:700;white-space:nowrap; }
.dealer-packages-actions { display:flex;justify-content:flex-end;padding:16px 18px;border-top:1px solid var(--line-2); }
@media(max-width:700px) {
  .dealer-price-input { width:130px; }
  .dealer-packages-actions .btn { width:100%;justify-content:center; }
}
</style>

<div class="page-head">
  <div>
    <h1>My Packages</h1>
    <p class="sub">Set your customer selling price for packages assigned by the Main ISP Admin.</p>
  </div>
</div>

<div class="dealer-packages-note">
  Package names and speeds, and wholesale rates, are set by the Main ISP Admin. You can only change your selling price.
</div>

<div class="card">
  <?php if (!$rows): ?>
  <div class="empty" style="padding:36px 20px;text-align:center">
    No packages have been assigned to your account yet. Please contact the Main ISP Admin.
  </div>
  <?php else: ?>
  <form method="post" action="dealer_packages.php">
    <?= csrf_field() ?><?= once_field() ?>
    <input type="hidden" name="action" value="save_selling_prices">
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Package</th>
            <th>Speed / Specifications</th>
            <th class="num">Wholesale Rate</th>
            <th class="num">My Selling Price</th>
            <th class="num">My Margin</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($rows as $row):
            $sellingPrice = $row['selling_price'] === null ? null : (float)$row['selling_price'];
            $margin = $sellingPrice === null ? null : $sellingPrice - (float)$row['custom_rate'];
          ?>
          <tr>
            <td><b><?= e($row['package_name']) ?></b></td>
            <td><?= e($row['package_description'] ?: 'Broadband') ?></td>
            <td class="num"><?= cur() ?> <?= number_format((float)$row['custom_rate'], 2) ?></td>
            <td class="num">
              <input class="dealer-price-input" type="number" name="selling_price[<?= (int)$row['id'] ?>]"
                     value="<?= $sellingPrice === null ? '' : e(number_format($sellingPrice, 2, '.', '')) ?>"
                     min="0" max="9999999999.99" step="0.01" inputmode="decimal" placeholder="Not set"
                     data-wholesale="<?= e(number_format((float)$row['custom_rate'], 2, '.', '')) ?>"
                     aria-label="Selling price for <?= e($row['package_name']) ?>">
            </td>
            <td class="num dealer-margin" data-margin data-currency="<?= e(cur()) ?>"
                style="color:<?= $margin === null ? 'var(--muted)' : ($margin >= 0 ? 'var(--green)' : 'var(--red)') ?>">
              <?= $margin === null ? 'Not set' : cur() . ' ' . number_format($margin, 2) ?>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="dealer-packages-actions">
      <button class="btn primary" type="submit"><?= icon('check') ?> Save selling prices</button>
    </div>
  </form>
  <?php endif; ?>
</div>

<script>
(function () {
  var formatter = new Intl.NumberFormat('en-PK', {minimumFractionDigits:2, maximumFractionDigits:2});
  document.querySelectorAll('.dealer-price-input').forEach(function (input) {
    input.addEventListener('input', function () {
      var cell = input.closest('tr').querySelector('[data-margin]');
      var currency = cell.getAttribute('data-currency');
      if (input.value === '') {
        cell.textContent = 'Not set';
        cell.style.color = 'var(--muted)';
        return;
      }
      var margin = parseFloat(input.value) - parseFloat(input.getAttribute('data-wholesale'));
      cell.textContent = currency + ' ' + formatter.format(margin);
      cell.style.color = margin >= 0 ? 'var(--green)' : 'var(--red)';
    });
  });
})();
</script>

<?php page_footer(); ?>
