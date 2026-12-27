<?php
require __DIR__ . '/lib.php';
require_once __DIR__ . '/invoice_automation.php';
require_once __DIR__ . '/dealer_invoice_pdf.php';
require_login();
require_admin();
check_csrf();

$hasDealerInvoiceKind = column_exists('dealer_invoices', 'invoice_kind');

function dealer_invoice_current_packages(int $dealerId, bool $portalEnabled): array {
    if ($portalEnabled) {
        return all(
            "SELECT dpr.package_id, p.name AS package_name, dpr.custom_rate,
                    COUNT(c.id) AS quantity
             FROM dealer_package_rates dpr
             JOIN packages p ON p.id = dpr.package_id
             LEFT JOIN customers c
               ON c.dealer_id = dpr.dealer_id
              AND c.package_id = dpr.package_id
              AND c.status = 'active'
              AND (c.expiry_date IS NULL OR c.expiry_date >= NOW())
             WHERE dpr.dealer_id = ?
             GROUP BY dpr.package_id, p.name, dpr.custom_rate
             HAVING COUNT(c.id) > 0
             ORDER BY p.name ASC",
            [$dealerId]
        );
    }

    return all(
        "SELECT dpr.package_id, p.name AS package_name, dpr.custom_rate, a.quantity
         FROM dealer_package_allocations a
         JOIN dealer_package_rates dpr
           ON dpr.dealer_id = a.dealer_id AND dpr.package_id = a.package_id
         JOIN packages p ON p.id = a.package_id
         WHERE a.dealer_id = ? AND a.quantity > 0
         ORDER BY p.name ASC",
        [$dealerId]
    );
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'send_invoice') {
    once_check('dealer_invoices.php');
    $invoiceInput = $_POST['invoice_id'] ?? null;
    $invoiceId = is_scalar($invoiceInput) && ctype_digit((string)$invoiceInput) ? (int)$invoiceInput : 0;
    $invoiceType = post('invoice_type');
    if (!in_array($invoiceType, ['legacy', 'ledger', 'portal', 'manual_period'], true)) $invoiceType = 'legacy';
    $invoice = null;
    if ($invoiceId > 0) {
        if ($invoiceType === 'ledger') {
            $invoice = one("SELECT * FROM dealer_invoice_ledgers WHERE id = ?", [$invoiceId]);
        } elseif ($hasDealerInvoiceKind) {
            $invoice = one("SELECT * FROM dealer_invoices WHERE id = ? AND invoice_kind = ?", [$invoiceId, $invoiceType]);
        } else {
            $invoiceTypeFilter = [
                'legacy' => 'billing_period IS NULL',
                'portal' => "billing_period IS NOT NULL AND invoice_number NOT LIKE 'DIM-%'",
                'manual_period' => "billing_period IS NOT NULL AND invoice_number LIKE 'DIM-%'",
            ][$invoiceType];
            $invoice = one("SELECT * FROM dealer_invoices WHERE id = ? AND {$invoiceTypeFilter}", [$invoiceId]);
        }
    }
    if (!$invoice) {
        flash('Select a saved dealer invoice before sending it.', 'error');
        redirect('dealer_invoices.php');
    }

    $recipient = normalize_phone((string)$invoice['dealer_phone_snapshot']);
    $viewParam = $invoiceType === 'ledger' ? 'ledger' : 'invoice';
    $returnUrl = 'dealer_invoices.php?dealer_id=' . (int)$invoice['dealer_id'] . '&' . $viewParam . '=' . $invoiceId;
    if (strlen($recipient) < 10 || strlen($recipient) > 15) {
        flash('This invoice has no valid dealer phone number. Update the dealer contact and generate a new invoice.', 'error');
        redirect($returnUrl);
    }

    $sendSettings = settings();
    if ($sendSettings['wa_provider'] !== 'baileys' || !wa_configured($sendSettings, null, 'system')) {
        flash('Connect the client admin WhatsApp in Settings before sending dealer invoice PDFs.', 'error');
        redirect($returnUrl);
    }

    try {
        $items = $invoiceType === 'ledger'
            ? all("SELECT package_name_snapshot, quantity, wholesale_rate_snapshot, package_total_snapshot,
                          purchase_date AS purchase_date_snapshot
                   FROM dealer_invoice_ledger_items WHERE ledger_id = ? ORDER BY purchase_date, id", [$invoiceId])
            : all("SELECT * FROM dealer_invoice_items WHERE invoice_id = ? ORDER BY id ASC", [$invoiceId]);
        $pdf = dealer_invoice_pdf_bytes($invoice, $items);
    } catch (Throwable $e) {
        error_log('Dealer invoice PDF generation failed before WhatsApp send: ' . $e->getMessage());
        flash('The invoice PDF could not be prepared, so it was not sent.', 'error');
        redirect($returnUrl);
    }

    $filename = preg_replace('/[^A-Za-z0-9._-]/', '-', $invoice['invoice_number']) . '.pdf';
    $caption = 'Dealer invoice ' . $invoice['invoice_number'] . ' · Total: '
        . $invoice['currency_snapshot'] . ' ' . number_format((float)$invoice['grand_total'], 2);
    [$ok, $info] = wa_send_document($sendSettings, $recipient, $pdf, $filename, $caption, 'system');
    q("INSERT INTO messages (customer_name, phone, kind, body, status, response) VALUES (?,?,?,?,?,?)", [
        '(dealer invoice) ' . $invoice['dealer_name_snapshot'],
        $invoice['dealer_phone_snapshot'],
        'dealer_invoice',
        '[PDF invoice ' . $invoice['invoice_number'] . '] ' . $caption,
        $ok ? 'sent' : 'failed',
        $info,
    ]);
    flash($ok ? 'Invoice PDF sent to ' . $invoice['dealer_name_snapshot'] . '.' : 'Invoice PDF was not sent: ' . $info, $ok ? 'success' : 'error');
    redirect($returnUrl);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'generate_invoice') {
    once_check('dealer_invoices.php');
    $dealerInput = $_POST['dealer_id'] ?? null;
    $dealerId = is_scalar($dealerInput) && ctype_digit((string)$dealerInput) ? (int)$dealerInput : 0;
    if ($dealerId < 1) {
        flash('Select a valid dealer before generating an invoice.', 'error');
        redirect('dealer_invoices.php');
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $dealer = one(
            "SELECT id, name, code, phone, cnic, area, billing_model
             FROM dealers WHERE id = ? FOR UPDATE",
            [$dealerId]
        );
        if (!$dealer) {
            $pdo->rollBack();
            flash('The selected dealer was not found. Refresh the page and try again.', 'error');
            redirect('dealer_invoices.php');
        }

        if ($dealer['billing_model'] === 'manual') {
            $pdo->rollBack();
            try {
                $manualInvoice = automation_generate_manual_period_invoice($dealerId);
            } catch (Throwable $e) {
                flash('The manual allocation invoice update failed. Check server diagnostics for the original exception details.', 'error');
                redirect('dealer_invoices.php?dealer_id=' . $dealerId);
            }
            if (!$manualInvoice) {
                flash('No new allocation charges or outstanding balance are due for this month.', 'success');
                redirect('dealer_invoices.php?dealer_id=' . $dealerId);
            }
            flash('Manual allocation invoice updated.', 'success');
            redirect('dealer_invoices.php?dealer_id=' . $dealerId . '&invoice=' . (int)$manualInvoice['id']);
        }

        if ($dealer['billing_model'] === 'portal') {
            $period = date('Y-m');
            $portalPeriodFilter = $hasDealerInvoiceKind
                ? "invoice_kind = 'portal'"
                : "invoice_number NOT LIKE 'DIM-%'";
            $existingPeriodInvoice = one(
                "SELECT * FROM dealer_invoices WHERE dealer_id = ? AND billing_period = ? AND {$portalPeriodFilter} FOR UPDATE",
                [$dealerId, $period]
            );
            if ($existingPeriodInvoice) {
                $pdo->commit();
                flash('The portal invoice for ' . $period . ' already exists. Its saved package counts and rates were kept.', 'success');
                redirect('dealer_invoices.php?dealer_id=' . $dealerId . '&invoice=' . (int)$existingPeriodInvoice['id']);
            }
            $packages = dealer_invoice_current_packages($dealerId, true);
            if (!$packages) {
                $pdo->rollBack();
                flash('No active, unexpired portal customers have an assigned dealer rate for this billing period.', 'error');
                redirect('dealer_invoices.php?dealer_id=' . $dealerId);
            }
            $settingsSnapshot = settings();
            $invoiceNumber = 'DIP-' . str_replace('-', '', $period) . '-' . str_pad((string)$dealerId, 8, '0', STR_PAD_LEFT);
            $totalQuantity = 0; $grandTotal = 0.0;
            foreach ($packages as $pkg) { $totalQuantity += (int)$pkg['quantity']; $grandTotal += (int)$pkg['quantity'] * (float)$pkg['custom_rate']; }
            $invoiceKindColumn = $hasDealerInvoiceKind ? ', invoice_kind' : '';
            $invoiceKindValue = $hasDealerInvoiceKind ? ", 'portal'" : '';
            q("INSERT INTO dealer_invoices (invoice_number, dealer_id, invoice_date, billing_period{$invoiceKindColumn}, dealer_name_snapshot, dealer_code_snapshot, dealer_phone_snapshot, dealer_cnic_snapshot, dealer_area_snapshot, company_name_snapshot, company_phone_snapshot, company_address_snapshot, currency_snapshot, total_quantity, grand_total) VALUES (?, ?, ?, ?{$invoiceKindValue}, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
              [$invoiceNumber, $dealerId, date('Y-m-d'), $period, $dealer['name'], $dealer['code'], $dealer['phone'], $dealer['cnic'], $dealer['area'], $settingsSnapshot['company_name'], $settingsSnapshot['company_phone'], $settingsSnapshot['company_address'], $settingsSnapshot['currency'], $totalQuantity, number_format($grandTotal, 2, '.', '')]);
            $portalInvoiceId = (int)$pdo->lastInsertId();
            foreach ($packages as $pkg) q("INSERT INTO dealer_invoice_items (invoice_id, package_id, package_name_snapshot, quantity, wholesale_rate_snapshot, package_total_snapshot) VALUES (?, ?, ?, ?, ?, ?)",
              [$portalInvoiceId, (int)$pkg['package_id'], $pkg['package_name'], (int)$pkg['quantity'], number_format((float)$pkg['custom_rate'], 2, '.', ''), number_format((int)$pkg['quantity'] * (float)$pkg['custom_rate'], 2, '.', '')]);
            $pdo->commit();
            flash('Portal invoice saved for ' . $period . ' using eligible customer counts and assigned dealer rates.', 'success');
            redirect('dealer_invoices.php?dealer_id=' . $dealerId . '&invoice=' . $portalInvoiceId);
        } else {
            $packages = dealer_invoice_current_packages($dealerId, false);
        }

        $ledger = one("SELECT * FROM dealer_invoice_ledgers WHERE dealer_id = ? FOR UPDATE", [$dealerId]);
        $latestInvoice = null;
        if (!$ledger) {
            $latestInvoice = one(
                "SELECT * FROM dealer_invoices WHERE dealer_id = ? AND billing_period IS NULL
                 ORDER BY invoice_date DESC, id DESC LIMIT 1",
                [$dealerId]
            );
        }
        if (!$ledger && !$latestInvoice && !$packages) {
            $pdo->rollBack();
            flash('There are no packages with a positive quantity for this dealer, so no invoice was generated.', 'error');
            redirect('dealer_invoices.php?dealer_id=' . $dealerId);
        }
        if (!$ledger && $latestInvoice) {
            $legacyQuantities = [];
            $legacyQuantitiesByName = [];
            foreach (all(
                "SELECT package_id, package_name_snapshot, SUM(quantity) AS quantity
                 FROM dealer_invoice_items
                 WHERE invoice_id = ?
                 GROUP BY package_id, package_name_snapshot",
                [(int)$latestInvoice['id']]
            ) as $savedQuantity) {
                if ($savedQuantity['package_id'] !== null) {
                    $legacyQuantities[(int)$savedQuantity['package_id']] =
                        ($legacyQuantities[(int)$savedQuantity['package_id']] ?? 0) + (int)$savedQuantity['quantity'];
                } else {
                    $name = strtolower(trim((string)$savedQuantity['package_name_snapshot']));
                    $legacyQuantitiesByName[$name] =
                        ($legacyQuantitiesByName[$name] ?? 0) + (int)$savedQuantity['quantity'];
                }
            }
            $hasIncrease = false;
            foreach ($packages as $package) {
                $packageId = (int)$package['package_id'];
                $packageName = strtolower(trim((string)$package['package_name']));
                $savedQuantity = $legacyQuantities[$packageId] ?? $legacyQuantitiesByName[$packageName] ?? 0;
                if ((int)$package['quantity'] > $savedQuantity) {
                    $hasIncrease = true;
                    break;
                }
            }
            if (!$hasIncrease) {
                $pdo->rollBack();
                flash('No new package quantities were found. The existing invoice was kept; no duplicate was created.', 'success');
                redirect('dealer_invoices.php?dealer_id=' . $dealerId . '&invoice=' . (int)$latestInvoice['id']);
            }
        }

        $settingsSnapshot = settings();
        $invoiceDate = date('Y-m-d');
        $companyNameSnapshot = $latestInvoice['company_name_snapshot'] ?? $settingsSnapshot['company_name'];
        $companyPhoneSnapshot = $latestInvoice['company_phone_snapshot'] ?? $settingsSnapshot['company_phone'];
        $companyAddressSnapshot = $latestInvoice['company_address_snapshot'] ?? $settingsSnapshot['company_address'];
        $currencySnapshot = $latestInvoice['currency_snapshot'] ?? $settingsSnapshot['currency'];
        if (!$ledger) {
            $invoiceNumber = 'DIC-' . str_pad((string)$dealerId, 10, '0', STR_PAD_LEFT);
            q(
                "INSERT INTO dealer_invoice_ledgers
                    (invoice_number, dealer_id, invoice_date, dealer_name_snapshot, dealer_code_snapshot,
                     dealer_phone_snapshot, dealer_cnic_snapshot, dealer_area_snapshot,
                     company_name_snapshot, company_phone_snapshot, company_address_snapshot, currency_snapshot)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [
                    $invoiceNumber, $dealerId, $invoiceDate, $dealer['name'], $dealer['code'],
                    $dealer['phone'], $dealer['cnic'], $dealer['area'],
                    $companyNameSnapshot, $companyPhoneSnapshot,
                    $companyAddressSnapshot, $currencySnapshot,
                ]
            );
            $ledgerId = (int)$pdo->lastInsertId();
            if ($latestInvoice) {
                $legacyItems = all(
                    "SELECT package_id, package_name_snapshot, quantity, wholesale_rate_snapshot, package_total_snapshot
                     FROM dealer_invoice_items WHERE invoice_id = ? ORDER BY id ASC",
                    [(int)$latestInvoice['id']]
                );
                foreach ($legacyItems as $item) {
                    q(
                        "INSERT INTO dealer_invoice_ledger_items
                            (ledger_id, package_id, purchase_date, package_name_snapshot, quantity,
                             wholesale_rate_snapshot, package_total_snapshot)
                         VALUES (?, ?, ?, ?, ?, ?, ?)",
                        [
                            $ledgerId, $item['package_id'], $latestInvoice['invoice_date'],
                            $item['package_name_snapshot'], (int)$item['quantity'],
                            $item['wholesale_rate_snapshot'], $item['package_total_snapshot'],
                        ]
                    );
                }
            }
            $ledger = one("SELECT * FROM dealer_invoice_ledgers WHERE id = ?", [$ledgerId]);
        }

        $ledgerId = (int)$ledger['id'];
        $ledgerQuantities = [];
        $ledgerQuantitiesByName = [];
        foreach (all(
            "SELECT package_id, package_name_snapshot, SUM(quantity) AS quantity
             FROM dealer_invoice_ledger_items
             WHERE ledger_id = ?
             GROUP BY package_id, package_name_snapshot",
            [$ledgerId]
        ) as $savedQuantity) {
            if ($savedQuantity['package_id'] !== null) {
                $packageId = (int)$savedQuantity['package_id'];
                $ledgerQuantities[$packageId] =
                    ($ledgerQuantities[$packageId] ?? 0) + (int)$savedQuantity['quantity'];
            } else {
                $name = strtolower(trim((string)$savedQuantity['package_name_snapshot']));
                $ledgerQuantitiesByName[$name] =
                    ($ledgerQuantitiesByName[$name] ?? 0) + (int)$savedQuantity['quantity'];
            }
        }

        $addedPackages = [];
        foreach ($packages as $package) {
            $packageId = (int)$package['package_id'];
            $currentQuantity = max(0, (int)$package['quantity']);
            $packageNameKey = strtolower(trim((string)$package['package_name']));
            $savedQuantity = $ledgerQuantities[$packageId] ?? $ledgerQuantitiesByName[$packageNameKey] ?? 0;
            $increase = max(0, $currentQuantity - $savedQuantity);
            if ($increase < 1) continue;

            $rate = (float)$package['custom_rate'];
            $addedPackages[] = [
                'package_id' => $packageId,
                'package_name' => $package['package_name'],
                'quantity' => $increase,
                'rate' => $rate,
                'total' => round($increase * $rate, 2),
            ];
        }

        foreach ($addedPackages as $package) {
            q(
                "INSERT INTO dealer_invoice_ledger_items
                    (ledger_id, package_id, purchase_date, package_name_snapshot, quantity,
                     wholesale_rate_snapshot, package_total_snapshot)
                 VALUES (?, ?, ?, ?, ?, ?, ?)",
                [
                    $ledgerId, $package['package_id'], $invoiceDate, $package['package_name'],
                    $package['quantity'], number_format($package['rate'], 2, '.', ''),
                    number_format($package['total'], 2, '.', ''),
                ]
            );
        }

        $totals = one(
            "SELECT COALESCE(SUM(quantity), 0) AS total_quantity,
                    COALESCE(SUM(package_total_snapshot), 0) AS grand_total
             FROM dealer_invoice_ledger_items WHERE ledger_id = ?",
            [$ledgerId]
        );
        q(
            "UPDATE dealer_invoice_ledgers SET invoice_date = ?, dealer_name_snapshot = ?,
                dealer_code_snapshot = ?, dealer_phone_snapshot = ?, dealer_cnic_snapshot = ?,
                dealer_area_snapshot = ?, company_name_snapshot = ?, company_phone_snapshot = ?,
                company_address_snapshot = ?, total_quantity = ?, grand_total = ?
             WHERE id = ?",
            [
                $addedPackages ? $invoiceDate : $ledger['invoice_date'],
                $dealer['name'], $dealer['code'], $dealer['phone'], $dealer['cnic'], $dealer['area'],
                $settingsSnapshot['company_name'], $settingsSnapshot['company_phone'],
                $settingsSnapshot['company_address'],
                (int)$totals['total_quantity'], number_format((float)$totals['grand_total'], 2, '.', ''),
                $ledgerId,
            ]
        );
        $pdo->commit();
        flash(
            $addedPackages
                ? 'Cumulative invoice updated with ' . count($addedPackages) . ' package increase(s).'
                : 'No new package quantities were found. The existing cumulative invoice was not duplicated.',
            'success'
        );
        redirect('dealer_invoices.php?dealer_id=' . $dealerId . '&ledger=' . $ledgerId);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Dealer invoice generation failed: ' . $e->getMessage());
        flash('The invoice could not be generated. No partial invoice was saved; please retry.', 'error');
        redirect('dealer_invoices.php?dealer_id=' . $dealerId);
    }
}

$ledgerPdfInput = $_GET['pdf_ledger'] ?? '';
if (is_scalar($ledgerPdfInput) && ctype_digit((string)$ledgerPdfInput) && (int)$ledgerPdfInput > 0) {
    $pdfInvoice = one("SELECT * FROM dealer_invoice_ledgers WHERE id = ?", [(int)$ledgerPdfInput]);
    if (!$pdfInvoice) {
        http_response_code(404);
        exit('Cumulative dealer invoice not found.');
    }
    $pdfItems = all(
        "SELECT package_name_snapshot, quantity, wholesale_rate_snapshot, package_total_snapshot,
                purchase_date AS purchase_date_snapshot
         FROM dealer_invoice_ledger_items WHERE ledger_id = ? ORDER BY purchase_date, id",
        [(int)$ledgerPdfInput]
    );
    $pdf = dealer_invoice_pdf_bytes($pdfInvoice, $pdfItems);
    $filename = preg_replace('/[^A-Za-z0-9._-]/', '-', $pdfInvoice['invoice_number']) . '.pdf';
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($pdf));
    echo $pdf;
    exit;
}

