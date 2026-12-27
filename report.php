<?php
require __DIR__ . '/lib.php';
require_once __DIR__ . '/dealer_finance.php';
require_login();
if (!is_dealer_session()) require_roles(['admin', 'super_admin'], (string)($_SESSION['user_role'] ?? ''));
$analyticsPage = basename((string)($_SERVER['SCRIPT_NAME'] ?? 'report.php')) === 'analytics.php';
$reportRoute = $analyticsPage ? 'analytics.php' : 'report.php';

function report_valid_month(string $value): bool {
    return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $value) === 1;
}

function report_valid_date(string $value): bool {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) return false;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $errors = DateTimeImmutable::getLastErrors();
    return $date instanceof DateTimeImmutable
        && (!$errors || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
        && $date->format('Y-m-d') === $value;
}

function report_period(string $prefix, array &$errors): array {
    $fallbackMonth = date('Y-m');
    $mode = (string)get($prefix . '_period', 'monthly');
    if (!in_array($mode, ['monthly', 'yearly', 'custom'], true)) {
        $errors[] = 'Invalid ' . ($prefix === 'c' ? 'customer' : 'dealer') . ' report period; monthly was selected.';
        $mode = 'monthly';
    }

    $monthDefault = $prefix === 'c' ? (string)get('month', $fallbackMonth) : $fallbackMonth;
    $month = (string)get($prefix . '_month', $monthDefault);
    if (!report_valid_month($month)) {
        $errors[] = 'Invalid month; the current month was selected.';
        $month = $fallbackMonth;
    }

    $year = (string)get($prefix . '_year', date('Y'));
    if (!preg_match('/^\d{4}$/D', $year) || (int)$year < 1970 || (int)$year > 2100) {
        $errors[] = 'Invalid year; the current year was selected.';
        $year = date('Y');
    }

    if ($mode === 'monthly') {
        $start = $month . '-01 00:00:00';
        $end = date('Y-m-d 00:00:00', strtotime($start . ' +1 month'));
        $label = date('F Y', strtotime($start));
        $fromInput = substr($start, 0, 10);
        $toInput = date('Y-m-d', strtotime($end . ' -1 day'));
    } elseif ($mode === 'yearly') {
        $start = $year . '-01-01 00:00:00';
        $end = ((int)$year + 1) . '-01-01 00:00:00';
        $label = $year;
        $fromInput = substr($start, 0, 10);
        $toInput = date('Y-m-d', strtotime($end . ' -1 day'));
    } else {
        $fromInput = (string)get($prefix . '_from', date('Y-m-01'));
        $toInput = (string)get($prefix . '_to', date('Y-m-d'));
        if (!report_valid_date($fromInput) || !report_valid_date($toInput)
            || $fromInput > $toInput
            || (strtotime($toInput . ' +1 day') - strtotime($fromInput)) > 366 * 86400) {
            $errors[] = 'Invalid custom date range; monthly was selected.';
            $mode = 'monthly';
            $start = $month . '-01 00:00:00';
            $end = date('Y-m-d 00:00:00', strtotime($start . ' +1 month'));
            $label = date('F Y', strtotime($start));
            $fromInput = substr($start, 0, 10);
            $toInput = date('Y-m-d', strtotime($end . ' -1 day'));
        } else {
            $start = $fromInput . ' 00:00:00';
            $end = date('Y-m-d 00:00:00', strtotime($toInput . ' +1 day'));
            $label = date('d M Y', strtotime($fromInput)) . ' – ' . date('d M Y', strtotime($toInput));
        }
    }

    $firstMonth = date('Y-m', strtotime($start));
    $lastMonth = date('Y-m', strtotime($end . ' -1 second'));
    $months = [];
    $cursor = strtotime($firstMonth . '-01');
    $last = strtotime($lastMonth . '-01');
    while ($cursor <= $last && count($months) < 14) {
        $months[] = date('Y-m', $cursor);
        $cursor = strtotime('+1 month', $cursor);
    }
    if ($mode === 'monthly') {
        $anchor = strtotime($month . '-01');
        $months = [];
        for ($i = 11; $i >= 0; $i--) $months[] = date('Y-m', strtotime("-$i months", $anchor));
    }

    $chartStart = $mode === 'monthly' ? $months[0] . '-01 00:00:00' : $start;
    $chartEnd = $end;
    return [
        'mode' => $mode, 'month' => $month, 'year' => $year, 'from' => $fromInput, 'to' => $toInput,
        'start' => $start, 'end' => $end, 'label' => $label, 'first_month' => $firstMonth,
        'last_month' => $lastMonth, 'month_end' => date('Y-m', strtotime($lastMonth . '-01 +1 month')),
        'as_of' => date('Y-m-d H:i:s', strtotime($end) - 1), 'months' => $months,
        'chart_start' => $chartStart, 'chart_end' => $chartEnd,
    ];
}

function report_url(array $params, string $page = 'report.php'): string {
    if (($params['tab'] ?? null) === 'customers') unset($params['tab']);
    $params = array_filter($params, static fn($value) => $value !== null && $value !== '');
    return $page . ($params ? '?' . http_build_query($params) : '');
}

function report_period_state(string $prefix, array $period, string $packageValue = 'all'): array {
    $state = [];
    if ($period['mode'] !== 'monthly') $state[$prefix . '_period'] = $period['mode'];

    if ($period['mode'] === 'monthly') {
        if ($period['month'] !== date('Y-m')) $state[$prefix . '_month'] = $period['month'];
    } elseif ($period['mode'] === 'yearly') {
        if ($period['year'] !== date('Y')) $state[$prefix . '_year'] = $period['year'];
    } else {
        $state[$prefix . '_from'] = $period['from'];
        $state[$prefix . '_to'] = $period['to'];
    }

    if ($prefix === 'c' && $packageValue !== 'all') $state['c_package_id'] = $packageValue;
    return $state;
}

function report_csv_value($value): string {
    if ($value === null) return '';
    if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) return (string)$value;
    $text = (string)$value;
    return preg_match('/^[\t\r\n ]*[=+\-@]/', $text) ? "'" . $text : $text;
}

function report_csv_row($stream, array $values): void {
    fputcsv($stream, array_map('report_csv_value', $values));
}

function report_bar_chart(array $rows, bool $isMoney = false): void {
    if (!$rows) {
        echo '<div class="report-empty">No data is available for this filter.</div>';
        return;
    }
    $max = 0.0;
    foreach ($rows as $row) $max = max($max, (float)$row['value']);
    $max = max(1.0, $max);
    echo '<div class="report-bar-list">';
    foreach ($rows as $row) {
        $value = (float)$row['value'];
        $width = max(0, min(100, $value / $max * 100));
        $display = $isMoney ? cur() . ' ' . money($value) : number_format($value);
        echo '<div class="report-bar-row"><div class="report-bar-heading"><span>' . e($row['label']) . '</span><b>' . e($display) . '</b></div>'
            . '<div class="report-bar-track" role="img" aria-label="' . e($row['label'] . ': ' . $display) . '"><span style="width:' . number_format($width, 2, '.', '') . '%"></span></div></div>';
    }
    echo '</div>';
}

function report_stacked_bar_chart(array $rows, array $months): void {
    if (!$rows) {
        echo '<div class="report-empty">No dealer collection data is available for this filter.</div>';
        return;
    }
    $colors = ['#3977e8', '#12a68a', '#f4a340', '#8b5cf6', '#e25568', '#0891b2',
        '#65a30d', '#d946ef', '#ea580c', '#475569', '#0f766e', '#6366f1'];
    $max = 0.0;
    foreach ($rows as $row) $max = max($max, array_sum($row['values']));
    $max = max(1.0, $max);
    echo '<div class="report-stacked-list">';
    foreach ($rows as $row) {
        $total = array_sum($row['values']);
        echo '<div class="report-stacked-row"><div class="report-bar-heading"><span>' . e($row['label']) . '</span><b>' . e(cur() . ' ' . money($total)) . '</b></div><div class="report-stacked-track" role="img" aria-label="' . e($row['label'] . ': ' . cur() . ' ' . money($total)) . '">';
        foreach ($months as $index => $monthKey) {
            $value = (float)($row['values'][$monthKey] ?? 0);
            if ($value <= 0) continue;
            $width = min(100, $value / $max * 100);
            echo '<span style="width:' . number_format($width, 2, '.', '') . '%;background:' . $colors[$index % count($colors)] . '" title="' . e(date('M Y', strtotime($monthKey . '-01')) . ': ' . cur() . ' ' . money($value)) . '"></span>';
        }
        echo '</div></div>';
    }
    echo '</div><div class="report-stacked-legend">';
    foreach ($months as $index => $monthKey) {
        echo '<span><i style="background:' . $colors[$index % count($colors)] . '"></i>' . e(date('M y', strtotime($monthKey . '-01'))) . '</span>';
    }
    echo '</div>';
}

