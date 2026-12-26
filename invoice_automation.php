<?php
/* Shared invoice automation helpers. Requires lib.php. */
require_once __DIR__ . '/dealer_invoice_pdf.php';

function invoice_automation_settings(): array {
    $keys = [
        'auto_customer_invoices' => '0', 'customer_invoice_mode' => 'fixed',
        'customer_invoice_day' => '1', 'last_customer_invoice_run' => '',
        'portal_dealer_invoice_day' => '',
    ];
    $rows = all("SELECT skey, svalue FROM settings WHERE skey IN ('auto_customer_invoices','customer_invoice_mode','customer_invoice_day','last_customer_invoice_run','portal_dealer_invoice_day')");
    foreach ($rows as $row) $keys[$row['skey']] = (string)$row['svalue'];
    return $keys;
}

function automation_portal_invoice_schedule_day(array $dealer, array $settings): int {
    if (($dealer['billing_model'] ?? '') !== 'portal') return 0;

    $globalDay = filter_var($settings['portal_dealer_invoice_day'] ?? '', FILTER_VALIDATE_INT);
    if ($globalDay !== false && $globalDay >= 1 && $globalDay <= 28) return $globalDay;

    $dealerDay = filter_var($dealer['portal_invoice_day'] ?? null, FILTER_VALIDATE_INT);
    return $dealerDay !== false && $dealerDay >= 1 && $dealerDay <= 28 ? $dealerDay : 0;
}

function automation_portal_invoice_is_due(int $invoiceDay, bool $force = false, ?int $dayOfMonth = null): bool {
    if ($force) return true;
    if ($invoiceDay < 1 || $invoiceDay > 28) return false;
    return ($dayOfMonth ?? (int)date('j')) >= $invoiceDay;
}

function automation_portal_next_invoice_date(int $invoiceDay, string $today): ?string {
    if ($invoiceDay < 1 || $invoiceDay > 28) return null;
    $currentDate = DateTimeImmutable::createFromFormat('!Y-m-d', $today);
    if (!$currentDate || $currentDate->format('Y-m-d') !== $today) {
        throw new InvalidArgumentException('A valid current date is required to calculate the portal schedule.');
    }

    $nextDate = $currentDate->setDate(
        (int)$currentDate->format('Y'),
        (int)$currentDate->format('n'),
        $invoiceDay
    );
    if ($nextDate < $currentDate) {
        $nextMonth = $currentDate->modify('first day of next month');
        $nextDate = $nextMonth->setDate((int)$nextMonth->format('Y'), (int)$nextMonth->format('n'), $invoiceDay);
    }
    return $nextDate->format('Y-m-d');
}

function automation_has_dealer_invoice_kind(): bool {
    static $exists = null;
    if ($exists === null) $exists = column_exists('dealer_invoices', 'invoice_kind');
    return $exists;
}

function automation_dealer_invoice_kind_filter(string $kind, string $alias = ''): string {
    if (!in_array($kind, ['legacy', 'portal', 'manual_period'], true)) {
        throw new InvalidArgumentException('Unsupported dealer invoice kind.');
    }
    if ($alias !== '' && !preg_match('/^[a-z][a-z0-9_]*$/D', $alias)) {
        throw new InvalidArgumentException('Invalid dealer invoice table alias.');
    }
    $prefix = $alias === '' ? '' : $alias . '.';
    if (automation_has_dealer_invoice_kind()) return "{$prefix}invoice_kind = '{$kind}'";
    if ($kind === 'legacy') return "{$prefix}billing_period IS NULL";
    if ($kind === 'manual_period') return "{$prefix}billing_period IS NOT NULL AND {$prefix}invoice_number LIKE 'DIM-%'";
    return "{$prefix}billing_period IS NOT NULL AND {$prefix}invoice_number NOT LIKE 'DIM-%'";
}

function automation_dealer_monthly_invoice_filter(string $alias = ''): string {
    $prefix = $alias === '' ? '' : $alias . '.';
    return automation_has_dealer_invoice_kind()
        ? "{$prefix}invoice_kind IN ('portal','manual_period')"
        : "{$prefix}billing_period IS NOT NULL";
}

function automation_dealer_invoice_kind_insert_parts(string $kind): array {
    if (!in_array($kind, ['legacy', 'portal', 'manual_period'], true)) {
        throw new InvalidArgumentException('Unsupported dealer invoice kind.');
    }
    return automation_has_dealer_invoice_kind()
        ? ['column' => ', invoice_kind', 'value' => ", '{$kind}'"]
        : ['column' => '', 'value' => ''];
}

function automation_dealer_invoice_snapshot_columns(): array {
    static $columns = null;
    if ($columns === null) {
        $columns = [];
        foreach ([
            'opening_balance_snapshot',
            'total_payable_snapshot',
            'payments_received_snapshot',
            'remaining_balance_snapshot',
        ] as $column) {
            $columns[$column] = column_exists('dealer_invoices', $column);
        }
    }
    return $columns;
}

function automation_log_manual_invoice_failure(Throwable $error, string $operation, ?string $logFile = null): void {
    if ($logFile === null) {
        // Keep the diagnostic directory above the application's public webroot.
        $logFile = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR
            . 'isp_billing_private_logs' . DIRECTORY_SEPARATOR . 'manual-allocation-invoice.log';
    }
    $record = [
        'timestamp' => date(DATE_ATOM),
        'operation' => $operation,
        'exception' => get_class($error),
        'message' => $error->getMessage(),
        'file' => $error->getFile(),
        'line' => $error->getLine(),
    ];
    foreach (array_slice($error->getTrace(), 0, 8) as $frame) {
        $record['trace'][] = [
            'file' => $frame['file'] ?? null,
            'line' => $frame['line'] ?? null,
            'function' => $frame['function'] ?? null,
        ];
    }

    try {
        $directory = dirname($logFile);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Could not create the private diagnostic directory.');
        }
        if (is_link($logFile)) throw new RuntimeException('The private diagnostic file cannot be a symbolic link.');
        $documentRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
        $realDirectory = realpath($directory);
        if ($documentRoot !== false && $realDirectory !== false) {
            $documentRoot = rtrim($documentRoot, "\\/") . DIRECTORY_SEPARATOR;
            $realDirectory = rtrim($realDirectory, "\\/") . DIRECTORY_SEPARATOR;
            if (stripos($realDirectory, $documentRoot) === 0) {
                throw new RuntimeException('The diagnostic directory resolves inside the public webroot.');
            }
        }
        $json = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false || @file_put_contents($logFile, $json . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
            throw new RuntimeException('Could not append the private diagnostic record.');
        }
    } catch (Throwable $loggingError) {
        error_log('Manual allocation invoice diagnostic write failed: ' . $loggingError->getMessage()
            . '; original exception: ' . get_class($error) . ': ' . $error->getMessage());
    }
}