$pdfInput = $_GET['pdf'] ?? '';
if (is_scalar($pdfInput) && ctype_digit((string)$pdfInput) && (int)$pdfInput > 0) {
    $pdfInvoice = one("SELECT * FROM dealer_invoices WHERE id = ?", [(int)$pdfInput]);
    if (!$pdfInvoice) {
        http_response_code(404);
        exit('Dealer invoice not found.');
    }
    $pdfItems = all("SELECT * FROM dealer_invoice_items WHERE invoice_id = ? ORDER BY id ASC", [(int)$pdfInput]);
    $pdf = dealer_invoice_pdf_bytes($pdfInvoice, $pdfItems);
    $filename = preg_replace('/[^A-Za-z0-9._-]/', '-', $pdfInvoice['invoice_number']) . '.pdf';
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($pdf));
    echo $pdf;
    exit;
}

$dealerInput = $_GET['dealer_id'] ?? '';
$selectedDealerId = is_scalar($dealerInput) && ctype_digit((string)$dealerInput) ? (int)$dealerInput : 0;

$search = trim(get('q'));
$invPage = q_int('page', 1, 1, 100000);
$invPerPage = q_int('per_page', 25, 10, 100);
$invSortKey = get('sort');
$invSort = sort_pick('sort', [
    'newest' => 'invoice_date DESC, created_at DESC, id DESC, invoice_type ASC',
    'oldest' => 'invoice_date ASC, created_at ASC, id ASC, invoice_type ASC',
    'date_desc' => 'invoice_date DESC, id DESC, invoice_type ASC',
    'date_asc' => 'invoice_date ASC, id ASC, invoice_type ASC',
    'total_desc' => 'grand_total DESC, id DESC, invoice_type ASC',
    'total_asc' => 'grand_total ASC, id ASC, invoice_type ASC',
], 'newest');
$invoiceHistoryParams = array_filter([
    'dealer_id' => $selectedDealerId ?: null,
    'q' => $search !== '' ? $search : null,
    'sort' => in_array($invSortKey, ['newest', 'oldest', 'date_desc', 'date_asc', 'total_desc', 'total_asc'], true) ? $invSortKey : null,
    'per_page' => $invPerPage !== 25 ? $invPerPage : null,
    'page' => $invPage > 1 ? $invPage : null,
], static function ($value): bool { return $value !== null && $value !== ''; });
$invoiceHistoryUrl = 'dealer_invoices.php' . ($invoiceHistoryParams ? '?' . http_build_query($invoiceHistoryParams) : '');
$where = [];
$args = [];
if ($selectedDealerId > 0) {
    $where[] = 'dealer_id = ?';
    $args[] = $selectedDealerId;
}
if ($search !== '') {
    $where[] = '(invoice_number LIKE ? OR dealer_name_snapshot LIKE ? OR dealer_code_snapshot LIKE ?)';
    $needle = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
    array_push($args, $needle, $needle, $needle);
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$legacyKindFilter = $hasDealerInvoiceKind ? "legacy.invoice_kind = 'legacy'" : '1=1';
$portalKindFilter = $hasDealerInvoiceKind ? "invoice_kind = 'portal'" : "invoice_number NOT LIKE 'DIM-%'";
$manualPeriodKindFilter = $hasDealerInvoiceKind ? "invoice_kind = 'manual_period'" : "invoice_number LIKE 'DIM-%'";
$invoiceSource = "(
    SELECT legacy.id, legacy.invoice_number, legacy.dealer_id, legacy.invoice_date,
           legacy.dealer_name_snapshot, legacy.dealer_code_snapshot, legacy.total_quantity,
           legacy.grand_total, legacy.currency_snapshot, legacy.created_at, 'legacy' AS invoice_type
    FROM dealer_invoices AS legacy
    WHERE legacy.billing_period IS NULL
      AND {$legacyKindFilter} AND NOT EXISTS (
        SELECT 1 FROM dealer_invoice_ledgers AS dl
        WHERE dl.dealer_id = legacy.dealer_id
          AND dl.invoice_date = legacy.invoice_date
          AND dl.total_quantity = legacy.total_quantity
          AND dl.grand_total = legacy.grand_total
    )
      AND (legacy.invoice_number LIKE 'DMS-%' OR NOT EXISTS (
        SELECT 1 FROM dealer_invoices AS newer
        WHERE newer.dealer_id = legacy.dealer_id
          AND newer.invoice_date = legacy.invoice_date
          AND newer.total_quantity = legacy.total_quantity
          AND newer.grand_total = legacy.grand_total
          AND (newer.created_at > legacy.created_at
               OR (newer.created_at = legacy.created_at AND newer.id > legacy.id))
      ))
    UNION ALL
    SELECT id, invoice_number, dealer_id, invoice_date, dealer_name_snapshot, dealer_code_snapshot,
           total_quantity, grand_total, currency_snapshot, created_at, 'ledger' AS invoice_type
    FROM dealer_invoice_ledgers
    UNION ALL
    SELECT id, invoice_number, dealer_id, invoice_date, dealer_name_snapshot, dealer_code_snapshot,
           total_quantity, grand_total, currency_snapshot, created_at, 'portal' AS invoice_type
    FROM dealer_invoices WHERE billing_period IS NOT NULL AND {$portalKindFilter}
    UNION ALL
    SELECT id, invoice_number, dealer_id, invoice_date, dealer_name_snapshot, dealer_code_snapshot,
           total_quantity, grand_total, currency_snapshot, created_at, 'manual_period' AS invoice_type
    FROM dealer_invoices WHERE billing_period IS NOT NULL AND {$manualPeriodKindFilter}
)";
$invoiceTotal = (int)val("SELECT COUNT(*) FROM {$invoiceSource} AS invoice_rows {$whereSql}", $args);
$invPager = page_window($invoiceTotal, $invPage, $invPerPage);
$invoices = all(
    "SELECT id, invoice_number, dealer_id, invoice_date, dealer_name_snapshot,
            dealer_code_snapshot, total_quantity, grand_total, currency_snapshot, created_at, invoice_type,
            (SELECT delivery.status FROM invoice_automation_deliveries AS delivery
             WHERE delivery.dealer_id = invoice_rows.dealer_id
               AND (
                 (invoice_rows.invoice_type = 'manual_period' AND delivery.invoice_type = 'manual_period'
                   AND delivery.dealer_invoice_id = invoice_rows.id)
                 OR (invoice_rows.invoice_type = 'portal' AND delivery.invoice_type = 'portal'
                   AND delivery.dealer_invoice_id = invoice_rows.id)
                 OR (invoice_rows.invoice_type = 'ledger' AND delivery.invoice_type = 'dealer'
                   AND delivery.ledger_id = invoice_rows.id)
               )
             ORDER BY GREATEST(COALESCE(delivery.delivered_at, delivery.created_at),
                               COALESCE(delivery.last_attempt_at, delivery.created_at)) DESC,
                      delivery.id DESC LIMIT 1) AS automation_status,
            (SELECT GREATEST(COALESCE(delivery.delivered_at, delivery.created_at),
                             COALESCE(delivery.last_attempt_at, delivery.created_at))
             FROM invoice_automation_deliveries AS delivery
             WHERE delivery.dealer_id = invoice_rows.dealer_id
               AND (
                 (invoice_rows.invoice_type = 'manual_period' AND delivery.invoice_type = 'manual_period'
                   AND delivery.dealer_invoice_id = invoice_rows.id)
                 OR (invoice_rows.invoice_type = 'portal' AND delivery.invoice_type = 'portal'
                   AND delivery.dealer_invoice_id = invoice_rows.id)
                 OR (invoice_rows.invoice_type = 'ledger' AND delivery.invoice_type = 'dealer'
                   AND delivery.ledger_id = invoice_rows.id)
               )
             ORDER BY GREATEST(COALESCE(delivery.delivered_at, delivery.created_at),
                               COALESCE(delivery.last_attempt_at, delivery.created_at)) DESC,
                      delivery.id DESC LIMIT 1) AS automation_status_at,
            (SELECT message.status FROM messages AS message
             WHERE message.kind IN ('dealer_invoice','automated_invoice')
               AND message.customer_name = CONCAT('(dealer invoice) ', invoice_rows.dealer_name_snapshot)
               AND (
                 (message.kind = 'dealer_invoice'
                   AND LOCATE(CONCAT('[PDF invoice ', invoice_rows.invoice_number, ']'), message.body) > 0)
                 OR (message.kind = 'automated_invoice'
                   AND LOCATE(CONCAT('invoice ', invoice_rows.invoice_number, ' '), message.body) > 0)
               )
             ORDER BY message.id DESC LIMIT 1) AS message_status,
            (SELECT message.created_at FROM messages AS message
             WHERE message.kind IN ('dealer_invoice','automated_invoice')
               AND message.customer_name = CONCAT('(dealer invoice) ', invoice_rows.dealer_name_snapshot)
               AND (
                 (message.kind = 'dealer_invoice'
                   AND LOCATE(CONCAT('[PDF invoice ', invoice_rows.invoice_number, ']'), message.body) > 0)
                 OR (message.kind = 'automated_invoice'
                   AND LOCATE(CONCAT('invoice ', invoice_rows.invoice_number, ' '), message.body) > 0)
               )
             ORDER BY message.id DESC LIMIT 1) AS message_status_at
     FROM {$invoiceSource} AS invoice_rows {$whereSql}
     ORDER BY {$invSort}
     LIMIT {$invPager['per_page']} OFFSET {$invPager['offset']}",
    $args
);
foreach ($invoices as &$invoice) {
    $messageTime = strtotime((string)($invoice['message_status_at'] ?? ''));
    $automationTime = strtotime((string)($invoice['automation_status_at'] ?? ''));
    $messageIsLatest = $invoice['message_status'] !== null
        && ($invoice['automation_status'] === null
            || ($messageTime !== false && ($automationTime === false || $messageTime >= $automationTime)));
    $invoice['delivery_status'] = $messageIsLatest
        ? $invoice['message_status']
        : $invoice['automation_status'];
    $invoice['delivery_status_at'] = $messageIsLatest
        ? $invoice['message_status_at']
        : $invoice['automation_status_at'];
    unset($invoice['automation_status'], $invoice['automation_status_at'], $invoice['message_status'], $invoice['message_status_at']);
}
unset($invoice);