function report_line_chart(array $labels, array $series, string $ariaLabel, bool $isMoney = false): void {
    if (!$labels || !$series) {
        echo '<div class="report-empty">No data is available for this filter.</div>';
        return;
    }
    $width = 820;
    $height = 300;
    $left = 58;
    $right = 18;
    $top = 24;
    $bottom = 54;
    $plotWidth = $width - $left - $right;
    $plotHeight = $height - $top - $bottom;
    $max = 0.0;
    foreach ($series as $line) foreach ($line['values'] as $value) $max = max($max, (float)$value);
    $max = max(1.0, $max);
    echo '<div class="report-line-chart"><svg viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-label="' . e($ariaLabel) . '">';
    for ($i = 0; $i <= 4; $i++) {
        $y = $top + ($plotHeight * $i / 4);
        $tick = $max * (4 - $i) / 4;
        $tickLabel = $isMoney ? cur() . ' ' . money($tick) : number_format($tick, 0);
        echo '<line x1="' . $left . '" y1="' . number_format($y, 1, '.', '') . '" x2="' . ($width - $right) . '" y2="' . number_format($y, 1, '.', '') . '" class="report-gridline"/>'
            . '<text x="' . ($left - 8) . '" y="' . number_format($y + 4, 1, '.', '') . '" text-anchor="end" class="report-axis-label">' . e($tickLabel) . '</text>';
    }
    $count = count($labels);
    foreach ($labels as $index => $label) {
        $x = $count === 1 ? $left + $plotWidth / 2 : $left + $plotWidth * $index / ($count - 1);
        echo '<text x="' . number_format($x, 1, '.', '') . '" y="' . ($height - 24) . '" text-anchor="middle" class="report-axis-label">' . e($label) . '</text>';
    }
    foreach ($series as $lineIndex => $line) {
        $color = $line['color'] ?? ($lineIndex === 0 ? '#3977e8' : '#12a68a');
        $points = [];
        foreach ($labels as $index => $label) {
            $value = (float)($line['values'][$index] ?? 0);
            $x = $count === 1 ? $left + $plotWidth / 2 : $left + $plotWidth * $index / ($count - 1);
            $y = $top + $plotHeight - ($value / $max * $plotHeight);
            $points[] = [number_format($x, 1, '.', ''), number_format($y, 1, '.', ''), $value, $label];
        }
        $pointString = implode(' ', array_map(function ($point) { return $point[0] . ',' . $point[1]; }, $points));
        echo '<polyline points="' . e($pointString) . '" fill="none" stroke="' . e($color) . '" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>';
        foreach ($points as $point) {
            $pointLabel = $isMoney ? cur() . ' ' . number_format($point[2], 2) : number_format($point[2], 2);
            echo '<circle cx="' . $point[0] . '" cy="' . $point[1] . '" r="4" fill="' . e($color) . '"><title>' . e($point[3] . ' · ' . $line['label'] . ': ' . $pointLabel) . '</title></circle>';
        }
        $legendX = $left + $lineIndex * 170;
        echo '<line x1="' . $legendX . '" y1="' . ($height - 7) . '" x2="' . ($legendX + 18) . '" y2="' . ($height - 7) . '" stroke="' . e($color) . '" stroke-width="3"/>'
            . '<text x="' . ($legendX + 24) . '" y="' . ($height - 3) . '" class="report-legend-label">' . e($line['label']) . '</text>';
    }
    echo '</svg></div>';
}

function report_doughnut(array $segments, int $total): void {
    $colors = ['#3977e8', '#f4a340', '#e25568', '#8b95a7'];
    $circumference = 2 * M_PI * 54;
    echo '<div class="report-donut-wrap"><svg class="report-donut" viewBox="0 0 160 160" role="img" aria-label="Customer status distribution">';
    echo '<circle cx="80" cy="80" r="54" fill="none" stroke="#edf0f5" stroke-width="22"/>';
    $offset = 0.0;
    if ($total > 0) {
        foreach ($segments as $index => $segment) {
            $value = max(0, (int)$segment['value']);
            if ($value === 0) continue;
            $length = $value / $total * $circumference;
            echo '<circle cx="80" cy="80" r="54" fill="none" stroke="' . $colors[$index % count($colors)] . '" stroke-width="22"'
                . ' stroke-dasharray="' . number_format($length, 2, '.', '') . ' ' . number_format($circumference - $length, 2, '.', '') . '"'
                . ' stroke-dashoffset="' . number_format(-$offset, 2, '.', '') . '" transform="rotate(-90 80 80)"><title>'
                . e($segment['label'] . ': ' . number_format($value)) . '</title></circle>';
            $offset += $length;
        }
    }
    echo '<text x="80" y="76" text-anchor="middle" class="report-donut-total">' . number_format($total) . '</text><text x="80" y="96" text-anchor="middle" class="report-donut-caption">Customers</text></svg><div class="report-donut-legend">';
    foreach ($segments as $index => $segment) {
        echo '<div><i style="background:' . $colors[$index % count($colors)] . '"></i><span>' . e($segment['label']) . '</span><b>' . number_format((int)$segment['value']) . '</b></div>';
    }
    echo '</div></div>';
}

function report_empty_row(int $columns, string $message): void {
    echo '<tr><td colspan="' . $columns . '" class="report-empty-cell">' . e($message) . '</td></tr>';
}

function report_pagination_block(array $pager, string $pageParam, string $ariaLabel, string $noun): void {
    $total = max(0, (int)($pager['total'] ?? 0));
    $start = $total > 0 ? (int)$pager['offset'] + 1 : 0;
    $end = min($total, (int)$pager['offset'] + (int)$pager['per_page']);
    echo '<div class="report-pager-row no-print"><p class="report-pager-summary">Showing <strong>'
        . number_format($start) . '–' . number_format($end) . '</strong> of <strong>' . number_format($total)
        . '</strong> ' . e($noun) . '</p><div class="report-pager-links">'
        . render_pagination($pager, $pageParam, $ariaLabel) . '</div></div>';
}

$csvMode = (string)get('csv');
$section = $csvMode === 'dealers' ? 'dealers' : (in_array($csvMode, ['customers', '1'], true) ? 'customers' : (string)get('tab', 'customers'));
if (!in_array($section, ['customers', 'dealers'], true)) $section = 'customers';
$newCustomerPage = q_int('c_new_page', 1, 1, 100000);
$billingCustomerPage = q_int('c_billing_page', 1, 1, 100000);
$dealerPerformancePage = q_int('d_page', 1, 1, 100000);

$filterErrors = [];
$cPeriod = report_period('c', $filterErrors);
$dPeriod = report_period('d', $filterErrors);
$packages = all("SELECT id, name FROM packages ORDER BY active DESC, name");
$packageValue = (string)get('c_package_id', 'all');
$packageId = null;
if ($packageValue !== 'all') {
    $packageId = filter_var($packageValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$packageId || !in_array((int)$packageId, array_map('intval', array_column($packages, 'id')), true)) {
        $filterErrors[] = 'Unknown package filter; all packages were selected.';
        $packageId = null;
        $packageValue = 'all';
    }
}

