<?php
require __DIR__ . '/lib.php';
require_login();
check_csrf();

const CUSTOMER_IMPORT_MAX_BYTES = 10485760; // 10 MiB
const CUSTOMER_IMPORT_MAX_ROWS = 5000;
const CUSTOMER_IMPORT_TTL = 1800;
const CUSTOMER_IMPORT_TEMP_PREFIX = 'isp'; // Windows PHP tempnam keeps only the first three prefix characters.

function ci_remove_stage(): void {
    $path = (string)($_SESSION['customer_import_stage'] ?? '');
    $parent = $path !== '' ? realpath(dirname($path)) : false;
    if ($path !== '' && is_file($path) && str_starts_with(basename($path), CUSTOMER_IMPORT_TEMP_PREFIX)
        && $parent !== false && $parent === realpath(sys_get_temp_dir())) @unlink($path);
    unset($_SESSION['customer_import_stage'], $_SESSION['customer_import_created'], $_SESSION['customer_import_scope']);
}
function ci_stage_valid(): bool {
    $path = (string)($_SESSION['customer_import_stage'] ?? '');
    $parent = $path !== '' ? realpath(dirname($path)) : false;
    if ($path === '' || !is_file($path) || !str_starts_with(basename($path), CUSTOMER_IMPORT_TEMP_PREFIX)
        || $parent === false || $parent !== realpath(sys_get_temp_dir())) return false;
    $created = (int)($_SESSION['customer_import_created'] ?? 0);
    if (!$created || time() - $created > CUSTOMER_IMPORT_TTL) { ci_remove_stage(); return false; }
    return true;
}
function ci_header_key(string $value): string {
    $value = preg_replace('/^\xEF\xBB\xBF/', '', trim($value));
    return strtolower(preg_replace('/[^a-z0-9]+/i', '', $value));
}
function ci_date(string $value, bool $dateTime = false): ?string {
    $value = trim($value);
    if ($value === '' || in_array(strtolower($value), ['-', 'n/a', 'na', 'null'], true)) return null;
    $formats = $dateTime
        ? ['!Y-m-d H:i:s', '!Y-m-d H:i', '!d/m/Y H:i:s', '!d/m/Y H:i', '!m/d/Y H:i:s', '!m/d/Y H:i', '!d-m-Y H:i:s', '!d-m-Y H:i', '!Y-m-d', '!d/m/Y', '!m/d/Y', '!d-m-Y', '!M j, Y', '!F j, Y']
        : ['!Y-m-d H:i:s', '!Y-m-d H:i', '!d/m/Y H:i:s', '!d/m/Y H:i', '!m/d/Y H:i:s', '!m/d/Y H:i', '!d-m-Y H:i:s', '!d-m-Y H:i', '!Y-m-d', '!d/m/Y', '!m/d/Y', '!d-m-Y', '!m-d-Y', '!Y/m/d', '!M j, Y', '!F j, Y'];
    foreach ($formats as $format) {
        $dt = DateTime::createFromFormat($format, $value);
        $errors = DateTime::getLastErrors();
        if ($dt && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
            if ($dateTime && str_contains($format, 'H:i')) return $dt->format('Y-m-d H:i:s');
            return $dateTime ? $dt->format('Y-m-d') . ' 23:59:00' : $dt->format('Y-m-d');
        }
    }
    return null;
}
function ci_safe_cell(string $value, int $limit): string {
    $value = trim($value);
    if (preg_match('/^[\s]*[=+@-]/u', $value)) $value = "'" . $value;
    return mb_substr($value, 0, $limit);
}
function ci_area_labels(array $row): array {
    // Area Assigned is a Yes/No flag in the National Broadband export, not a location.
    return [
        (string)($row['nb_fields']['nb_sub_area'] ?? ''),
        (string)($row['nb_fields']['nb_minor_area'] ?? ''),
        (string)($row['nb_fields']['nb_major_area'] ?? ''),
    ];
}
function ci_status(string $value): string {
    $s = strtolower(trim($value));
    if ($s === '') return 'active';
    $compact = preg_replace('/[^a-z0-9]+/', '', $s);
    if (preg_match('/inact|disable|suspend|terminat|expir|block|violat|offline|notactive/', $compact) || $compact === '0') return 'inactive';
    return preg_match('/act|enable|online|valid/', $compact) || $compact === '1' ? 'active' : 'inactive';
}
function ci_read_stage(): array {
    $rows = [];
    $fh = fopen((string)$_SESSION['customer_import_stage'], 'rb');
    if (!$fh) return [];
    while (($line = fgets($fh)) !== false) {
        $row = json_decode($line, true);
        if (is_array($row)) $rows[] = $row;
    }
    fclose($fh);
    return $rows;
}
function ci_import_scope(): array {
    if (is_dealer_impersonation()) {
        $state = $_SESSION['dealer_impersonation'];
        $dealerId = (int)($state['dealer_id'] ?? current_dealer_id() ?? 0);
        return [
            'key' => 'admin-impersonation:' . (int)($state['admin_user_id'] ?? 0) . ':dealer:' . $dealerId . ':audit:' . (int)($state['audit_id'] ?? 0),
            'label' => 'Admin is impersonating Dealer #' . $dealerId . '. CSV import is disabled; return to the normal Admin session to import direct customers.',
            'dealer_id' => $dealerId,
            'blocked' => true,
        ];
    }
    if (is_dealer_session()) {
        $dealerId = current_dealer_id();
        if ($dealerId === null || $dealerId < 1) {
            http_response_code(403);
            exit('Dealer customer scope is unavailable.');
        }
        return [
            'key' => 'dealer:' . $dealerId,
            'label' => 'Dealer-owned customers only (dealer_id = ' . $dealerId . ').',
            'dealer_id' => $dealerId,
            'blocked' => false,
        ];
    }
    $role = (string)($_SESSION['user_role'] ?? '');
    if (in_array($role, ['admin', 'super_admin'], true)) {
        $adminId = (int)($_SESSION['user_id'] ?? 0);
        return [
            'key' => 'admin-direct:' . $role . ':' . $adminId,
            'label' => 'Admin direct customers only (dealer_id IS NULL).',
            'dealer_id' => null,
            'blocked' => false,
        ];
    }
    http_response_code(403);
    exit('Customer import access denied.');
}
function ci_stage_scope_matches(): bool {
    $scope = ci_import_scope();
    $saved = (string)($_SESSION['customer_import_scope'] ?? '');
    if (!$scope['blocked'] && $saved !== '' && hash_equals($scope['key'], $saved)) return true;
    ci_remove_stage();
    unset($_SESSION['customer_import_progress']);
    return false;
}
function ci_classify(array $rows): array {
    $scope = ci_import_scope();
    if ($scope['blocked']) {
        http_response_code(403);
        exit('CSV import is disabled while Admin is impersonating a Dealer. Return to the normal Admin session first.');
    }
    $scopeSql = $scope['dealer_id'] !== null ? ' AND c.dealer_id = ?' : ' AND c.dealer_id IS NULL';
    $scopeParams = $scope['dealer_id'] !== null ? [$scope['dealer_id']] : [];
    $lookup = [];
    foreach (array_chunk(array_values(array_unique(array_column($rows, 'username'))), 400) as $ids) {
        if (!$ids) continue;
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $found = all("SELECT c.id, c.user_id, c.dealer_id, c.package_id FROM customers c WHERE c.user_id IN ($marks)" . $scopeSql, array_merge($ids, $scopeParams));
        foreach ($found as $r) $lookup[strtolower((string)$r['user_id'])] = $r;
    }
    // User IDs are globally unique. A match outside the current scope is protected from insertion/update.
    $globalIds = array_values(array_diff(array_values(array_unique(array_column($rows, 'username'))), array_column(array_values($lookup), 'user_id')));
    $protected = [];
    foreach (array_chunk($globalIds, 400) as $ids) {
        if (!$ids) continue;
        $marks = implode(',', array_fill(0, count($ids), '?'));
        foreach (all("SELECT user_id FROM customers WHERE user_id IN ($marks)", $ids) as $r) $protected[strtolower((string)$r['user_id'])] = true;
    }
    $seen = [];
    $legacyPhoneErrors = [
        'Invalid or missing 11-digit Pakistani Phone/Mobile',
        'Invalid Phone (use an 11-digit Pakistani mobile)',
    ];
    foreach ($rows as &$r) {
        $key = strtolower($r['username']);
        $r['_existing'] = null;
        $r['_protected'] = false;
        $r['_invalid'] = array_values(array_filter(
            (array)($r['_invalid'] ?? []),
            static fn($message) => !in_array($message, $legacyPhoneErrors, true)
        ));
        $r['_phone_warnings'] = [];
        $phone = (string)($r['phone'] ?? '');
        if ($phone === '') $r['_phone_warnings'][] = 'Phone number is blank.';
        elseif (normalize_pakistan_mobile($phone) === '') $r['_phone_warnings'][] = 'Phone format is not a recognized 11-digit Pakistani mobile.';
        $phone2 = (string)($r['phone2'] ?? '');
        if ($phone2 !== '' && normalize_pakistan_mobile($phone2) === '') $r['_phone_warnings'][] = 'Additional phone format is not a recognized 11-digit Pakistani mobile.';
        if (!empty($r['_invalid'])) { $r['_type'] = 'invalid'; continue; }
        if (isset($seen[$key])) { $r['_type'] = 'duplicate'; continue; }
        $seen[$key] = true;
        if (isset($lookup[$key])) { $r['_type'] = 'existing'; $r['_existing'] = $lookup[$key]; }
        elseif (isset($protected[$key])) { $r['_type'] = 'existing'; $r['_protected'] = true; }
        else $r['_type'] = 'new';
    }
    unset($r);
    return $rows;
}
function ci_load_csv(array $file): array {
    $uploadError = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($uploadError !== UPLOAD_ERR_OK) {
        if (in_array($uploadError, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) return [[], 'The CSV exceeds the server upload limit. Choose a smaller file.'];
        if ($uploadError === UPLOAD_ERR_NO_FILE) return [[], 'Choose a CSV file to upload.'];
        if ($uploadError === UPLOAD_ERR_PARTIAL) return [[], 'The CSV upload was interrupted. Please try again.'];
        return [[], 'The CSV upload did not complete. Check the server upload settings and try again.'];
    }
    if (!is_uploaded_file((string)$file['tmp_name'])) return [[], 'PHP could not verify the temporary upload. Check the PHP upload temporary directory and its permissions.'];
    if ((int)$file['size'] < 1) return [[], 'The uploaded CSV is empty.'];
    if ((int)$file['size'] > CUSTOMER_IMPORT_MAX_BYTES) return [[], 'Choose a CSV file under 10 MB.'];
    $name = (string)($file['name'] ?? '');
    if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'csv') return [[], 'Only .csv files are supported.'];
    $sample = file_get_contents((string)$file['tmp_name'], false, null, 0, 8192);
    if ($sample === false || str_contains($sample, "\0") || (function_exists('mb_check_encoding') && !mb_check_encoding($sample, 'UTF-8'))) return [[], 'The file must be a text CSV encoded as UTF-8.'];
    if (class_exists('finfo')) {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string)$file['tmp_name']);
        if (!in_array($mime, ['text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel', 'application/octet-stream'], true)) return [[], 'The uploaded file is not a supported text CSV.'];
    }
    $fh = fopen((string)$file['tmp_name'], 'rb');
    if (!$fh) return [[], 'The uploaded CSV could not be read.'];
    $first = fgets($fh);
    if ($first === false) { fclose($fh); return [[], 'The CSV file is empty.']; }
    $delimiter = ',';
    foreach (["\t", ';', ','] as $candidate) if (count(str_getcsv($first, $candidate)) > count(str_getcsv($first, $delimiter))) $delimiter = $candidate;
    rewind($fh);
    $headers = fgetcsv($fh, null, $delimiter, '"', '');
    if (!$headers) { fclose($fh); return [[], 'A header row is required.']; }
    $columns = [];
    foreach ($headers as $i => $header) $columns[ci_header_key((string)$header)] = $i;
    // Password and CNIC are intentionally not mapped or copied to staging.
    $pick = static function(array $keys) use ($columns): ?int { foreach ($keys as $key) if (isset($columns[$key])) return $columns[$key]; return null; };
    $ix = [
        'username' => $pick(['username', 'userid', 'user', 'login']),
        'name' => $pick(['fullname', 'customername', 'name']),
        'phone' => $pick(['phone', 'telephone', 'contact']),
        'mobile' => $pick(['mobile', 'mobileno', 'cell', 'cellphone']),
        'address' => $pick(['address', 'location']),
        'status' => $pick(['status', 'state']),
        'package' => $pick(['package', 'packagename', 'plan', 'profile']),
        'registered' => $pick(['regdate', 'registrationdate', 'createddate']),
        'activated' => $pick(['activationdate', 'activateddate', 'startdate']),
        'expires' => $pick(['expirationdate', 'expirydate', 'expiredate', 'validuntil']),
        'major_area' => $pick(['majorarea']), 'minor_area' => $pick(['minorarea']), 'sub_area' => $pick(['subarea']),
        'area_assigned' => $pick(['areaassigned']), 'mac' => $pick(['mac', 'macaddress']), 'model' => $pick(['model', 'devicemodel']),
        'contractor' => $pick(['contractor']), 'sub_contractor' => $pick(['subcontractor']), 'comments' => $pick(['comments', 'comment']),
        'ipt_bandwidth' => $pick(['iptbandwidthmbps']), 'cdn_bandwidth' => $pick(['cdnbandwidthmbps']),
        'total_bandwidth' => $pick(['totalbandwidthmbps']), 'user_category' => $pick(['usercategoryfairabuser', 'usercategory']),
        'expiry_plan' => $pick(['expiryplan']), 'termination' => $pick(['terminationdate']), 'block_reason' => $pick(['blockreason']), 'exempted' => $pick(['exempted']),
    ];
    if ($ix['username'] === null || $ix['name'] === null || ($ix['phone'] === null && $ix['mobile'] === null) || $ix['status'] === null) {
        fclose($fh); return [[], 'Required CSV headers are Username, Full Name, Status, and Phone or Mobile.'];
    }
    $path = tempnam(sys_get_temp_dir(), CUSTOMER_IMPORT_TEMP_PREFIX);
    if ($path === false) { fclose($fh); return [[], 'Secure temporary storage is unavailable.']; }
    @chmod($path, 0600);
    $out = fopen($path, 'wb');
    if (!$out) { fclose($fh); @unlink($path); return [[], 'Secure temporary storage is unavailable.']; }
    $count = 0;
    $line = 1;
    $rowFailure = false;
    $stageFailure = false;
    while (($data = fgetcsv($fh, null, $delimiter, '"', '')) !== false) {
        $line++;
        if ($data === [null] || count(array_filter($data, static fn($v) => trim((string)$v) !== '')) === 0) continue;
        if (++$count > CUSTOMER_IMPORT_MAX_ROWS) { $rowFailure = true; break; }
        $get = static function(?int $col) use ($data): string { return $col === null ? '' : trim((string)($data[$col] ?? '')); };
        $username = $get($ix['username']);
        $fullName = $get($ix['name']);
        $sourcePhone = $get($ix['phone']);
        $mobile = $get($ix['mobile']);
        $phone = $mobile !== '' ? $mobile : $sourcePhone;
        $phone2 = $sourcePhone !== '' && $sourcePhone !== $phone ? $sourcePhone : '';
        $phoneDigits = normalize_pakistan_mobile($phone);
        $phone2Digits = $phone2 !== '' ? normalize_pakistan_mobile($phone2) : '';
        $registeredRaw = $get($ix['registered']);
        $activationRaw = $get($ix['activated']);
        $startRaw = $activationRaw !== '' ? $activationRaw : $registeredRaw;
        $startDate = $startRaw === '' ? null : ci_date($startRaw);
        $registrationDate = $registeredRaw === '' ? null : ci_date($registeredRaw, true);
        $expiryRaw = $get($ix['expires']);
        $expiry = $expiryRaw === '' ? null : ci_date($expiryRaw, true);
        $statusRaw = $get($ix['status']);
        $errors = [];
        if ($username === '' || strlen($username) > 60 || !preg_match('/^[\w.@-]{1,60}$/u', $username)) $errors[] = 'Invalid or missing Username';
        if ($fullName === '' || mb_strlen($fullName) > 150) $errors[] = 'Invalid or missing Full Name';
        if ($statusRaw === '') $errors[] = 'Missing Status';
        if ($startRaw !== '' && $startDate === null) $errors[] = 'Invalid registration/activation date';
        if ($registeredRaw !== '' && $registrationDate === null) $errors[] = 'Invalid registration date';
        if ($expiryRaw !== '' && $expiry === null) $errors[] = 'Invalid expiration date';
        $terminationRaw = $get($ix['termination']);
        $terminationDate = $terminationRaw === '' ? null : ci_date($terminationRaw, true);
        if ($terminationRaw !== '' && $terminationDate === null) $errors[] = 'Invalid termination date';
        $bandwidth = [];
        foreach (['ipt_bandwidth' => 'IPT', 'cdn_bandwidth' => 'CDN', 'total_bandwidth' => 'Total'] as $column => $label) {
            $raw = $get($ix[$column]);
            if ($raw !== '' && !preg_match('/^\d+(?:\.\d{1,2})?$/', $raw)) $errors[] = "Invalid $label bandwidth";
            $bandwidth[$column] = $raw === '' || !preg_match('/^\d+(?:\.\d{1,2})?$/', $raw) ? null : $raw;
        }
        $exemptedRaw = strtolower($get($ix['exempted']));
        $exempted = in_array($exemptedRaw, ['yes', 'y', 'true', '1'], true) ? 1
            : (in_array($exemptedRaw, ['no', 'n', 'false', '0'], true) ? 0 : null);
        if ($exemptedRaw !== '' && $exempted === null) $errors[] = 'Invalid Exempted value';
        $record = [
            'line' => $line, 'username' => $username, 'name' => ci_safe_cell($fullName, 150),
            'phone' => $phoneDigits !== '' ? $phoneDigits : mb_substr($phone, 0, 30),
            'phone2' => $phone2Digits !== '' ? $phone2Digits : mb_substr($phone2, 0, 30),
            'address' => ci_safe_cell($get($ix['address']), 4000), 'source_status' => mb_substr($statusRaw, 0, 80),
            'status' => ci_status($statusRaw), 'package_name' => mb_substr($get($ix['package']), 0, 150),
            'start_date' => $startDate, 'expiry_date' => $expiry,
            'nb_fields' => [
                'nb_mobile' => ci_safe_cell($mobile, 30),
                'nb_major_area' => ci_safe_cell($get($ix['major_area']), 100),
                'nb_minor_area' => ci_safe_cell($get($ix['minor_area']), 100),
                'nb_sub_area' => ci_safe_cell($get($ix['sub_area']), 100),
                'nb_area_assigned' => ci_safe_cell($get($ix['area_assigned']), 150),
                'nb_source_status' => ci_safe_cell($statusRaw, 80),
                'nb_registration_date' => $registrationDate,
                'nb_mac_address' => ci_safe_cell($get($ix['mac']), 64),
                'nb_device_model' => ci_safe_cell($get($ix['model']), 150),
                'nb_ipt_bandwidth_mbps' => $bandwidth['ipt_bandwidth'],
                'nb_cdn_bandwidth_mbps' => $bandwidth['cdn_bandwidth'],
                'nb_total_bandwidth_mbps' => $bandwidth['total_bandwidth'],
                'nb_user_category' => ci_safe_cell($get($ix['user_category']), 50),
                'nb_expiry_plan' => ci_safe_cell($get($ix['expiry_plan']), 100),
                'nb_block_reason' => ci_safe_cell($get($ix['block_reason']), 255),
                'nb_termination_date' => $terminationDate,
                'nb_contractor' => ci_safe_cell($get($ix['contractor']), 150),
                'nb_sub_contractor' => ci_safe_cell($get($ix['sub_contractor']), 150),
                'nb_package_name' => ci_safe_cell($get($ix['package']), 150),
                'nb_exempted' => $exempted,
                'nb_comments' => ci_safe_cell($get($ix['comments']), 4000),
            ],
            'area_assigned' => ci_safe_cell($get($ix['area_assigned']), 150),
            '_invalid' => $errors,
        ];
        if (fwrite($out, json_encode($record, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n") === false) { $stageFailure = true; break; }
    }
    fclose($fh); fclose($out);
    if ($rowFailure) { @unlink($path); return [[], 'The CSV exceeds the 5,000 row limit. Split it into smaller files.']; }
    if ($stageFailure) { @unlink($path); return [[], 'The secure preview could not be written. Check available disk space and try again.']; }
    if ($count === 0) { @unlink($path); return [[], 'The CSV contains no customer rows.']; }
    ci_remove_stage();
    $_SESSION['customer_import_stage'] = $path;
    $_SESSION['customer_import_created'] = time();
    $_SESSION['customer_import_scope'] = ci_import_scope()['key'];
    return [[], ''];
}

$error = '';
$currentScope = ci_import_scope();
$result = null;
$selectedPackageMap = is_array($_POST['package_map'] ?? null) ? $_POST['package_map'] : [];
$progress = $_SESSION['customer_import_progress'] ?? null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    once_check('customers_import.php');
    if ($currentScope['blocked'] && in_array($action, ['upload', 'import', 'continue'], true)) {
        ci_remove_stage();
        unset($_SESSION['customer_import_progress']);
        $error = $currentScope['label'];
        if ((string)($_POST['_ajax_upload'] ?? '') === '1'
            || strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest') {
            $retryToken = bin2hex(random_bytes(12));
            $_SESSION['once'][$retryToken] = time();
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            http_response_code(403);
            echo json_encode(['ok' => false, 'preview' => false, 'error' => $error, 'once' => $retryToken, 'csrf' => csrf_token()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
    } elseif (in_array($action, ['import', 'continue'], true) && ci_stage_valid() && !ci_stage_scope_matches()) {
        $error = 'The ownership scope changed since this preview was created. The old preview and batch progress were discarded; upload the CSV again in the current account scope.';
    } elseif ($action === 'upload') {
        unset($_SESSION['customer_import_progress']);
        ci_remove_stage();
        try {
            [, $error] = ci_load_csv($_FILES['customer_csv'] ?? []);
        } catch (Throwable $e) {
            error_log('[customer_import] CSV upload processing failed.');
            $error = 'The CSV could not be processed. Check that it is a valid UTF-8 CSV under the size and row limits.';
        }
        if ((string)($_POST['_ajax_upload'] ?? '') === '1'
            || strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest') {
            $reply = ['ok' => $error === '', 'preview' => $error === '', 'error' => $error];
            if ($error !== '') {
                $retryToken = bin2hex(random_bytes(12));
                $_SESSION['once'][$retryToken] = time();
                $reply['once'] = $retryToken;
                $reply['csrf'] = csrf_token();
            }
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            http_response_code($error === '' ? 200 : 422);
            echo json_encode($reply, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
    } elseif ($action === 'cancel') {
        ci_remove_stage();
        unset($_SESSION['customer_import_progress']);
        flash('Import preview cleared.');
        redirect('customers.php');
    } elseif (($action === 'import' || $action === 'continue') && ci_stage_valid()) {
        if ($action === 'import') {
            $accepted = ['active', 'inactive'];
            $rows = ci_classify(ci_read_stage());
            $missingNbColumns = array_values(array_diff(array_keys(customer_nb_import_field_definitions()), array_keys(customer_nb_import_columns())));
            if ($missingNbColumns) $error = 'Review and run the manual SQL file database/national_broadband_customer_fields.sql before importing; no customer rows were saved because the database lacks the supplementary mapping fields.';
            $submittedPackageMap = [];
            foreach ($selectedPackageMap as $sourceName => $localId) {
                $sourceKey = strtolower(trim((string)$sourceName));
                if ($sourceKey !== '' && is_scalar($localId) && ctype_digit((string)$localId) && (int)$localId > 0) $submittedPackageMap[$sourceKey] = (int)$localId;
            }
            if ($error === '') {
                $packagesForValidation = all('SELECT id, name, active FROM packages');
                $usablePackageIds = [];
                foreach ($packagesForValidation as $package) if (!empty($package['active'])) $usablePackageIds[(int)$package['id']] = true;
                $scopeForPackageValidation = current_dealer_id();
                if ($scopeForPackageValidation !== null) {
                    $usablePackageIds = [];
                    foreach (all('SELECT dpr.package_id FROM dealer_package_rates dpr JOIN packages p ON p.id = dpr.package_id WHERE dpr.dealer_id = ? AND dpr.selling_price IS NOT NULL AND p.active = 1', [$scopeForPackageValidation]) as $package) $usablePackageIds[(int)$package['package_id']] = true;
                }
                $sourcePackages = array_values(array_unique(array_filter(array_map(
                    static fn($r) => trim((string)($r['package_name'] ?? '')),
                    array_filter($rows, static fn($r) => ($r['_type'] ?? '') === 'new'
                        && in_array($r['status'] ?? '', $accepted, true))
                ))));
                $unmappedNames = [];
                foreach ($sourcePackages as $sourcePackage) {
                    $key = strtolower(trim($sourcePackage));
                    $exactIds = [];
                    foreach ($packagesForValidation as $package) if (strtolower(trim($package['name'])) === $key && isset($usablePackageIds[(int)$package['id']])) $exactIds[] = (int)$package['id'];
                    $chosen = (int)($submittedPackageMap[$key] ?? 0);
                    if (count($exactIds) === 1) continue;
                    if ($chosen > 0 && isset($usablePackageIds[$chosen])) continue;
                    $unmappedNames[] = $sourcePackage;
                }
                if ($unmappedNames) $error = 'Choose a verified active local package for each unmatched CSV package before saving. Unmapped: ' . implode(', ', $unmappedNames) . '. No customer rows were saved.';
            }
            // Freeze preview classification so rows retain the same owner and duplicate classification across batches.
            if ($error === '') {
                $fh = fopen((string)$_SESSION['customer_import_stage'], 'wb');
                if (!$fh) $error = 'The staged preview is unavailable. Upload the CSV again.';
                else {
                    foreach ($rows as $r) {
                        $r['_existing_id'] = (int)($r['_existing']['id'] ?? 0);
                        $r['_existing_package_id'] = (int)($r['_existing']['package_id'] ?? 0);
                        $r['_existing_area_id'] = (int)($r['_existing']['area_id'] ?? 0);
                        unset($r['_existing']);
                        if (fwrite($fh, json_encode($r, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n") === false) $error = 'The preview could not be staged safely. Upload the CSV again.';
                    }
                    fclose($fh);
                    if ($error !== '') ci_remove_stage();
                }
            }
            if ($error === '') {
                $_SESSION['customer_import_progress'] = [
                    'scope_key' => $currentScope['key'], 'statuses' => $accepted, 'package_map' => $submittedPackageMap, 'cursor' => 0, 'inserted' => 0,
                    'existing_checked' => 0,
                    'nb_fields_missing' => array_values(array_diff(array_keys(customer_nb_import_field_definitions()), array_keys(customer_nb_import_columns()))),
                    'existing_skipped' => count(array_filter($rows, static fn($r) => ($r['_type'] ?? '') === 'existing' && (!empty($r['_protected']) || empty($r['_existing_id'])) && in_array($r['status'] ?? '', $accepted, true))),
                    'duplicates_skipped' => count(array_filter($rows, static fn($r) => ($r['_type'] ?? '') === 'duplicate')),
                    'invalid_skipped' => count(array_filter($rows, static fn($r) => ($r['_type'] ?? '') === 'invalid')),
                    'failed' => 0,
                ];
                $progress = $_SESSION['customer_import_progress'];
            }
        } else {
            $progress = $_SESSION['customer_import_progress'] ?? null;
            if (!is_array($progress)) $error = 'There is no active import to continue.';
            elseif (array_key_exists('update_existing', $progress)) {
                unset($_SESSION['customer_import_progress']);
                ci_remove_stage();
                $progress = null;
                $error = 'This saved preview used the previous update-existing behavior. Upload the CSV again; existing customers will now be skipped safely.';
            }
            elseif (!isset($progress['scope_key']) || !hash_equals($currentScope['key'], (string)$progress['scope_key'])) {
                ci_remove_stage();
                unset($_SESSION['customer_import_progress']);
                $progress = null;
                $error = 'The ownership scope changed since this preview was created. The old preview and batch progress were discarded; upload the CSV again in the current account scope.';
            }
        }

        if ($error === '' && is_array($progress)) {
            $rows = ci_read_stage();
            $scopeDealerId = $currentScope['dealer_id'];
            $packages = all('SELECT id, name, active, price FROM packages');
            $packageLookup = [];
            $packagesById = [];
            foreach ($packages as $p) { $packageLookup[strtolower(trim($p['name']))][] = (int)$p['id']; $packagesById[(int)$p['id']] = $p; }
            $areas = all('SELECT id, name FROM areas');
            $areaLookup = [];
            foreach ($areas as $a) $areaLookup[strtolower(trim($a['name']))][] = (int)$a['id'];
            $nbColumns = customer_nb_import_columns();
            $dealerPackages = [];
            if ($scopeDealerId !== null) foreach (all('SELECT package_id, selling_price FROM dealer_package_rates WHERE dealer_id = ?', [$scopeDealerId]) as $p) $dealerPackages[(int)$p['package_id']] = $p['selling_price'] !== null;
            $selected = [];
            foreach ($rows as $r) {
                if (in_array($r['_type'] ?? '', ['invalid', 'duplicate'], true) || !in_array($r['status'], $progress['statuses'], true)) continue;
                if (($r['_type'] ?? '') === 'existing' && (!empty($r['_protected']) || empty($r['_existing_id']))) continue;
                $r['_package_id'] = null;
                if ($r['package_name'] !== '') {
                    $packageKey = strtolower(trim($r['package_name']));
                    $matches = $packageLookup[$packageKey] ?? [];
                    if (($r['_type'] ?? '') === 'existing') {
                        // For existing customers, the CSV package name is source-managed.
                        // Assign only an exact local name match; never map it to another package.
                        if (count($matches) === 1 && ($scopeDealerId === null || !empty($dealerPackages[$matches[0]]))) $r['_package_id'] = $matches[0];
                        else $r['_package_warning'] = true;
                    } else {
                        $explicitId = (int)($progress['package_map'][$packageKey] ?? 0);
                        if (count($matches) === 1 && !empty($packagesById[$matches[0]]['active']) && ($scopeDealerId === null || !empty($dealerPackages[$matches[0]]))) $r['_package_id'] = $matches[0];
                        elseif ($explicitId > 0 && isset($packagesById[$explicitId]) && !empty($packagesById[$explicitId]['active']) && ($scopeDealerId === null || !empty($dealerPackages[$explicitId]))) $r['_package_id'] = $explicitId;
                        else $r['_package_warning'] = true;
                    }
                }
                $r['_area_id'] = null;
                $areaValues = ci_area_labels($r);
                foreach ($areaValues as $areaValue) {
                    $value = (string)$areaValue;
                    $matches = $areaLookup[strtolower(trim($value))] ?? [];
                    if ($value !== '' && count($matches) === 1) { $r['_area_id'] = $matches[0]; break; }
                }
                $selected[] = $r;
            }
            $total = count($selected);
            $offset = (int)$progress['cursor'];
            $batch = array_slice($selected, $offset, 250);
            if ($batch) {
                $pdo = db();
                $insertedBatch = 0;
                $duplicateBatch = 0;
                $existingBatch = 0;
                try {
                    $pdo->beginTransaction();
                    foreach ($batch as $r) {
                        if (($r['_type'] ?? '') === 'existing' && (int)($r['_existing_id'] ?? 0) > 0) {
                            $sets = [];
                            $args = [];
                            $fill = static function(string $column, $value, bool $nullableOnly = false) use (&$sets, &$args): void {
                                if ($value === null || $value === '') return;
                                $blank = $nullableOnly ? "$column IS NULL" : "($column IS NULL OR $column = '')";
                                $sets[] = "$column = CASE WHEN $blank THEN ? ELSE $column END";
                                $args[] = $value;
                            };
                            // Preserve customer core fields except the source-managed package ID handled below.
                            // Other import metadata is fill-only; the CSV package label always follows the latest source.
                            foreach ($r['nb_fields'] ?? [] as $column => $value) {
                                if (!isset($nbColumns[$column])) continue;
                                if ($column === 'nb_package_name' && $value !== null && $value !== '') {
                                    $sets[] = '`nb_package_name` = ?';
                                    $args[] = $value;
                                } else {
                                    $fill($column, $value, in_array($column, ['nb_ipt_bandwidth_mbps', 'nb_cdn_bandwidth_mbps', 'nb_total_bandwidth_mbps', 'nb_registration_date', 'nb_termination_date', 'nb_exempted'], true));
                                }
                            }
                            if ((int)($r['_package_id'] ?? 0) > 0 && (int)$r['_package_id'] !== (int)($r['_existing_package_id'] ?? 0)) {
                                $sets[] = 'package_id = ?';
                                $args[] = (int)$r['_package_id'];
                            }
                            if ((int)($r['_area_id'] ?? 0) > 0 && (int)$r['_area_id'] !== (int)($r['_existing_area_id'] ?? 0)) {
                                $sets[] = 'area_id = ?';
                                $args[] = (int)$r['_area_id'];
                            }
                            if ($sets) {
                                $args[] = (int)$r['_existing_id'];
                                $ownerSql = $scopeDealerId !== null ? ' AND dealer_id = ?' : ' AND dealer_id IS NULL';
                                if ($scopeDealerId !== null) $args[] = $scopeDealerId;
                                q('UPDATE customers SET ' . implode(', ', $sets) . ' WHERE id = ?' . $ownerSql, $args);
                            }
                            $existingBatch++;
                            continue;
                        }
                        try {
                            $insertColumns = ['name','user_id','phone','phone2','phone3','cnic','address','package_id','dealer_id','area_id','start_date','expiry_date','status','reminders_off','notes'];
                            $insertValues = [$r['name'], $r['username'], $r['phone'], $r['phone2'] !== '' ? $r['phone2'] : null, null, null,
                                $r['address'], $r['_package_id'], $scopeDealerId, $r['_area_id'], $r['start_date'], $r['expiry_date'], $r['status'], 0, ''];
                            foreach ($r['nb_fields'] ?? [] as $column => $value) if (isset($nbColumns[$column])) { $insertColumns[] = $column; $insertValues[] = $value === '' ? null : $value; }
                            $quotedColumns = implode(', ', array_map(static fn($column) => '`' . $column . '`', $insertColumns));
                            $placeholders = implode(', ', array_fill(0, count($insertColumns), '?'));
                            q('INSERT INTO customers (' . $quotedColumns . ') VALUES (' . $placeholders . ')', $insertValues);
                            $insertedBatch++;
                        } catch (PDOException $e) {
                            $errorInfo = $e->errorInfo ?? [];
                            if ((int)($errorInfo[1] ?? 0) === 1062 && str_contains((string)($errorInfo[2] ?? ''), 'uq_user_id')) {
                                $duplicateBatch++;
                                continue;
                            }
                            throw $e;
                        }
                    }
                    $pdo->commit();
                    $progress['inserted'] += $insertedBatch;
                    $progress['existing_checked'] = ($progress['existing_checked'] ?? 0) + $existingBatch;
                    $progress['duplicates_skipped'] = ($progress['duplicates_skipped'] ?? 0) + $duplicateBatch;
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    $progress['failed'] += count($batch);
                    error_log('[customer_import] Batch failed; internal details withheld.');
                }
                $progress['cursor'] += count($batch);
            }
            $_SESSION['customer_import_progress'] = $progress;
            if ($progress['cursor'] >= $total) {
                $unmapped = count(array_filter($selected, static fn($r) => !empty($r['_package_warning'])));
                $result = [
                    'inserted' => $progress['inserted'], 'existing_skipped' => $progress['existing_skipped'] ?? 0,
                    'existing_checked' => $progress['existing_checked'] ?? 0,
                    'duplicates_skipped' => $progress['duplicates_skipped'] ?? 0, 'invalid_skipped' => $progress['invalid_skipped'] ?? 0,
                    'failed' => $progress['failed'], 'unmapped' => $unmapped,
                    'nb_fields_missing' => count($progress['nb_fields_missing'] ?? []),
                ];
                ci_remove_stage();
                unset($_SESSION['customer_import_progress']);
                $progress = null;
            }
        }
    } else $error = 'The preview expired. Upload the CSV again.';
}

$progress = $_SESSION['customer_import_progress'] ?? null;
if (ci_stage_valid() && !ci_stage_scope_matches()) {
    $progress = null;
    $error = $currentScope['blocked']
        ? $currentScope['label']
        : 'The ownership scope changed since this preview was created. The old preview and batch progress were discarded; upload the CSV again in the current account scope.';
}
$staged = [];
$counts = ['new' => 0, 'existing' => 0, 'duplicate' => 0, 'invalid' => 0];
$packageRows = [];
$packageRowsById = [];
$packageNames = [];
$sourcePackageNames = [];
$previewDealerId = current_dealer_id();
$previewDealerPackages = [];
$previewPackageWarnings = 0;
$previewAreaWarnings = 0;
$nbColumns = [];
$nbMissingColumns = [];
$localAreasById = [];
try {
    $staged = ci_stage_valid() ? (is_array($progress) ? ci_read_stage() : ci_classify(ci_read_stage())) : [];
    foreach ($staged as $r) $counts[$r['_type']]++;
    $nbColumns = customer_nb_import_columns();
    $nbMissingColumns = array_values(array_diff(array_keys(customer_nb_import_field_definitions()), array_keys($nbColumns)));
    $packageRows = all('SELECT id, name, active, price FROM packages ORDER BY name');
    foreach ($packageRows as $p) {
        $packageId = (int)$p['id'];
        $packageNames[strtolower(trim($p['name']))][] = $packageId;
        $packageRowsById[$packageId] = $p;
    }
    if ($previewDealerId !== null) foreach (all('SELECT package_id, selling_price FROM dealer_package_rates WHERE dealer_id = ?', [$previewDealerId]) as $p) $previewDealerPackages[(int)$p['package_id']] = $p['selling_price'] !== null;
    $localAreas = all('SELECT id, name FROM areas');
    $localAreaLookup = [];
    foreach ($localAreas as $areaRow) {
        $areaId = (int)$areaRow['id'];
        $localAreaLookup[strtolower(trim($areaRow['name']))][] = $areaId;
        $localAreasById[$areaId] = $areaRow;
    }
    foreach ($staged as $stagedRow) {
        if (($stagedRow['_type'] ?? '') !== 'new') continue;
        if ($stagedRow['package_name'] !== '') {
            $matches = $packageNames[strtolower(trim($stagedRow['package_name']))] ?? [];
            if (count($matches) !== 1 || empty($packageRows[array_search($matches[0], array_column($packageRows, 'id'), true)]['active']) || ($previewDealerId !== null && empty($previewDealerPackages[$matches[0]]))) $previewPackageWarnings++;
        }
        $areaValues = ci_area_labels($stagedRow);
        if (array_filter($areaValues, static fn($value) => trim((string)$value) !== '')
            && !array_filter($areaValues, static fn($value) => trim((string)$value) !== '' && count($localAreaLookup[strtolower(trim((string)$value))] ?? []) === 1)) $previewAreaWarnings++;
    }
    $sourcePackageNames = array_values(array_unique(array_filter(array_map(static fn($row) => trim((string)($row['package_name'] ?? '')), array_filter($staged, static fn($row) => ($row['_type'] ?? '') === 'new')))));
} catch (Throwable $e) {
    error_log('[customer_import] Preview could not be loaded.');
    $error = 'The preview could not be loaded. Your customer records were not changed. Please refresh the page or upload the CSV again.';
    $staged = [];
    $counts = ['new' => 0, 'existing' => 0, 'duplicate' => 0, 'invalid' => 0];
}
$isPreview = (bool)$staged;
$isProgress = is_array($progress) && $isPreview;
page_header('Import Customers', 'customers', 'customers.php');
?>
<div class="page-head"><div><h1>Import Customers</h1><p class="sub">Upload a customer CSV file</p></div><a class="btn" href="customers.php">Back to Customers</a></div>
<?php if ($error !== ''): ?><div class="flash error"><?= e($error) ?></div><?php endif; ?>
<?php if ($currentScope['blocked']): ?><div class="flash error"><?= e($currentScope['label']) ?></div><?php endif; ?>
<?php if ($result): ?><div class="flash <?= $result['failed'] ? 'error' : 'success' ?>">Import complete: <?= (int)$result['inserted'] ?> new customers inserted; <?= (int)$result['existing_checked'] ?> matching customers checked and blank import-only source fields filled; <?= (int)$result['existing_skipped'] ?> customers outside your ownership scope skipped; <?= (int)$result['duplicates_skipped'] ?> repeated CSV rows skipped; <?= (int)$result['invalid_skipped'] ?> invalid rows skipped; <?= (int)$result['failed'] ?> rows in failed batches; <?= (int)$result['unmapped'] ?> rows had an unmapped or unavailable package; <?= (int)$result['nb_fields_missing'] ?> supplementary database columns are not installed yet. Existing customer core fields, ownership, bills, payments, notes and reminder settings were preserved. <a href="customers.php?filter=all&amp;sort=id_desc">View customer list</a></div><?php endif; ?>
<div class="card pad ci-upload-card">
<?php if (!$isPreview): ?>
  <p class="ci-upload-copy">CSV only, up to 10 MB and 5,000 rows. Required columns: <b>Username</b>, <b>Full Name</b>, <b>Status</b>, and <b>Phone</b> or <b>Mobile</b>.</p>
  <form id="customer-import-upload" method="post" action="customers_import.php" enctype="multipart/form-data" class="ci-upload-form" data-ajax-submit>
    <?= csrf_field() ?><?= once_field() ?><input type="hidden" name="action" value="upload">
    <input type="hidden" name="MAX_FILE_SIZE" value="<?= CUSTOMER_IMPORT_MAX_BYTES ?>">
    <div class="ci-file-field"><label for="customer_csv">Choose CSV file</label><input id="customer_csv" type="file" name="customer_csv" accept=".csv,text/csv" required></div>
    <div id="upload-feedback" class="flash error" role="alert" aria-live="assertive" hidden></div>
    <button id="customer-import-submit" class="btn primary" type="submit" <?= $currentScope['blocked'] ? 'disabled' : '' ?>><span id="customer-import-spinner" class="ci-spinner" hidden aria-hidden="true"></span><span id="customer-import-button-text">Upload and Preview</span></button>
  </form>
<?php elseif ($isProgress):
  $progressSelected = 0;
  foreach ($staged as $r) if (in_array($r['_type'] ?? '', ['new','existing'], true) && empty($r['_protected']) && in_array($r['status'], $progress['statuses'], true)) $progressSelected++;
?>
  <h2>Import in progress</h2>
  <p><?= number_format((int)$progress['cursor']) ?> of <?= number_format($progressSelected) ?> eligible new/existing rows processed. <?= number_format((int)$progress['inserted']) ?> new customers inserted; <?= number_format((int)($progress['existing_checked'] ?? 0)) ?> existing customers checked; <?= number_format((int)($progress['existing_skipped'] ?? 0)) ?> protected existing customers skipped; <?= number_format((int)$progress['failed']) ?> rows failed in rolled-back batches.</p>
  <p class="hint">Each request processes up to 250 rows. You can continue in another request without restarting completed batches.</p>
  <form method="post"><?= csrf_field() ?><?= once_field() ?><input type="hidden" name="action" value="continue"><button class="btn primary">Continue Import</button></form>
<?php else: ?>
  <div class="ci-preview-counts" aria-label="CSV preview summary">
    <?php foreach ([
        'new' => ['New', 'Can be added'],
        'existing' => ['Existing', 'Already in the customer list'],
        'duplicate' => ['Duplicates', 'Repeated username in this CSV'],
        'invalid' => ['Invalid', 'Review the validation reason below'],
    ] as $key => [$label, $description]): ?>
      <div class="ci-preview-count ci-preview-count-<?= e($key) ?>">
        <div><b><?= e($label) ?></b><small><?php if ($key === 'invalid' && $counts['invalid'] > 0): ?><a href="#import-invalid-records">View <?= number_format($counts['invalid']) ?> reasons</a><?php else: ?><?= e($description) ?><?php endif; ?></small></div>
        <strong><?= number_format($counts[$key]) ?></strong>
      </div>
    <?php endforeach; ?>
  </div>
  <div class="ci-preview-notice" role="note">
    <strong>Preview only — nothing has been saved.</strong>
    <p>All CSV status groups are included. New customers keep their mapped status (terminated and unrecognized statuses are saved as inactive); you can activate them later. Existing usernames are not reinserted, and only blank import-only fields may be filled. Phone validation is warning-only: new rows keep the CSV value (up to the 30-character phone-field limit), while existing phone fields are never overwritten. Core details, ownership and billing history stay unchanged.</p>
  </div>
  <?php if ($nbMissingColumns): ?><p class="flash error">The database is missing <?= count($nbMissingColumns) ?> National Broadband detail columns, so those supplementary fields cannot be saved yet. Review the manual SQL file <code>database/national_broadband_customer_fields.sql</code>; this portal will not run it automatically.</p><?php endif; ?>
  <p class="hint">All statuses are included during import. Preview tables are paginated by group. Exact CSV package-name and area-label matches use the corresponding local IDs. Existing package or area assignments stay unchanged when no safe exact match exists. Package warnings: <?= number_format($previewPackageWarnings) ?>; source area labels without a matching local area: <?= number_format($previewAreaWarnings) ?>.</p>
  <?php if ($sourcePackageNames): ?><div class="form-section"><h3>Confirm package mappings</h3><p class="hint">Exact package names are matched automatically. For unmatched CSV package names, choose a local package only if you have verified that it is equivalent; leaving the choice blank keeps the source label and does not assign a package.</p>
    <div class="grid grid-2" style="gap:0 18px">
    <?php foreach ($sourcePackageNames as $sourcePackage): $exact = $packageNames[strtolower(trim($sourcePackage))] ?? []; $exactPackage = count($exact) === 1 ? ($packageRowsById[(int)$exact[0]] ?? null) : null; $preselected = $exactPackage && !empty($exactPackage['active']) && ($previewDealerId === null || !empty($previewDealerPackages[(int)$exactPackage['id']])) ? (int)$exactPackage['id'] : 0; $chosen = (int)($selectedPackageMap[$sourcePackage] ?? $selectedPackageMap[strtolower(trim($sourcePackage))] ?? $preselected); ?>
      <div class="field"><label><?= e($sourcePackage) ?></label><select form="customer-import-confirm" name="package_map[<?= e($sourcePackage) ?>]"><option value="" <?= !$chosen ? 'selected' : '' ?>>Leave unmapped</option>
        <?php foreach ($packageRows as $packageRow): if (empty($packageRow['active']) || ($previewDealerId !== null && empty($previewDealerPackages[(int)$packageRow['id']])) ) continue; ?>
          <option value="<?= (int)$packageRow['id'] ?>" <?= $chosen === (int)$packageRow['id'] ? 'selected' : '' ?>><?= e($packageRow['name']) ?> — <?= cur() ?> <?= money($packageRow['price']) ?></option>
        <?php endforeach; ?>
      </select></div>
    <?php endforeach; ?>
    </div></div><?php endif; ?>
  <?php foreach (['new'=>'New records','existing'=>'Existing records','duplicate'=>'Duplicate records','invalid'=>'Invalid records'] as $key=>$label): ?>
    <h3 <?= $key === 'invalid' ? 'id="import-invalid-records"' : '' ?>><?= e($label) ?> (<?= (int)$counts[$key] ?>)</h3>
    <div class="table-wrap"><table><thead><tr><th>CSV row</th><th>Username</th><th>Name</th><th>Phone</th><th>Status</th><th>Package</th><th>Area</th><th>Validation / warning</th></tr></thead><tbody>
    <?php
      $groupRows = array_values(array_filter($staged, static fn($row) => $row['_type'] === $key));
      $reviewPage = q_int('review_' . $key, 1, 1, 100000);
      $reviewOffset = ($reviewPage - 1) * 100;
      $visibleRows = array_slice($groupRows, $reviewOffset, 100);
      foreach ($visibleRows as $r):
      $warningParts = array_merge($r['_invalid'] ?? [], $r['_phone_warnings'] ?? []);
      if ($r['_protected']) $warningParts[] = 'Existing username is owned outside your access; protected';
      elseif ($r['_type'] === 'duplicate') $warningParts[] = 'Repeated Username in this file; skipped';
      elseif ($r['package_name'] !== '') {
          $packageMatches = $packageNames[strtolower(trim($r['package_name']))] ?? [];
          if ($r['_type'] === 'new' && (count($packageMatches) !== 1 || ($previewDealerId !== null && empty($previewDealerPackages[$packageMatches[0]])))) $warningParts[] = 'Unmapped, ambiguous, or unavailable package; will not be assigned';
      }
      if ($r['_type'] === 'existing' && !empty($r['_phone_warnings']) && empty($r['_protected'])) $warningParts[] = 'Existing phone fields will not be overwritten.';
      $sourceAreaValues = ci_area_labels($r);
      $sourceAreaLabel = '';
      $matchedAreaId = null;
      foreach ($sourceAreaValues as $sourceAreaValue) {
          $sourceAreaValue = trim((string)$sourceAreaValue);
          if ($sourceAreaValue === '') continue;
          if ($sourceAreaLabel === '') $sourceAreaLabel = $sourceAreaValue;
          $areaMatches = $localAreaLookup[strtolower($sourceAreaValue)] ?? [];
          if (count($areaMatches) === 1) { $matchedAreaId = (int)$areaMatches[0]; break; }
      }
      if ($sourceAreaLabel !== '' && $matchedAreaId === null) $warningParts[] = $r['_type'] === 'existing' ? 'No exact local area match; current area is retained.' : 'No exact local area match; no area will be assigned.';
      $warnings = implode('; ', array_filter($warningParts));
    ?>
      <?php $rowPackageMatches = $r['package_name'] !== '' ? ($packageNames[strtolower(trim($r['package_name']))] ?? []) : []; $rowLocalPackage = count($rowPackageMatches) === 1 ? ($packageRowsById[(int)$rowPackageMatches[0]] ?? null) : null; $rowPackageUsable = $rowLocalPackage && (($r['_type'] === 'existing' || !empty($rowLocalPackage['active'])) && ($previewDealerId === null || !empty($previewDealerPackages[(int)$rowLocalPackage['id']]))); $matchedArea = $matchedAreaId !== null ? ($localAreasById[$matchedAreaId] ?? null) : null; ?>
      <tr><td><?= (int)$r['line'] ?></td><td><?= e($r['username']) ?></td><td><?= e($r['name']) ?></td><td><?= e(format_pakistan_mobile((string)$r['phone'])) ?></td><td><?= e($r['source_status'] ?: 'Active (default)') ?></td><td><?= e($r['package_name']) ?><?php if ($rowPackageUsable): ?><small class="table-secondary">Local: <?= e($rowLocalPackage['name']) ?> (#<?= (int)$rowLocalPackage['id'] ?>)</small><?php elseif ($r['package_name'] !== '' && $r['_type'] === 'existing'): ?><small class="table-secondary">No safe exact local match; current package retained</small><?php endif; ?></td><td><?php if ($matchedArea): ?><?= e($matchedArea['name']) ?> (#<?= $matchedAreaId ?>)<?php elseif ($sourceAreaLabel !== ''): ?><?= e($sourceAreaLabel) ?><?php else: ?>-<?php endif; ?></td><td><?= e($warnings ?: '-') ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$groupRows): ?><tr><td colspan="8" class="empty">No records in this group.</td></tr><?php endif; ?></tbody></table></div>
    <?php if (count($groupRows) > 100): ?>
      <div class="form-actions" style="justify-content:flex-end;margin:8px 0 18px">
        <span class="hint">Rows <?= $reviewOffset + 1 ?>â€“<?= min($reviewOffset + 100, count($groupRows)) ?> of <?= number_format(count($groupRows)) ?></span>
        <?php if ($reviewPage > 1): ?><a class="btn sm" href="?<?= e(http_build_query(['review_'.$key=>$reviewPage-1])) ?>">Previous</a><?php endif; ?>
        <?php if ($reviewOffset + 100 < count($groupRows)): ?><a class="btn sm" href="?<?= e(http_build_query(['review_'.$key=>$reviewPage+1])) ?>">Next</a><?php endif; ?>
      </div>
    <?php endif; ?>
  <?php endforeach; ?>
  <div class="ci-import-footer">
    <p class="hint">All status groups are processed. Duplicate and invalid rows are skipped; existing usernames are not added again.</p>
    <div class="ci-preview-actions">
      <form id="customer-import-confirm" method="post" data-confirm="Import all eligible CSV records?" data-text="All statuses, including inactive and terminated, will be processed. New customers keep their mapped status; existing usernames will not be reinserted." data-yes="Import">
        <?= csrf_field() ?><?= once_field() ?><input type="hidden" name="action" value="import">
        <button class="btn primary" <?= $currentScope['blocked'] ? 'disabled' : '' ?>>Import all eligible</button>
      </form>
      <form method="post" data-confirm="Discard this CSV preview?" data-text="Nothing will be saved." data-yes="Discard" data-tone="danger"><?= csrf_field() ?><?= once_field() ?><input type="hidden" name="action" value="cancel"><button class="btn">Discard preview</button></form>
    </div>
  </div>
<?php endif; ?>
</div>
<?php page_footer(<<<'HTML'
<style>
.ci-upload-card{max-width:900px}
.ci-preview-counts{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;margin-bottom:14px}
.ci-preview-count{display:flex;align-items:center;justify-content:space-between;gap:12px;min-width:0;padding:13px 15px;border:1px solid #dfe7f1;border-radius:12px;background:#fff}
.ci-preview-count b{display:block;color:var(--ink-2);font-size:13px;font-weight:700}
.ci-preview-count small{display:block;margin-top:3px;color:var(--muted);font-size:12px;line-height:1.4}
.ci-preview-count small a{color:var(--brand);font-weight:650;text-decoration:underline;text-underline-offset:2px}
.ci-preview-count strong{flex:0 0 auto;color:var(--brand);font-size:23px;line-height:1;font-weight:750;font-variant-numeric:tabular-nums}
.ci-preview-count-invalid strong{color:#b45309}
.ci-preview-notice{display:grid;grid-template-columns:minmax(150px,.38fr) minmax(0,1fr);gap:5px 16px;margin:0 0 16px;padding:13px 15px;border:1px solid #f3d48c;border-radius:12px;background:#fffbeb;color:#62420a;font-size:13.5px;line-height:1.5}
.ci-preview-notice strong{font-weight:750}
.ci-preview-notice p{min-width:0;margin:0}
.ci-import-footer{margin-top:4px;padding-top:15px;border-top:1px solid var(--line-2)}
.ci-import-footer > .hint{margin:0 0 11px}
.ci-preview-actions{display:flex;align-items:center;gap:9px;flex-wrap:wrap}
.ci-preview-actions form{margin:0}
.ci-preview-actions .btn{min-height:42px}
.ci-upload-copy{max-width:680px;margin:0 0 20px;color:var(--muted);font-size:14px;line-height:1.6}
.ci-upload-form{display:grid;gap:16px;max-width:560px;margin:0}
.ci-file-field{display:grid;gap:7px;min-width:0}
.ci-file-field label{font-size:13px;font-weight:650}
.ci-file-field input[type=file]{box-sizing:border-box;width:100%;min-height:44px;padding:7px;border:1px solid var(--line);border-radius:10px;background:#f8fafc;color:var(--ink);font:inherit;font-size:13px}
.ci-file-field input[type=file]::file-selector-button{margin-right:10px;padding:7px 11px;border:0;border-radius:7px;background:#eef2ff;color:#3730a3;font:inherit;font-weight:650;cursor:pointer}
.ci-upload-form .btn{justify-self:start;min-height:42px}
.ci-upload-form .flash{margin:0}
.ci-spinner{display:inline-block;width:15px;height:15px;border:2px solid rgba(255,255,255,.45);border-top-color:#fff;border-radius:50%;animation:ci-spin .7s linear infinite;vertical-align:-2px;margin-right:7px}
.ci-spinner[hidden]{display:none}
@keyframes ci-spin{to{transform:rotate(360deg)}}
@media(max-width:600px){.ci-upload-card.card.pad{padding:18px 14px}.ci-preview-counts{gap:8px}.ci-preview-count{align-items:flex-start;padding:11px 12px}.ci-preview-count small{font-size:11.5px}.ci-preview-count strong{font-size:21px}.ci-preview-notice{grid-template-columns:minmax(0,1fr);gap:4px;padding:12px;font-size:13px}.ci-preview-actions{display:grid;grid-template-columns:minmax(0,1fr)}.ci-preview-actions form,.ci-preview-actions .btn{width:100%}.ci-preview-actions .btn{justify-content:center}.ci-upload-copy{font-size:13px}.ci-upload-form{max-width:none;width:100%}.ci-upload-form .btn{width:100%;justify-content:center}}
</style>
<script>
(function(){
  const form=document.getElementById('customer-import-upload');
  const input=document.getElementById('customer_csv');
  const feedback=document.getElementById('upload-feedback');
  const submit=document.getElementById('customer-import-submit');
  const spinner=document.getElementById('customer-import-spinner');
  const buttonText=document.getElementById('customer-import-button-text');
  if(!form||!input||!feedback||!submit||!spinner||!buttonText)return;
  const uploadUrl=form.getAttribute('action');
  function showError(message){feedback.textContent=message;feedback.hidden=false;}
  function resetBusy(){form.dataset.busy='0';submit.disabled=false;spinner.hidden=true;buttonText.textContent='Upload and Preview';}
  window.addEventListener('pageshow',resetBusy);
  input.addEventListener('change',function(){feedback.hidden=true;});
  form.addEventListener('submit',async function(event){
    event.preventDefault();
    if(form.dataset.busy==='1')return;
    const file=input.files&&input.files[0];
    if(!file){showError('Choose a CSV file first.');input.focus();return;}
    if(file.size>10485760){showError('This file is larger than the 10 MB limit. Choose a smaller CSV.');return;}
    form.dataset.busy='1';submit.disabled=true;spinner.hidden=false;buttonText.textContent='Uploading and validatingâ€¦';feedback.hidden=true;
    const controller=new AbortController();
    const timeout=setTimeout(function(){controller.abort();},120000);
    try{
      const body=new FormData(form);
      body.append('_ajax_upload','1');
      const response=await fetch(uploadUrl,{method:'POST',body:body,credentials:'same-origin',cache:'no-store',signal:controller.signal,headers:{'X-Requested-With':'XMLHttpRequest'}});
      const responseText=await response.text();
      let result=null;
      try{result=JSON.parse(responseText);}catch(parseError){
        // PHP may emit a startup notice before the JSON body when it falls back to its system temp directory.
        const start=responseText.indexOf('{"ok":');
        const end=responseText.lastIndexOf('}');
        if(start>=0&&end>start){try{result=JSON.parse(responseText.slice(start,end+1));}catch(ignore){result=null;}}
      }
      if(response.ok&&result&&result.ok&&result.preview){window.location.assign(uploadUrl);return;}
      if(result&&result.once){const once=form.querySelector('input[name="_once"]');if(once)once.value=result.once;}
      if(result&&result.csrf){const csrf=form.querySelector('input[name="csrf"]');if(csrf)csrf.value=result.csrf;}
      if(result&&typeof result.error==='string')showError(result.error);
      else {
        const doc=new DOMParser().parseFromString(responseText,'text/html');
        const returnedForm=doc.querySelector('#customer-import-upload');
        const returnedOnce=returnedForm&&returnedForm.querySelector('input[name="_once"]');
        const returnedCsrf=returnedForm&&returnedForm.querySelector('input[name="csrf"]');
        const once=form.querySelector('input[name="_once"]');
        const csrf=form.querySelector('input[name="csrf"]');
        if(returnedOnce&&once)once.value=returnedOnce.value;
        if(returnedCsrf&&csrf)csrf.value=returnedCsrf.value;
        if(doc.querySelector('input[name="action"][value="import"]')){window.location.assign(uploadUrl);return;}
        const flash=doc.querySelector('.flash.error');
        if(flash)showError(flash.textContent.trim());
        else if(new URL(response.url).pathname.toLowerCase().endsWith('/login.php'))showError('Your login session expired. Sign in again, then choose the CSV file again.');
        else if(response.status===400)showError('The form token expired or the server rejected the request. Refresh the page and keep the upload below 10 MB.');
        else if(response.status===413)showError('The server rejected this upload as too large. Reduce the file size and try again.');
        else if(response.status>=500)showError('The server could not process this upload. Check the PHP/Apache error log or contact your administrator.');
        else if(returnedForm)showError('The server returned the upload page without a preview. Its latest form token has been refreshed; retry the upload.');
        else showError('Unexpected server response (HTTP '+response.status+', '+(response.headers.get('content-type')||'unknown content type')+'). Check the PHP/Apache error log.');
      }
    }catch(error){
      if(error&&error.name==='AbortError')showError('The upload timed out after 2 minutes. Check the server/network, then choose the file and try again.');
      else showError('The upload could not reach the server. Check your connection and try again.');
    }finally{clearTimeout(timeout);resetBusy();}
  });
})();
</script>
HTML
); ?>