$ledgerIdInput = $_GET['ledger'] ?? '';
$ledgerId = is_scalar($ledgerIdInput) && ctype_digit((string)$ledgerIdInput) ? (int)$ledgerIdInput : 0;
$invoiceIdInput = $_GET['invoice'] ?? '';
$invoiceId = is_scalar($invoiceIdInput) && ctype_digit((string)$invoiceIdInput) ? (int)$invoiceIdInput : 0;
$portalIdInput = $_GET['portal'] ?? '';
$portalInvoiceId = is_scalar($portalIdInput) && ctype_digit((string)$portalIdInput) ? (int)$portalIdInput : 0;
$viewType = $ledgerId > 0 ? 'ledger' : ($portalInvoiceId > 0 ? 'portal' : 'legacy');
$viewInvoice = $ledgerId > 0
    ? one("SELECT * FROM dealer_invoice_ledgers WHERE id = ?", [$ledgerId])
    : (($portalInvoiceId > 0 || $invoiceId > 0) ? one("SELECT * FROM dealer_invoices WHERE id = ?", [$portalInvoiceId ?: $invoiceId]) : null);
$viewItems = [];
if ($viewInvoice && $viewType !== 'ledger') $viewType = dealer_invoice_row_type($viewInvoice);
if ($viewInvoice && $viewType === 'manual_period') {
    $viewInvoice = array_merge($viewInvoice, automation_manual_period_snapshot_values($viewInvoice));
}
if ($viewInvoice && $viewType === 'ledger') {
    $viewItems = all(
        "SELECT package_name_snapshot, quantity, wholesale_rate_snapshot, package_total_snapshot,
                purchase_date AS purchase_date_snapshot
         FROM dealer_invoice_ledger_items WHERE ledger_id = ? ORDER BY purchase_date, id",
        [$ledgerId]
    );
} elseif ($viewInvoice) {
    $viewItems = all("SELECT * FROM dealer_invoice_items WHERE invoice_id = ? ORDER BY id ASC", [(int)$viewInvoice['id']]);
}
$invoiceWhatsAppSettings = $viewInvoice ? settings() : [];
$invoiceRecipient = $viewInvoice ? normalize_phone((string)$viewInvoice['dealer_phone_snapshot']) : '';
$invoiceWhatsAppReady = $viewInvoice
    && $invoiceWhatsAppSettings['wa_provider'] === 'baileys'
    && strlen($invoiceRecipient) >= 10
    && strlen($invoiceRecipient) <= 15
    && wa_configured($invoiceWhatsAppSettings, null, 'system');