function automation_dealer_packages(int $dealerId, bool $portalEnabled): array {
    if ($portalEnabled) {
        return all("SELECT dpr.package_id, p.name AS package_name, dpr.custom_rate, COUNT(c.id) AS quantity
                    FROM dealer_package_rates dpr JOIN packages p ON p.id = dpr.package_id
                    LEFT JOIN customers c ON c.dealer_id = dpr.dealer_id AND c.package_id = dpr.package_id
                      AND c.status = 'active' AND (c.expiry_date IS NULL OR c.expiry_date >= NOW())
                    WHERE dpr.dealer_id = ? GROUP BY dpr.package_id, p.name, dpr.custom_rate
                    HAVING COUNT(c.id) > 0 ORDER BY p.name", [$dealerId]);
    }
    return all("SELECT dpr.package_id, p.name AS package_name, dpr.custom_rate, a.quantity
                FROM dealer_package_allocations a
                JOIN dealer_package_rates dpr ON dpr.dealer_id = a.dealer_id AND dpr.package_id = a.package_id
                JOIN packages p ON p.id = a.package_id WHERE a.dealer_id = ? AND a.quantity > 0 ORDER BY p.name", [$dealerId]);
}

function automation_manual_supplement_quantities(int $dealerId): array {
    $saved = [];
    $legacyKindFilter = automation_dealer_invoice_kind_filter('legacy', 'd');
    foreach (all(
        "SELECT i.package_id, i.package_name_snapshot, SUM(i.quantity) AS quantity
         FROM dealer_invoices d
         JOIN dealer_invoice_items i ON i.invoice_id = d.id
         WHERE d.dealer_id = ? AND d.billing_period IS NULL
           AND {$legacyKindFilter} AND d.invoice_number LIKE 'DMS-%'
         GROUP BY i.package_id, i.package_name_snapshot",
        [$dealerId]
    ) as $row) {
        $key = $row['package_id'] !== null
            ? 'id:' . (int)$row['package_id']
            : 'name:' . strtolower(trim($row['package_name_snapshot']));
        $saved[$key] = (int)$row['quantity'];
    }
    return $saved;
}

function automation_manual_increment_items(array $packages, array $saved): array {
    $increments = [];
    foreach ($packages as $package) {
        $key = ($package['package_id'] ?? null) !== null
            ? 'id:' . (int)$package['package_id']
            : 'name:' . strtolower(trim((string)$package['package_name']));
        $increase = max(0, (int)$package['quantity'] - ($saved[$key] ?? 0));
        if ($increase > 0) {
            $increments[] = [
                'package_id' => $package['package_id'] ?? null,
                'package_name' => (string)$package['package_name'],
                'quantity' => $increase,
                'rate' => (float)$package['custom_rate'],
            ];
        }
    }
    return $increments;
}

/** Uses the same cumulative, incremental quantity ledger as the manual dealer invoice page. */
function automation_generate_dealer_ledger(int $dealerId, ?bool &$changed = null): ?array {
    $changed = false;
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $dealer = one("SELECT id, name, code, phone, cnic, area, billing_model FROM dealers WHERE id = ? FOR UPDATE", [$dealerId]);
        if (!$dealer) { $pdo->rollBack(); return null; }
        if ($dealer['billing_model'] !== 'manual') { $pdo->rollBack(); return null; }
        $packages = automation_dealer_packages($dealerId, false);
        $ledger = one("SELECT * FROM dealer_invoice_ledgers WHERE dealer_id = ? FOR UPDATE", [$dealerId]);
        $legacy = null;
        if (!$ledger) $legacy = one("SELECT * FROM dealer_invoices WHERE dealer_id = ? AND billing_period IS NULL AND invoice_number NOT LIKE 'DMS-%' ORDER BY invoice_date DESC, id DESC LIMIT 1", [$dealerId]);
        if (!$ledger && !$legacy && !$packages) { $pdo->rollBack(); return null; }
        if (!$ledger && $legacy) {
            $oldQuantities = [];
            foreach (all("SELECT package_id, package_name_snapshot, SUM(quantity) AS quantity
                          FROM dealer_invoice_items WHERE invoice_id = ? GROUP BY package_id, package_name_snapshot", [(int)$legacy['id']]) as $row) {
                $key = $row['package_id'] !== null ? 'id:' . (int)$row['package_id'] : 'name:' . strtolower(trim($row['package_name_snapshot']));
                $oldQuantities[$key] = ($oldQuantities[$key] ?? 0) + (int)$row['quantity'];
            }
            $hasIncrease = false;
            foreach ($packages as $pkg) {
                $key = $pkg['package_id'] !== null ? 'id:' . (int)$pkg['package_id'] : 'name:' . strtolower(trim($pkg['package_name']));
                if ((int)$pkg['quantity'] > ($oldQuantities[$key] ?? 0)) { $hasIncrease = true; break; }
            }
            if (!$hasIncrease) { $pdo->rollBack(); return null; }
        }

        $s = settings();
        $date = today();
        if (!$ledger) {
            $number = 'DIC-' . str_pad((string)$dealerId, 10, '0', STR_PAD_LEFT);
            q("INSERT INTO dealer_invoice_ledgers
               (invoice_number, dealer_id, invoice_date, dealer_name_snapshot, dealer_code_snapshot,
                dealer_phone_snapshot, dealer_cnic_snapshot, dealer_area_snapshot, company_name_snapshot,
                company_phone_snapshot, company_address_snapshot, currency_snapshot)
               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
              [$number, $dealerId, $date, $dealer['name'], $dealer['code'], $dealer['phone'], $dealer['cnic'], $dealer['area'],
               $s['company_name'], $s['company_phone'], $s['company_address'], $s['currency']]);
            $ledger = one("SELECT * FROM dealer_invoice_ledgers WHERE dealer_id = ?", [$dealerId]);
            if ($legacy) {
                foreach (all("SELECT package_id, package_name_snapshot, quantity, wholesale_rate_snapshot, package_total_snapshot
                              FROM dealer_invoice_items WHERE invoice_id = ? ORDER BY id", [(int)$legacy['id']]) as $item) {
                    q("INSERT INTO dealer_invoice_ledger_items
                       (ledger_id, package_id, purchase_date, package_name_snapshot, quantity, wholesale_rate_snapshot, package_total_snapshot)
                       VALUES (?, ?, ?, ?, ?, ?, ?)", [$ledger['id'], $item['package_id'], $legacy['invoice_date'], $item['package_name_snapshot'],
                       $item['quantity'], $item['wholesale_rate_snapshot'], $item['package_total_snapshot']]);
                }
            }
        }
        $ledgerId = (int)$ledger['id'];
        $saved = [];
        foreach (all("SELECT package_id, package_name_snapshot, SUM(quantity) AS quantity
                      FROM dealer_invoice_ledger_items WHERE ledger_id = ? GROUP BY package_id, package_name_snapshot", [$ledgerId]) as $row) {
            if ($row['package_id'] !== null) $saved['id:' . (int)$row['package_id']] = (int)$row['quantity'];
            else $saved['name:' . strtolower(trim($row['package_name_snapshot']))] = (int)$row['quantity'];
        }
        foreach (automation_manual_supplement_quantities($dealerId) as $key => $quantity) {
            $saved[$key] = ($saved[$key] ?? 0) + $quantity;
        }
        $increments = automation_manual_increment_items($packages, $saved);
        foreach ($increments as $item) {
            q("INSERT INTO dealer_invoice_ledger_items
               (ledger_id, package_id, purchase_date, package_name_snapshot, quantity, wholesale_rate_snapshot, package_total_snapshot)
               VALUES (?, ?, ?, ?, ?, ?, ?)", [$ledgerId, $item['package_id'], $date, $item['package_name'], $item['quantity'],
               number_format($item['rate'], 2, '.', ''), number_format($item['quantity'] * $item['rate'], 2, '.', '')]);
        }
        $totals = one("SELECT COALESCE(SUM(quantity),0) AS quantity, COALESCE(SUM(package_total_snapshot),0) AS total
                       FROM dealer_invoice_ledger_items WHERE ledger_id = ?", [$ledgerId]);
        q("UPDATE dealer_invoice_ledgers SET invoice_date = ?, dealer_name_snapshot = ?, dealer_code_snapshot = ?,
             dealer_phone_snapshot = ?, dealer_cnic_snapshot = ?, dealer_area_snapshot = ?, company_name_snapshot = ?,
             company_phone_snapshot = ?, company_address_snapshot = ?, total_quantity = ?, grand_total = ? WHERE id = ?",
          [$increments ? $date : $ledger['invoice_date'], $dealer['name'], $dealer['code'], $dealer['phone'], $dealer['cnic'], $dealer['area'],
           $s['company_name'], $s['company_phone'], $s['company_address'], (int)$totals['quantity'], $totals['total'], $ledgerId]);
        if (!$increments) { $pdo->rollBack(); return null; }
        $lastItemId = (int)val("SELECT COALESCE(MAX(id),0) FROM dealer_invoice_ledger_items WHERE ledger_id = ?", [$ledgerId]);
        automation_enqueue_manual('dealer-manual:' . $dealerId . ':' . $lastItemId, $dealerId, $ledgerId);
        $pdo->commit();
        $changed = true;
        return one("SELECT * FROM dealer_invoice_ledgers WHERE id = ?", [$ledgerId]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** Net account balance immediately before a manual invoice month begins. */
function automation_manual_opening_balance(int $dealerId, string $periodStart): float {
    $legacyKindFilter = automation_dealer_invoice_kind_filter('legacy', 'legacy');
    $newerLegacyKindFilter = automation_dealer_invoice_kind_filter('legacy', 'newer');
    $monthlyInvoiceFilter = automation_dealer_monthly_invoice_filter('i');
    $invoicedBefore = (float)val(
        "SELECT COALESCE(SUM(period_rows.amount),0) FROM (
           SELECT legacy.grand_total AS amount
           FROM dealer_invoices legacy
           WHERE legacy.dealer_id = ? AND legacy.billing_period IS NULL
             AND {$legacyKindFilter} AND legacy.invoice_date < ?
             AND NOT EXISTS (
               SELECT 1 FROM dealer_invoice_ledgers dl
               WHERE dl.dealer_id = legacy.dealer_id
                 AND NOT EXISTS (
                   SELECT 1 FROM dealer_invoice_items li
                   WHERE li.invoice_id = legacy.id AND (
                     SELECT COUNT(*) FROM dealer_invoice_items li2
                     WHERE li2.invoice_id = legacy.id AND li2.package_id <=> li.package_id
                       AND li2.package_name_snapshot = li.package_name_snapshot AND li2.quantity = li.quantity
                       AND li2.wholesale_rate_snapshot = li.wholesale_rate_snapshot
                       AND li2.package_total_snapshot = li.package_total_snapshot
                   ) > (
                     SELECT COUNT(*) FROM dealer_invoice_ledger_items lli
                     WHERE lli.ledger_id = dl.id AND lli.purchase_date = legacy.invoice_date
                       AND lli.package_id <=> li.package_id AND lli.package_name_snapshot = li.package_name_snapshot
                       AND lli.quantity = li.quantity AND lli.wholesale_rate_snapshot = li.wholesale_rate_snapshot
                       AND lli.package_total_snapshot = li.package_total_snapshot
                   )
                 )
             )
             AND (legacy.invoice_number LIKE 'DMS-%' OR NOT EXISTS (
               SELECT 1 FROM dealer_invoices newer
               WHERE newer.dealer_id = legacy.dealer_id AND {$newerLegacyKindFilter}
                 AND newer.billing_period IS NULL AND newer.invoice_date = legacy.invoice_date
                 AND newer.total_quantity = legacy.total_quantity AND newer.grand_total = legacy.grand_total
                 AND (newer.created_at > legacy.created_at OR (newer.created_at = legacy.created_at AND newer.id > legacy.id))
             ))
           UNION ALL
           SELECT lli.package_total_snapshot AS amount
           FROM dealer_invoice_ledger_items lli
           JOIN dealer_invoice_ledgers dl ON dl.id = lli.ledger_id
           WHERE dl.dealer_id = ? AND lli.purchase_date < ?
           UNION ALL
           SELECT i.grand_total AS amount FROM dealer_invoices i
           WHERE i.dealer_id = ? AND i.billing_period IS NOT NULL
             AND {$monthlyInvoiceFilter} AND i.invoice_date < ?
         ) period_rows",
        [$dealerId, $periodStart, $dealerId, $periodStart, $dealerId, $periodStart]
    );
    $receivedBefore = (float)val(
        "SELECT COALESCE(SUM(amount),0) FROM dealer_payments WHERE dealer_id = ? AND paid_at < ?",
        [$dealerId, $periodStart]
    );
    return round($invoicedBefore - $receivedBefore, 2);
}

function automation_manual_period_payments(int $dealerId, string $periodStart): float {
    return (float)val(
        "SELECT COALESCE(SUM(amount),0) FROM dealer_payments
         WHERE dealer_id = ? AND paid_at >= ? AND paid_at <= NOW()",
        [$dealerId, $periodStart]
    );
}

function automation_manual_period_snapshot_values(array $invoice): array {
    $period = (string)($invoice['billing_period'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}$/D', $period)) {
        throw new RuntimeException('Manual monthly invoice has no valid billing period.');
    }
    $dealerId = (int)$invoice['dealer_id'];
    $periodStart = $period . '-01 00:00:00';
    $openingBalance = array_key_exists('opening_balance_snapshot', $invoice)
        ? (float)$invoice['opening_balance_snapshot']
        : automation_manual_opening_balance($dealerId, $periodStart);
    $totalPayable = array_key_exists('total_payable_snapshot', $invoice)
        ? (float)$invoice['total_payable_snapshot']
        : max(0, $openingBalance + (float)$invoice['grand_total']);
    $paymentsReceived = array_key_exists('payments_received_snapshot', $invoice)
        ? (float)$invoice['payments_received_snapshot']
        : automation_manual_period_payments($dealerId, $periodStart);
    $remainingBalance = array_key_exists('remaining_balance_snapshot', $invoice)
        ? (float)$invoice['remaining_balance_snapshot']
        : max(0, $totalPayable - $paymentsReceived);

    return [
        'opening_balance_snapshot' => $openingBalance,
        'total_payable_snapshot' => $totalPayable,
        'payments_received_snapshot' => $paymentsReceived,
        'remaining_balance_snapshot' => $remainingBalance,
    ];
}

/** One retryable WhatsApp job per manual-period invoice document. */
function automation_enqueue_manual_period(string $key, int $dealerId, int $invoiceId): void {
    $pending = one("SELECT id FROM invoice_automation_deliveries
                    WHERE invoice_type = 'manual_period' AND dealer_id = ? AND dealer_invoice_id = ?
                      AND status IN ('pending','failed') ORDER BY id LIMIT 1 FOR UPDATE", [$dealerId, $invoiceId]);
    if ($pending) {
        q("UPDATE invoice_automation_deliveries SET automation_key = ?, status = 'pending', attempts = 0,
             next_attempt_at = NULL, last_error = NULL WHERE id = ?", [$key, (int)$pending['id']]);
        return;
    }
    automation_enqueue($key, 'manual_period', null, $dealerId, null, $invoiceId);
}

function automation_resolve_delivery_type(array $job): string {
    $type = (string)($job['invoice_type'] ?? '');
    if ($type !== '') return $type;

    $dealerInvoiceId = (int)($job['dealer_invoice_id'] ?? 0);
    $dealerId = (int)($job['dealer_id'] ?? 0);
    if ($dealerInvoiceId > 0 && $dealerId > 0) {
        $invoiceKindColumn = automation_has_dealer_invoice_kind() ? ', invoice_kind' : '';
        $invoice = one(
            "SELECT invoice_number, billing_period{$invoiceKindColumn} FROM dealer_invoices WHERE id = ? AND dealer_id = ?",
            [$dealerInvoiceId, $dealerId]
        );
        if (!$invoice) return $type;

        $number = (string)$invoice['invoice_number'];
        if (strncmp($number, 'DMS-', 4) === 0) return 'manual_period';
        $invoiceKind = (string)($invoice['invoice_kind'] ?? '');
        if (in_array($invoiceKind, ['portal','manual_period'], true)) return $invoiceKind;
        if (empty($invoice['billing_period'])) return $type;
        return strncmp($number, 'DIM-', 4) === 0 ? 'manual_period' : 'portal';
    }

    if ((int)($job['bill_id'] ?? 0) > 0) return 'customer';
    if ((int)($job['ledger_id'] ?? 0) > 0 && $dealerId > 0) return 'dealer';
    return $type;
}

function automation_create_manual_supplement_invoice(array $dealer, string $period, array $increments): array {
    $dealerId = (int)$dealer['id'];
    $prefix = 'DMS-' . str_replace('-', '', $period) . '-' . str_pad((string)$dealerId, 8, '0', STR_PAD_LEFT) . '-';
    $sequence = (int)val(
        "SELECT COUNT(*) FROM dealer_invoices WHERE dealer_id = ? AND invoice_number LIKE ?",
        [$dealerId, $prefix . '%']
    ) + 1;
    $invoiceNumber = $prefix . str_pad((string)$sequence, 4, '0', STR_PAD_LEFT);
    $settingsSnapshot = settings();
    $totalQuantity = 0;
    $grandTotal = 0.0;
    foreach ($increments as $item) {
        $totalQuantity += (int)$item['quantity'];
        $grandTotal += (int)$item['quantity'] * (float)$item['rate'];
    }

    $invoiceKindParts = automation_dealer_invoice_kind_insert_parts('legacy');
    q("INSERT INTO dealer_invoices
       (invoice_number, dealer_id, invoice_date, billing_period{$invoiceKindParts['column']}, dealer_name_snapshot,
        dealer_code_snapshot, dealer_phone_snapshot, dealer_cnic_snapshot, dealer_area_snapshot,
        company_name_snapshot, company_phone_snapshot, company_address_snapshot, currency_snapshot,
        total_quantity, grand_total)
       VALUES (?, ?, ?, NULL{$invoiceKindParts['value']}, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
      [$invoiceNumber, $dealerId, today(), $dealer['name'], $dealer['code'], $dealer['phone'], $dealer['cnic'], $dealer['area'],
       $settingsSnapshot['company_name'], $settingsSnapshot['company_phone'], $settingsSnapshot['company_address'],
       $settingsSnapshot['currency'], $totalQuantity, number_format($grandTotal, 2, '.', '')]);
    $invoiceId = (int)db()->lastInsertId();
    foreach ($increments as $item) {
        q("INSERT INTO dealer_invoice_items
           (invoice_id, package_id, package_name_snapshot, quantity, wholesale_rate_snapshot, package_total_snapshot)
           VALUES (?, ?, ?, ?, ?, ?)",
          [$invoiceId, $item['package_id'], $item['package_name'], $item['quantity'],
           number_format($item['rate'], 2, '.', ''), number_format($item['quantity'] * $item['rate'], 2, '.', '')]);
    }
    automation_enqueue_manual_period(
        'dealer-manual-supplement:' . $dealerId . ':' . $period . ':' . $invoiceId,
        $dealerId,
        $invoiceId
    );
    return one("SELECT * FROM dealer_invoices WHERE id = ?", [$invoiceId]);
}

/** Adds only allocation quantity above all manual quantities already snapshotted. */
function automation_generate_manual_period_invoice(int $dealerId): ?array {
    $pdo = null;
    $operation = 'open_database_connection';
    try {
        $pdo = db();
        $operation = 'begin_transaction';
        $pdo->beginTransaction();
        $operation = 'inspect_invoice_snapshot_columns';
        $snapshotColumns = automation_dealer_invoice_snapshot_columns();
        $operation = 'lock_manual_dealer';
        $dealer = one("SELECT id, name, code, phone, cnic, area, billing_model FROM dealers WHERE id = ? FOR UPDATE", [$dealerId]);
        if (!$dealer || $dealer['billing_model'] !== 'manual') { $pdo->rollBack(); return null; }
        $period = date('Y-m');
        $periodStart = $period . '-01 00:00:00';
        $operation = 'load_current_month_invoice';
        $manualInvoiceFilter = automation_dealer_invoice_kind_filter('manual_period', 'd');
        $invoice = one(
            "SELECT * FROM dealer_invoices d
             WHERE d.dealer_id = ? AND d.billing_period = ? AND {$manualInvoiceFilter} FOR UPDATE",
            [$dealerId, $period]
        );
        $operation = 'lock_invoice_delivery_status';
        $invoiceDeliveries = $invoice ? all(
            "SELECT id, status FROM invoice_automation_deliveries
             WHERE dealer_id = ? AND dealer_invoice_id = ? AND invoice_type = 'manual_period'
             ORDER BY id FOR UPDATE",
            [$dealerId, (int)$invoice['id']]
        ) : [];
        $alreadySent = null;
        foreach ($invoiceDeliveries as $delivery) {
            if (in_array($delivery['status'], ['sending', 'sent'], true)) {
                $alreadySent = $delivery;
                break;
            }
        }
        if ($invoice && !$alreadySent) {
            $operation = 'check_invoice_message_history';
            $alreadySent = one(
                "SELECT id FROM messages
                 WHERE kind IN ('dealer_invoice','automated_invoice') AND status = 'sent' AND body LIKE ? LIMIT 1",
                ['%' . $invoice['invoice_number'] . '%']
            );
        }
        $operation = 'load_current_manual_allocations';
        $packages = automation_dealer_packages($dealerId, false);
        $operation = 'load_dealer_invoice_ledger';
        $ledger = one("SELECT id FROM dealer_invoice_ledgers WHERE dealer_id = ? FOR UPDATE", [$dealerId]);
        $saved = [];
        if ($ledger) {
            $operation = 'load_ledger_quantities';
            foreach (all("SELECT package_id, package_name_snapshot, SUM(quantity) AS quantity
                          FROM dealer_invoice_ledger_items WHERE ledger_id = ? GROUP BY package_id, package_name_snapshot", [(int)$ledger['id']]) as $row) {
                $key = $row['package_id'] !== null ? 'id:' . (int)$row['package_id'] : 'name:' . strtolower(trim($row['package_name_snapshot']));
                $saved[$key] = ($saved[$key] ?? 0) + (int)$row['quantity'];
            }
        } else {
            $operation = 'load_legacy_invoice_quantities';
            $legacyKindFilter = automation_dealer_invoice_kind_filter('legacy', 'd');
            $legacy = one("SELECT d.id FROM dealer_invoices d
                           WHERE d.dealer_id = ? AND d.billing_period IS NULL AND {$legacyKindFilter}
                             AND d.invoice_number NOT LIKE 'DMS-%'
                           ORDER BY d.invoice_date DESC, d.created_at DESC, d.id DESC LIMIT 1", [$dealerId]);
            if ($legacy) foreach (all("SELECT package_id, package_name_snapshot, SUM(quantity) AS quantity
                                      FROM dealer_invoice_items WHERE invoice_id = ?
                                      GROUP BY package_id, package_name_snapshot", [(int)$legacy['id']]) as $row) {
                $key = $row['package_id'] !== null ? 'id:' . (int)$row['package_id'] : 'name:' . strtolower(trim($row['package_name_snapshot']));
                $saved[$key] = ($saved[$key] ?? 0) + (int)$row['quantity'];
            }
        }
        $operation = 'load_monthly_invoice_quantities';
        $savedManualPeriodFilter = automation_dealer_invoice_kind_filter('manual_period', 'd');
        foreach (all("SELECT i.package_id, i.package_name_snapshot, SUM(i.quantity) AS quantity
                      FROM dealer_invoices d JOIN dealer_invoice_items i ON i.invoice_id = d.id
                      WHERE d.dealer_id = ? AND d.billing_period IS NOT NULL AND {$savedManualPeriodFilter}
                      GROUP BY i.package_id, i.package_name_snapshot", [$dealerId]) as $row) {
            $key = $row['package_id'] !== null ? 'id:' . (int)$row['package_id'] : 'name:' . strtolower(trim($row['package_name_snapshot']));
            $saved[$key] = ($saved[$key] ?? 0) + (int)$row['quantity'];
        }
        $operation = 'load_supplement_invoice_quantities';
        foreach (automation_manual_supplement_quantities($dealerId) as $key => $quantity) {
            $saved[$key] = ($saved[$key] ?? 0) + $quantity;
        }

        $increments = automation_manual_increment_items($packages, $saved);
        if ($invoice) {
            if ($alreadySent) {
                if ($increments) {
                    $operation = 'create_charges_only_supplement';
                    $supplement = automation_create_manual_supplement_invoice($dealer, $period, $increments);
                    $operation = 'commit_supplement_invoice';
                    $pdo->commit();
                    return $supplement;
                }
                $operation = 'commit_unchanged_delivered_invoice';
                $pdo->commit();
                $operation = 'reload_delivered_monthly_invoice';
                return one("SELECT * FROM dealer_invoices WHERE id = ?", [(int)$invoice['id']]);
            }
        }
        $operation = 'calculate_monthly_opening_balance';
        $opening = $invoice && array_key_exists('opening_balance_snapshot', $invoice)
            ? (float)$invoice['opening_balance_snapshot']
            : automation_manual_opening_balance($dealerId, $periodStart);
        $isNewInvoice = !$invoice;
        // A month with a carried balance still gets an invoice, even if no new allocation was added.
        if (!$increments && $opening <= 0 && !$invoice) { $pdo->rollBack(); return null; }
        $operation = 'load_company_invoice_settings';
        $settingsSnapshot = settings();
        if (!$invoice) {
            $number = 'DIM-' . str_replace('-', '', $period) . '-' . str_pad((string)$dealerId, 8, '0', STR_PAD_LEFT);
            $operation = 'insert_monthly_invoice';
            $invoiceKindParts = automation_dealer_invoice_kind_insert_parts('manual_period');
            $openingBalanceColumn = $snapshotColumns['opening_balance_snapshot'] ? ', opening_balance_snapshot' : '';
            $openingBalanceValue = $snapshotColumns['opening_balance_snapshot'] ? ', ?' : '';
            $invoiceValues = [
                $number, $dealerId, today(), $period, $dealer['name'], $dealer['code'], $dealer['phone'],
                $dealer['cnic'], $dealer['area'], $settingsSnapshot['company_name'],
                $settingsSnapshot['company_phone'], $settingsSnapshot['company_address'],
                $settingsSnapshot['currency'],
            ];
            if ($snapshotColumns['opening_balance_snapshot']) {
                $invoiceValues[] = number_format($opening, 2, '.', '');
            }
            q("INSERT INTO dealer_invoices
               (invoice_number, dealer_id, invoice_date, billing_period{$invoiceKindParts['column']}, dealer_name_snapshot,
                dealer_code_snapshot, dealer_phone_snapshot, dealer_cnic_snapshot, dealer_area_snapshot,
                company_name_snapshot, company_phone_snapshot, company_address_snapshot, currency_snapshot{$openingBalanceColumn})
               VALUES (?, ?, ?, ?{$invoiceKindParts['value']}, ?, ?, ?, ?, ?, ?, ?, ?, ?{$openingBalanceValue})",
              $invoiceValues);
            $operation = 'reload_monthly_invoice';
            $invoice = one(
                "SELECT * FROM dealer_invoices d
                 WHERE d.dealer_id = ? AND d.billing_period = ? AND " . automation_dealer_invoice_kind_filter('manual_period', 'd'),
                [$dealerId, $period]
            );
        }
        $invoiceId = (int)$invoice['id'];
        $operation = 'insert_allocation_delta_items';
        foreach ($increments as $item) q(
            "INSERT INTO dealer_invoice_items (invoice_id, package_id, package_name_snapshot, quantity, wholesale_rate_snapshot, package_total_snapshot)
             VALUES (?, ?, ?, ?, ?, ?)",
            [$invoiceId, $item['package_id'], $item['package_name'], $item['quantity'], number_format($item['rate'], 2, '.', ''), number_format($item['quantity'] * $item['rate'], 2, '.', '')]
        );
        $operation = 'calculate_monthly_invoice_totals';
        $totals = one("SELECT COALESCE(SUM(quantity),0) AS quantity, COALESCE(SUM(package_total_snapshot),0) AS charges
                       FROM dealer_invoice_items WHERE invoice_id = ?", [$invoiceId]);
        $operation = 'calculate_period_payment_snapshot';
        $periodPayments = automation_manual_period_payments($dealerId, $periodStart);
        $opening = $invoice && array_key_exists('opening_balance_snapshot', $invoice)
            ? (float)$invoice['opening_balance_snapshot']
            : automation_manual_opening_balance($dealerId, $periodStart);
        $totalPayable = max(0, $opening + (float)$totals['charges']);
        $remaining = max(0, $totalPayable - $periodPayments);
        $operation = 'update_pending_monthly_invoice';
        $manualInvoiceFilter = automation_dealer_invoice_kind_filter('manual_period');
        $updateFields = ['total_quantity = ?', 'grand_total = ?'];
        $updateValues = [(int)$totals['quantity'], number_format((float)$totals['charges'], 2, '.', '')];
        foreach ([
            'total_payable_snapshot' => $totalPayable,
            'payments_received_snapshot' => $periodPayments,
            'remaining_balance_snapshot' => $remaining,
        ] as $column => $value) {
            if (!$snapshotColumns[$column]) continue;
            $updateFields[] = "{$column} = ?";
            $updateValues[] = number_format($value, 2, '.', '');
        }
        $updateValues[] = $invoiceId;
        q("UPDATE dealer_invoices SET " . implode(', ', $updateFields) . " WHERE id = ? AND {$manualInvoiceFilter}", $updateValues);
        if ($increments || $isNewInvoice) {
            $operation = 'enqueue_monthly_invoice_delivery';
            $lastItemId = (int)val("SELECT COALESCE(MAX(id),0) FROM dealer_invoice_items WHERE invoice_id = ?", [$invoiceId]);
            automation_enqueue_manual_period('dealer-manual-period:' . $dealerId . ':' . $period . ':' . $lastItemId, $dealerId, $invoiceId);
        }
        $operation = 'commit_monthly_invoice_update';
        $pdo->commit();
        $operation = 'reload_monthly_invoice_after_commit';
        return one("SELECT * FROM dealer_invoices WHERE id = ?", [$invoiceId]);
    } catch (Throwable $e) {
        if ($pdo instanceof PDO && $pdo->inTransaction()) {
            try {
                $pdo->rollBack();
            } catch (Throwable $rollbackError) {
                error_log('Manual allocation invoice rollback failed: ' . $rollbackError->getMessage());
            }
        }
        automation_log_manual_invoice_failure($e, $operation);
        throw $e;
    }
}

/** Creates one immutable portal dealer invoice per calendar billing month. */
function automation_generate_portal_invoice(int $dealerId, string $period, ?bool &$created = null): ?array {
    $created = false;
    $pdo = db(); $pdo->beginTransaction();
    try {
        $dealer = one("SELECT id, name, code, phone, cnic, area FROM dealers WHERE id = ? AND billing_model = 'portal' FOR UPDATE", [$dealerId]);
        if (!$dealer) { $pdo->rollBack(); return null; }
        $portalInvoiceFilter = automation_dealer_invoice_kind_filter('portal', 'd');
        $existing = one(
            "SELECT * FROM dealer_invoices d WHERE d.dealer_id = ? AND d.billing_period = ? AND {$portalInvoiceFilter} FOR UPDATE",
            [$dealerId, $period]
        );
        // The invoice may have been saved manually, or queue insertion may have failed
        // after invoice commit. Return it so the scheduled run can still enqueue delivery.
        if ($existing) { $pdo->commit(); return $existing; }
        $packages = automation_dealer_packages($dealerId, true);
        if (!$packages) { $pdo->rollBack(); return null; }
        $s = settings(); $number = 'DIP-' . str_replace('-', '', $period) . '-' . str_pad((string)$dealerId, 8, '0', STR_PAD_LEFT);
        $quantity = 0; $total = 0.0;
        foreach ($packages as $pkg) { $quantity += (int)$pkg['quantity']; $total += (int)$pkg['quantity'] * (float)$pkg['custom_rate']; }
        $invoiceKindParts = automation_dealer_invoice_kind_insert_parts('portal');
        q("INSERT INTO dealer_invoices (invoice_number, dealer_id, invoice_date, billing_period{$invoiceKindParts['column']}, dealer_name_snapshot, dealer_code_snapshot, dealer_phone_snapshot, dealer_cnic_snapshot, dealer_area_snapshot, company_name_snapshot, company_phone_snapshot, company_address_snapshot, currency_snapshot, total_quantity, grand_total) VALUES (?, ?, ?, ?{$invoiceKindParts['value']}, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
          [$number, $dealerId, today(), $period, $dealer['name'], $dealer['code'], $dealer['phone'], $dealer['cnic'], $dealer['area'], $s['company_name'], $s['company_phone'], $s['company_address'], $s['currency'], $quantity, number_format($total, 2, '.', '')]);
        $id = (int)$pdo->lastInsertId();
        foreach ($packages as $pkg) q("INSERT INTO dealer_invoice_items (invoice_id, package_id, package_name_snapshot, quantity, wholesale_rate_snapshot, package_total_snapshot) VALUES (?, ?, ?, ?, ?, ?)",
          [$id, (int)$pkg['package_id'], $pkg['package_name'], (int)$pkg['quantity'], number_format((float)$pkg['custom_rate'], 2, '.', ''), number_format((int)$pkg['quantity'] * (float)$pkg['custom_rate'], 2, '.', '')]);
        $pdo->commit(); $created = true; return one("SELECT * FROM dealer_invoices WHERE id = ?", [$id]);
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}

function automation_pdf(array $lines): string {
    $escape = static function (string $value): string {
        $value = preg_replace('/[\r\n\t]+/', ' ', $value);
        if (function_exists('iconv')) { $converted = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value); if ($converted !== false) $value = $converted; }
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], preg_replace('/[^\x20-\x7E]/', '?', $value));
    };
    $stream = "BT\n/F1 10 Tf\n48 790 Td\n";
    foreach ($lines as $index => $line) {
        if ($index === 0) $stream .= "/F1 18 Tf\n(" . $escape((string)$line) . ") Tj\n/F1 10 Tf\n0 -30 Td\n";
        else $stream .= '(' . $escape((string)$line) . ") Tj\n0 -17 Td\n";
    }
    $stream .= "ET\n";
    $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
                3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
                4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
                5 => '<< /Length ' . strlen($stream) . ">>\nstream\n" . $stream . 'endstream'];
    $pdf = "%PDF-1.4\n"; $offsets = [0];
    foreach ($objects as $id => $obj) { $offsets[$id] = strlen($pdf); $pdf .= "$id 0 obj\n$obj\nendobj\n"; }
    $xref = strlen($pdf); $pdf .= "xref\n0 6\n0000000000 65535 f \n";
    for ($id = 1; $id <= 5; $id++) $pdf .= sprintf("%010d 00000 n \n", $offsets[$id]);
    return $pdf . "trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n$xref\n%%EOF";
}

function automation_dealer_pdf(array $invoice): string {
    $items = all("SELECT package_name_snapshot, quantity, wholesale_rate_snapshot, package_total_snapshot
                  FROM dealer_invoice_ledger_items WHERE ledger_id = ? ORDER BY id", [(int)$invoice['id']]);
    return dealer_invoice_pdf_bytes($invoice, $items);
}

function automation_customer_pdf(array $bill): string {
    return automation_pdf([
        settings()['company_name'], 'CUSTOMER INVOICE ' . bill_no($bill['id']),
        'Issue date: ' . date('Y-m-d', strtotime($bill['created_at'])),
        'Due date: ' . ($bill['due_date'] ?: '-'),
        'Customer: ' . $bill['customer_name'], 'Customer ID: ' . ($bill['user_id'] ?: $bill['customer_id']),
        'Package: ' . ($bill['package_name'] ?: '-'),
        'Billing period: ' . ($bill['bill_month'] ?: '-') . ' (' . ($bill['period_from'] ?: '-') . ' to ' . ($bill['period_to'] ?: '-') . ')',
        'Amount due: ' . settings()['currency'] . ' ' . number_format((float)$bill['amount'], 2),
    ]);
}

function automation_enqueue(string $key, string $type, ?int $billId, ?int $dealerId, ?int $ledgerId, ?int $dealerInvoiceId = null): void {
    q("INSERT INTO invoice_automation_deliveries (automation_key, invoice_type, bill_id, dealer_id, ledger_id, dealer_invoice_id, status)
       VALUES (?, ?, ?, ?, ?, ?, 'pending') ON DUPLICATE KEY UPDATE automation_key = VALUES(automation_key)",
      [$key, $type, $billId, $dealerId, $ledgerId, $dealerInvoiceId]);
}

/** Keep one retryable cumulative-ledger document per manual dealer at a time. */
function automation_enqueue_manual(string $key, int $dealerId, int $ledgerId): void {
    $pending = one("SELECT id FROM invoice_automation_deliveries
                    WHERE invoice_type = 'dealer' AND dealer_id = ? AND ledger_id = ?
                      AND status IN ('pending','failed')
                    ORDER BY id LIMIT 1 FOR UPDATE", [$dealerId, $ledgerId]);
    if ($pending) {
        q("UPDATE invoice_automation_deliveries
           SET automation_key = ?, status = 'pending', attempts = 0, next_attempt_at = NULL,
               last_error = NULL
           WHERE id = ?", [$key, (int)$pending['id']]);
        return;
    }
    automation_enqueue($key, 'dealer', null, $dealerId, $ledgerId);
}

function automation_generate_customers(string $mode, string $month, ?int $onlyCustomerId = null): array {
    $args = [];
    $where = "c.status = 'active' AND c.package_id IS NOT NULL AND (c.dealer_id IS NULL OR dpr.selling_price IS NOT NULL)";
    if ($mode === 'expiry') { $where .= ' AND DATE(c.expiry_date) = ?'; $args[] = today(); }
    if ($onlyCustomerId !== null) { $where .= ' AND c.id = ?'; $args[] = $onlyCustomerId; }
    $customers = all("SELECT c.*, p.name AS package_name,
                        CASE WHEN c.dealer_id IS NULL THEN p.price ELSE dpr.selling_price END AS invoice_price
                      FROM customers c JOIN packages p ON p.id = c.package_id
                      LEFT JOIN dealer_package_rates dpr ON dpr.dealer_id = c.dealer_id AND dpr.package_id = c.package_id
                      WHERE {$where} ORDER BY c.id", $args);
    $made = 0; $skipped = 0; $errors = 0;
    foreach ($customers as $c) {
        $pdo = db(); $pdo->beginTransaction();
        try {
            $locked = one("SELECT c.*, p.name AS package_name,
                              CASE WHEN c.dealer_id IS NULL THEN p.price ELSE dpr.selling_price END AS invoice_price
                           FROM customers c JOIN packages p ON p.id = c.package_id
                           LEFT JOIN dealer_package_rates dpr ON dpr.dealer_id = c.dealer_id AND dpr.package_id = c.package_id
                           WHERE c.id = ? FOR UPDATE", [(int)$c['id']]);
            if (!$locked || $locked['status'] !== 'active' || $locked['invoice_price'] === null || (float)$locked['invoice_price'] < 0) { $pdo->rollBack(); $skipped++; continue; }
            if ($mode === 'expiry' && (!$locked['expiry_date'] || substr($locked['expiry_date'], 0, 10) !== today())) { $pdo->rollBack(); $skipped++; continue; }
            $billMonth = $month;
            if ($mode === 'expiry') $billMonth = date('Y-m', strtotime(add_month($locked['expiry_date'], 1)));
            $already = one("SELECT id FROM bills WHERE customer_id = ? AND bill_month = ? AND COALESCE(package_name,'') <> ? LIMIT 1", [(int)$c['id'], $billMonth, 'Purana baqaya']);
            if ($already) { $pdo->rollBack(); $skipped++; continue; }
            $registry = one("SELECT id FROM invoice_automation_deliveries WHERE automation_key = ?", ['customer:' . (int)$c['id'] . ':' . $billMonth]);
            if ($registry) { $pdo->rollBack(); $skipped++; continue; }
            if ($mode === 'expiry') {
                $from = $locked['expiry_date']; $to = add_month($from, 1); $due = substr($from, 0, 10);
            } else {
                $from = $billMonth . '-01 00:00:00'; $to = date('Y-m-t', strtotime($from)) . ' 23:59:59'; $due = substr($from, 0, 10);
            }
            $billId = create_bill($locked, (float)$locked['invoice_price'], $from, $to, 'Automated customer invoice', $billMonth);
            q("INSERT INTO invoice_automation_deliveries (automation_key, invoice_type, bill_id, status, due_date)
               VALUES (?, 'customer', ?, 'pending', ?)", ['customer:' . (int)$c['id'] . ':' . $billMonth, $billId, $due]);
            $pdo->commit(); $made++;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Automated customer invoice generation failed for record ' . (int)$c['id'] . ': ' . $e->getMessage());
            $skipped++; $errors++;
        }
    }
    return ['generated' => $made, 'skipped' => $skipped, 'errors' => $errors];
}

function automation_deliver_pending(int $limit = 50, ?int $dealerInvoiceId = null, ?int $dealerId = null, ?int $deliveryId = null): array {
    $summary = ['sent' => 0, 'failed' => 0, 'unsupported' => 0, 'pending' => 0];
    $jobFilter = '';
    $jobArgs = [];
    if ($dealerInvoiceId !== null || $dealerId !== null) {
        if ($dealerInvoiceId === null || $dealerInvoiceId < 1 || $dealerId === null || $dealerId < 1) {
            throw new InvalidArgumentException('A valid dealer and invoice are required for targeted delivery.');
        }
        $jobFilter = " AND invoice_type = 'manual_period' AND dealer_invoice_id = ? AND dealer_id = ?";
        $jobArgs = [$dealerInvoiceId, $dealerId];
    }
    if ($deliveryId !== null) {
        if ($deliveryId < 1) throw new InvalidArgumentException('A valid delivery ID is required for targeted retry.');
        $jobFilter .= ' AND id = ?';
        $jobArgs[] = $deliveryId;
    }
    $jobs = all("SELECT * FROM invoice_automation_deliveries
                 WHERE status IN ('pending','failed') AND attempts < 5 AND (next_attempt_at IS NULL OR next_attempt_at <= NOW())
                 {$jobFilter} ORDER BY id LIMIT " . max(1, min(100, $limit)), $jobArgs);
    foreach ($jobs as $job) {
        $claim = q("UPDATE invoice_automation_deliveries SET status = 'sending', attempts = attempts + 1, last_attempt_at = NOW()
                    WHERE id = ? AND status IN ('pending','failed')", [(int)$job['id']]);
        if ($claim->rowCount() !== 1) continue;
        try {
            $jobType = automation_resolve_delivery_type($job);
            $s = settings();
            if ($jobType === 'manual_period') {
                $manualInvoiceFilter = automation_dealer_invoice_kind_filter('manual_period', 'di');
                $legacySupplementFilter = automation_dealer_invoice_kind_filter('legacy', 'di');
                $queuedInvoice = one(
                    "SELECT di.invoice_number FROM dealer_invoices di WHERE di.id = ? AND di.dealer_id = ?
                     AND (({$manualInvoiceFilter}) OR ({$legacySupplementFilter} AND di.invoice_number LIKE 'DMS-%'))",
                    [(int)$job['dealer_invoice_id'], (int)$job['dealer_id']]
                );
                if ($queuedInvoice && one(
                    "SELECT id FROM messages
                     WHERE kind IN ('dealer_invoice','automated_invoice') AND status = 'sent' AND body LIKE ? LIMIT 1",
                    ['%' . $queuedInvoice['invoice_number'] . '%']
                )) {
                    q("UPDATE invoice_automation_deliveries SET status = 'sent',
                         delivered_at = COALESCE(delivered_at, NOW()), last_error = NULL, next_attempt_at = NULL
                       WHERE id = ?", [(int)$job['id']]);
                    $summary['sent']++;
                    continue;
                }
            }
            if ($jobType === 'customer') {
                $bill = one("SELECT b.*, c.name AS customer_name, c.user_id, c.phone, c.dealer_id
                             FROM bills b JOIN customers c ON c.id = b.customer_id WHERE b.id = ?", [(int)$job['bill_id']]);
                if (!$bill) throw new RuntimeException('The linked customer bill no longer exists.');
                $bill['due_date'] = $job['due_date'];
                $pdf = automation_customer_pdf($bill);
                $phone = (string)$bill['phone'];
                $account = !empty($bill['dealer_id']) ? 'dealer-' . (int)$bill['dealer_id'] : 'system';
                $caption = 'Customer invoice ' . bill_no($bill['id']) . ' · ' . $s['currency'] . ' ' . number_format((float)$bill['amount'], 2);
            } else {
                $portal = $jobType === 'portal';
                $manualPeriod = $jobType === 'manual_period';
                $portalInvoiceFilter = automation_dealer_invoice_kind_filter('portal', 'di');
                $manualInvoiceFilter = automation_dealer_invoice_kind_filter('manual_period', 'di');
                $legacySupplementFilter = automation_dealer_invoice_kind_filter('legacy', 'di');
                $invoice = $portal
                    ? one("SELECT * FROM dealer_invoices di WHERE di.id = ? AND di.dealer_id = ? AND {$portalInvoiceFilter}", [(int)$job['dealer_invoice_id'], (int)$job['dealer_id']])
                    : ($manualPeriod
                        ? one("SELECT * FROM dealer_invoices di
                               WHERE di.id = ? AND di.dealer_id = ? AND (
                                 {$manualInvoiceFilter}
                                 OR ({$legacySupplementFilter} AND di.invoice_number LIKE 'DMS-%')
                               )", [(int)$job['dealer_invoice_id'], (int)$job['dealer_id']])
                        : one("SELECT * FROM dealer_invoice_ledgers WHERE id = ? AND dealer_id = ?", [(int)$job['ledger_id'], (int)$job['dealer_id']]));
                if (!$invoice) throw new RuntimeException('The linked dealer invoice no longer exists.');
                $manualSupplement = $manualPeriod && strncmp((string)$invoice['invoice_number'], 'DMS-', 4) === 0;
                $manualSnapshot = $manualPeriod && !$manualSupplement
                    ? automation_manual_period_snapshot_values($invoice)
                    : [];
                if ($portal || $manualPeriod) {
                    $pdfItems = all("SELECT * FROM dealer_invoice_items WHERE invoice_id = ? ORDER BY id", [(int)$invoice['id']]);
                    $pdf = dealer_invoice_pdf_bytes($invoice, $pdfItems);
                } else $pdf = automation_dealer_pdf($invoice);
                $phone = (string)$invoice['dealer_phone_snapshot']; $account = 'system';
                $captionAmount = $manualPeriod && !$manualSupplement
                    ? $manualSnapshot['total_payable_snapshot']
                    : (float)$invoice['grand_total'];
                $caption = ($manualSupplement ? 'Supplemental dealer invoice ' : 'Dealer invoice ') . $invoice['invoice_number'] . ' · ' . $invoice['currency_snapshot'] . ' ' . number_format($captionAmount, 2);
            }
            $provider = wa_provider_for_account($s, $account);
            if ($provider !== 'baileys') {
                q("UPDATE invoice_automation_deliveries SET status = 'unsupported', last_error = ?, next_attempt_at = NULL WHERE id = ?",
                  ['Configured provider does not support PDF document delivery; Baileys bridge is required.', (int)$job['id']]);
                $summary['unsupported']++; continue;
            }
            if (!wa_configured($s, null, $account)) throw new RuntimeException('WhatsApp document account is not connected.');
            $filename = $jobType === 'customer' ? 'customer-invoice-' . (int)$job['bill_id'] . '.pdf' : preg_replace('/[^A-Za-z0-9._-]/', '-', $invoice['invoice_number']) . '.pdf';
            [$ok, $info] = wa_send_document($s, $phone, $pdf, $filename, $caption, $account);
            q("INSERT INTO messages (customer_name, phone, kind, body, status, response) VALUES (?, ?, 'automated_invoice', ?, ?, ?)",
              [$jobType === 'customer' ? $bill['customer_name'] : '(dealer invoice) ' . $invoice['dealer_name_snapshot'], $phone, $caption, $ok ? 'sent' : 'failed', $info]);
            if ($ok) {
                q("UPDATE invoice_automation_deliveries SET status = 'sent', delivered_at = NOW(), last_error = NULL WHERE id = ?", [(int)$job['id']]);
                $summary['sent']++;
            } else {
                q("UPDATE invoice_automation_deliveries SET status = 'failed', last_error = ?, next_attempt_at = DATE_ADD(NOW(), INTERVAL 30 MINUTE) WHERE id = ?", [mb_substr($info, 0, 1000), (int)$job['id']]);
                $summary['failed']++;
            }
        } catch (Throwable $e) {
            q("UPDATE invoice_automation_deliveries SET status = 'failed', last_error = ?, next_attempt_at = DATE_ADD(NOW(), INTERVAL 30 MINUTE) WHERE id = ?",
              [mb_substr($e->getMessage(), 0, 1000), (int)$job['id']]);
            error_log('Automated invoice delivery failed for job ' . (int)$job['id'] . ': ' . $e->getMessage());
            $summary['failed']++;
        }
    }
    if ($dealerInvoiceId === null) {
        $summary['pending'] = (int)val("SELECT COUNT(*) FROM invoice_automation_deliveries WHERE status IN ('pending','sending')");
    } else {
        $summary['pending'] = (int)val(
            "SELECT COUNT(*) FROM invoice_automation_deliveries
             WHERE status IN ('pending','sending') AND invoice_type = 'manual_period'
               AND dealer_invoice_id = ? AND dealer_id = ?",
            [$dealerInvoiceId, $dealerId]
        );
    }
    return $summary;
}

function automation_deliver_manual_invoice_now(array $invoice): array {
    $invoiceId = (int)($invoice['id'] ?? 0);
    $dealerId = (int)($invoice['dealer_id'] ?? 0);
    if ($invoiceId < 1 || $dealerId < 1) {
        throw new InvalidArgumentException('The saved manual invoice is missing its dealer or invoice ID.');
    }
    return automation_deliver_pending(1, $invoiceId, $dealerId);
}

function automation_run(bool $force = false, bool $retryFailures = false): array {
    $s = invoice_automation_settings();
    $todayDate = today(); $month = date('Y-m');
    $result = ['dealer_generated' => 0, 'customer_generated' => 0, 'skipped' => 0];
    if ($retryFailures) q("UPDATE invoice_automation_deliveries SET status = 'pending', attempts = 0, next_attempt_at = NULL WHERE status = 'failed'");
    // Keep undelivered monthly invoices current, invoice delivered deltas separately, and carry balances monthly.
    // Allocation saves use the same idempotent generator; this runner recovers missed saves.
    foreach (all("SELECT id FROM dealers WHERE billing_model = 'manual' ORDER BY id") as $dealer) {
        try {
            $invoice = automation_generate_manual_period_invoice((int)$dealer['id']);
            if ($invoice) $result['dealer_generated']++;
        } catch (Throwable $e) {
            $result['skipped']++;
            error_log('Manual allocation invoice automation failed for dealer ' . (int)$dealer['id'] . ': ' . $e->getMessage());
        }
    }

    // Global portal day overrides saved per-dealer days; Manual Allocation remains separate.
    foreach (all("SELECT id, billing_model, portal_invoice_day FROM dealers WHERE billing_model = 'portal' ORDER BY id") as $dealer) {
        $invoiceDay = automation_portal_invoice_schedule_day($dealer, $s);
        if (!automation_portal_invoice_is_due($invoiceDay, $force)) continue;
        try {
            $portalCreated = false;
            $invoice = automation_generate_portal_invoice((int)$dealer['id'], $month, $portalCreated);
            if (!$invoice) continue;
            automation_enqueue('dealer-portal:' . (int)$dealer['id'] . ':' . $month, 'portal', null, (int)$dealer['id'], null, (int)$invoice['id']);
            if ($portalCreated) $result['dealer_generated']++;
        } catch (Throwable $e) {
            $result['skipped']++;
            error_log('Portal dealer invoice automation failed for dealer ' . (int)$dealer['id'] . ': ' . $e->getMessage());
        }
    }
    if ($s['auto_customer_invoices'] === '1' || $force) {
        $mode = in_array($s['customer_invoice_mode'], ['fixed','expiry'], true) ? $s['customer_invoice_mode'] : 'fixed';
        if ($mode === 'fixed' && ($force || (int)date('j') >= (int)$s['customer_invoice_day']) && ($force || $s['last_customer_invoice_run'] !== $month)) {
            $targetMonth = date('Y-m', strtotime('first day of next month'));
            $r = automation_generate_customers('fixed', $targetMonth);
            $result['customer_generated'] += $r['generated']; $result['skipped'] += $r['skipped'];
            if (!$r['errors']) set_setting('last_customer_invoice_run', $month);
        } elseif ($mode === 'expiry' && ($force || $s['last_customer_invoice_run'] !== $todayDate)) {
            $r = automation_generate_customers('expiry', date('Y-m', strtotime('first day of next month')));
            $result['customer_generated'] += $r['generated']; $result['skipped'] += $r['skipped'];
            if (!$r['errors']) set_setting('last_customer_invoice_run', $todayDate);
        }
    }
    $result['delivery'] = automation_deliver_pending();
    return $result;
}