$isDealer = is_dealer_session();
$dealerOptions = [];
$selectedDealerId = null;
if ($isDealer) {
    $selectedDealerId = current_dealer_id();
    if ($selectedDealerId === null || $selectedDealerId < 1) {
        http_response_code(403);
        exit('Dealer report scope is unavailable.');
    }
    $dealerOptions = all("SELECT id, name, code FROM dealers WHERE id = ?", [$selectedDealerId]);
} else {
    $dealerOptions = all("SELECT id, name, code FROM dealers ORDER BY name, id");
    $dealerValue = (string)get('d_dealer_id', 'all');
    if ($dealerValue !== 'all') {
        $validatedDealerId = filter_var($dealerValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $knownDealerIds = array_map('intval', array_column($dealerOptions, 'id'));
        if (!$validatedDealerId || !in_array((int)$validatedDealerId, $knownDealerIds, true)) {
            $filterErrors[] = 'Unknown dealer filter; all dealers were selected.';
        } else {
            $selectedDealerId = (int)$validatedDealerId;
        }
    }
}
$dealerValue = $isDealer ? (string)$selectedDealerId : ($selectedDealerId === null ? 'all' : (string)$selectedDealerId);

$ownership = customer_ownership_scope();
$customerScopeSql = $ownership['sql'];
$customerScopeParams = $ownership['params'];
$customerFilterSql = $customerScopeSql . ($packageId !== null ? ' AND c.package_id = ?' : '');
$customerFilterParams = $customerScopeParams;
if ($packageId !== null) $customerFilterParams[] = (int)$packageId;

$customerState = report_period_state('c', $cPeriod, $packageValue);
$dealerState = report_period_state('d', $dPeriod);
if (!$isDealer && $selectedDealerId !== null) $dealerState['d_dealer_id'] = $dealerValue;
$customerTabUrl = report_url(array_merge($customerState, $dealerState, ['tab' => 'customers']), $reportRoute) . '#customer-reports';
$dealerTabUrl = report_url(array_merge($customerState, $dealerState, ['tab' => 'dealers']), $reportRoute) . '#dealer-reports';
$customerResetUrl = report_url(array_merge($dealerState, ['tab' => 'customers']), $reportRoute) . '#customer-reports';
$dealerResetUrl = report_url(array_merge($customerState, ['tab' => 'dealers']), $reportRoute) . '#dealer-reports';
$customerCsvUrl = report_url(array_merge($customerState, $dealerState, ['tab' => 'customers', 'csv' => 'customers']));
$dealerCsvUrl = report_url(array_merge($customerState, $dealerState, ['tab' => 'dealers', 'csv' => 'dealers']));
$reportPaginationState = [];
if ($section === 'customers') {
    if ($newCustomerPage > 1) $reportPaginationState['c_new_page'] = $newCustomerPage;
    if ($billingCustomerPage > 1) $reportPaginationState['c_billing_page'] = $billingCustomerPage;
} elseif ($dealerPerformancePage > 1) {
    $reportPaginationState['d_page'] = $dealerPerformancePage;
}
$canonicalParams = array_merge($customerState, $dealerState, ['tab' => $section], $reportPaginationState);
$canonicalUrl = report_url($canonicalParams, $reportRoute);
$canonicalQuery = (string)(parse_url($canonicalUrl, PHP_URL_QUERY) ?: '');
if ($csvMode === '' && !$filterErrors && (string)($_SERVER['QUERY_STRING'] ?? '') !== $canonicalQuery) {
    redirect($canonicalUrl . ($section === 'dealers' ? '#dealer-reports' : '#customer-reports'));
}

$customerStats = one(
    "SELECT COUNT(*) AS total,
            COALESCE(SUM(c.created_at >= ? AND c.created_at < ?),0) AS new_count,
            COALESCE(SUM(c.status = 'active' AND (c.expiry_date IS NULL OR c.expiry_date > ?)),0) AS active_count,
            COALESCE(SUM(c.status = 'active' AND c.expiry_date > ? AND c.expiry_date <= ?),0) AS expiring_count,
            COALESCE(SUM(c.status = 'active' AND c.expiry_date <= ?),0) AS expired_count,
            COALESCE(SUM(c.status = 'inactive'),0) AS inactive_count
     FROM customers c WHERE c.created_at < ?{$customerFilterSql}",
    array_merge([$cPeriod['start'], $cPeriod['end'], $cPeriod['as_of'], $cPeriod['as_of'],
        date('Y-m-d H:i:s', strtotime($cPeriod['as_of'] . ' +' . reminder_days() . ' days')),
        $cPeriod['as_of'], $cPeriod['end']], $customerFilterParams)
);
$statusRows = one(
    "SELECT COALESCE(SUM(c.status = 'active' AND (c.expiry_date IS NULL OR c.expiry_date > ?)),0) AS active_count,
            COALESCE(SUM(c.status = 'active' AND c.expiry_date > ? AND c.expiry_date <= ?),0) AS expiring_count,
            COALESCE(SUM(c.status = 'active' AND c.expiry_date <= ?),0) AS expired_count,
            COALESCE(SUM(c.status = 'inactive'),0) AS inactive_count
     FROM customers c WHERE c.created_at < ?{$customerFilterSql}",
    array_merge([
        date('Y-m-d H:i:s', strtotime($cPeriod['as_of'] . ' +' . reminder_days() . ' days')),
        $cPeriod['as_of'], date('Y-m-d H:i:s', strtotime($cPeriod['as_of'] . ' +' . reminder_days() . ' days')),
        $cPeriod['as_of'], $cPeriod['end'],
    ], $customerFilterParams)
);

$customerGrowthRows = all(
    "SELECT DATE_FORMAT(c.created_at, '%Y-%m') AS month, COUNT(*) AS total
     FROM customers c WHERE c.created_at >= ? AND c.created_at < ?{$customerFilterSql}
     GROUP BY DATE_FORMAT(c.created_at, '%Y-%m') ORDER BY month",
    array_merge([$cPeriod['chart_start'], $cPeriod['chart_end']], $customerFilterParams)
);
$customerGrowthByMonth = [];
foreach ($customerGrowthRows as $row) $customerGrowthByMonth[$row['month']] = (int)$row['total'];
$customerGrowthSeed = (int)val(
    "SELECT COUNT(*) FROM customers c WHERE c.created_at < ?{$customerFilterSql}",
    array_merge([$cPeriod['chart_start']], $customerFilterParams)
);
$customerGrowth = [];
$cumulativeCustomers = $customerGrowthSeed;
foreach ($cPeriod['months'] as $monthKey) {
    $newCount = $customerGrowthByMonth[$monthKey] ?? 0;
    $cumulativeCustomers += $newCount;
    $customerGrowth[] = ['month' => $monthKey, 'label' => date('M y', strtotime($monthKey . '-01')),
        'new' => $newCount, 'total' => $cumulativeCustomers];
}

$customerStatusTrend = [];
foreach ($cPeriod['months'] as $monthKey) {
    $bucketEnd = date('Y-m-d 00:00:00', strtotime($monthKey . '-01 +1 month'));
    if ($bucketEnd > $cPeriod['end']) $bucketEnd = $cPeriod['end'];
    $asOfBucket = date('Y-m-d H:i:s', strtotime($bucketEnd) - 1);
    $row = one(
        "SELECT COALESCE(SUM(c.status = 'active' AND (c.expiry_date IS NULL OR c.expiry_date > ?)),0) AS active_count,
                COALESCE(SUM(c.status = 'active' AND c.expiry_date <= ?),0) AS expired_count
         FROM customers c WHERE c.created_at < ?{$customerFilterSql}",
        array_merge([$asOfBucket, $asOfBucket, $bucketEnd], $customerFilterParams)
    );
    $customerStatusTrend[] = ['label' => date('M y', strtotime($monthKey . '-01')),
        'active' => (int)$row['active_count'], 'expired' => (int)$row['expired_count']];
}

$packageRows = all(
    "SELECT COALESCE(p.name, 'Unassigned') AS label, COUNT(*) AS total
     FROM customers c LEFT JOIN packages p ON p.id = c.package_id
     WHERE c.created_at < ?{$customerFilterSql}
     GROUP BY c.package_id, p.name ORDER BY total DESC, label",
    array_merge([$cPeriod['end']], $customerFilterParams)
);
$customerPackageChart = array_map(function ($row) { return ['label' => $row['label'], 'value' => (int)$row['total']]; }, $packageRows);
$customerStatusSegments = [
    ['label' => 'Active', 'value' => (int)$statusRows['active_count']],
    ['label' => 'Expiring soon', 'value' => (int)$statusRows['expiring_count']],
    ['label' => 'Expired', 'value' => (int)$statusRows['expired_count']],
    ['label' => 'Inactive', 'value' => (int)$statusRows['inactive_count']],
];
$customerStatusTotal = array_sum(array_column($customerStatusSegments, 'value'));

$newCustomerQuery = "SELECT c.id, c.name, c.user_id, c.phone, c.created_at, c.expiry_date, c.status, p.name AS package_name
                     FROM customers c LEFT JOIN packages p ON p.id = c.package_id
                     WHERE c.created_at >= ? AND c.created_at < ?{$customerFilterSql}
                     ORDER BY c.created_at DESC, c.id DESC";
$newCustomerParams = array_merge([$cPeriod['start'], $cPeriod['end']], $customerFilterParams);
$newCustomerTotal = (int)val(
    "SELECT COUNT(*) FROM customers c WHERE c.created_at >= ? AND c.created_at < ?{$customerFilterSql}",
    $newCustomerParams
);
$newCustomerPager = page_window($newCustomerTotal, $newCustomerPage, 20);
$newCustomerPager['total'] = $newCustomerTotal;
$newCustomerRows = all(
    $newCustomerQuery . (in_array($csvMode, ['customers', '1'], true)
        ? ''
        : " LIMIT {$newCustomerPager['per_page']} OFFSET {$newCustomerPager['offset']}"),
    $newCustomerParams
);

$billStartMonth = $cPeriod['first_month'];
$billEndMonth = $cPeriod['month_end'];
$billingTotals = one(
    "SELECT COUNT(*) AS bill_count, COALESCE(SUM(b.amount),0) AS billed,
            COALESCE(SUM(b.paid_amount),0) AS recovered,
            COALESCE(SUM(b.status = 'paid'),0) AS paid_count,
            COALESCE(SUM(b.status = 'partial'),0) AS partial_count,
            COALESCE(SUM(b.status = 'unpaid'),0) AS unpaid_count
     FROM bills b JOIN customers c ON c.id = b.customer_id
     WHERE b.bill_month >= ? AND b.bill_month < ?{$customerFilterSql}",
    array_merge([$billStartMonth, $billEndMonth], $customerFilterParams)
);
$periodCollection = (float)val(
    "SELECT COALESCE(SUM(p.amount),0) FROM payments p JOIN customers c ON c.id = p.customer_id
     WHERE p.paid_at >= ? AND p.paid_at < ?{$customerFilterSql}",
    array_merge([$cPeriod['start'], $cPeriod['end']], $customerFilterParams)
);
$allocationSplit = one(
    "SELECT COALESCE(SUM(CASE WHEN b.bill_month >= ? AND b.bill_month < ? THEN a.amount ELSE 0 END),0) AS period_amount,
            COALESCE(SUM(CASE WHEN b.bill_month < ? THEN a.amount ELSE 0 END),0) AS older_amount,
            COALESCE(SUM(CASE WHEN b.bill_month >= ? THEN a.amount ELSE 0 END),0) AS future_amount
     FROM payment_allocations a
     JOIN payments p ON p.id = a.payment_id
     JOIN bills b ON b.id = a.bill_id
     JOIN customers c ON c.id = b.customer_id AND c.id = p.customer_id
     WHERE p.paid_at >= ? AND p.paid_at < ?{$customerFilterSql}",
    array_merge([$billStartMonth, $billEndMonth, $billStartMonth, $billEndMonth,
        $cPeriod['start'], $cPeriod['end']], $customerFilterParams)
);
$unallocatedCollection = $periodCollection - (float)$allocationSplit['period_amount']
    - (float)$allocationSplit['older_amount'] - (float)$allocationSplit['future_amount'];
$currentOutstanding = (float)val(
    "SELECT COALESCE(SUM(b.amount - b.paid_amount),0) FROM bills b JOIN customers c ON c.id = b.customer_id
     WHERE b.status <> 'paid'{$customerFilterSql}",
    $customerFilterParams
);
$billingTrendBills = all(
    "SELECT b.bill_month AS month, COALESCE(SUM(b.amount),0) AS billed, COALESCE(SUM(b.paid_amount),0) AS recovered
     FROM bills b JOIN customers c ON c.id = b.customer_id
     WHERE b.bill_month >= ? AND b.bill_month < ?{$customerFilterSql}
     GROUP BY b.bill_month ORDER BY b.bill_month",
    array_merge([
        date('Y-m', strtotime($cPeriod['chart_start'])),
        date('Y-m', strtotime(date('Y-m', strtotime($cPeriod['chart_end'] . ' -1 second')) . '-01 +1 month')),
    ], $customerFilterParams)
);
$billingTrendByMonth = [];
foreach ($billingTrendBills as $row) $billingTrendByMonth[$row['month']] = ['billed' => (float)$row['billed'], 'recovered' => (float)$row['recovered']];
$collectionTrendRows = all(
    "SELECT DATE_FORMAT(p.paid_at, '%Y-%m') AS month, COALESCE(SUM(p.amount),0) AS total
     FROM payments p JOIN customers c ON c.id = p.customer_id
     WHERE p.paid_at >= ? AND p.paid_at < ?{$customerFilterSql}
     GROUP BY DATE_FORMAT(p.paid_at, '%Y-%m') ORDER BY month",
    array_merge([$cPeriod['chart_start'], $cPeriod['chart_end']], $customerFilterParams)
);
$collectionTrendByMonth = [];
foreach ($collectionTrendRows as $row) $collectionTrendByMonth[$row['month']] = (float)$row['total'];
$customerBillingTrend = [];
foreach ($cPeriod['months'] as $monthKey) {
    $billMonth = $billingTrendByMonth[$monthKey] ?? ['billed' => 0.0, 'recovered' => 0.0];
    $customerBillingTrend[] = ['label' => date('M y', strtotime($monthKey . '-01')),
        'billed' => $billMonth['billed'], 'collection' => $collectionTrendByMonth[$monthKey] ?? 0.0];
}

$billingCustomerQuery =
    "SELECT c.id, c.name, c.user_id, c.phone,
            (SELECT COALESCE(SUM(b.amount),0) FROM bills b WHERE b.customer_id = c.id AND b.bill_month >= ? AND b.bill_month < ?) AS billed,
            (SELECT COALESCE(SUM(b.paid_amount),0) FROM bills b WHERE b.customer_id = c.id AND b.bill_month >= ? AND b.bill_month < ?) AS recovered,
            (SELECT COALESCE(SUM(p.amount),0) FROM payments p WHERE p.customer_id = c.id AND p.paid_at >= ? AND p.paid_at < ?) AS collected,
            (SELECT COALESCE(SUM(b.amount - b.paid_amount),0) FROM bills b WHERE b.customer_id = c.id AND b.status <> 'paid') AS outstanding
     FROM customers c
     WHERE (
        EXISTS (SELECT 1 FROM bills b WHERE b.customer_id = c.id AND b.bill_month >= ? AND b.bill_month < ?)
        OR EXISTS (SELECT 1 FROM payments p WHERE p.customer_id = c.id AND p.paid_at >= ? AND p.paid_at < ?)
     ){$customerFilterSql}";
$billingCustomerQuery .= " ORDER BY outstanding DESC, c.name";
$billingCustomerParams = array_merge([$billStartMonth, $billEndMonth, $cPeriod['start'], $cPeriod['end']], $customerFilterParams);
$billingCustomerTotal = (int)val(
    "SELECT COUNT(*) FROM customers c
     WHERE (
        EXISTS (SELECT 1 FROM bills b WHERE b.customer_id = c.id AND b.bill_month >= ? AND b.bill_month < ?)
        OR EXISTS (SELECT 1 FROM payments p WHERE p.customer_id = c.id AND p.paid_at >= ? AND p.paid_at < ?)
     ){$customerFilterSql}",
    $billingCustomerParams
);
$billingCustomerPager = page_window($billingCustomerTotal, $billingCustomerPage, 20);
$billingCustomerPager['total'] = $billingCustomerTotal;
$billingCustomerRows = all(
    $billingCustomerQuery . ($csvMode === '1'
        ? ''
        : " LIMIT {$billingCustomerPager['per_page']} OFFSET {$billingCustomerPager['offset']}"),
    array_merge([$billStartMonth, $billEndMonth, $billStartMonth, $billEndMonth,
        $cPeriod['start'], $cPeriod['end']], $billingCustomerParams)
);

$dealerWhereSql = $selectedDealerId !== null ? ' AND d.id = ?' : '';
$dealerWhereParams = $selectedDealerId !== null ? [$selectedDealerId] : [];
$dealerStats = one(
    "SELECT COUNT(*) AS total, COALESCE(SUM(d.status = 'active'),0) AS active,
            COALESCE(SUM(d.created_at >= ? AND d.created_at < ?),0) AS new_count
     FROM dealers d WHERE d.created_at < ?{$dealerWhereSql}",
    array_merge([$dPeriod['start'], $dPeriod['end'], $dPeriod['end']], $dealerWhereParams)
);
$dealerRows = all(
    "SELECT d.id, d.name, d.code, d.status, d.created_at
     FROM dealers d WHERE d.created_at < ?{$dealerWhereSql} ORDER BY d.name, d.id",
    array_merge([$dPeriod['end']], $dealerWhereParams)
);
$dealerInvoiceSource = dealer_settlement_invoice_source_sql();
$dealerInvoiceFinancialRows = all(
    "SELECT dealer_id,
            COALESCE(SUM(CASE WHEN invoice_date >= ? AND invoice_date < ? THEN grand_total ELSE 0 END),0) AS period_invoiced,
            COALESCE(SUM(grand_total),0) AS invoiced_by_period_end
     FROM {$dealerInvoiceSource} AS invoice_rows
     WHERE invoice_date < ?
     GROUP BY dealer_id",
    [$dPeriod['start'], $dPeriod['end'], $dPeriod['end']]
);
$dealerPaymentFinancialRows = all(
    "SELECT dealer_id,
            COALESCE(SUM(CASE WHEN paid_at >= ? AND paid_at < ? THEN amount ELSE 0 END),0) AS period_received,
            COALESCE(SUM(amount),0) AS received_by_period_end
     FROM dealer_payments
     WHERE paid_at < ?
     GROUP BY dealer_id",
    [$dPeriod['start'], $dPeriod['end'], $dPeriod['end']]
);
$dealerInvoicesByPeriod = [];
$dealerInvoicedByPeriodEnd = [];
$dealerPaymentsByPeriod = [];
$dealerReceivedByPeriodEnd = [];
foreach ($dealerInvoiceFinancialRows as $row) {
    $dealerId = (int)$row['dealer_id'];
    $dealerInvoicesByPeriod[$dealerId] = (float)$row['period_invoiced'];
    $dealerInvoicedByPeriodEnd[$dealerId] = (float)$row['invoiced_by_period_end'];
}
foreach ($dealerPaymentFinancialRows as $row) {
    $dealerId = (int)$row['dealer_id'];
    $dealerPaymentsByPeriod[$dealerId] = (float)$row['period_received'];
    $dealerReceivedByPeriodEnd[$dealerId] = (float)$row['received_by_period_end'];
}

if ($isDealer) {
    $dealerCustomerScopeSql = ' AND c.dealer_id = ?';
    $dealerCustomerScopeParams = [$selectedDealerId];
} elseif ($selectedDealerId !== null) {
    $dealerCustomerScopeSql = ' AND c.dealer_id = ?';
    $dealerCustomerScopeParams = [$selectedDealerId];
} else {
    $dealerCustomerScopeSql = ' AND c.dealer_id IS NOT NULL';
    $dealerCustomerScopeParams = [];
}
$dealerCustomerTotalRows = all(
    "SELECT c.dealer_id, COUNT(*) AS total
     FROM customers c WHERE c.created_at < ?{$dealerCustomerScopeSql}
     GROUP BY c.dealer_id",
    array_merge([$dPeriod['end']], $dealerCustomerScopeParams)
);
$dealerCustomerNewRows = all(
    "SELECT c.dealer_id, COUNT(*) AS total
     FROM customers c WHERE c.created_at >= ? AND c.created_at < ?{$dealerCustomerScopeSql}
     GROUP BY c.dealer_id",
    array_merge([$dPeriod['start'], $dPeriod['end']], $dealerCustomerScopeParams)
);
$dealerCollectionRows = all(
    "SELECT c.dealer_id, COALESCE(SUM(p.amount),0) AS total
     FROM payments p JOIN customers c ON c.id = p.customer_id
     WHERE p.paid_at >= ? AND p.paid_at < ?{$dealerCustomerScopeSql}
     GROUP BY c.dealer_id",
    array_merge([$dPeriod['start'], $dPeriod['end']], $dealerCustomerScopeParams)
);
$dealerOutstandingRows = all(
    "SELECT c.dealer_id, COALESCE(SUM(b.amount - b.paid_amount),0) AS total
     FROM bills b JOIN customers c ON c.id = b.customer_id
     WHERE b.status <> 'paid'{$dealerCustomerScopeSql}
     GROUP BY c.dealer_id",
    $dealerCustomerScopeParams
);
$dealerCustomerTotals = [];
$dealerCustomerNew = [];
$dealerCollections = [];
$dealerOutstanding = [];
foreach ($dealerCustomerTotalRows as $row) $dealerCustomerTotals[(int)$row['dealer_id']] = (int)$row['total'];
foreach ($dealerCustomerNewRows as $row) $dealerCustomerNew[(int)$row['dealer_id']] = (int)$row['total'];
foreach ($dealerCollectionRows as $row) $dealerCollections[(int)$row['dealer_id']] = (float)$row['total'];
foreach ($dealerOutstandingRows as $row) $dealerOutstanding[(int)$row['dealer_id']] = (float)$row['total'];
$dealerPerformance = [];
foreach ($dealerRows as $row) {
    $id = (int)$row['id'];
    $dealerInvoicedToEnd = $dealerInvoicedByPeriodEnd[$id] ?? 0.0;
    $dealerReceivedToEnd = $dealerReceivedByPeriodEnd[$id] ?? 0.0;
    $dealerPerformance[] = [
        'id' => $id, 'name' => $row['name'], 'code' => $row['code'], 'status' => $row['status'],
        'created_at' => $row['created_at'], 'customers' => $dealerCustomerTotals[$id] ?? 0,
        'new_customers' => $dealerCustomerNew[$id] ?? 0, 'collection' => $dealerCollections[$id] ?? 0.0,
        'outstanding' => $dealerOutstanding[$id] ?? 0.0,
        'dealer_invoiced' => $dealerInvoicesByPeriod[$id] ?? 0.0,
        'dealer_received' => $dealerPaymentsByPeriod[$id] ?? 0.0,
        'dealer_balance' => max(0.0, $dealerInvoicedToEnd - $dealerReceivedToEnd),
        'dealer_credit' => max(0.0, $dealerReceivedToEnd - $dealerInvoicedToEnd),
    ];
}
$dealerCustomerTotal = array_sum(array_column($dealerPerformance, 'customers'));
$dealerCustomerNewTotal = array_sum(array_column($dealerPerformance, 'new_customers'));
$dealerCollectionTotal = array_sum(array_column($dealerPerformance, 'collection'));
$dealerOutstandingTotal = array_sum(array_column($dealerPerformance, 'outstanding'));
$dealerInvoiceTotal = array_sum(array_column($dealerPerformance, 'dealer_invoiced'));
$dealerPaymentTotal = array_sum(array_column($dealerPerformance, 'dealer_received'));
$dealerBalanceTotal = array_sum(array_column($dealerPerformance, 'dealer_balance'));
$dealerCreditTotal = array_sum(array_column($dealerPerformance, 'dealer_credit'));
$dealerPerformancePager = page_window(count($dealerPerformance), $dealerPerformancePage, 10);
$dealerPerformancePager['total'] = count($dealerPerformance);
$dealerReportRows = array_slice(
    $dealerPerformance,
    $dealerPerformancePager['offset'],
    $dealerPerformancePager['per_page']
);

$dGrowthRows = all(
    "SELECT DATE_FORMAT(d.created_at, '%Y-%m') AS month, COUNT(*) AS total
     FROM dealers d WHERE d.created_at >= ? AND d.created_at < ?{$dealerWhereSql}
     GROUP BY DATE_FORMAT(d.created_at, '%Y-%m') ORDER BY month",
    array_merge([$dPeriod['chart_start'], $dPeriod['chart_end']], $dealerWhereParams)
);
$dGrowthByMonth = [];
foreach ($dGrowthRows as $row) $dGrowthByMonth[$row['month']] = (int)$row['total'];
$dGrowthSeed = (int)val(
    "SELECT COUNT(*) FROM dealers d WHERE d.created_at < ?{$dealerWhereSql}",
    array_merge([$dPeriod['chart_start']], $dealerWhereParams)
);
$dealerTrend = [];
$cumulativeDealers = $dGrowthSeed;
foreach ($dPeriod['months'] as $monthKey) {
    $newCount = $dGrowthByMonth[$monthKey] ?? 0;
    $cumulativeDealers += $newCount;
    $dealerTrend[] = ['label' => date('M y', strtotime($monthKey . '-01')),
        'new_dealers' => $newCount, 'total_dealers' => $cumulativeDealers];
}
$dealerCustomerGrowthRows = all(
    "SELECT DATE_FORMAT(c.created_at, '%Y-%m') AS month, COUNT(*) AS total
     FROM customers c WHERE c.created_at >= ? AND c.created_at < ?{$dealerCustomerScopeSql}
     GROUP BY DATE_FORMAT(c.created_at, '%Y-%m') ORDER BY month",
    array_merge([$dPeriod['chart_start'], $dPeriod['chart_end']], $dealerCustomerScopeParams)
);
$dealerCustomerGrowthByMonth = [];
foreach ($dealerCustomerGrowthRows as $row) $dealerCustomerGrowthByMonth[$row['month']] = (int)$row['total'];
$dealerCustomerGrowthSeed = (int)val(
    "SELECT COUNT(*) FROM customers c WHERE c.created_at < ?{$dealerCustomerScopeSql}",
    array_merge([$dPeriod['chart_start']], $dealerCustomerScopeParams)
);
$dealerCollectionTrendRows = all(
    "SELECT DATE_FORMAT(p.paid_at, '%Y-%m') AS month, COALESCE(SUM(p.amount),0) AS total
     FROM payments p JOIN customers c ON c.id = p.customer_id
     WHERE p.paid_at >= ? AND p.paid_at < ?{$dealerCustomerScopeSql}
     GROUP BY DATE_FORMAT(p.paid_at, '%Y-%m') ORDER BY month",
    array_merge([$dPeriod['chart_start'], $dPeriod['chart_end']], $dealerCustomerScopeParams)
);
$dealerFinanceScopeSql = $selectedDealerId !== null ? ' AND dealer_id = ?' : '';
$dealerFinanceScopeParams = $selectedDealerId !== null ? [$selectedDealerId] : [];
$dealerInvoiceTrendRows = all(
    "SELECT DATE_FORMAT(invoice_date, '%Y-%m') AS month, COALESCE(SUM(grand_total),0) AS total
     FROM {$dealerInvoiceSource} AS invoice_rows
     WHERE invoice_date >= ? AND invoice_date < ?{$dealerFinanceScopeSql}
     GROUP BY DATE_FORMAT(invoice_date, '%Y-%m') ORDER BY month",
    array_merge([$dPeriod['chart_start'], $dPeriod['chart_end']], $dealerFinanceScopeParams)
);
$dealerPaymentTrendRows = all(
    "SELECT DATE_FORMAT(paid_at, '%Y-%m') AS month, COALESCE(SUM(amount),0) AS total
     FROM dealer_payments
     WHERE paid_at >= ? AND paid_at < ?{$dealerFinanceScopeSql}
     GROUP BY DATE_FORMAT(paid_at, '%Y-%m') ORDER BY month",
    array_merge([$dPeriod['chart_start'], $dPeriod['chart_end']], $dealerFinanceScopeParams)
);
$dealerInvoiceTrendByMonth = [];
$dealerPaymentTrendByMonth = [];
foreach ($dealerInvoiceTrendRows as $row) $dealerInvoiceTrendByMonth[$row['month']] = (float)$row['total'];
foreach ($dealerPaymentTrendRows as $row) $dealerPaymentTrendByMonth[$row['month']] = (float)$row['total'];
$dealerFinancialTrend = [];
foreach ($dPeriod['months'] as $monthKey) {
    $dealerFinancialTrend[] = [
        'label' => date('M y', strtotime($monthKey . '-01')),
        'invoiced' => $dealerInvoiceTrendByMonth[$monthKey] ?? 0.0,
        'received' => $dealerPaymentTrendByMonth[$monthKey] ?? 0.0,
    ];
}
$dealerMonthlyCollectionRows = all(
    "SELECT c.dealer_id, DATE_FORMAT(p.paid_at, '%Y-%m') AS month, COALESCE(SUM(p.amount),0) AS total
     FROM payments p JOIN customers c ON c.id = p.customer_id
     WHERE p.paid_at >= ? AND p.paid_at < ?{$dealerCustomerScopeSql}
     GROUP BY c.dealer_id, DATE_FORMAT(p.paid_at, '%Y-%m') ORDER BY c.dealer_id, month",
    array_merge([$dPeriod['chart_start'], $dPeriod['chart_end']], $dealerCustomerScopeParams)
);
$dealerCollectionByMonth = [];
foreach ($dealerCollectionTrendRows as $row) $dealerCollectionByMonth[$row['month']] = (float)$row['total'];
$dealerMonthlyCollectionByDealer = [];
foreach ($dealerMonthlyCollectionRows as $row) $dealerMonthlyCollectionByDealer[(int)$row['dealer_id']][$row['month']] = (float)$row['total'];
$dealerMonthlyCollectionChart = [];
foreach ($dealerPerformance as $row) {
    $dealerMonthlyCollectionChart[] = [
        'label' => $row['name'],
        'values' => $dealerMonthlyCollectionByDealer[$row['id']] ?? [],
    ];
}
$dealerTrendCustomerTotal = $dealerCustomerGrowthSeed;
$dealerCustomerTrend = [];
$dealerCollectionTrend = [];
foreach ($dPeriod['months'] as $monthKey) {
    $dealerCustomerTrendValue = $dealerCustomerGrowthByMonth[$monthKey] ?? 0;
    $dealerTrendCustomerTotal += $dealerCustomerTrendValue;
    $label = date('M y', strtotime($monthKey . '-01'));
    $dealerCustomerTrend[] = ['label' => $label, 'new' => $dealerCustomerTrendValue, 'total' => $dealerTrendCustomerTotal];
    $dealerCollectionTrend[] = ['label' => $label, 'collection' => $dealerCollectionByMonth[$monthKey] ?? 0.0];
}
$dealerCustomerBar = array_map(function ($row) { return ['label' => $row['name'], 'value' => (int)$row['customers']]; }, $dealerPerformance);
$dealerCollectionBar = array_map(function ($row) { return ['label' => $row['name'], 'value' => (float)$row['collection']]; }, $dealerPerformance);

if ($csvMode !== '') {
    if (!in_array($csvMode, ['customers', 'dealers', '1'], true)) {
        http_response_code(400);
        exit('Invalid report export type.');
    }
    $out = fopen('php://output', 'w');
    header('Content-Type: text/csv; charset=utf-8');
    $filename = $section === 'dealers' ? 'dealer-report.csv' : 'customer-report-' . $cPeriod['first_month'] . '.csv';
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    fwrite($out, "\xEF\xBB\xBF");

    if ($csvMode === 'dealers') {
        report_csv_row($out, ['Dealer report', $dPeriod['label']]);
        report_csv_row($out, ['Total dealers at period end', (int)$dealerStats['total']]);
        report_csv_row($out, ['Active dealers (current status)', (int)$dealerStats['active']]);
        report_csv_row($out, ['New dealers', (int)$dealerStats['new_count']]);
        report_csv_row($out, ['Customers assigned to selected dealers', $dealerCustomerTotal]);
        report_csv_row($out, ['New assigned customers', $dealerCustomerNewTotal]);
        report_csv_row($out, ['Dealer invoice value dated in selected period', $dealerInvoiceTotal]);
        report_csv_row($out, ['Dealer payments received in selected period', $dealerPaymentTotal]);
        report_csv_row($out, ['Dealer balance due at period end', $dealerBalanceTotal]);
        report_csv_row($out, ['Dealer advance credit at period end', $dealerCreditTotal]);
        report_csv_row($out, ['Customer payments collected', $dealerCollectionTotal]);
        report_csv_row($out, ['Current customer bill outstanding', $dealerOutstandingTotal]);
        report_csv_row($out, []);
        report_csv_row($out, ['Month', 'New dealers', 'Total dealers by creation date', 'New assigned customers',
            'Total assigned customers by creation date', 'Customer payments from assigned customers',
            'Dealer invoices', 'Dealer payments received']);
        foreach ($dPeriod['months'] as $index => $monthKey) {
            report_csv_row($out, [$monthKey, $dealerTrend[$index]['new_dealers'], $dealerTrend[$index]['total_dealers'],
                $dealerCustomerTrend[$index]['new'], $dealerCustomerTrend[$index]['total'], $dealerCollectionTrend[$index]['collection'],
                $dealerFinancialTrend[$index]['invoiced'], $dealerFinancialTrend[$index]['received']]);
        }
        report_csv_row($out, []);
        report_csv_row($out, array_merge(['Dealer-wise monthly customer payments'], $dPeriod['months']));
        foreach ($dealerMonthlyCollectionChart as $row) {
            $values = [];
            foreach ($dPeriod['months'] as $monthKey) $values[] = $row['values'][$monthKey] ?? 0;
            report_csv_row($out, array_merge([$row['label']], $values));
        }
        report_csv_row($out, []);
        report_csv_row($out, ['Dealer', 'Code', 'Status', 'Created', 'Customers', 'New customers', 'Dealer invoices in period',
            'Dealer payments in period', 'Dealer balance due at period end', 'Dealer advance credit at period end',
            'Customer payments in period', 'Current customer bill outstanding']);
        foreach ($dealerPerformance as $row) {
            report_csv_row($out, [$row['name'], $row['code'], $row['status'], $row['created_at'], $row['customers'],
                $row['new_customers'], $row['dealer_invoiced'], $row['dealer_received'], $row['dealer_balance'],
                $row['dealer_credit'], $row['collection'], $row['outstanding']]);
        }
        report_csv_row($out, []);
        report_csv_row($out, ['Customer collections are subscriber payments grouped by current dealer assignment. Dealer invoices and remittances are reported separately above.']);
    } elseif ($csvMode === 'customers') {
        report_csv_row($out, ['Customer report', $cPeriod['label']]);
        report_csv_row($out, ['Customers created by period end', (int)$customerStats['total']]);
        report_csv_row($out, ['New customers in period', (int)$customerStats['new_count']]);
        report_csv_row($out, ['Active at period end (current status/expiry fields)', (int)$customerStats['active_count']]);
        report_csv_row($out, ['Expired by period end (current status/expiry fields)', (int)$customerStats['expired_count']]);
        report_csv_row($out, ['Expiring within reminder window', (int)$customerStats['expiring_count']]);
        report_csv_row($out, []);
        report_csv_row($out, ['Month', 'New customers', 'Total customers by creation date']);
        foreach ($customerGrowth as $row) report_csv_row($out, [$row['month'], $row['new'], $row['total']]);
        report_csv_row($out, []);
        report_csv_row($out, ['Month', 'Active customers*', 'Expired customers*']);
        foreach ($customerStatusTrend as $row) report_csv_row($out, [$row['label'], $row['active'], $row['expired']]);
        report_csv_row($out, []);
        report_csv_row($out, ['Package', 'Customers']);
        foreach ($packageRows as $row) report_csv_row($out, [$row['label'], (int)$row['total']]);
        report_csv_row($out, []);
        report_csv_row($out, ['New customer ID', 'Name', 'User ID', 'Phone', 'Package', 'Created', 'Expiry', 'Stored status']);
        foreach ($newCustomerRows as $row) {
            report_csv_row($out, [$row['id'], $row['name'], $row['user_id'], $row['phone'], $row['package_name'],
                $row['created_at'], $row['expiry_date'], $row['status']]);
        }
    } else {
        report_csv_row($out, ['Billing and collection report', $cPeriod['label']]);
        report_csv_row($out, ['Bills', (int)$billingTotals['bill_count']]);
        report_csv_row($out, ['Billed', (float)$billingTotals['billed']]);
        report_csv_row($out, ['Recovered on selected bill months', (float)$billingTotals['recovered']]);
        report_csv_row($out, ['Outstanding on selected bill months', (float)$billingTotals['billed'] - (float)$billingTotals['recovered']]);
        report_csv_row($out, ['Payments received in selected date range', $periodCollection]);
        report_csv_row($out, ['Current outstanding balance', $currentOutstanding]);
        report_csv_row($out, ['Allocated to selected bill months', (float)$allocationSplit['period_amount']]);
        report_csv_row($out, ['Allocated to older bills', (float)$allocationSplit['older_amount']]);
        report_csv_row($out, ['Allocated to future bills', (float)$allocationSplit['future_amount']]);
        report_csv_row($out, ['Unallocated difference', $unallocatedCollection]);
        report_csv_row($out, []);
        report_csv_row($out, ['Customer', 'User ID', 'Phone', 'Billed', 'Paid against selected bill months', 'Payments in selected dates', 'Current outstanding']);
        foreach ($billingCustomerRows as $row) {
            report_csv_row($out, [$row['name'], $row['user_id'], $row['phone'], $row['billed'], $row['recovered'], $row['collected'], $row['outstanding']]);
        }
    }
    fclose($out);
    exit;
}

page_header($analyticsPage ? 'Analytics' : 'Reports', $analyticsPage ? 'analytics' : 'report', $isDealer ? 'index.php' : 'menu.php');
?>
<style>
.report-view.reports-view .analytics-only,
.report-view.analytics-view .reports-only { display:none !important; }
</style>
<div class="report-view <?= $analyticsPage ? 'analytics-view' : 'reports-view' ?>">
<div class="page-head report-page-head">
  <div><h1><?= $analyticsPage ? 'Analytics' : 'Reports' ?></h1>
    <p><?= $analyticsPage ? 'Visual trends and charts. Open Reports for the detailed record tables.' : 'Filtered customer and dealer record tables. Open Analytics for charts and trends.' ?></p></div>
  <button type="button" class="btn btn-outline-secondary no-print" onclick="window.print()"><?= icon('print') ?> Print</button>
</div>
<?php if ($filterErrors): ?><div class="alert alert-warning report-alert"><?= e(implode(' ', array_unique($filterErrors))) ?></div><?php endif; ?>
<nav class="report-tabs no-print" aria-label="Report sections">
  <a class="<?= $section === 'customers' ? 'active' : '' ?>" href="<?= e($customerTabUrl) ?>"><?= icon('users') ?><span><?= $analyticsPage ? 'Customer Analytics' : 'Customer Reports' ?></span></a>
  <a class="<?= $section === 'dealers' ? 'active' : '' ?>" href="<?= e($dealerTabUrl) ?>"><?= icon('chart') ?><span><?= $analyticsPage ? 'Dealer Analytics' : 'Dealer Reports' ?></span></a>
</nav>

<?php if ($section === 'customers'): ?>
<section class="report-section" id="customer-reports">
  <div class="report-section-heading"><div><h2><?= $analyticsPage ? 'Customer analytics' : 'Customer records' ?></h2><p><?= e($cPeriod['label']) ?> · <?= $isDealer ? 'your customers only' : ($ownership['sql'] !== '' ? 'direct customers only' : 'all customers') ?></p></div>
    <a class="btn btn-outline-primary no-print reports-only" href="<?= e($customerCsvUrl) ?>"><?= icon('download') ?> Export filtered CSV</a></div>
  <form class="report-filter-card no-print" method="get" action="<?= e($reportRoute) ?>#customer-reports">
    <input type="hidden" name="tab" value="customers">
    <?php foreach ($dealerState as $key => $value): ?><input type="hidden" name="<?= e($key) ?>" value="<?= e($value) ?>"><?php endforeach; ?>
    <div class="report-filter-grid">
      <label>Report period<select name="c_period" onchange="this.form.submit()"><option value="monthly" <?= $cPeriod['mode'] === 'monthly' ? 'selected' : '' ?>>Monthly</option><option value="yearly" <?= $cPeriod['mode'] === 'yearly' ? 'selected' : '' ?>>Yearly</option><option value="custom" <?= $cPeriod['mode'] === 'custom' ? 'selected' : '' ?>>Custom dates</option></select></label>
      <?php if ($cPeriod['mode'] === 'monthly'): ?><label>Month<input type="month" name="c_month" value="<?= e($cPeriod['month']) ?>"></label>
      <?php elseif ($cPeriod['mode'] === 'yearly'): ?><label>Year<input type="number" name="c_year" min="1970" max="2100" value="<?= e($cPeriod['year']) ?>"></label>
      <?php else: ?><label>From<input type="date" name="c_from" value="<?= e($cPeriod['from']) ?>"></label><label>To<input type="date" name="c_to" value="<?= e($cPeriod['to']) ?>"></label><?php endif; ?>
      <label>Package<select name="c_package_id"><option value="all" <?= $packageValue === 'all' ? 'selected' : '' ?>>All packages</option>
        <?php foreach ($packages as $package): ?><option value="<?= (int)$package['id'] ?>" <?= $packageId === (int)$package['id'] ? 'selected' : '' ?>><?= e($package['name']) ?></option><?php endforeach; ?>
      </select></label>
      <div class="report-filter-actions"><button type="submit" class="btn btn-primary"><?= icon('search') ?> Apply</button><a class="btn btn-light" href="<?= e($customerResetUrl) ?>">Reset</a></div>
    </div>
  </form>

  <div class="report-summary-grid analytics-only">
    <article class="report-stat"><span class="report-stat-icon blue"><?= icon('users') ?></span><div><small>Total customers by period end</small><strong><?= number_format((int)$customerStats['total']) ?></strong></div></article>
    <article class="report-stat"><span class="report-stat-icon green"><?= icon('plus') ?></span><div><small>New customers</small><strong><?= number_format((int)$customerStats['new_count']) ?></strong></div></article>
    <article class="report-stat"><span class="report-stat-icon teal"><?= icon('check') ?></span><div><small>Active at period end*</small><strong><?= number_format((int)$customerStats['active_count']) ?></strong></div></article>
    <article class="report-stat"><span class="report-stat-icon red"><?= icon('clock') ?></span><div><small>Expired at period end*</small><strong><?= number_format((int)$customerStats['expired_count']) ?></strong></div></article>
    <article class="report-stat"><span class="report-stat-icon amber"><?= icon('bell') ?></span><div><small>Expiring in reminder window*</small><strong><?= number_format((int)$customerStats['expiring_count']) ?></strong></div></article>
  </div>
  <div class="report-note">* Status and expiry dates are the current stored values evaluated at the report period end. The database does not keep historical status snapshots or dealer-assignment history.</div>

  <div class="report-chart-grid analytics-only">
    <article class="report-panel"><header><div><h3>Customer growth trend</h3><p>New additions compared with cumulative customer records</p></div></header>
      <?php report_line_chart(array_column($customerGrowth, 'label'), [
          ['label' => 'New customers', 'values' => array_column($customerGrowth, 'new'), 'color' => '#12a68a'],
          ['label' => 'Cumulative customers', 'values' => array_column($customerGrowth, 'total'), 'color' => '#3977e8'],
      ], 'Customer growth trend'); ?></article>
    <article class="report-panel"><header><div><h3>Customer status</h3><p>Current status and expiry fields at period end</p></div></header>
      <?php report_doughnut($customerStatusSegments, $customerStatusTotal); ?></article>
  </div>

  <article class="report-panel report-table-panel reports-only">
    <header><div><h3>New customers in period</h3><p>20 newest records per page; CSV export includes all matching records.</p></div></header>
    <div class="report-table-scroll"><table class="table table-hover report-table"><thead><tr><th>Customer</th><th>User ID</th><th>Phone</th><th>Package</th><th>Added</th><th>Expiry</th><th>Status</th></tr></thead><tbody>
      <?php if (!$newCustomerRows): report_empty_row(7, 'No new customers match this period and filter.'); else: foreach ($newCustomerRows as $row): ?>
      <tr><td><a href="customer.php?id=<?= (int)$row['id'] ?>"><?= e($row['name']) ?></a></td><td><?= e($row['user_id'] ?: '—') ?></td><td><?= e(format_pakistan_mobile((string)$row['phone'])) ?></td>
        <td><?= e($row['package_name'] ?: 'Unassigned') ?></td><td><?= e(fdt($row['created_at'])) ?></td><td><?= e(fdt($row['expiry_date'])) ?></td><td><?= e(ucfirst($row['status'])) ?></td></tr>
      <?php endforeach; endif; ?>
    </tbody></table></div>
    <?php report_pagination_block($newCustomerPager, 'c_new_page', 'New customer report pages', 'customers'); ?>
  </article>

  <details class="report-details analytics-only" <?= $analyticsPage ? 'open' : '' ?>>
    <summary><div><h3>More customer analytics</h3><p>Monthly registrations, package distribution, and status trend.</p></div></summary>
    <div class="report-details-content">
      <div class="report-chart-grid">
        <article class="report-panel"><header><div><h3>Monthly new customers</h3><p>New customer registrations by month</p></div></header>
          <?php report_bar_chart(array_map(function ($row) { return ['label' => $row['label'], 'value' => $row['new']]; }, $customerGrowth)); ?></article>
        <article class="report-panel"><header><div><h3>Package-wise distribution</h3><p>Customers created by the report period end</p></div></header>
          <?php report_bar_chart($customerPackageChart); ?></article>
        <article class="report-panel"><header><div><h3>Active vs expired trend</h3><p>Monthly status estimates from current stored values*</p></div></header>
          <?php report_line_chart(array_column($customerStatusTrend, 'label'), [
              ['label' => 'Active', 'values' => array_column($customerStatusTrend, 'active'), 'color' => '#12a68a'],
              ['label' => 'Expired', 'values' => array_column($customerStatusTrend, 'expired'), 'color' => '#e25568'],
          ], 'Active versus expired customer trend'); ?></article>
      </div>
    </div>
  </details>

  <details class="report-details">
    <summary><div><h3>Billing &amp; collections</h3><p>Bills by invoice month; cash received by payment date.</p></div></summary>
    <div class="report-details-content">
  <div class="report-summary-grid report-summary-grid-four analytics-only">
    <article class="report-stat"><span class="report-stat-icon blue"><?= icon('bill') ?></span><div><small>Bills in invoice months</small><strong><?= number_format((int)$billingTotals['bill_count']) ?></strong></div></article>
    <article class="report-stat"><span class="report-stat-icon amber"><?= icon('cash') ?></span><div><small>Billed</small><strong><?= e(cur()) ?> <?= money($billingTotals['billed']) ?></strong></div></article>
    <article class="report-stat"><span class="report-stat-icon green"><?= icon('check') ?></span><div><small>Paid against selected bills</small><strong><?= e(cur()) ?> <?= money($billingTotals['recovered']) ?></strong></div></article>
    <article class="report-stat"><span class="report-stat-icon red"><?= icon('clock') ?></span><div><small>Current outstanding</small><strong><?= e(cur()) ?> <?= money($currentOutstanding) ?></strong></div></article>
    <article class="report-stat"><span class="report-stat-icon teal"><?= icon('cash') ?></span><div><small>Payments received in dates</small><strong><?= e(cur()) ?> <?= money($periodCollection) ?></strong></div></article>
  </div>
  <div class="report-chart-grid analytics-only">
    <article class="report-panel"><header><div><h3>Monthly billing and collection trend</h3><p>Invoice totals and cash payment dates by month</p></div></header>
      <?php report_line_chart(array_column($customerBillingTrend, 'label'), [
          ['label' => 'Billed', 'values' => array_column($customerBillingTrend, 'billed'), 'color' => '#3977e8'],
          ['label' => 'Payments received', 'values' => array_column($customerBillingTrend, 'collection'), 'color' => '#12a68a'],
      ], 'Monthly billing and collection trend', true); ?></article>
    <article class="report-panel"><header><div><h3>Payment allocation</h3><p>Allocations are reconciled through the same customer on bill and payment.</p></div></header>
      <div class="report-financial-list"><div><span>Applied to selected invoice months</span><b><?= e(cur()) ?> <?= money($allocationSplit['period_amount']) ?></b></div>
        <div><span>Applied to older invoices</span><b><?= e(cur()) ?> <?= money($allocationSplit['older_amount']) ?></b></div>
        <div><span>Applied to future invoices</span><b><?= e(cur()) ?> <?= money($allocationSplit['future_amount']) ?></b></div>
      <div><span>Unallocated difference</span><b><?= e(cur()) ?> <?= money($unallocatedCollection) ?></b></div>
        <div><span>Unpaid / partial bills in invoice months</span><b><?= number_format((int)$billingTotals['unpaid_count'] + (int)$billingTotals['partial_count']) ?></b></div>
      </div>
    </article>
  </div>
  <article class="report-panel report-table-panel reports-only"><header><div><h3>Customer billing summary</h3><p>20 matching customers per page.</p></div></header>
    <div class="report-table-scroll"><table class="table table-hover report-table"><thead><tr><th>Customer</th><th>User ID</th><th>Phone</th><th>Billed</th><th>Paid against bills</th><th>Payments received</th><th>Current outstanding</th></tr></thead><tbody>
      <?php if (!$billingCustomerRows): report_empty_row(7, 'No billing or payment records match this period.'); else: foreach ($billingCustomerRows as $row): ?>
      <tr><td><?= e($row['name']) ?></td><td><?= e($row['user_id'] ?: '—') ?></td><td><?= e(format_pakistan_mobile((string)$row['phone'])) ?></td><td><?= e(cur()) ?> <?= money($row['billed']) ?></td>
        <td><?= e(cur()) ?> <?= money($row['recovered']) ?></td><td><?= e(cur()) ?> <?= money($row['collected']) ?></td><td><?= e(cur()) ?> <?= money($row['outstanding']) ?></td></tr>
      <?php endforeach; endif; ?>
    </tbody></table></div>
    <?php report_pagination_block($billingCustomerPager, 'c_billing_page', 'Customer billing report pages', 'customers'); ?>
  </article>
    </div>
  </details>
</section>

<?php else: ?>
<section class="report-section" id="dealer-reports">
  <div class="report-section-heading"><div><h2><?= $analyticsPage ? 'Dealer analytics' : 'Dealer records' ?></h2><p><?= e($dPeriod['label']) ?> · dealer settlements and assigned-customer activity are shown separately.</p></div>
    <a class="btn btn-outline-primary no-print reports-only" href="<?= e($dealerCsvUrl) ?>"><?= icon('download') ?> Export filtered CSV</a></div>
  <form class="report-filter-card no-print" method="get" action="<?= e($reportRoute) ?>#dealer-reports">
    <input type="hidden" name="tab" value="dealers">
    <?php foreach ($customerState as $key => $value): ?><input type="hidden" name="<?= e($key) ?>" value="<?= e($value) ?>"><?php endforeach; ?>
    <div class="report-filter-grid">
      <label>Report period<select name="d_period" onchange="this.form.submit()"><option value="monthly" <?= $dPeriod['mode'] === 'monthly' ? 'selected' : '' ?>>Monthly</option><option value="yearly" <?= $dPeriod['mode'] === 'yearly' ? 'selected' : '' ?>>Yearly</option><option value="custom" <?= $dPeriod['mode'] === 'custom' ? 'selected' : '' ?>>Custom dates</option></select></label>
      <?php if ($dPeriod['mode'] === 'monthly'): ?><label>Month<input type="month" name="d_month" value="<?= e($dPeriod['month']) ?>"></label>
      <?php elseif ($dPeriod['mode'] === 'yearly'): ?><label>Year<input type="number" name="d_year" min="1970" max="2100" value="<?= e($dPeriod['year']) ?>"></label>
      <?php else: ?><label>From<input type="date" name="d_from" value="<?= e($dPeriod['from']) ?>"></label><label>To<input type="date" name="d_to" value="<?= e($dPeriod['to']) ?>"></label><?php endif; ?>
      <?php if (!$isDealer): ?><label>Dealer<select name="d_dealer_id"><option value="all" <?= $dealerValue === 'all' ? 'selected' : '' ?>>All dealers</option>
        <?php foreach ($dealerOptions as $dealer): ?><option value="<?= (int)$dealer['id'] ?>" <?= $selectedDealerId === (int)$dealer['id'] ? 'selected' : '' ?>><?= e($dealer['name'] . ' (' . $dealer['code'] . ')') ?></option><?php endforeach; ?>
      </select></label><?php endif; ?>
      <div class="report-filter-actions"><button type="submit" class="btn btn-primary"><?= icon('search') ?> Apply</button><a class="btn btn-light" href="<?= e($dealerResetUrl) ?>">Reset</a></div>
    </div>
  </form>

  <div class="report-finance-summary reports-only">
    <article class="report-stat"><span class="report-stat-icon blue"><?= icon('cash') ?></span><div><small>Dealer invoices in period</small><strong><?= e(cur()) ?> <?= money($dealerInvoiceTotal) ?></strong></div></article>
    <article class="report-stat"><span class="report-stat-icon teal"><?= icon('check') ?></span><div><small>Dealer payments received</small><strong><?= e(cur()) ?> <?= money($dealerPaymentTotal) ?></strong></div></article>
    <article class="report-stat"><span class="report-stat-icon red"><?= icon('clock') ?></span><div><small>Dealer balance due at period end</small><strong><?= e(cur()) ?> <?= money($dealerBalanceTotal) ?></strong></div></article>
    <article class="report-stat"><span class="report-stat-icon amber"><?= icon('plus') ?></span><div><small>Dealer advance credit at period end</small><strong><?= e(cur()) ?> <?= money($dealerCreditTotal) ?></strong></div></article>
  </div>
  <div class="report-summary-grid analytics-only">
    <article class="report-stat"><span class="report-stat-icon blue"><?= icon('users') ?></span><div><small>Dealers by period end</small><strong><?= number_format((int)$dealerStats['total']) ?></strong></div></article>
    <article class="report-stat"><span class="report-stat-icon teal"><?= icon('plus') ?></span><div><small>New dealers</small><strong><?= number_format((int)$dealerStats['new_count']) ?></strong></div></article>
    <article class="report-stat"><span class="report-stat-icon blue"><?= icon('users') ?></span><div><small>Assigned customers by period end</small><strong><?= number_format($dealerCustomerTotal) ?></strong></div></article>
    <article class="report-stat"><span class="report-stat-icon teal"><?= icon('cash') ?></span><div><small>Dealer payments received in period</small><strong><?= e(cur()) ?> <?= money($dealerPaymentTotal) ?></strong></div></article>
    <article class="report-stat"><span class="report-stat-icon red"><?= icon('clock') ?></span><div><small>Dealer balance due at period end</small><strong><?= e(cur()) ?> <?= money($dealerBalanceTotal) ?></strong></div></article>
  </div>
  <div class="report-note">* Dealer invoices and remittances are separate from subscriber billing. Customer-payment zeros mean no linked subscriber payments in the selected period; customer outstanding is based on current unpaid subscriber bills. Customer figures use current dealer assignments; historical reassignment is not stored.</div>

  <div class="report-chart-grid analytics-only">
    <article class="report-panel"><header><div><h3>Dealer-wise customer growth</h3><p>New and cumulative customers using current dealer assignments</p></div></header>
      <?php report_line_chart(array_column($dealerCustomerTrend, 'label'), [
          ['label' => 'New customers', 'values' => array_column($dealerCustomerTrend, 'new'), 'color' => '#12a68a'],
          ['label' => 'Total assigned customers', 'values' => array_column($dealerCustomerTrend, 'total'), 'color' => '#3977e8'],
      ], 'Dealer customer growth trend'); ?></article>
    <article class="report-panel"><header><div><h3>Monthly customer collection trend</h3><p>Subscriber payments grouped by current dealer assignment and payment date</p></div></header>
      <?php report_line_chart(array_column($dealerCollectionTrend, 'label'), [
          ['label' => 'Customer payments from assigned accounts', 'values' => array_column($dealerCollectionTrend, 'collection'), 'color' => '#3977e8'],
      ], 'Monthly customer collection trend', true); ?></article>
    <article class="report-panel"><header><div><h3>Dealer invoices and payments</h3><p>Dealer invoice totals and remittances grouped by their recorded dates</p></div></header>
      <?php report_line_chart(array_column($dealerFinancialTrend, 'label'), [
          ['label' => 'Invoices', 'values' => array_column($dealerFinancialTrend, 'invoiced'), 'color' => '#8b5cf6'],
          ['label' => 'Payments received', 'values' => array_column($dealerFinancialTrend, 'received'), 'color' => '#12a68a'],
      ], 'Monthly dealer invoices and payments', true); ?></article>
  </div>

  <details class="report-details analytics-only" <?= $analyticsPage ? 'open' : '' ?>>
    <summary><div><h3>More dealer analytics</h3><p>Additional dealer counts, comparisons, and monthly collection breakdown.</p></div></summary>
    <div class="report-details-content">
      <div class="report-summary-grid report-summary-grid-two">
        <article class="report-stat"><span class="report-stat-icon green"><?= icon('check') ?></span><div><small>Active dealers*</small><strong><?= number_format((int)$dealerStats['active']) ?></strong></div></article>
        <article class="report-stat"><span class="report-stat-icon green"><?= icon('plus') ?></span><div><small>New assigned customers</small><strong><?= number_format($dealerCustomerNewTotal) ?></strong></div></article>
      </div>
      <div class="report-chart-grid">
        <article class="report-panel"><header><div><h3>Dealer growth</h3><p>New dealers and cumulative dealers by creation date</p></div></header>
          <?php report_line_chart(array_column($dealerTrend, 'label'), [
              ['label' => 'New dealers', 'values' => array_column($dealerTrend, 'new_dealers'), 'color' => '#12a68a'],
              ['label' => 'Total dealers', 'values' => array_column($dealerTrend, 'total_dealers'), 'color' => '#3977e8'],
          ], 'Dealer growth trend'); ?></article>
        <article class="report-panel"><header><div><h3>Dealer-wise customer comparison</h3><p>Customers currently assigned to each dealer</p></div></header>
          <?php report_bar_chart($dealerCustomerBar); ?></article>
        <article class="report-panel"><header><div><h3>Selected-period collection comparison</h3><p>Payments received from each dealer’s currently assigned customers</p></div></header>
          <?php report_bar_chart($dealerCollectionBar, true); ?></article>
        <article class="report-panel report-panel-wide"><header><div><h3>Dealer-wise monthly collections</h3><p>Stacked by month; select one dealer above to focus the chart.</p></div></header>
          <?php report_stacked_bar_chart($dealerMonthlyCollectionChart, $dPeriod['months']); ?></article>
      </div>
    </div>
  </details>

  <article class="report-panel report-table-panel reports-only"><header><div><h3>Dealer performance</h3><p>10 dealers per page; dealer settlement totals and assigned-customer activity are separated.</p></div></header>
    <p class="report-table-hint no-print">Scroll horizontally to view all dealer and customer figures.</p>
    <div class="report-table-scroll" role="region" tabindex="0" aria-label="Dealer performance report table; scroll horizontally to view all columns"><table class="table table-hover report-table report-table-wide"><thead><tr><th>Dealer</th><th>Code</th><th>Status*</th><th>Added</th><th>Total customers</th><th>New customers</th><th>Invoice total (period)</th><th>Remittances (period)</th><th>Balance due (period end)</th><th>Advance credit (period end)</th><th>Subscriber collections (period)</th><th>Customer bills due</th></tr></thead><tbody>
      <?php if (!$dealerPerformance): report_empty_row(12, 'No dealers match this period and filter.'); else: foreach ($dealerReportRows as $row): ?>
      <tr><td><?= e($row['name']) ?></td><td><?= e($row['code']) ?></td><td><?= e(ucfirst($row['status'])) ?></td><td><?= e(fdt($row['created_at'])) ?></td>
        <td><?= number_format($row['customers']) ?></td><td><?= number_format($row['new_customers']) ?></td>
        <td><?= e(cur()) ?> <?= money($row['dealer_invoiced']) ?></td><td><?= e(cur()) ?> <?= money($row['dealer_received']) ?></td>
        <td><?= e(cur()) ?> <?= money($row['dealer_balance']) ?></td><td><?= e(cur()) ?> <?= money($row['dealer_credit']) ?></td>
        <td><?= e(cur()) ?> <?= money($row['collection']) ?></td><td><?= e(cur()) ?> <?= money($row['outstanding']) ?></td></tr>
      <?php endforeach; endif; ?>
    </tbody></table></div>
    <?php report_pagination_block($dealerPerformancePager, 'd_page', 'Dealer performance report pages', 'dealers'); ?>
  </article>
</section>
<?php endif; ?>
</div>
<?php
page_footer();