if (($invoiceId > 0 || $ledgerId > 0) && !$viewInvoice) {
    flash('The requested dealer invoice was not found.', 'error');
}

page_header('Invoices', 'invoices');
?>

<style>
.di-hero { position:relative;display:flex;justify-content:space-between;align-items:center;gap:24px;overflow:hidden;margin-bottom:20px;padding:27px 30px;border:1px solid #dce7f5;border-radius:18px;background:linear-gradient(115deg,#102b4e 0%,#174b7a 62%,#2179a3 100%);box-shadow:0 12px 30px rgba(20,54,91,.12); }
.di-hero::after { position:absolute;right:-65px;top:-115px;width:300px;height:300px;border:1px solid rgba(255,255,255,.13);border-radius:50%;content:"";box-shadow:0 0 0 32px rgba(255,255,255,.035),0 0 0 66px rgba(255,255,255,.025);pointer-events:none; }
.di-hero-copy,.di-hero-count { position:relative;z-index:1; }
.di-hero-kicker { display:flex;align-items:center;gap:8px;margin-bottom:8px;color:#b9daf4;font-size:11px;font-weight:800;letter-spacing:.13em;text-transform:uppercase; }
.di-hero-kicker::before { width:7px;height:7px;border-radius:50%;background:#61d6b2;content:"";box-shadow:0 0 0 4px rgba(97,214,178,.15); }
.di-hero h1 { margin:0;color:#fff;font-size:27px;font-weight:750;letter-spacing:-.035em;line-height:1.2; }
.di-hero .sub { max-width:620px;margin:8px 0 0;color:#d4e4f2;font-size:13px;line-height:1.55; }
.di-hero-count { min-width:154px;padding:14px 18px;border:1px solid rgba(255,255,255,.18);border-radius:13px;background:rgba(255,255,255,.10);backdrop-filter:blur(8px); }
.di-hero-count span { display:block;color:#d4e4f2;font-size:10px;font-weight:700;letter-spacing:.08em;text-transform:uppercase; }
.di-hero-count strong { display:block;margin-top:3px;color:#fff;font-size:27px;font-weight:750;line-height:1.15; }
.di-detail-heading { display:flex;align-items:center;justify-content:space-between;gap:18px;margin:0 0 18px;padding:18px 22px;border:1px solid #e1e8f0;border-radius:15px;background:linear-gradient(120deg,#fff,#f8fbff);box-shadow:0 6px 20px rgba(28,48,74,.045); }
.di-detail-kicker { color:#647b95;font-size:10px;font-weight:800;letter-spacing:.12em;text-transform:uppercase; }
.di-detail-heading h1 { margin:4px 0 3px;color:#172b45;font-size:23px;font-weight:760;letter-spacing:-.035em; }
.di-detail-heading p { margin:0;color:#6b7d91;font-size:12px; }
.di-history { overflow:hidden;border:1px solid #e3eaf2;border-radius:15px;box-shadow:0 8px 26px rgba(28,48,74,.055); }
.di-history > .card-head { min-height:72px;padding:17px 20px; }
.di-history > .card-head h2 { color:#172b45;font-size:17px !important;font-weight:750 !important;letter-spacing:-.02em; }
.di-history .count { display:inline-flex;align-items:center;justify-content:center;min-height:24px;margin-top:5px;padding:2px 9px;border:1px solid #dbeafe;border-radius:999px;background:#eff6ff;color:#245a91;font-size:11px;font-weight:750; }
.di-actions { display:flex;gap:7px;flex-wrap:wrap; }
.di-invoice-head { display:flex;justify-content:space-between;align-items:flex-start;gap:14px;flex-wrap:wrap; }
.di-invoice-meta { color:var(--muted);font-size:13px;line-height:1.7; }
.di-total { font-size:19px;font-weight:800;white-space:nowrap; }
.di-filters { display:flex;gap:9px;align-items:center;flex-wrap:wrap;padding:13px 18px;border-top:1px solid #edf1f6;border-bottom:1px solid #e7edf4;background:#f8fafc; }
.di-filters input[type=search] { min-width:250px;min-height:40px;border-color:#dbe3ec;border-radius:9px;background:#fff; }
.di-filters select { width:auto;min-width:170px;min-height:40px;border-color:#dbe3ec;border-radius:9px;background:#fff; }
.di-filters .btn { min-height:40px;border-radius:9px;font-weight:700; }
.di-history .table-wrap { overflow-x:auto;-webkit-overflow-scrolling:touch;scrollbar-width:thin; }
.di-history table { min-width:980px; }
.di-history th:nth-child(1),.di-history td:nth-child(1) { min-width:190px; }
.di-history th:nth-child(2),.di-history td:nth-child(2) { min-width:145px; }
.di-history th:nth-child(3),.di-history td:nth-child(3) { min-width:110px;white-space:nowrap; }
.di-history th:nth-child(4),.di-history td:nth-child(4) { min-width:88px;white-space:nowrap; }
.di-history th:nth-child(5),.di-history td:nth-child(5) { min-width:145px;white-space:nowrap; }
.di-history th:nth-child(6),.di-history td:nth-child(6) { min-width:145px;white-space:nowrap; }
.di-history th:nth-child(7),.di-history td:nth-child(7) { min-width:150px;white-space:nowrap; }
.di-history .di-actions { flex-wrap:nowrap; }
.di-scroll-hint { display:none; }
.di-invoice-mobile-list { display:none; }
.di-invoice-mobile-card { min-width:0;padding:13px;border:1px solid #e3eaf2;border-radius:12px;background:#fff; }
.di-invoice-mobile-head { display:flex;align-items:flex-start;justify-content:space-between;gap:9px;flex-wrap:wrap; }
.di-invoice-mobile-grid { display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px;margin-top:12px; }
.di-invoice-mobile-field { min-width:0;padding:9px;border:1px solid #edf1f5;border-radius:9px;background:#f8fafc; }
.di-invoice-mobile-field small { display:block;margin-bottom:4px;color:#718096;font-size:10px;font-weight:750;letter-spacing:.04em;text-transform:uppercase; }
.di-invoice-mobile-field strong { display:block;color:#263449;font-size:12px;overflow-wrap:anywhere; }
.di-invoice-mobile-card .di-actions { display:flex;gap:8px;margin-top:11px; }
.di-invoice-mobile-card .di-actions .btn { flex:1;justify-content:center; }
.di-history thead th { padding:12px 14px;background:#f2f6fa;color:#61748b;font-size:10px;font-weight:800;letter-spacing:.065em;text-transform:uppercase;border-bottom:1px solid #e3eaf2; }
.di-history tbody td { padding:13px 14px;border-bottom:1px solid #edf1f5;color:#33465d;font-size:12.5px;vertical-align:middle; }
.di-history tbody tr:last-child td { border-bottom:0; }
.di-history tbody tr:hover td { background:#f9fbfd; }
.di-invoice-cell { min-width:190px; }
.di-invoice-number { display:block;color:#1b3554;font-family:ui-monospace,SFMono-Regular,Consolas,monospace;font-size:12px;font-weight:800;letter-spacing:.01em;white-space:nowrap; }
.di-invoice-type { display:inline-flex;margin-top:5px;padding:3px 8px;border:1px solid #dfe8f2;border-radius:999px;background:#f5f8fc;color:#52677f;font-size:10px;font-weight:700;white-space:nowrap; }
.di-delivery-status { display:inline-flex;align-items:center;gap:6px;padding:5px 9px;border:1px solid #dfe7ef;border-radius:999px;background:#f7f9fc;color:#52657b;font-size:10px;font-weight:750;white-space:nowrap; }
.di-delivery-status::before { width:6px;height:6px;border-radius:50%;background:#94a3b8;content:""; }
.di-delivery-status.sent { border-color:#bbf7d0;background:#f0fdf4;color:#166534; }
.di-delivery-status.sent::before { background:#22c55e; }
.di-delivery-status.pending,.di-delivery-status.sending { border-color:#fde68a;background:#fffbeb;color:#92400e; }
.di-delivery-status.pending::before,.di-delivery-status.sending::before { background:#f59e0b; }
.di-delivery-status.failed,.di-delivery-status.unsupported { border-color:#fecaca;background:#fef2f2;color:#991b1b; }
.di-delivery-status.failed::before,.di-delivery-status.unsupported::before { background:#ef4444; }
.di-delivery-status.not-sent { border-color:#e2e8f0;background:#f8fafc;color:#64748b; }
.di-history .empty { padding:38px 20px;color:#718096;text-align:center; }
.di-back-row { margin:0 0 12px; }
.di-back-link { display:inline-flex;align-items:center;gap:8px;min-height:40px;padding:8px 14px;border:1px solid #d7e1eb;border-radius:9px;background:#fff;color:#294865;font-size:12px;font-weight:750;text-decoration:none;box-shadow:0 3px 10px rgba(28,48,74,.045); }
.di-back-link:hover { border-color:#a9c2da;background:#f7fafc;color:#163b60;text-decoration:none; }
.di-preview { position:relative;overflow:hidden;padding:38px 42px;border:1px solid #e2e8f0;border-radius:18px;background:#fff;box-shadow:0 10px 30px -10px rgba(15,23,42,.08),0 1px 3px rgba(15,23,42,.04);color:#1e293b; }
.di-preview::before { position:absolute;top:0;left:0;width:100%;height:5px;background:linear-gradient(90deg,#2563eb 0%,#06b6d4 50%,#4f46e5 100%);content:""; }
.di-preview > .card-head { display:block;padding:0 0 0;margin:0;border:0; }
.di-preview-head { display:flex;justify-content:space-between;align-items:flex-start;gap:20px;padding-bottom:24px;margin-bottom:26px;border-bottom:1px solid #edf2f7; }
.di-brand-lockup { display:block;min-width:0; }
.di-brand-icon { display:block;width:min(330px,100%);height:auto;max-height:72px;margin:0 0 8px;padding:0;border:0;border-radius:0;background:none;object-fit:contain;object-position:left center; }
.di-company { display:none; }
.di-company-contact { margin-top:0;color:#64748b;font-size:12.5px;line-height:1.4;overflow-wrap:anywhere; }
.di-doc-meta { min-width:200px;padding:14px 20px;border:1px solid #e2e8f0;border-radius:14px;background:#f8fafc;text-align:right;box-shadow:0 1px 2px rgba(15,23,42,.03); }
.di-doc-title { margin-bottom:2px;color:#2563eb;font-size:11px;font-weight:800;letter-spacing:.12em; }
.di-doc-number { margin:0 0 4px;color:#0f172a;font-size:25px;font-weight:850;letter-spacing:-.025em;line-height:1.1;overflow-wrap:anywhere; }
.di-doc-meta .small { color:#64748b; }
.di-preview-actions { justify-content:flex-end;margin-top:12px; }
.di-preview-actions .btn { min-height:39px;border-radius:9px;font-weight:700; }
.di-preview-actions form { display:flex; }
.di-dealer-card { margin:0 0 26px;padding:22px 24px;border:1px solid #edf2f7;border-radius:14px;background:#f8fafc; }
.di-section-label { margin-bottom:12px;padding-bottom:6px;border-bottom:1px dashed #e2e8f0;color:#64748b;font-size:11px;font-weight:750;letter-spacing:.08em;text-transform:uppercase; }
.di-info-grid { display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px 28px; }
.di-info-item { min-width:0; }
.di-info-item.address { grid-column:1/-1; }
.di-info-item small { display:block;margin-bottom:4px;color:#64748b;font-size:10px;font-weight:700;letter-spacing:.045em;text-transform:uppercase; }
.di-info-item b { display:block;color:#1e293b;font-size:13px;font-weight:650;overflow-wrap:anywhere; }
.di-preview .table-wrap { overflow-x:auto;margin-bottom:24px;border:1px solid #e2e8f0;border-radius:14px; }
.di-preview table { width:100%;min-width:540px;border-collapse:collapse; }
.di-preview thead th { padding:13px 18px;background:#f8fafc;color:#475569;font-size:11px;font-weight:750;text-transform:uppercase;letter-spacing:.07em;border:0;border-bottom:1px solid #e2e8f0; }
.di-preview tbody td { padding:15px 18px;border-bottom:1px solid #f1f5f9;color:#1e293b;font-size:14px; }
.di-preview tbody tr:nth-child(even) td { background:#f8fafc; }
.di-preview tbody tr:hover td { background:#f1f6fb; }
.di-preview tbody td:last-child { color:#142744;font-weight:700; }
.di-preview .di-totals { display:grid;grid-template-columns:repeat(auto-fit,minmax(185px,1fr));gap:12px;margin:0 0 24px; }
.di-quantity-total,.di-grand-total { display:flex;min-width:0;min-height:76px;flex-direction:column;justify-content:center;padding:12px 15px;border:1px solid #e2e8f0;border-radius:14px;background:#fff;color:#1e293b; }
.di-quantity-total { color:#718096;font-size:10px;font-weight:750;letter-spacing:.055em;text-transform:uppercase; }
.di-quantity-total strong { display:block;margin-top:5px;color:#142744;font-size:21px;letter-spacing:0; }
.di-grand-total { border-left:3px solid #2563eb; }
.di-grand-total span { display:block;color:#718096;font-size:10px;font-weight:750;letter-spacing:.055em;text-transform:uppercase; }
.di-grand-total strong { display:block;margin-top:6px;color:#142744;font-size:18px;font-weight:760;font-variant-numeric:tabular-nums;overflow-wrap:anywhere;line-height:1.3; }
.di-grand-total-emphasis { border-color:#bfdbfe;border-left:4px solid #2563eb;background:#eff6ff; }
.di-grand-total-emphasis strong { color:#1d4ed8;font-size:20px; }
.di-preview-footer { margin-top:20px;padding-top:14px;border-top:1px solid #e5e9ef;color:#718096;font-size:11px;line-height:1.6; }
.di-preview-footer strong { color:#263449;font-size:12px;font-weight:700; }
@media(max-width:750px) {
  .di-hero { align-items:flex-start;padding:22px; }
  .di-hero-count { min-width:125px; }
  .di-filters input[type=search] { flex:1 1 100%;min-width:0; }
  .di-filters select { flex:1 1 150px;min-width:0; }
  .di-scroll-hint { display:block;padding:10px 16px 0;color:#718096;font-size:11px; }
  .di-detail-heading { align-items:flex-start; }
  .di-preview { padding:25px 22px; }
}
@media(max-width:600px) {
  .di-hero { flex-direction:column;gap:16px;padding:20px;border-radius:14px; }
  .di-hero h1 { font-size:23px; }
  .di-hero-count { display:flex;align-items:center;justify-content:space-between;width:100%;min-width:0;padding:10px 13px; }
  .di-hero-count strong { margin:0;font-size:22px; }
  .di-filters input[type=search],.di-filters select { flex-basis:100%;width:100%;min-width:0; }
  .di-filters .btn { flex:1;justify-content:center; }
  .di-actions .btn { flex:1; }
  .di-detail-heading { flex-direction:column;align-items:stretch;padding:17px; }
  .di-detail-heading h1 { font-size:21px; }
  .di-detail-heading .di-back-link { justify-content:center; }
  .di-preview { padding:20px 16px; }
  .di-preview-head { flex-direction:column; }
  .di-doc-meta { width:100%;min-width:0;text-align:left; }
  .di-preview-actions { justify-content:flex-start; }
  .di-preview-actions form { flex:1 1 auto; }
  .di-preview-actions .btn { justify-content:center; }
  .di-preview .di-totals { grid-template-columns:repeat(2,minmax(0,1fr)); }
  .di-quantity-total,.di-grand-total { padding:11px; }
  .di-grand-total strong { font-size:16px; }
  .di-history > .card-head { padding:14px 16px; }
}
@media(max-width:420px) {
  .di-preview .di-totals { grid-template-columns:minmax(0,1fr); }
  .di-preview-actions .btn { font-size:11px; }
}
@media(max-width:1000px) {
  .di-history .table-wrap,.di-scroll-hint { display:none; }
  .di-invoice-mobile-list { display:grid;gap:9px;padding:12px; }
  .di-filters { display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px;padding:12px; }
  .di-filters input[type=search] { grid-column:1/-1;width:100%;min-width:0; }
  .di-filters select { width:100%;min-width:0; }
  .di-filters .btn { grid-column:1/-1;justify-content:center; }
  .di-history .di-invoice-number { white-space:normal;overflow-wrap:anywhere; }
  .di-history .di-invoice-type { white-space:normal; }
}
@media print {
  @page { size:A4; margin:13mm; }
  .page-head,.di-hero,.di-history { display:none !important; }
  .content-wrapper { margin-left:0 !important; }
  .content-wrapper > .content { padding:0 !important; }
  .main { max-width:none !important;padding:0 !important; }
  .di-preview { margin:0 !important;padding:0 !important;border:0 !important;border-radius:0 !important;box-shadow:none !important; }
  .di-preview::before { display:none !important; }
  .di-preview .card-head { padding:0 0 12px !important; }
  .di-preview .table-wrap { overflow:visible !important; }
  .di-preview table { break-inside:auto; }
  .di-preview tr { break-inside:avoid; }
  .di-preview thead { display:table-header-group; }
}
</style>

<?php if (!$viewInvoice): ?>
<div class="di-hero no-print">
  <div class="di-hero-copy">
    <div class="di-hero-kicker">Billing workspace</div>
    <h1>Invoices</h1>
    <p class="sub">Review, download, and track invoices for all dealers. Open any invoice to view its saved details.</p>
  </div>
  <div class="di-hero-count"><span>Invoices found</span><strong><?= number_format($invoiceTotal) ?></strong></div>
</div>
<?php else: ?>
<div class="di-detail-heading no-print">
  <div>
    <div class="di-detail-kicker">Billing workspace&nbsp; / &nbsp;Invoices</div>
    <h1>Invoice details</h1>
    <p>Review, download, or print this saved invoice.</p>
  </div>
  <a class="di-back-link" href="<?= e($invoiceHistoryUrl) ?>"><span aria-hidden="true">&larr;</span> Back to invoice history</a>
</div>
<?php endif; ?>

<?php if ($viewInvoice): ?>
<section class="card di-preview">
  <div class="card-head">
    <div class="di-preview-head">
      <div class="di-brand-lockup">
        <img class="di-brand-icon" src="assets/brand/my-internet-services-horizontal.svg?v=2" alt="My Internet Services">
        <div>
          <div class="di-company">My Internet Services</div>
          <div class="di-company-contact">
            <?php if (!empty($viewInvoice['company_phone_snapshot'])): ?><?= e($viewInvoice['company_phone_snapshot']) ?><?php endif; ?>
            <?php if (!empty($viewInvoice['company_phone_snapshot']) && !empty($viewInvoice['company_address_snapshot'])): ?> · <?php endif; ?>
            <?php if (!empty($viewInvoice['company_address_snapshot'])): ?><?= e($viewInvoice['company_address_snapshot']) ?><?php endif; ?>
          </div>
        </div>
      </div>
      <div class="di-doc-meta">
        <div class="di-doc-title"><?= strncmp((string)$viewInvoice['invoice_number'], 'DMS-', 4) === 0 ? 'SUPPLEMENTAL INVOICE' : 'DEALER INVOICE' ?></div>
        <div class="di-doc-number"><?= e($viewInvoice['invoice_number']) ?></div>
        <div class="small muted">Date: <?= e(fdate($viewInvoice['invoice_date'])) ?></div>
        <?php if (strncmp((string)$viewInvoice['invoice_number'], 'DMS-', 4) === 0): ?><div class="small muted">Manual allocation supplement · charges only; monthly opening balance is not repeated</div>
        <?php elseif ($viewType === 'ledger'): ?><div class="small muted">Cumulative invoice · later increases are shown by date</div>
        <?php else: ?><div class="small muted"><?= e(dealer_invoice_type_label(array_merge($viewInvoice, ['invoice_type' => $viewType]))) ?> saved invoice</div><?php endif; ?>
        <div class="di-actions di-preview-actions no-print">
          <a class="btn primary" href="dealer_invoices.php?<?= $viewType === 'ledger' ? 'pdf_ledger' : 'pdf' ?>=<?= (int)$viewInvoice['id'] ?>"><?= icon('download') ?> Download this invoice PDF</a>
          <?php if ($invoiceWhatsAppReady): ?>
          <form method="post" class="inline" data-confirm="Send this dealer invoice PDF on WhatsApp?" data-text="Invoice <?= e($viewInvoice['invoice_number']) ?> will be sent from the client admin's linked WhatsApp to <?= e($viewInvoice['dealer_name_snapshot']) ?> at <?= e(format_pakistan_mobile((string)$viewInvoice['dealer_phone_snapshot'])) ?>." data-yes="Yes, send PDF">
            <?= csrf_field() ?><?= once_field() ?>
            <input type="hidden" name="action" value="send_invoice">
            <input type="hidden" name="invoice_id" value="<?= (int)$viewInvoice['id'] ?>">
            <input type="hidden" name="invoice_type" value="<?= e($viewType) ?>">
            <button class="btn wa"><?= icon('chat') ?> Send PDF on WhatsApp</button>
          </form>
          <?php elseif (strlen($invoiceRecipient) < 10 || strlen($invoiceRecipient) > 15): ?>
          <span class="small muted">Dealer phone number is missing or invalid.</span>
          <?php elseif ($invoiceWhatsAppSettings['wa_provider'] !== 'baileys'): ?>
          <a class="btn" href="settings.php">Enable admin WhatsApp to send PDF</a>
          <?php else: ?>
          <a class="btn" href="whatsapp_connect.php">Connect admin WhatsApp to send PDF</a>
          <?php endif; ?>
          <button class="btn" type="button" onclick="window.print()"><?= icon('print') ?> Print view</button>
        </div>
      </div>
    </div>
  </div>
  <div class="di-dealer-card">
    <div class="di-section-label">Dealer information</div>
    <div class="di-info-grid">
      <div class="di-info-item"><small>Dealer name</small><b><?= e($viewInvoice['dealer_name_snapshot']) ?></b></div>
      <div class="di-info-item"><small>Dealer code</small><b><?= e($viewInvoice['dealer_code_snapshot']) ?></b></div>
      <div class="di-info-item"><small>Phone number</small><b><?= e($viewInvoice['dealer_phone_snapshot'] ? format_pakistan_mobile((string)$viewInvoice['dealer_phone_snapshot']) : '—') ?></b></div>
      <div class="di-info-item"><small>CNIC</small><b><?= e($viewInvoice['dealer_cnic_snapshot'] ? format_pakistan_cnic((string)$viewInvoice['dealer_cnic_snapshot']) : '—') ?></b></div>
      <div class="di-info-item address"><small>Address</small><b><?= e($viewInvoice['dealer_area_snapshot'] ?: '—') ?></b></div>
    </div>
  </div>
  <div class="table-wrap">
    <table>
      <thead><tr><th>Package name</th><th class="num">Quantity</th><th class="num">Rate (<?= e(rtrim($viewInvoice['currency_snapshot'], '.') . '.') ?>)</th><th class="num">Total (<?= e(rtrim($viewInvoice['currency_snapshot'], '.') . '.') ?>)</th></tr></thead>
      <tbody>
      <?php $lastPurchaseDate = null; ?>
      <?php foreach ($viewItems as $item): ?>
        <?php if ($viewType === 'ledger' && ($item['purchase_date_snapshot'] ?? null) !== $lastPurchaseDate): ?>
        <tr><td colspan="4" style="background:#eff6ff;color:#1e40af;font-weight:700">Added <?= e(fdate($item['purchase_date_snapshot'])) ?></td></tr>
        <?php $lastPurchaseDate = $item['purchase_date_snapshot']; endif; ?>
        <tr>
          <td><b><?= e($item['package_name_snapshot']) ?></b></td>
          <td class="num"><?= number_format((int)$item['quantity']) ?></td>
          <td class="num"><?= e($viewInvoice['currency_snapshot']) ?> <?= number_format((float)$item['wholesale_rate_snapshot'], 2) ?></td>
          <td class="num"><b><?= e($viewInvoice['currency_snapshot']) ?> <?= number_format((float)$item['package_total_snapshot'], 2) ?></b></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <div class="di-totals">
    <div class="di-quantity-total">Total quantity<strong><?= number_format((int)$viewInvoice['total_quantity']) ?></strong></div>
    <?php if ($viewType === 'manual_period'): ?>
      <div class="di-grand-total"><span>Previous outstanding</span><strong><?= e($viewInvoice['currency_snapshot']) ?> <?= number_format((float)$viewInvoice['opening_balance_snapshot'], 2) ?></strong></div>
      <div class="di-grand-total"><span>New package charges</span><strong><?= e($viewInvoice['currency_snapshot']) ?> <?= number_format((float)$viewInvoice['grand_total'], 2) ?></strong></div>
      <div class="di-grand-total"><span>Payments received</span><strong><?= e($viewInvoice['currency_snapshot']) ?> <?= number_format((float)$viewInvoice['payments_received_snapshot'], 2) ?></strong></div>
      <div class="di-grand-total"><span>Remaining balance</span><strong><?= e($viewInvoice['currency_snapshot']) ?> <?= number_format((float)$viewInvoice['remaining_balance_snapshot'], 2) ?></strong></div>
      <div class="di-grand-total di-grand-total-emphasis"><span>Total payable</span><strong><?= e($viewInvoice['currency_snapshot']) ?> <?= number_format((float)$viewInvoice['total_payable_snapshot'], 2) ?></strong></div>
    <?php else: ?>
      <div class="di-grand-total di-grand-total-emphasis"><span>Grand total</span><strong><?= e($viewInvoice['currency_snapshot']) ?> <?= number_format((float)$viewInvoice['grand_total'], 2) ?></strong></div>
    <?php endif; ?>
  </div>
  <div class="di-preview-footer">
    <strong>Thank you for your business.</strong><br>
    <?= e($viewInvoice['company_name_snapshot']) ?>
    <?php if (!empty($viewInvoice['company_phone_snapshot'])): ?> · <?= e($viewInvoice['company_phone_snapshot']) ?><?php endif; ?><br>
    This is a computer-generated invoice.
  </div>
</section>
<?php endif; ?>

<?php if (!$viewInvoice): ?>
<section class="card di-history no-print" style="margin-top:18px">
  <div class="card-head">
    <div>
      <h2 style="margin:0;font-size:17px">Invoice history</h2>
      <span class="count"><?= number_format($invoiceTotal) ?> invoice<?= $invoiceTotal === 1 ? '' : 's' ?></span>
    </div>
  </div>
  <form method="get" action="dealer_invoices.php" class="di-filters">
    <input type="search" name="q" value="<?= e($search) ?>" placeholder="Search invoice or dealer" aria-label="Search invoice or dealer">
    <?php if ($selectedDealerId): ?><input type="hidden" name="dealer_id" value="<?= $selectedDealerId ?>"><?php endif; ?>
    <select name="sort" aria-label="Sort"><option value="newest" <?= $invSort==='invoice_date DESC, created_at DESC, id DESC, invoice_type ASC'?'selected':'' ?>>Newest</option><option value="oldest" <?= $invSort==='invoice_date ASC, created_at ASC, id ASC, invoice_type ASC'?'selected':'' ?>>Oldest</option><option value="date_desc" <?= $invSort==='invoice_date DESC, id DESC, invoice_type ASC'?'selected':'' ?>>Date newest</option><option value="date_asc" <?= $invSort==='invoice_date ASC, id ASC, invoice_type ASC'?'selected':'' ?>>Date oldest</option><option value="total_desc" <?= $invSort==='grand_total DESC, id DESC, invoice_type ASC'?'selected':'' ?>>Total high-low</option><option value="total_asc" <?= $invSort==='grand_total ASC, id ASC, invoice_type ASC'?'selected':'' ?>>Total low-high</option></select>
    <select name="per_page" aria-label="Invoices per page">
      <?php foreach ([10, 25, 50, 100] as $limit): ?><option value="<?= $limit ?>" <?= $invPerPage === $limit ? 'selected' : '' ?>><?= $limit ?> per page</option><?php endforeach; ?>
    </select>
    <button class="btn" type="submit"><?= icon('search') ?> Filter</button>
    <?php if ($search !== '' || $selectedDealerId): ?><a class="btn" href="dealer_invoices.php">Clear</a><?php endif; ?>
  </form>
  <?php if (!$invoices): ?>
    <div class="empty">No invoices match these filters. Invoices appear here after allocation or billing automation creates them.</div>
  <?php else: ?>
    <p class="di-scroll-hint">Swipe horizontally to view all invoice columns.</p>
    <div class="table-wrap">
      <table>
        <thead><tr><th>Invoice no. / type</th><th>Dealer</th><th>Date</th><th class="num">Quantity</th><th class="num">Grand total</th><th>WhatsApp delivery</th><th>Actions</th></tr></thead>
        <tbody>
        <?php foreach ($invoices as $invoice): ?>
          <tr>
            <td class="di-invoice-cell"><span class="di-invoice-number"><?= e($invoice['invoice_number']) ?></span><span class="di-invoice-type"><?= e(dealer_invoice_type_label($invoice)) ?></span></td>
            <td><?= e($invoice['dealer_name_snapshot']) ?><div class="small muted"><?= e($invoice['dealer_code_snapshot']) ?></div></td>
            <td><?= e(fdate($invoice['invoice_date'])) ?></td>
            <td class="num"><?= number_format((int)$invoice['total_quantity']) ?></td>
            <td class="num"><b><?= e($invoice['currency_snapshot']) ?> <?= number_format((float)$invoice['grand_total'], 2) ?></b></td>
            <td><span class="di-delivery-status <?= e($invoice['delivery_status'] ?: 'not-sent') ?>"><?= e($invoice['delivery_status'] ? ucfirst(str_replace('_', ' ', $invoice['delivery_status'])) : 'Not sent') ?></span></td>
            <td><div class="di-actions">
              <a class="btn sm" href="dealer_invoices.php?<?= e(http_build_query(array_merge($invoiceHistoryParams, [$invoice['invoice_type'] === 'ledger' ? 'ledger' : 'invoice' => (int)$invoice['id']]))) ?>">View</a>
              <a class="btn sm" href="dealer_invoices.php?<?= $invoice['invoice_type'] === 'ledger' ? 'pdf_ledger' : 'pdf' ?>=<?= (int)$invoice['id'] ?>"><?= icon('download') ?> PDF</a>
            </div></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="di-invoice-mobile-list">
      <?php foreach ($invoices as $invoice): ?>
      <article class="di-invoice-mobile-card">
        <div class="di-invoice-mobile-head">
          <div>
            <span class="di-invoice-number"><?= e($invoice['invoice_number']) ?></span>
            <span class="di-invoice-type"><?= e(dealer_invoice_type_label($invoice)) ?></span>
          </div>
          <span class="di-delivery-status <?= e($invoice['delivery_status'] ?: 'not-sent') ?>"><?= e($invoice['delivery_status'] ? ucfirst(str_replace('_', ' ', $invoice['delivery_status'])) : 'Not sent') ?></span>
        </div>
        <div class="di-invoice-mobile-grid">
          <div class="di-invoice-mobile-field"><small>Dealer</small><strong><?= e($invoice['dealer_name_snapshot']) ?> · <?= e($invoice['dealer_code_snapshot']) ?></strong></div>
          <div class="di-invoice-mobile-field"><small>Date</small><strong><?= e(fdate($invoice['invoice_date'])) ?></strong></div>
          <div class="di-invoice-mobile-field"><small>Quantity</small><strong><?= number_format((int)$invoice['total_quantity']) ?></strong></div>
          <div class="di-invoice-mobile-field"><small>Grand total</small><strong><?= e($invoice['currency_snapshot']) ?> <?= number_format((float)$invoice['grand_total'], 2) ?></strong></div>
        </div>
        <div class="di-actions">
          <a class="btn sm" href="dealer_invoices.php?<?= e(http_build_query(array_merge($invoiceHistoryParams, [$invoice['invoice_type'] === 'ledger' ? 'ledger' : 'invoice' => (int)$invoice['id']]))) ?>">View</a>
          <a class="btn sm" href="dealer_invoices.php?<?= $invoice['invoice_type'] === 'ledger' ? 'pdf_ledger' : 'pdf' ?>=<?= (int)$invoice['id'] ?>"><?= icon('download') ?> PDF</a>
        </div>
      </article>
      <?php endforeach; ?>
    </div>
    <div class="report-pager-row">
      <p class="report-pager-summary">
        Showing <strong><?= number_format($invPager['offset'] + 1) ?>–<?= number_format(min($invoiceTotal, $invPager['offset'] + count($invoices))) ?></strong>
        of <strong><?= number_format($invoiceTotal) ?></strong> invoices
      </p>
      <div class="report-pager-links"><?= render_pagination($invPager) ?></div>
    </div>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php page_footer(); ?>
