<?php

function dealer_invoice_row_type(array $invoice): string {
    $invoiceKind = (string)($invoice['invoice_kind'] ?? '');
    if (in_array($invoiceKind, ['legacy', 'portal', 'manual_period'], true)) return $invoiceKind;
    if (empty($invoice['billing_period'])) return 'legacy';
    return strncmp((string)($invoice['invoice_number'] ?? ''), 'DIM-', 4) === 0
        ? 'manual_period'
        : 'portal';
}

function dealer_invoice_type_label(array $invoice): string {
    $invoiceNumber = (string)($invoice['invoice_number'] ?? '');
    if (strncmp($invoiceNumber, 'DMS-', 4) === 0) {
        return 'Allocation supplement';
    }
    if (strncmp($invoiceNumber, 'DIC-', 4) === 0) return 'Cumulative';
    $invoiceType = $invoice['invoice_type'] ?? dealer_invoice_row_type($invoice);
    return [
        'legacy' => 'Historical',
        'ledger' => 'Cumulative',
        'portal' => 'Portal monthly',
        'manual_period' => 'Manual monthly',
    ][$invoiceType] ?? 'Dealer invoice';
}

function dealer_invoice_pdf_bytes(array $invoice, array $items): string {
    $iconSvg = file_get_contents(__DIR__ . '/assets/brand/my-internet-services-icon.svg');
    if ($iconSvg === false || !preg_match_all('/<path\b([^>]*)>/i', $iconSvg, $svgPaths)) {
        throw new RuntimeException('The invoice brand icon could not be loaded.');
    }
    $logoPaths = $svgPaths[1];
    $pdfColor = static function (string $attributes, string $channel): ?array {
        if (!preg_match('/\bdata-pdf-' . preg_quote($channel, '/') . '="([^"]+)"/', $attributes, $match) || $match[1] === 'none') {
            return null;
        }
        $parts = array_map('floatval', explode(',', $match[1]));
        return count($parts) === 3 ? $parts : null;
    };
    $plain = static function ($value): string {
        $text = preg_replace('/[\r\n\t]+/', ' ', (string)$value);
        if (function_exists('iconv')) {
            $converted = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
            if ($converted !== false) $text = $converted;
        }
        return preg_replace('/[^\x20-\x7E]/', '?', $text);
    };
    $escape = static function (string $text): string {
        return str_replace(["\\", "(", ")"], ["\\\\", "\\(", "\\)"], $text);
    };

    $hasPurchaseDates = $items && array_key_exists('purchase_date_snapshot', $items[0]);
    $pageRows = [];
    $currentRows = [];
    $currentHeight = 0;
    $pageIndex = 0;
    $pageDate = null;
    foreach ($items as $item) {
        $purchaseDate = $hasPurchaseDates ? (string)$item['purchase_date_snapshot'] : '';
        $needsSection = $hasPurchaseDates && $purchaseDate !== $pageDate;
        $rowHeight = 23 + ($needsSection ? 20 : 0);
        $pageLimit = $pageIndex === 0 ? 420 : 506;
        if ($currentRows && $currentHeight + $rowHeight > $pageLimit) {
            $pageRows[] = $currentRows;
            $currentRows = [];
            $currentHeight = 0;
            $pageIndex++;
            $pageDate = null;
            $needsSection = $hasPurchaseDates;
            $rowHeight = 23 + ($needsSection ? 20 : 0);
        }
        if ($needsSection) {
            $currentRows[] = ['type' => 'section', 'date' => $purchaseDate];
            $currentHeight += 20;
            $pageDate = $purchaseDate;
        }
        $currentRows[] = ['type' => 'item', 'item' => $item];
        $currentHeight += 23;
    }
    if ($currentRows) $pageRows[] = $currentRows;
    if (!$pageRows) $pageRows = [[]];

    $streams = [];
    foreach ($pageRows as $pageIndex => $rows) {
        $content = '';
        $text = static function ($value, float $x, float $top, int $size = 10, bool $bold = false, array $color = [0.12, 0.16, 0.23]) use (&$content, $plain, $escape): void {
            $baseline = 842 - $top - $size;
            $content .= sprintf(
                "%.3F %.3F %.3F rg BT /F%d %d Tf 1 0 0 1 %.2F %.2F Tm (%s) Tj ET\n",
                $color[0], $color[1], $color[2], $bold ? 2 : 1, $size, $x, $baseline, $escape($plain($value))
            );
        };
        $right = static function ($value, float $edge, float $top, int $size = 10, bool $bold = false, array $color = [0.12, 0.16, 0.23]) use ($text, $plain): void {
            $label = $plain($value);
            $text($label, $edge - strlen($label) * $size * 0.52, $top, $size, $bold, $color);
        };
        $rect = static function (float $x, float $top, float $width, float $height, array $color) use (&$content): void {
            $bottom = 842 - $top - $height;
            $content .= sprintf("%.3F %.3F %.3F rg %.2F %.2F %.2F %.2F re f\n", $color[0], $color[1], $color[2], $x, $bottom, $width, $height);
        };
        $line = static function (float $x1, float $top, float $x2, array $color = [0.86, 0.88, 0.91]) use (&$content): void {
            $y = 842 - $top;
            $content .= sprintf("%.3F %.3F %.3F RG 0.55 w %.2F %.2F m %.2F %.2F l S\n", $color[0], $color[1], $color[2], $x1, $y, $x2, $y);
        };
        $truncate = static function ($value, int $max) use ($plain): string {
            $value = $plain($value);
            return strlen($value) > $max ? substr($value, 0, $max - 3) . '...' : $value;
        };
        $drawLogo = static function (float $left, float $top, float $size) use (&$content, $logoPaths, $pdfColor): void {
            $scale = $size / 100;
            foreach ($logoPaths as $attributes) {
                if (!preg_match('/\bd="([^"]+)"/', $attributes, $pathMatch)) continue;
                preg_match_all('/[A-Z]|-?(?:\d+(?:\.\d*)?|\.\d+)/', $pathMatch[1], $pathTokens);
                $tokens = $pathTokens[0];
                $operators = '';
                for ($i = 0; $i < count($tokens);) {
                    $command = $tokens[$i++];
                    if ($command === 'Z') {
                        $operators .= "h\n";
                        continue;
                    }
                    if ($command === 'M' || $command === 'L') {
                        if ($i + 1 >= count($tokens)) throw new RuntimeException('Invalid path in invoice brand icon.');
                        $x = $left + (float)$tokens[$i++] * $scale;
                        $y = 842 - ($top + (float)$tokens[$i++] * $scale);
                        $operators .= sprintf("%.2F %.2F %s\n", $x, $y, $command === 'M' ? 'm' : 'l');
                    } elseif ($command === 'C') {
                        if ($i + 5 >= count($tokens)) throw new RuntimeException('Invalid curve in invoice brand icon.');
                        $coordinates = [];
                        for ($point = 0; $point < 3; $point++) {
                            $coordinates[] = $left + (float)$tokens[$i++] * $scale;
                            $coordinates[] = 842 - ($top + (float)$tokens[$i++] * $scale);
                        }
                        $operators .= sprintf(
                            "%.2F %.2F %.2F %.2F %.2F %.2F c\n",
                            $coordinates[0], $coordinates[1], $coordinates[2],
                            $coordinates[3], $coordinates[4], $coordinates[5]
                        );
                    } else {
                        throw new RuntimeException('Unsupported path command in invoice brand icon.');
                    }
                }

                $fill = $pdfColor($attributes, 'fill');
                $stroke = $pdfColor($attributes, 'stroke');
                if ($fill === null && $stroke === null) continue;
                $content .= "q\n1 J 1 j\n";
                if ($fill !== null) $content .= sprintf("%.3F %.3F %.3F rg\n", $fill[0], $fill[1], $fill[2]);
                if ($stroke !== null) {
                    preg_match('/\bdata-pdf-width="([^"]+)"/', $attributes, $widthMatch);
                    $width = (float)($widthMatch[1] ?? '1');
                    $content .= sprintf("%.3F %.3F %.3F RG %.2F w\n", $stroke[0], $stroke[1], $stroke[2], $width * $scale);
                }
                $content .= $operators . ($fill !== null && $stroke !== null ? "B\n" : ($fill !== null ? "f\n" : "S\n")) . "Q\n";
            }
        };

        $currency = $plain($invoice['currency_snapshot'] ?? 'Rs');
        $companyName = 'My Internet Services';
        $companyPhone = trim((string)($invoice['company_phone_snapshot'] ?? ''));
        $companyAddress = trim((string)($invoice['company_address_snapshot'] ?? ''));

        $navy = [0.078, 0.153, 0.267];
        $royalBlue = [0.145, 0.388, 0.651];
        $bodyText = [0.149, 0.204, 0.286];
        $muted = [0.443, 0.502, 0.584];
        $soft = [0.961, 0.969, 0.980];

        $rect(44, 18, 507, 4, $royalBlue);
        $rect(44, 18, 72, 4, [0.18, 0.72, 0.80]);
        $drawLogo(44, 31, 44);
        $text($truncate($companyName, 30), 98, 34, 20, true, $navy);
        if ($companyPhone !== '') $text($truncate('Phone: ' . $companyPhone, 42), 98, 61, 9, false, $muted);
        if ($companyAddress !== '') $text($truncate('Address: ' . $companyAddress, 42), 98, 74, 9, false, $muted);
        $rect(356, 28, 195, 68, $soft);
        $rect(356, 28, 3, 68, $royalBlue);
        $text('INVOICE TYPE', 371, 34, 7, true, $muted);
        $text(strtoupper(dealer_invoice_type_label($invoice)), 371, 45, 10, true, $royalBlue);
        $text('INVOICE NUMBER', 371, 62, 7, true, $muted);
        $text($truncate($invoice['invoice_number'], 28), 371, 72, 10, true, $navy);
        $right('DATE  ' . date('d M Y', strtotime($invoice['invoice_date'])), 539, 85, 8, false, $muted);
        $line(44, 106, 551, [0.86, 0.89, 0.93]);

        if ($pageIndex === 0) {
            $rect(44, 112, 507, 112, $soft);
            $text('DEALER INFORMATION', 58, 122, 9, true, $royalBlue);

            $text('DEALER NAME', 58, 141, 8, true, $muted);
            $text($truncate($invoice['dealer_name_snapshot'], 40), 58, 152, 10, true, $bodyText);
            $text('PHONE NUMBER', 58, 169, 8, true, $muted);
            $text($truncate(format_pakistan_mobile((string)$invoice['dealer_phone_snapshot']) ?: '-', 34), 58, 180, 9, false, $bodyText);
            $text('ADDRESS', 58, 197, 8, true, $muted);
            $text($truncate($invoice['dealer_area_snapshot'] ?: '-', 78), 58, 208, 9, false, $bodyText);

            $text('DEALER CODE', 330, 141, 8, true, $muted);
            $text($truncate($invoice['dealer_code_snapshot'], 30), 330, 152, 10, true, $bodyText);
            $text('CNIC', 330, 169, 8, true, $muted);
            $text($truncate(format_pakistan_cnic((string)$invoice['dealer_cnic_snapshot']) ?: '-', 30), 330, 180, 9, false, $bodyText);
        }

        $tableTop = $pageIndex === 0 ? 242 : 122;
        $headerHeight = 26;
        $rowTop = $tableTop + $headerHeight;
        $rowHeight = 23;
        $currencyLabel = rtrim($currency, '.') . '.';
        $rect(44, $tableTop, 507, $headerHeight, $navy);
        $text('PACKAGE', 55, $tableTop + 8, 9, true, [1, 1, 1]);
        $right('QUANTITY', 354, $tableTop + 8, 9, true, [1, 1, 1]);
        $right('RATE (' . $currencyLabel . ')', 450, $tableTop + 8, 9, true, [1, 1, 1]);
        $right('TOTAL (' . $currencyLabel . ')', 540, $tableTop + 8, 9, true, [1, 1, 1]);

        $packageRowIndex = 0;
        foreach ($rows as $row) {
            if ($row['type'] === 'section') {
                $sectionHeight = 20;
                $rect(44, $rowTop, 507, $sectionHeight, $soft);
                $sectionDate = $row['date'] !== '' ? date('d M Y', strtotime($row['date'])) : '';
                $text('PURCHASE ADDED ON ' . $sectionDate, 55, $rowTop + 5, 8, true, $royalBlue);
                $rowTop += $sectionHeight;
                continue;
            }
            $item = $row['item'];
            $top = $rowTop;
            $rowBottom = $top + $rowHeight;
            if ($packageRowIndex % 2 === 1) $rect(44, $top, 507, $rowHeight, [0.992, 0.994, 0.997]);
            $text($truncate($item['package_name_snapshot'], 48), 55, $top + 6, 9, false, $bodyText);
            $right(number_format((int)$item['quantity']), 354, $top + 6, 9, false, $bodyText);
            $right(number_format((float)$item['wholesale_rate_snapshot'], 2), 450, $top + 6, 9, false, $bodyText);
            $right(number_format((float)$item['package_total_snapshot'], 2), 540, $top + 6, 9, true, $bodyText);
            $line(44, $rowBottom, 551, [0.90, 0.92, 0.95]);
            $rowTop = $rowBottom;
            $packageRowIndex++;
        }
        $tableBottom = $rowTop;

        if ($pageIndex === count($pageRows) - 1) {
            $totalTop = $tableBottom + 16;
            $text('TOTAL QUANTITY', 55, $totalTop + 9, 9, true, $muted);
            $text(number_format((int)$invoice['total_quantity']), 55, $totalTop + 24, 16, true, $navy);
            $manualPeriod = dealer_invoice_row_type($invoice) === 'manual_period';
            $manualSnapshot = $manualPeriod ? automation_manual_period_snapshot_values($invoice) : [];
            $summaryHeight = $manualPeriod ? 112 : 60;
            $rect(348, $totalTop, 203, $summaryHeight, $soft);
            $rect(348, $totalTop, 3, $summaryHeight, $royalBlue);
            if ($manualPeriod) {
                $text('Previous outstanding', 362, $totalTop + 8, 8, false, $muted);
                $right($currency . ' ' . number_format($manualSnapshot['opening_balance_snapshot'], 2), 539, $totalTop + 8, 8, false, $bodyText);
                $text('New package charges', 362, $totalTop + 23, 8, false, $muted);
                $right($currency . ' ' . number_format((float)$invoice['grand_total'], 2), 539, $totalTop + 23, 8, false, $bodyText);
                $text('Payments received', 362, $totalTop + 38, 8, false, $muted);
                $right($currency . ' ' . number_format($manualSnapshot['payments_received_snapshot'], 2), 539, $totalTop + 38, 8, false, $bodyText);
                $text('Remaining balance', 362, $totalTop + 53, 8, false, $muted);
                $right($currency . ' ' . number_format($manualSnapshot['remaining_balance_snapshot'], 2), 539, $totalTop + 53, 8, false, $bodyText);
                $text('TOTAL PAYABLE', 362, $totalTop + 72, 9, true, $muted);
                $right($currency . ' ' . number_format($manualSnapshot['total_payable_snapshot'], 2), 539, $totalTop + 88, 15, true, $navy);
            } else {
                $text('GRAND TOTAL', 362, $totalTop + 9, 9, true, $muted);
                $right($currency . ' ' . number_format((float)$invoice['grand_total'], 2), 539, $totalTop + 27, 22, true, $navy);
            }
        }

        $footerTop = $pageIndex === count($pageRows) - 1 ? min(770, $tableBottom + (dealer_invoice_row_type($invoice) === 'manual_period' ? 140 : 90)) : 770;
        $line(44, $footerTop, 551, [0.88, 0.90, 0.93]);
        $text('Thank you for your business.', 44, $footerTop + 8, 9, true, $navy);
        $footerDetails = trim(implode('  |  ', array_filter([
            $companyName,
            $companyPhone !== '' ? 'Phone: ' . $companyPhone : '',
        ], static fn($value) => trim((string)$value) !== '')));
        $text($truncate($footerDetails, 90), 44, $footerTop + 24, 8, false, $muted);
        $text('This is a computer-generated invoice.', 44, $footerTop + 37, 7, false, $muted);
        $right('Page ' . ($pageIndex + 1) . ' of ' . count($pageRows), 551, $footerTop + 37, 7, false, $muted);
        $streams[] = $content;
    }

    $objects = [
        1 => '<< /Type /Catalog /Pages 2 0 R >>',
        3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
        4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
    ];
    $pageRefs = [];
    foreach ($streams as $index => $stream) {
        $streamId = 5 + $index * 2;
        $pageId = $streamId + 1;
        $objects[$streamId] = '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream";
        $objects[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . $streamId . ' 0 R >>';
        $pageRefs[] = $pageId . ' 0 R';
    }
    $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $pageRefs) . '] /Count ' . count($pageRefs) . ' >>';
    ksort($objects);

    $pdf = "%PDF-1.4\n";
    $offsets = [0];
    foreach ($objects as $id => $object) {
        $offsets[$id] = strlen($pdf);
        $pdf .= $id . " 0 obj\n" . $object . "\nendobj\n";
    }
    $xrefOffset = strlen($pdf);
    $size = max(array_keys($objects)) + 1;
    $pdf .= "xref\n0 $size\n0000000000 65535 f \n";
    for ($id = 1; $id < $size; $id++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$id] ?? 0);
    }
    $pdf .= "trailer\n<< /Size $size /Root 1 0 R >>\nstartxref\n$xrefOffset\n%%EOF";
    return $pdf;
}

