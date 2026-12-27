<?php
/**
 * External ISP Panel Integration Library (Phase 3 - Master Panel Hierarchy)
 * - Credential encryption (AES-256-GCM)
 * - URL & SSRF validation
 * - Multi-ISP & Panel adapter registry (National Broadband, Cybernetics, Generic Web)
 *   NOTE: No National Broadband / Cybernetics endpoints, URLs, or form fields are assumed.
 *   Unverified drivers inspect login forms dynamically and require live structure verification
 *   or explicit endpoint configuration before syncing.
 * - Master Panel Hierarchy Sync:
 *     Master Panel -> Main Client Direct Customers (dealer_id = NULL)
 *                  -> Dealers / Sub-Dealers (dealers + external_panel_dealer_links)
 *                  -> Reported Customer Counts & Per-Dealer Individual Customers (dealer_id = X)
 * - Strict ownership isolation, duplicate prevention & billing protection
 * - Independent 24-hour cron sync runner
 *
 * NOTE: This file never creates or alters database tables automatically.
 */

const PANEL_SYNC_TABLES = [
    'external_panel_connections',
    'external_panel_package_maps',
    'external_panel_customer_links',
    'external_panel_sync_logs',
];

function panel_sync_tables_ready(bool $refresh = false): bool {
    static $ready = null;
    if ($ready !== null && !$refresh) {
        return $ready;
    }
    try {
        $rows = all("SHOW TABLES LIKE 'external_panel_%'");
        $found = [];
        foreach ($rows as $row) {
            $found[] = (string)reset($row);
        }
        $ready = count(array_intersect(PANEL_SYNC_TABLES, $found)) === count(PANEL_SYNC_TABLES);
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

function panel_sync_hierarchy_ready(bool $refresh = false): bool {
    static $ready = null;
    if ($ready !== null && !$refresh) {
        return $ready;
    }
    if (!panel_sync_tables_ready($refresh)) {
        $ready = false;
        return false;
    }
    try {
        $hasDealerLinks = (bool)one("SHOW TABLES LIKE 'external_panel_dealer_links'");
        $hasConnScope = (bool)one("SHOW COLUMNS FROM external_panel_connections LIKE 'connection_scope'");
        $hasCustOwner = (bool)one("SHOW COLUMNS FROM external_panel_customer_links LIKE 'owner_type'");
        $hasLogCols   = (bool)one("SHOW COLUMNS FROM external_panel_sync_logs LIKE 'direct_fetched'");
        $ready = $hasDealerLinks && $hasConnScope && $hasCustOwner && $hasLogCols;
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

function panel_sync_networks(): array {
    return [
        'national_broadband' => 'National Broadband',
        'cybernetics'        => 'Cybernetics',
        'other_isp'          => 'Other ISP / Network',
    ];
}

function panel_sync_types(): array {
    return [
        'nb_master_panel' => [
            'label'           => 'National Broadband Master / Dealer Panel',
            'network'         => 'national_broadband',
            'driver_verified' => false,
            'description'     => 'Web login panel for National Broadband. Hierarchy endpoints are pending live panel verification unless configured in Advanced Panel Overrides.',
        ],
        'cybernetics_master_panel' => [
            'label'           => 'Cybernetics Master / Dealer Panel',
            'network'         => 'cybernetics',
            'driver_verified' => false,
            'description'     => 'Web login panel for Cybernetics. Hierarchy endpoints are pending live panel verification unless configured in Advanced Panel Overrides.',
        ],
        'generic_web_panel' => [
            'label'           => 'Generic Web Billing / RADIUS Panel (Configurable)',
            'network'         => 'other_isp',
            'driver_verified' => true,
            'description'     => 'Configurable CSRF/session web panel with explicit Direct Customers, Dealers, and Dealer Customers endpoints.',
        ],
    ];
}

/* -------------------------------------------------------------------------
 * Security helpers: AES-256-GCM encryption + URL/SSRF validation
 * ---------------------------------------------------------------------- */

function panel_sync_secret_key(): string {
    $cfgKey = trim((string)($GLOBALS['CONFIG']['panel_sync_key'] ?? ''));
    if ($cfgKey !== '') {
        if (str_starts_with($cfgKey, 'base64:')) {
            $raw = base64_decode(substr($cfgKey, 7), true);
            if ($raw !== false && strlen($raw) === 32) {
                return $raw;
            }
        }
        return hash('sha256', $cfgKey, true);
    }

    $keyFile = __DIR__ . '/panel_sync_key.php';
    if (is_file($keyFile)) {
        $loaded = require $keyFile;
        if (is_string($loaded) && str_starts_with($loaded, 'base64:')) {
            $raw = base64_decode(substr($loaded, 7), true);
            if ($raw !== false && strlen($raw) === 32) {
                return $raw;
            }
        }
    }

    $raw = random_bytes(32);
    $encoded = 'base64:' . base64_encode($raw);
    $php = "<?php\n// Auto-generated encryption key for external panel credentials. Keep private.\nreturn "
         . var_export($encoded, true) . ";\n";
    if (@file_put_contents($keyFile, $php, LOCK_EX) === false) {
        throw new RuntimeException('Could not initialize panel_sync_key.php for credential encryption.');
    }
    @chmod($keyFile, 0600);
    return $raw;
}

function panel_sync_encrypt(string $plaintext): string {
    if ($plaintext === '') {
        throw new InvalidArgumentException('Password cannot be empty.');
    }
    $key = panel_sync_secret_key();
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
    if ($cipher === false || strlen($tag) !== 16) {
        throw new RuntimeException('Failed to encrypt credential.');
    }
    return 'v1:' . base64_encode($iv . $tag . $cipher);
}

function panel_sync_decrypt(string $encoded): string {
    if (!str_starts_with($encoded, 'v1:')) {
        throw new RuntimeException('Unsupported credential encryption format.');
    }
    $blob = base64_decode(substr($encoded, 3), true);
    if ($blob === false || strlen($blob) <= 28) {
        throw new RuntimeException('Encrypted credential payload is corrupted.');
    }
    $iv = substr($blob, 0, 12);
    $tag = substr($blob, 12, 16);
    $cipher = substr($blob, 28);
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', panel_sync_secret_key(), OPENSSL_RAW_DATA, $iv, $tag, '');
    if ($plain === false) {
        throw new RuntimeException('Could not decrypt stored credential.');
    }
    return $plain;
}

function panel_sync_redact(string $message, array $secrets = []): string {
    foreach ($secrets as $secret) {
        if ($secret !== '' && strlen($secret) >= 3) {
            $message = str_replace($secret, '***', $message);
        }
    }
    return mb_substr(trim($message), 0, 1000);
}

function panel_sync_is_blocked_ip(string $ip): bool {
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $long = ip2long($ip);
        if ($long === false) return true;
        $blocked = [
            ['127.0.0.0', '127.255.255.255'],
            ['0.0.0.0', '0.255.255.255'],
            ['169.254.0.0', '169.254.255.255'],
        ];
        foreach ($blocked as [$start, $end]) {
            if ($long >= ip2long($start) && $long <= ip2long($end)) {
                return true;
            }
        }
        return false;
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        $packed = @inet_pton($ip);
        if ($packed === false) return true;
        $hex = bin2hex($packed);
        if ($hex === str_repeat('0', 31) . '1' || $hex === str_repeat('0', 32)) return true;
        if (str_starts_with($hex, 'fe8') || str_starts_with($hex, 'fe9')
            || str_starts_with($hex, 'fea') || str_starts_with($hex, 'feb')) {
            return true;
        }
        return false;
    }
    return true;
}

function panel_sync_validate_url(string $url): array {
    $url = trim($url);
    if ($url === '' || strlen($url) > 500) {
        return [false, 'Master Panel URL is required and must be under 500 characters.'];
    }
    $parts = @parse_url($url);
    if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
        return [false, 'Enter a valid http:// or https:// Master Panel URL.'];
    }
    $scheme = strtolower($parts['scheme']);
    if (!in_array($scheme, ['http', 'https'], true)) {
        return [false, 'Only HTTP or HTTPS URLs are allowed.'];
    }
    if (isset($parts['user']) || isset($parts['pass'])) {
        return [false, 'Do not embed credentials inside the URL.'];
    }
    $host = strtolower(trim($parts['host'], '[]'));
    if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')) {
        return [false, 'Localhost URLs are blocked for security.'];
    }
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        if (panel_sync_is_blocked_ip($host)) {
            return [false, 'This IP address range is blocked for security.'];
        }
    } else {
        $resolved = @gethostbynamel($host);
        if (is_array($resolved)) {
            foreach ($resolved as $ip) {
                if (panel_sync_is_blocked_ip($ip)) {
                    return [false, 'Target host resolves to a blocked IP address.'];
                }
            }
        }
    }
    return [true, $url];
}

function panel_sync_resolve_url(string $baseUrl, string $target): string {
    $target = trim($target);
    if ($target === '' || $target === '#') return $baseUrl;
    if (preg_match('~^https?://~i', $target)) return $target;
    $base = parse_url($baseUrl);
    if (!$base || empty($base['scheme']) || empty($base['host'])) return $target;
    $origin = $base['scheme'] . '://' . $base['host'] . (isset($base['port']) ? ':' . $base['port'] : '');
    if (str_starts_with($target, '//')) return $base['scheme'] . ':' . $target;
    if (str_starts_with($target, '/')) return $origin . $target;
    $path = $base['path'] ?? '/';
    $dir = rtrim(str_replace('\\', '/', dirname($path)), '/');
    return $origin . ($dir !== '' ? $dir : '') . '/' . ltrim($target, './');
}

/* -------------------------------------------------------------------------
 * Stateful cURL HTTP Client
 * ---------------------------------------------------------------------- */

class PanelSyncHttpClient {
    private string $cookieFile;
    private int $cookiesReceived = 0;

    public function __construct() {
        $tmp = @tempnam(sys_get_temp_dir(), 'isp_ps_');
        if ($tmp === false) {
            throw new RuntimeException('Could not allocate temporary cookie jar.');
        }
        $this->cookieFile = $tmp;
    }

    public function __destruct() {
        $this->close();
    }

    public function close(): void {
        if ($this->cookieFile !== '' && is_file($this->cookieFile)) {
            @unlink($this->cookieFile);
        }
        $this->cookieFile = '';
    }

    public function getCookiesReceived(): int {
        return $this->cookiesReceived;
    }

    public function request(string $method, string $url, $body = null, array $headers = [], ?string $referer = null): array {
        $currentUrl = $url;
        $currentMethod = strtoupper($method);
        $currentBody = $body;

        for ($hop = 0; $hop <= 5; $hop++) {
            [$okUrl, $errOrUrl] = panel_sync_validate_url($currentUrl);
            if (!$okUrl) {
                return ['ok' => false, 'status' => 0, 'url' => $currentUrl, 'headers' => [], 'body' => '', 'error' => $errOrUrl];
            }

            $ch = curl_init($currentUrl);
            if ($ch === false) {
                return ['ok' => false, 'status' => 0, 'url' => $currentUrl, 'headers' => [], 'body' => '', 'error' => 'Failed to initialize cURL.'];
            }

            $respHeaders = [];
            $reqHeaders = array_merge([
                'Accept: text/html,application/xhtml+xml,application/json;q=0.9,*/*;q=0.8',
                'Accept-Language: en-US,en;q=0.9',
            ], $headers);
            if ($referer) {
                $reqHeaders[] = 'Referer: ' . $referer;
            }

            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT        => 30,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36',
                CURLOPT_COOKIEFILE     => $this->cookieFile,
                CURLOPT_COOKIEJAR      => $this->cookieFile,
                CURLOPT_HTTPHEADER     => $reqHeaders,
                CURLOPT_HEADERFUNCTION => static function ($chHandle, $line) use (&$respHeaders) {
                    $len = strlen($line);
                    $parts = explode(':', $line, 2);
                    if (count($parts) === 2) {
                        $respHeaders[strtolower(trim($parts[0]))][] = trim($parts[1]);
                    }
                    return $len;
                },
            ]);

            if ($currentMethod === 'POST') {
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($currentBody) ? http_build_query($currentBody) : (string)$currentBody);
            }

            $rawBody = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($ch);
            curl_close($ch);

            if (!empty($respHeaders['set-cookie'])) {
                $this->cookiesReceived += count($respHeaders['set-cookie']);
            }

            if ($rawBody === false) {
                return ['ok' => false, 'status' => $status, 'url' => $currentUrl, 'headers' => $respHeaders, 'body' => '', 'error' => 'HTTP request failed: ' . $curlErr];
            }

            if (in_array($status, [301, 302, 303, 307, 308], true) && !empty($respHeaders['location'][0])) {
                $nextUrl = panel_sync_resolve_url($currentUrl, $respHeaders['location'][0]);
                $referer = $currentUrl;
                $currentUrl = $nextUrl;
                if (in_array($status, [301, 302, 303], true)) {
                    $currentMethod = 'GET';
                    $currentBody = null;
                }
                continue;
            }

            $contentType = (string)($respHeaders['content-type'][0] ?? '');
            return [
                'ok'           => $status >= 200 && $status < 400,
                'status'       => $status,
                'url'          => $currentUrl,
                'content_type' => $contentType,
                'headers'      => $respHeaders,
                'body'         => (string)$rawBody,
                'error'        => $status >= 400 ? "HTTP status $status returned by panel." : '',
            ];
        }

        return ['ok' => false, 'status' => 0, 'url' => $currentUrl, 'headers' => [], 'body' => '', 'error' => 'Too many HTTP redirects from panel.'];
    }
}

/* -------------------------------------------------------------------------
 * Panel Adapters (Driver Pattern + Hierarchy Snapshot)
 * ---------------------------------------------------------------------- */

interface PanelAdapterInterface {
    public function isDriverVerified(): bool;
    public function testConnection(array $connection, string $password): array;
    public function fetchCustomers(array $connection, string $password): array;
    public function fetchHierarchySnapshot(array $connection, string $password): array;
}

abstract class BaseFormPanelAdapter implements PanelAdapterInterface {
    public function isDriverVerified(): bool {
        return true;
    }

    protected function extraConfig(array $connection): array {
        $raw = (string)($connection['extra_config_json'] ?? '');
        if ($raw === '') return [];
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    protected function detectBlockOrCaptcha(string $html): ?string {
        $lower = strtolower($html);
        if (str_contains($lower, 'g-recaptcha') || str_contains($lower, 'h-captcha')
            || str_contains($lower, 'cf-turnstile') || preg_match('/\bcaptcha\b/i', $html)) {
            return 'Panel login page contains a CAPTCHA or anti-bot challenge; automatic login cannot bypass CAPTCHAs.';
        }
        if (str_contains($lower, 'just a moment') && str_contains($lower, 'cloudflare')) {
            return 'Panel is protected by a Cloudflare interactive challenge.';
        }
        return null;
    }

    protected function detectInvalidCredentials(string $html): ?string {
        $patterns = [
            'invalid username', 'invalid credentials', 'wrong username', 'wrong password',
            'incorrect password', 'these credentials do not match', 'authentication failed',
            'invalid login', 'account is disabled', 'account suspended', 'user not found',
            'incorrect username', 'login failed',
        ];
        $lower = strtolower($html);
        foreach ($patterns as $p) {
            if (str_contains($lower, $p)) {
                return 'Panel rejected the username or password (' . $p . ').';
            }
        }
        return null;
    }

    protected function hasPasswordInputInDom(string $html): bool {
        if (!str_contains(strtolower($html), 'password')) return false;
        libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $loaded = @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        libxml_clear_errors();
        if (!$loaded) return str_contains(strtolower($html), 'type="password"');
        $xpath = new DOMXPath($dom);
        $nodes = $xpath->query('//form//input[translate(@type,"PASSWORD","password")="password"]');
        return $nodes && $nodes->length > 0;
    }

    protected function extractLoginForm(string $html, string $currentUrl, array $extra): array {
        libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $loaded = @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        libxml_clear_errors();
        if (!$loaded) {
            return ['found' => false, 'error' => 'Could not parse Master Panel login HTML.'];
        }

        $xpath = new DOMXPath($dom);
        $forms = $xpath->query('//form');
        if (!$forms || $forms->length === 0) {
            return ['found' => false, 'error' => 'No HTML login form found at Master Panel URL (panel may use JavaScript SPA login).'];
        }

        $selectedForm = null;
        foreach ($forms as $form) {
            $pwInputs = $xpath->query('.//input[translate(@type,"PASSWORD","password")="password"]', $form);
            if ($pwInputs && $pwInputs->length > 0) {
                $selectedForm = $form;
                break;
            }
        }
        if (!$selectedForm) {
            $selectedForm = $forms->item(0);
        }

        $actionAttr = trim((string)$selectedForm->getAttribute('action'));
        $methodAttr = strtoupper(trim((string)$selectedForm->getAttribute('method')) ?: 'POST');
        $actionUrl = panel_sync_resolve_url($currentUrl, $actionAttr !== '' ? $actionAttr : $currentUrl);

        $hiddenFields = [];
        $detectedInputNames = [];
        $userField = trim((string)($extra['username_field'] ?? ''));
        $passField = trim((string)($extra['password_field'] ?? ''));

        $inputs = $xpath->query('.//input', $selectedForm);
        foreach ($inputs as $inp) {
            $name = trim((string)$inp->getAttribute('name'));
            if ($name === '') continue;
            $type = strtolower(trim((string)$inp->getAttribute('type')) ?: 'text');
            $val = (string)$inp->getAttribute('value');
            $detectedInputNames[] = $name . ($type !== '' ? " ($type)" : '');

            if ($type === 'hidden') {
                $hiddenFields[$name] = $val;
            } elseif ($type === 'password' && $passField === '') {
                $passField = $name;
            } elseif (in_array($type, ['text', 'email'], true) && $userField === '') {
                $lname = strtolower($name);
                if (preg_match('/user|login|email|uname|admin|dealer|account/', $lname)) {
                    $userField = $name;
                }
            }
        }

        if ($userField === '') {
            foreach ($inputs as $inp) {
                $name = trim((string)$inp->getAttribute('name'));
                $type = strtolower(trim((string)$inp->getAttribute('type')) ?: 'text');
                if ($name !== '' && in_array($type, ['text', 'email'], true)) {
                    $userField = $name;
                    break;
                }
            }
        }
        if ($userField === '') $userField = 'username';
        if ($passField === '') $passField = 'password';

        $metaCsrf = $xpath->query('//meta[@name="csrf-token"]/@content');
        if ($metaCsrf && $metaCsrf->length > 0 && !isset($hiddenFields['_token'])) {
            $tokenVal = trim((string)$metaCsrf->item(0)->nodeValue);
            if ($tokenVal !== '') {
                $hiddenFields['_token'] = $tokenVal;
            }
        }

        return [
            'found'          => true,
            'action_url'     => $actionUrl,
            'method'         => $methodAttr,
            'user_field'     => $userField,
            'pass_field'     => $passField,
            'fields'         => $hiddenFields,
            'detected_names' => $detectedInputNames,
        ];
    }

    protected function login(PanelSyncHttpClient $http, array $connection, string $password): array {
        $extra = $this->extraConfig($connection);
        $loginUrl = (string)$connection['login_url'];

        $getResp = $http->request('GET', $loginUrl);
        if (!$getResp['ok']) {
            return ['ok' => false, 'message' => $getResp['error'] ?: 'Unable to reach Master Panel URL.', 'diagnostics' => ['http_status' => $getResp['status']]];
        }

        if ($blocker = $this->detectBlockOrCaptcha($getResp['body'])) {
            return ['ok' => false, 'message' => $blocker, 'diagnostics' => ['url' => $getResp['url'], 'blocked' => true]];
        }

        $form = $this->extractLoginForm($getResp['body'], $getResp['url'], $extra);
        if (!$form['found']) {
            return ['ok' => false, 'message' => $form['error'], 'diagnostics' => ['url' => $getResp['url'], 'http_status' => $getResp['status']]];
        }

        $payload = $form['fields'];
        $payload[$form['user_field']] = (string)$connection['username'];
        $payload[$form['pass_field']] = $password;

        $authMode = strtolower(trim((string)($extra['auth_mode'] ?? 'form')));
        $headers = [];
        $reqBody = $payload;
        if ($authMode === 'json') {
            $headers[] = 'Content-Type: application/json';
            $headers[] = 'Accept: application/json';
            if (!empty($form['fields']['_token'])) {
                $headers[] = 'X-CSRF-TOKEN: ' . $form['fields']['_token'];
            }
            $reqBody = json_encode($payload);
        }

        $postResp = $http->request($form['method'], $form['action_url'], $reqBody, $headers, $getResp['url']);
        $diagnostics = [
            'login_form_action'     => $form['action_url'],
            'login_method'          => $form['method'],
            'detected_inputs'       => $form['detected_names'],
            'used_user_field'       => $form['user_field'],
            'used_pass_field'       => $form['pass_field'],
            'post_status'           => $postResp['status'],
            'post_final_url'        => $postResp['url'],
            'cookies_received'      => $http->getCookiesReceived(),
            'direct_url_configured' => trim((string)($extra['direct_customers_url'] ?? $extra['customers_url'] ?? '')) !== '',
            'dealers_url_configured'=> trim((string)($extra['dealers_url'] ?? '')) !== '',
        ];

        if (!$postResp['ok']) {
            return ['ok' => false, 'message' => $postResp['error'] ?: 'Login POST failed.', 'diagnostics' => $diagnostics];
        }
        if ($blocker = $this->detectBlockOrCaptcha($postResp['body'])) {
            return ['ok' => false, 'message' => $blocker, 'diagnostics' => $diagnostics];
        }
        if ($badCreds = $this->detectInvalidCredentials($postResp['body'])) {
            return ['ok' => false, 'message' => $badCreds, 'diagnostics' => $diagnostics];
        }
        if ($this->hasPasswordInputInDom($postResp['body'])) {
            return [
                'ok'          => false,
                'message'     => 'Panel returned a login password form after sign-in attempt. Check credentials, field names, or anti-bot checks.',
                'diagnostics' => $diagnostics,
            ];
        }
        if (str_contains(strtolower((string)($postResp['content_type'] ?? '')), 'json')) {
            $json = json_decode($postResp['body'], true);
            if (is_array($json) && (($json['ok'] ?? null) === false || ($json['success'] ?? null) === false || !empty($json['error']))) {
                return [
                    'ok'          => false,
                    'message'     => 'Panel login rejected: ' . mb_substr((string)($json['message'] ?? $json['error'] ?? 'Unknown JSON error'), 0, 200),
                    'diagnostics' => $diagnostics,
                ];
            }
        }

        return [
            'ok'          => true,
            'message'     => 'Authorized session established at ' . $postResp['url'],
            'final_url'   => $postResp['url'],
            'body'        => $postResp['body'],
            'diagnostics' => $diagnostics,
        ];
    }

    public function testConnection(array $connection, string $password): array {
        $http = new PanelSyncHttpClient();
        try {
            $res = $this->login($http, $connection, $password);
            $extra = $this->extraConfig($connection);
            $msg = (string)$res['message'];
            $hasAnyEndpoint = trim((string)($extra['direct_customers_url'] ?? $extra['customers_url'] ?? '')) !== ''
                           || trim((string)($extra['dealers_url'] ?? '')) !== '';
            if (!empty($res['ok']) && !$this->isDriverVerified() && !$hasAnyEndpoint) {
                $msg .= ' (Login verified; hierarchy sync remains pending until panel endpoints are verified/configured.)';
            }
            return [
                'ok'          => (bool)$res['ok'],
                'message'     => $msg,
                'diagnostics' => $res['diagnostics'] ?? [],
            ];
        } finally {
            $http->close();
        }
    }

    protected function fetchPagedEndpoint(PanelSyncHttpClient $http, string $startUrl, string $referer, array $extra, callable $parser): array {
        $nextUrl = panel_sync_resolve_url($referer, $startUrl);
        $visited = [];
        $allRecords = [];
        $pagesFetched = 0;

        for ($page = 1; $page <= 20 && $nextUrl !== ''; $page++) {
            if (isset($visited[$nextUrl])) break;
            $visited[$nextUrl] = true;

            $resp = $http->request('GET', $nextUrl, null, [], $referer);
            if (!$resp['ok']) {
                if ($pagesFetched === 0) {
                    return ['ok' => false, 'records' => [], 'pages' => 0, 'error' => $resp['error']];
                }
                break;
            }
            if ($this->hasPasswordInputInDom($resp['body'])) {
                return ['ok' => false, 'records' => [], 'pages' => $pagesFetched, 'error' => 'Session redirected back to login form when requesting ' . $nextUrl];
            }

            $pagesFetched++;
            $parsed = $parser($resp['body'], (string)($resp['content_type'] ?? ''), $resp['url'], $extra);
            foreach ($parsed['records'] as $rec) {
                $allRecords[] = $rec;
            }
            $nextUrl = $parsed['next_url'] !== '' ? panel_sync_resolve_url($resp['url'], $parsed['next_url']) : '';
        }

        return ['ok' => true, 'records' => $allRecords, 'pages' => $pagesFetched, 'error' => ''];
    }

    public function fetchCustomers(array $connection, string $password): array {
        $extra = $this->extraConfig($connection);
        $customersUrl = trim((string)($extra['customers_url'] ?? $extra['direct_customers_url'] ?? ''));

        if (!$this->isDriverVerified() && $customersUrl === '') {
            return [
                'ok'      => false,
                'pending' => true,
                'records' => [],
                'message' => 'Integration pending live panel verification: National Broadband / Cybernetics endpoints are not assumed. Run Test Connection to inspect login form, or configure verified endpoints in Advanced Panel Overrides.',
            ];
        }
        if ($customersUrl === '') {
            return [
                'ok'      => false,
                'pending' => true,
                'records' => [],
                'message' => 'Customers List URL is not configured yet. Open Edit -> Advanced Panel Overrides and enter the panel customer list URL.',
            ];
        }

        $http = new PanelSyncHttpClient();
        try {
            $loginRes = $this->login($http, $connection, $password);
            if (!$loginRes['ok']) {
                return ['ok' => false, 'pending' => false, 'records' => [], 'message' => $loginRes['message'], 'diagnostics' => $loginRes['diagnostics'] ?? []];
            }

            $paged = $this->fetchPagedEndpoint($http, $customersUrl, (string)$loginRes['final_url'], $extra, function ($body, $ct, $url, $ext) {
                return $this->parseCustomerResponse($body, $ct, $ext);
            });
            if (!$paged['ok']) {
                return ['ok' => false, 'pending' => false, 'records' => [], 'message' => 'Authenticated, but failed to fetch customers list: ' . $paged['error'], 'diagnostics' => $loginRes['diagnostics'] ?? []];
            }

            $unique = [];
            $seen = [];
            foreach ($paged['records'] as $rec) {
                $id = $rec['external_user_id'];
                if (!isset($seen[$id])) {
                    $seen[$id] = true;
                    $unique[] = $rec;
                }
            }

            return [
                'ok'          => true,
                'pending'     => false,
                'records'     => $unique,
                'message'     => 'Fetched ' . count($unique) . " unique record(s) across {$paged['pages']} page(s).",
                'diagnostics' => ($loginRes['diagnostics'] ?? []) + ['pages_fetched' => $paged['pages']],
            ];
        } finally {
            $http->close();
        }
    }

    public function fetchHierarchySnapshot(array $connection, string $password): array {
        $extra = $this->extraConfig($connection);
        $directUrl = trim((string)($extra['direct_customers_url'] ?? $extra['customers_url'] ?? ''));
        $dealersUrl = trim((string)($extra['dealers_url'] ?? ''));
        $dealerCustomersTpl = trim((string)($extra['dealer_customers_url'] ?? ''));

        if (!$this->isDriverVerified() && $directUrl === '' && $dealersUrl === '') {
            return [
                'ok'      => false,
                'pending' => true,
                'message' => 'Master Panel hierarchy integration is pending live panel verification: National Broadband / Cybernetics endpoints are not assumed. Run Test Connection to inspect login form, or enter verified Direct Customers / Dealers / Dealer Customers URLs in Advanced Panel Overrides.',
            ];
        }
        if ($directUrl === '' && $dealersUrl === '') {
            return [
                'ok'      => false,
                'pending' => true,
                'message' => 'No hierarchy endpoints configured yet. Configure Direct Customers URL and/or Dealers List URL under Advanced Panel Overrides.',
            ];
        }

        $http = new PanelSyncHttpClient();
        try {
            $loginRes = $this->login($http, $connection, $password);
            if (!$loginRes['ok']) {
                return ['ok' => false, 'pending' => false, 'message' => $loginRes['message'], 'diagnostics' => $loginRes['diagnostics'] ?? []];
            }

            $baseRef = (string)$loginRes['final_url'];
            $directCustomers = [];
            $dealers = [];
            $dealerCustomers = [];
            $stageWarnings = [];

            // Step 1: Main Client Direct Customers
            if ($directUrl !== '') {
                $directRes = $this->fetchPagedEndpoint($http, $directUrl, $baseRef, $extra, function ($body, $ct, $url, $ext) {
                    return $this->parseCustomerResponse($body, $ct, $ext);
                });
                if (!$directRes['ok']) {
                    return [
                        'ok'          => false,
                        'pending'     => false,
                        'message'     => 'Authenticated, but failed to fetch Direct Customers: ' . $directRes['error'],
                        'diagnostics' => $loginRes['diagnostics'] ?? [],
                    ];
                }
                $seenDirect = [];
                foreach ($directRes['records'] as $rec) {
                    $id = $rec['external_user_id'];
                    if (!isset($seenDirect[$id])) {
                        $seenDirect[$id] = true;
                        $directCustomers[] = $rec;
                    }
                }
            }

            // Step 2 & 3: Main Client Dealers / Sub-Dealers + Reported Customer Count
            if ($dealersUrl !== '') {
                $dealersRes = $this->fetchPagedEndpoint($http, $dealersUrl, $baseRef, $extra, function ($body, $ct, $url, $ext) {
                    return $this->parseDealerResponse($body, $ct, $url, $ext);
                });
                if (!$dealersRes['ok']) {
                    return [
                        'ok'          => false,
                        'pending'     => false,
                        'message'     => 'Authenticated, but failed to fetch Dealers list: ' . $dealersRes['error'],
                        'diagnostics' => $loginRes['diagnostics'] ?? [],
                    ];
                }
                $seenDealers = [];
                foreach ($dealersRes['records'] as $dlr) {
                    $did = $dlr['external_dealer_id'];
                    if (!isset($seenDealers[$did])) {
                        $seenDealers[$did] = true;
                        $dealers[] = $dlr;
                    }
                }

                // Step 4: Individual Dealer Customers
                foreach ($dealers as &$dlr) {
                    $extDealerId = $dlr['external_dealer_id'];
                    $extDealerUser = $dlr['username'] !== '' ? $dlr['username'] : $extDealerId;

                    $targetDealerCustUrl = '';
                    if ($dealerCustomersTpl !== '') {
                        $targetDealerCustUrl = str_replace(
                            ['{external_dealer_id}', '{dealer_id}', '{username}'],
                            [rawurlencode($extDealerId), rawurlencode($extDealerId), rawurlencode($extDealerUser)],
                            $dealerCustomersTpl
                        );
                    } elseif (!empty($dlr['customers_url'])) {
                        $targetDealerCustUrl = (string)$dlr['customers_url'];
                    }

                    if ($targetDealerCustUrl === '') {
                        $stageWarnings[] = "No per-dealer customers URL configured for dealer '{$dlr['name']}' ($extDealerId).";
                        continue;
                    }

                    $dCustRes = $this->fetchPagedEndpoint($http, $targetDealerCustUrl, $baseRef, $extra, function ($body, $ct, $url, $ext) {
                        return $this->parseCustomerResponse($body, $ct, $ext);
                    });
                    if (!$dCustRes['ok']) {
                        $stageWarnings[] = "Dealer '{$dlr['name']}' ($extDealerId) customers fetch failed: " . $dCustRes['error'];
                        continue;
                    }

                    $uniqueCust = [];
                    $seenDC = [];
                    foreach ($dCustRes['records'] as $cRec) {
                        $cid = $cRec['external_user_id'];
                        if (!isset($seenDC[$cid])) {
                            $seenDC[$cid] = true;
                            $uniqueCust[] = $cRec;
                        }
                    }
                    if ($dlr['reported_customer_count'] === null) {
                        $dlr['reported_customer_count'] = count($uniqueCust);
                    }
                    $dealerCustomers[$extDealerId] = $uniqueCust;
                }
                unset($dlr);
            }

            return [
                'ok'               => true,
                'pending'          => false,
                'direct_customers' => $directCustomers,
                'dealers'          => $dealers,
                'dealer_customers' => $dealerCustomers,
                'stage_warnings'   => $stageWarnings,
                'diagnostics'      => $loginRes['diagnostics'] ?? [],
            ];
        } finally {
            $http->close();
        }
    }

    protected function extractTableRowsFromHtml(string $body, string $baseUrl = ''): array {
        libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $loaded = @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $body);
        libxml_clear_errors();
        if (!$loaded) return ['rows' => [], 'next_url' => ''];

        $xpath = new DOMXPath($dom);
        $tables = $xpath->query('//table');
        $rowsOut = [];

        if ($tables && $tables->length > 0) {
            foreach ($tables as $table) {
                $headers = [];
                $thNodes = $xpath->query('.//thead//th|.//tr[1]/th', $table);
                foreach ($thNodes as $th) {
                    $headers[] = strtolower(trim(preg_replace('/\s+/', ' ', $th->textContent)));
                }
                if (count($headers) < 2) continue;

                $trNodes = $xpath->query('.//tbody//tr', $table);
                if (!$trNodes || $trNodes->length === 0) {
                    $trNodes = $xpath->query('.//tr[position()>1]', $table);
                }
                foreach ($trNodes as $tr) {
                    $cells = $xpath->query('./td', $tr);
                    if (!$cells || $cells->length === 0) continue;
                    $assoc = [];
                    $rowHref = '';
                    foreach ($cells as $idx => $td) {
                        $key = $headers[$idx] ?? ('col_' . $idx);
                        $assoc[$key] = trim(preg_replace('/\s+/', ' ', $td->textContent));
                        if ($rowHref === '') {
                            $aNode = $xpath->query('.//a[@href]', $td);
                            if ($aNode && $aNode->length > 0) {
                                $href = trim((string)$aNode->item(0)->getAttribute('href'));
                                if ($href !== '' && $href !== '#' && !str_starts_with(strtolower($href), 'javascript:')) {
                                    $rowHref = $baseUrl !== '' ? panel_sync_resolve_url($baseUrl, $href) : $href;
                                }
                            }
                        }
                    }
                    if ($rowHref !== '' && !isset($assoc['_row_href'])) {
                        $assoc['_row_href'] = $rowHref;
                    }
                    $rowsOut[] = $assoc;
                }
                if ($rowsOut) break;
            }
        }

        $nextUrl = '';
        $nextLink = $xpath->query('//a[@rel="next"]/@href | //ul[contains(@class,"pagination")]//a[contains(text(),"Next") or contains(text(),"›") or contains(text(),"»")][not(ancestor::li[contains(@class,"disabled")])]/@href');
        if ($nextLink && $nextLink->length > 0) {
            $cand = trim((string)$nextLink->item(0)->nodeValue);
            if ($cand !== '' && $cand !== '#' && !str_starts_with(strtolower($cand), 'javascript:')) {
                $nextUrl = $cand;
            }
        }

        return ['rows' => $rowsOut, 'next_url' => $nextUrl];
    }

    protected function parseCustomerResponse(string $body, string $contentType, array $extra = []): array {
        $trimmed = ltrim($body);
        $colMap = is_array($extra['column_map'] ?? null) ? $extra['column_map'] : [];

        if (str_contains(strtolower($contentType), 'json') || str_starts_with($trimmed, '{') || str_starts_with($trimmed, '[')) {
            $json = json_decode($body, true);
            if (is_array($json)) {
                $rows = $json['data'] ?? $json['rows'] ?? $json['aaData'] ?? $json['users'] ?? $json['customers'] ?? $json['subscribers'] ?? $json;
                if (!is_array($rows)) return ['records' => [], 'next_url' => ''];
                $out = [];
                foreach ($rows as $row) {
                    if (!is_array($row)) continue;
                    $norm = $this->normalizeRecord($row, $colMap);
                    if ($norm !== null) $out[] = $norm;
                }
                $nextUrl = is_string($json['next_page_url'] ?? null) ? trim($json['next_page_url']) : '';
                return ['records' => $out, 'next_url' => $nextUrl];
            }
        }

        $htmlTable = $this->extractTableRowsFromHtml($body);
        $out = [];
        foreach ($htmlTable['rows'] as $row) {
            $norm = $this->normalizeRecord($row, $colMap);
            if ($norm !== null) $out[] = $norm;
        }
        return ['records' => $out, 'next_url' => $htmlTable['next_url']];
    }

    protected function parseDealerResponse(string $body, string $contentType, string $baseUrl = '', array $extra = []): array {
        $trimmed = ltrim($body);
        $dealerColMap = is_array($extra['dealer_column_map'] ?? null) ? $extra['dealer_column_map'] : [];

        if (str_contains(strtolower($contentType), 'json') || str_starts_with($trimmed, '{') || str_starts_with($trimmed, '[')) {
            $json = json_decode($body, true);
            if (is_array($json)) {
                $rows = $json['dealers'] ?? $json['sub_dealers'] ?? $json['data'] ?? $json['rows'] ?? $json;
                if (!is_array($rows)) return ['records' => [], 'next_url' => ''];
                $out = [];
                foreach ($rows as $row) {
                    if (!is_array($row)) continue;
                    $norm = $this->normalizeDealerRecord($row, $dealerColMap);
                    if ($norm !== null) $out[] = $norm;
                }
                $nextUrl = is_string($json['next_page_url'] ?? null) ? trim($json['next_page_url']) : '';
                return ['records' => $out, 'next_url' => $nextUrl];
            }
        }

        $htmlTable = $this->extractTableRowsFromHtml($body, $baseUrl);
        $out = [];
        foreach ($htmlTable['rows'] as $row) {
            $norm = $this->normalizeDealerRecord($row, $dealerColMap);
            if ($norm !== null) $out[] = $norm;
        }
        return ['records' => $out, 'next_url' => $htmlTable['next_url']];
    }

    protected function normalizeDate(?string $raw): ?string {
        $raw = trim((string)$raw);
        if ($raw === '' || $raw === '-' || $raw === '—' || $raw === 'N/A') return null;
        if (function_exists('parse_dt')) {
            $dt = parse_dt($raw);
            if ($dt) return $dt;
        }
        $ts = strtotime(str_replace('/', '-', $raw));
        return $ts !== false ? date('Y-m-d H:i:s', $ts) : null;
    }

    /**
     * Build lowercase + snake_case field lookup map and picker closure for row normalization.
     */
    protected function buildFieldPicker(array $raw, array $colMap = []): array {
        $lower = [];
        foreach ($raw as $k => $v) {
            if (!is_scalar($v)) continue;
            $lk = strtolower(trim((string)$k));
            $val = trim((string)$v);
            if ($lk === '') continue;
            $lower[$lk] = $val;
            $snake = trim((string)preg_replace('/[^a-z0-9]+/', '_', $lk), '_');
            if ($snake !== '' && !isset($lower[$snake])) {
                $lower[$snake] = $val;
            }
        }

        $mapped = [];
        foreach ($colMap as $sourceKey => $targetField) {
            $lk = strtolower(trim((string)$sourceKey));
            $snake = trim((string)preg_replace('/[^a-z0-9]+/', '_', $lk), '_');
            $val = $lower[$lk] ?? ($snake !== '' ? ($lower[$snake] ?? null) : null);
            if ($val !== null && $val !== '') {
                $mapped[(string)$targetField] = $val;
            }
        }

        $pick = static function (string $target, array $keys) use ($lower, $mapped): string {
            if (isset($mapped[$target]) && $mapped[$target] !== '') {
                return $mapped[$target];
            }
            foreach ($keys as $k) {
                if (isset($lower[$k]) && $lower[$k] !== '') return $lower[$k];
            }
            foreach ($keys as $k) {
                foreach ($lower as $lk => $lv) {
                    if ($lv !== '' && str_contains($lk, $k)) return $lv;
                }
            }
            return '';
        };

        return ['lower' => $lower, 'pick' => $pick];
    }

    protected function normalizeRecord(array $raw, array $colMap = []): ?array {
        $fp   = $this->buildFieldPicker($raw, $colMap);
        $pick = $fp['pick'];

        $extId = $pick('external_user_id', ['username', 'user_id', 'userid', 'pppoe', 'account', 'login', 'subscriber_id', 'id']);
        $name  = $pick('name', ['full_name', 'fullname', 'customer_name', 'name', 'subscriber']);
        $phone = $pick('phone', ['phone', 'mobile', 'cell', 'whatsapp', 'contact']);
        $pkg   = $pick('package_name', ['package', 'plan', 'profile', 'service', 'speed']);
        $exp   = $pick('expiry_date', ['expiry', 'expire', 'expiration', 'valid_until', 'due_date']);
        $stat  = strtolower($pick('status', ['status', 'state']));
        $addr  = $pick('address', ['address', 'area', 'location']);
        $cnic  = $pick('cnic', ['cnic', 'nic']);

        if ($extId === '' && $name === '') return null;
        if ($extId === '') $extId = preg_replace('/\s+/', '_', strtolower($name));

        $status = 'active';
        if ($stat !== '' && (str_contains($stat, 'inact') || str_contains($stat, 'disable') || str_contains($stat, 'suspend') || str_contains($stat, 'terminat') || str_contains($stat, 'expir') || $stat === '0')) {
            $status = 'inactive';
        }

        $cleanCnic = null;
        if ($cnic !== '') {
            $digits = preg_replace('/\D/', '', $cnic);
            if (strlen($digits) === 13) {
                $cleanCnic = substr($digits, 0, 5) . '-' . substr($digits, 5, 7) . '-' . substr($digits, 12, 1);
            }
        }

        return [
            'external_user_id' => mb_substr($extId, 0, 120),
            'name'             => mb_substr($name !== '' ? $name : $extId, 0, 150),
            'phone'            => mb_substr($phone, 0, 30),
            'package_name'     => mb_substr($pkg, 0, 150),
            'expiry_date'      => $this->normalizeDate($exp),
            'status'           => $status,
            'address'          => $addr,
            'cnic'             => $cleanCnic,
        ];
    }

    protected function normalizeDealerRecord(array $raw, array $colMap = []): ?array {
        $fp    = $this->buildFieldPicker($raw, $colMap);
        $lower = $fp['lower'];
        $pick  = $fp['pick'];

        $extDealerId = $pick('external_dealer_id', ['dealer_id', 'reseller_id', 'id', 'code', 'username', 'login']);
        $name        = $pick('name', ['dealer_name', 'reseller_name', 'business_name', 'name', 'full_name']);
        $username    = $pick('username', ['username', 'user', 'login', 'account']);
        $phone       = $pick('phone', ['phone', 'mobile', 'cell', 'contact']);
        $area        = $pick('area', ['area', 'address', 'city', 'location']);
        $cnic        = $pick('cnic', ['cnic', 'nic']);
        $stat        = strtolower($pick('status', ['status', 'state']));
        $countRaw    = $pick('reported_customer_count', ['total_customers', 'customer_count', 'customers_count', 'users_count', 'total_users', 'users', 'customers', 'count']);
        $custUrl     = $pick('customers_url', ['customers_url', 'users_url']);
        if ($custUrl === '' && !empty($lower['_row_href'])) {
            $custUrl = $lower['_row_href'];
        }

        if ($extDealerId === '' && $name === '' && $username === '') return null;
        if ($extDealerId === '') $extDealerId = $username !== '' ? $username : preg_replace('/\s+/', '_', strtolower($name));
        if ($name === '') $name = $username !== '' ? $username : $extDealerId;

        $status = 'active';
        if ($stat !== '' && (str_contains($stat, 'inact') || str_contains($stat, 'disable') || str_contains($stat, 'suspend') || $stat === '0')) {
            $status = 'inactive';
        }

        $reportedCount = null;
        if ($countRaw !== '') {
            $digits = preg_replace('/\D/', '', $countRaw);
            if ($digits !== '') {
                $reportedCount = (int)$digits;
            }
        }

        $cleanCnic = '';
        if ($cnic !== '') {
            $digits = preg_replace('/\D/', '', $cnic);
            if (strlen($digits) === 13) {
                $cleanCnic = substr($digits, 0, 5) . '-' . substr($digits, 5, 7) . '-' . substr($digits, 12, 1);
            }
        }

        return [
            'external_dealer_id'      => mb_substr($extDealerId, 0, 120),
            'name'                    => mb_substr($name, 0, 150),
            'username'                => mb_substr(strtolower($username), 0, 50),
            'phone'                   => mb_substr($phone, 0, 30),
            'area'                    => mb_substr($area, 0, 255),
            'cnic'                    => $cleanCnic,
            'status'                  => $status,
            'reported_customer_count' => $reportedCount,
            'customers_url'           => $custUrl,
        ];
    }
}

class NationalBroadbandPanelAdapter extends BaseFormPanelAdapter {
    public function isDriverVerified(): bool {
        return false;
    }
}

class CyberneticsPanelAdapter extends BaseFormPanelAdapter {
    public function isDriverVerified(): bool {
        return false;
    }
}

class GenericWebPanelAdapter extends BaseFormPanelAdapter {}

function panel_sync_adapter(string $panelType): PanelAdapterInterface {
    return match ($panelType) {
        'nb_master_panel'          => new NationalBroadbandPanelAdapter(),
        'cybernetics_master_panel' => new CyberneticsPanelAdapter(),
        default                    => new GenericWebPanelAdapter(),
    };
}

/* -------------------------------------------------------------------------
 * Connection Test, Hierarchy Upsert (Dealers + Customers) & 24h Runner
 * ---------------------------------------------------------------------- */

function panel_sync_test_connection(int $connectionId): array {
    if (!panel_sync_tables_ready()) {
        return [false, 'Database tables for External Panel Sync are not installed yet.'];
    }
    $conn = one("SELECT * FROM external_panel_connections WHERE id = ?", [$connectionId]);
    if (!$conn) {
        return [false, 'Panel connection not found.'];
    }

    $started = now();
    $password = '';
    $diagnostics = [];
    try {
        $password = panel_sync_decrypt((string)$conn['password_enc']);
        $adapter = panel_sync_adapter((string)$conn['panel_type']);
        $res = $adapter->testConnection($conn, $password);
        $ok = !empty($res['ok']);
        $msg = panel_sync_redact((string)$res['message'], [$password]);
        $diagnostics = is_array($res['diagnostics'] ?? null) ? $res['diagnostics'] : [];
    } catch (Throwable $e) {
        $ok = false;
        $msg = panel_sync_redact($e->getMessage(), [$password]);
    }

    $testStatus = $ok ? 'ok' : 'failed';
    q(
        "UPDATE external_panel_connections
         SET last_test_at = NOW(), last_test_status = ?, last_test_message = ?,
             last_error = IF(? = 'failed', ?, last_error)
         WHERE id = ?",
        [$testStatus, mb_substr($msg, 0, 500), $testStatus, $msg, $connectionId]
    );
    $logDealerId = !empty($conn['dealer_id']) ? (int)$conn['dealer_id'] : null;
    q(
        "INSERT INTO external_panel_sync_logs
            (connection_id, dealer_id, trigger_type, status, error_message, details_json, started_at, finished_at)
         VALUES (?, ?, 'test', ?, ?, ?, ?, NOW())",
        [
            $connectionId,
            $logDealerId,
            $ok ? 'success' : 'failed',
            $ok ? null : $msg,
            $diagnostics ? json_encode(['diagnostics' => $diagnostics], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            $started,
        ]
    );

    return [$ok, $msg];
}

function panel_sync_upsert_dealers(int $connectionId, array $dealerRecords): array {
    $preserveManual = !empty($scopeOptions['preserve_manual']);

    $applyCustomerUpdate = static function (int $customerId, string $name, string $rawPhone, string $address, ?int $mappedPkgId, ?string $expiry, ?string $status) use ($ownerType, $dealerId, $preserveManual): void {
        $whereOwner = $ownerType === 'direct' ? 'dealer_id IS NULL' : 'dealer_id = ?';
        $updParams = $preserveManual
            ? [$name, $rawPhone, $rawPhone, $address, $address, $mappedPkgId, $expiry, $status, $customerId]
            : [$name, $rawPhone, $rawPhone, $address, $address, $mappedPkgId, $expiry, $status ?? 'active', $customerId];
        if ($ownerType === 'dealer') {
            $updParams[] = $dealerId;
        }
        $sql = $preserveManual
            ? "UPDATE customers
               SET name = CASE WHEN COALESCE(name, '') = '' OR name = user_id THEN ? ELSE name END,
                   phone = CASE WHEN ? <> '' AND (COALESCE(phone, '') = '' OR phone = 'N/A') THEN ? ELSE phone END,
                   address = CASE WHEN ? <> '' AND COALESCE(address, '') = '' THEN ? ELSE address END,
                   package_id = COALESCE(package_id, ?),
                   expiry_date = COALESCE(?, expiry_date),
                   status = COALESCE(?, status)
               WHERE id = ? AND {$whereOwner}"
            : "UPDATE customers
               SET name = ?,
                   phone = CASE WHEN ? <> '' THEN ? ELSE phone END,
                   address = CASE WHEN ? <> '' THEN ? ELSE address END,
                   package_id = COALESCE(?, package_id),
                   expiry_date = COALESCE(?, expiry_date),
                   status = ?
               WHERE id = ? AND {$whereOwner}";
        q($sql, $updParams);
    };

    $imported = 0;
    $updated = 0;
    $skipped = 0;
    $errors = 0;
    $warnings = [];
    $dealerMap = []; // external_dealer_id => local dealers.id
    $seenBatch = [];
    $pdo = db();

    foreach ($dealerRecords as $dlr) {
        $extDealerId = trim((string)($dlr['external_dealer_id'] ?? ''));
        if ($extDealerId === '' || isset($seenBatch[$extDealerId])) {
            $skipped++;
            continue;
        }
        $seenBatch[$extDealerId] = true;

        $name = trim((string)($dlr['name'] ?? $extDealerId));
        $extUsername = strtolower(trim((string)($dlr['username'] ?? '')));
        $phone = trim((string)($dlr['phone'] ?? ''));
        $area = trim((string)($dlr['area'] ?? ''));
        $cnic = trim((string)($dlr['cnic'] ?? ''));
        $status = in_array($dlr['status'] ?? 'active', ['active', 'inactive'], true) ? $dlr['status'] : 'active';
        $reportedCount = $dlr['reported_customer_count'] !== null ? max(0, (int)$dlr['reported_customer_count']) : 0;

        $hashPayload = hash('sha256', json_encode([
            $extDealerId, $name, $extUsername, $phone, $area, $status, $reportedCount,
        ]));

        try {
            // 1. Existing link in external_panel_dealer_links
            $link = one(
                "SELECT id, dealer_id, last_payload_hash FROM external_panel_dealer_links
                 WHERE connection_id = ? AND external_dealer_id = ?",
                [$connectionId, $extDealerId]
            );
            if ($link) {
                $localDealerId = (int)$link['dealer_id'];
                $dealerMap[$extDealerId] = $localDealerId;
                if ($link['last_payload_hash'] === $hashPayload) {
                    q("UPDATE external_panel_dealer_links SET last_synced_at = NOW() WHERE id = ?", [(int)$link['id']]);
                    $skipped++;
                    continue;
                }
                q(
                    "UPDATE dealers
                     SET name = ?,
                         phone = CASE WHEN ? <> '' AND (phone = 'N/A' OR phone = '') THEN ? ELSE phone END,
                         area = CASE WHEN ? <> '' AND (area IS NULL OR area = '') THEN ? ELSE area END
                     WHERE id = ?",
                    [$name, $phone, $phone, $area, $area, $localDealerId]
                );
                q(
                    "UPDATE external_panel_dealer_links
                     SET external_dealer_name = ?, external_dealer_username = ?,
                         reported_customer_count = ?, last_payload_hash = ?, last_synced_at = NOW()
                     WHERE id = ?",
                    [$name, $extUsername !== '' ? $extUsername : null, $reportedCount, $hashPayload, (int)$link['id']]
                );
                $updated++;
                continue;
            }

            // 2. Safe match against existing dealers without duplicating accounts
            $matchedDealer = null;
            if ($extUsername !== '') {
                $matchedDealer = one("SELECT id FROM dealers WHERE LOWER(username) = LOWER(?) LIMIT 1", [$extUsername]);
            }
            if (!$matchedDealer) {
                $nameMatches = all("SELECT id FROM dealers WHERE LOWER(name) = LOWER(?)", [$name]);
                if (count($nameMatches) === 1) {
                    $matchedDealer = $nameMatches[0];
                } elseif (count($nameMatches) > 1) {
                    $warnings['dealer_ambiguous'][] = "Multiple existing local dealers share name '$name'; skipped auto-matching external dealer '$extDealerId'.";
                }
            }

            if ($matchedDealer) {
                $localDealerId = (int)$matchedDealer['id'];
                $alreadyLinkedOther = one(
                    "SELECT id, external_dealer_id FROM external_panel_dealer_links WHERE dealer_id = ? LIMIT 1",
                    [$localDealerId]
                );
                if ($alreadyLinkedOther) {
                    $warnings['dealer_link_conflict'][] = "Local dealer #$localDealerId ('$name') is already linked to external dealer '{$alreadyLinkedOther['external_dealer_id']}'; skipped '$extDealerId'.";
                    $errors++;
                    continue;
                }
                q(
                    "INSERT INTO external_panel_dealer_links
                        (connection_id, external_dealer_id, external_dealer_name, external_dealer_username,
                         dealer_id, reported_customer_count, synced_customer_count, last_payload_hash, last_synced_at)
                     VALUES (?, ?, ?, ?, ?, ?, 0, ?, NOW())",
                    [$connectionId, $extDealerId, $name, $extUsername !== '' ? $extUsername : null, $localDealerId, $reportedCount, $hashPayload]
                );
                $dealerMap[$extDealerId] = $localDealerId;
                $updated++;
                continue;
            }

            // 3. Create new local dealer (portal disabled + locked random password hash)
            $nextNum = ((int)val("SELECT COALESCE(MAX(id), 0) FROM dealers")) + 1;
            $code = 'DLR-' . str_pad((string)$nextNum, 3, '0', STR_PAD_LEFT);
            while (one("SELECT 1 FROM dealers WHERE code = ?", [$code])) {
                $nextNum++;
                $code = 'DLR-' . str_pad((string)$nextNum, 3, '0', STR_PAD_LEFT);
            }

            $baseUsername = preg_replace('/[^a-z0-9_.-]/', '', $extUsername !== '' ? $extUsername : strtolower(preg_replace('/\s+/', '_', $name)));
            if (strlen($baseUsername) < 3) {
                $baseUsername = 'dealer_' . $nextNum;
            }
            $candidateUsername = substr($baseUsername, 0, 50);
            $suffixIdx = 1;
            while (one("SELECT 1 FROM dealers WHERE username = ?", [$candidateUsername]) || one("SELECT 1 FROM users WHERE username = ?", [$candidateUsername])) {
                $suffix = '_' . $suffixIdx++;
                $candidateUsername = substr($baseUsername, 0, 50 - strlen($suffix)) . $suffix;
            }

            $lockedPassHash = password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT);
            $safeCnic = $cnic !== '' ? $cnic : 'N/A';
            $safePhone = $phone !== '' ? $phone : 'N/A';

            $startedTx = false;
            if (!$pdo->inTransaction()) {
                $pdo->beginTransaction();
                $startedTx = true;
            }
            q(
                "INSERT INTO dealers (code, name, username, password_hash, cnic, phone, area, status, portal_enabled)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0)",
                [$code, $name, $candidateUsername, $lockedPassHash, $safeCnic, $safePhone, $area !== '' ? $area : null, $status]
            );
            $newDealerId = (int)$pdo->lastInsertId();
            q(
                "INSERT INTO external_panel_dealer_links
                    (connection_id, external_dealer_id, external_dealer_name, external_dealer_username,
                     dealer_id, reported_customer_count, synced_customer_count, last_payload_hash, last_synced_at)
                 VALUES (?, ?, ?, ?, ?, ?, 0, ?, NOW())",
                [$connectionId, $extDealerId, $name, $extUsername !== '' ? $extUsername : null, $newDealerId, $reportedCount, $hashPayload]
            );
            if ($startedTx) {
                $pdo->commit();
            }
            $dealerMap[$extDealerId] = $newDealerId;
            $imported++;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors++;
            $warnings['dealer_errors'][] = $extDealerId . ': ' . mb_substr($e->getMessage(), 0, 180);
        }
    }

    return [
        'fetched'    => count($dealerRecords),
        'imported'   => $imported,
        'updated'    => $updated,
        'skipped'    => $skipped,
        'errors'     => $errors,
        'dealer_map' => $dealerMap,
        'warnings'   => $warnings,
    ];
}

function panel_sync_upsert_customers(array $connection, array $records, array $scopeOptions = []): array {
    $connectionId = (int)$connection['id'];
    $hierarchyReady = panel_sync_hierarchy_ready();

    $ownerType = ($scopeOptions['owner_type'] ?? '') === 'direct' ? 'direct' : 'dealer';
    $dealerId = $ownerType === 'direct'
        ? null
        : (isset($scopeOptions['dealer_id']) ? (int)$scopeOptions['dealer_id'] : (int)($connection['dealer_id'] ?? 0));
    $extDealerId = $ownerType === 'dealer'
        ? (string)($scopeOptions['external_dealer_id'] ?? ($dealerId > 0 ? 'local_' . $dealerId : ''))
        : null;
    $ownerScopeKey = $ownerType === 'direct' ? 'direct' : ('dealer:' . $extDealerId);

    if ($ownerType === 'dealer' && ($dealerId === null || $dealerId < 1)) {
        return [
            'total_fetched' => count($records),
            'imported'      => 0,
            'updated'       => 0,
            'skipped'       => 0,
            'errors'        => count($records),
            'warnings'      => ['row_errors' => ['Dealer ID missing for dealer-scoped customer sync.']],
        ];
    }

    $mapRows = all("SELECT external_package_name, package_id FROM external_panel_package_maps WHERE connection_id = ?", [$connectionId]);
    $pkgMap = [];
    foreach ($mapRows as $m) {
        $pkgMap[strtolower(trim((string)$m['external_package_name']))] = (int)$m['package_id'];
    }

    $dealerRates = [];
    if ($dealerId !== null && $dealerId > 0) {
        foreach (all("SELECT package_id FROM dealer_package_rates WHERE dealer_id = ?", [$dealerId]) as $r) {
            $dealerRates[(int)$r['package_id']] = true;
        }
    }

    $preserveManual = !empty($scopeOptions['preserve_manual']);

    $applyCustomerUpdate = static function (int $customerId, string $name, string $rawPhone, string $address, ?int $mappedPkgId, ?string $expiry, ?string $status) use ($ownerType, $dealerId, $preserveManual): void {
        $whereOwner = $ownerType === 'direct' ? 'dealer_id IS NULL' : 'dealer_id = ?';
        $updParams = $preserveManual
            ? [$name, $rawPhone, $rawPhone, $address, $address, $mappedPkgId, $expiry, $status, $customerId]
            : [$name, $rawPhone, $rawPhone, $address, $address, $mappedPkgId, $expiry, $status ?? 'active', $customerId];
        if ($ownerType === 'dealer') {
            $updParams[] = $dealerId;
        }
        $sql = $preserveManual
            ? "UPDATE customers
               SET name = CASE WHEN COALESCE(name, '') = '' OR name = user_id THEN ? ELSE name END,
                   phone = CASE WHEN ? <> '' AND (COALESCE(phone, '') = '' OR phone = 'N/A') THEN ? ELSE phone END,
                   address = CASE WHEN ? <> '' AND COALESCE(address, '') = '' THEN ? ELSE address END,
                   package_id = COALESCE(package_id, ?),
                   expiry_date = COALESCE(?, expiry_date),
                   status = COALESCE(?, status)
               WHERE id = ? AND {$whereOwner}"
            : "UPDATE customers
               SET name = ?,
                   phone = CASE WHEN ? <> '' THEN ? ELSE phone END,
                   address = CASE WHEN ? <> '' THEN ? ELSE address END,
                   package_id = COALESCE(?, package_id),
                   expiry_date = COALESCE(?, expiry_date),
                   status = ?
               WHERE id = ? AND {$whereOwner}";
        q($sql, $updParams);
    };

    $imported = 0;
    $updated = 0;
    $skipped = 0;
    $errors = 0;
    $warnings = [];
    $seenBatch = [];
    $pdo = db();

    foreach ($records as $rec) {
        $extUserId = trim((string)($rec['external_user_id'] ?? ''));
        if ($extUserId === '' || isset($seenBatch[$extUserId])) {
            $skipped++;
            continue;
        }
        $seenBatch[$extUserId] = true;

        $extPkgName = trim((string)($rec['package_name'] ?? ''));
        $mappedPkgId = null;
        if ($extPkgName !== '') {
            $candidatePkg = $pkgMap[strtolower($extPkgName)] ?? null;
            if ($candidatePkg !== null) {
                if ($ownerType === 'direct') {
                    $mappedPkgId = $candidatePkg;
                } elseif (isset($dealerRates[$candidatePkg])) {
                    $mappedPkgId = $candidatePkg;
                } else {
                    $warnings['unrated_pkg'][$extPkgName] = "Package '$extPkgName' is mapped to local package #$candidatePkg, but dealer #$dealerId has no custom rate in dealer_package_rates.";
                }
            } else {
                $warnings['unmapped_pkg'][$extPkgName] = "Unmapped external package: '$extPkgName'.";
            }
        }

        $rawPhone = trim((string)($rec['phone'] ?? ''));
        $insertPhone = $rawPhone !== '' ? $rawPhone : 'N/A';
        $name = trim((string)($rec['name'] ?? $extUserId));
        $rawStatus = isset($rec['status']) && is_string($rec['status']) ? strtolower(trim($rec['status'])) : '';
        $status = in_array($rawStatus, ['active', 'inactive'], true)
            ? $rawStatus
            : ($preserveManual ? null : 'active');
        $expiry = $rec['expiry_date'] ?? null;
        $address = trim((string)($rec['address'] ?? ''));
        $cnic = $rec['cnic'] ?? null;

        $hashPayload = hash('sha256', json_encode([
            $ownerScopeKey, $extUserId, $name, $rawPhone, $mappedPkgId, $expiry, $status, $address, $cnic, $preserveManual ? 'pm' : 'std',
        ]));

        try {
            $link = $hierarchyReady
                ? one(
                    "SELECT l.id, l.customer_id, l.last_payload_hash, c.dealer_id AS actual_dealer_id
                     FROM external_panel_customer_links l
                     JOIN customers c ON c.id = l.customer_id
                     WHERE l.connection_id = ? AND l.owner_scope_key = ? AND l.external_user_id = ?",
                    [$connectionId, $ownerScopeKey, $extUserId]
                )
                : one(
                    "SELECT l.id, l.customer_id, l.last_payload_hash, c.dealer_id AS actual_dealer_id
                     FROM external_panel_customer_links l
                     JOIN customers c ON c.id = l.customer_id
                     WHERE l.connection_id = ? AND l.external_user_id = ?",
                    [$connectionId, $extUserId]
                );

            if ($link) {
                $customerId = (int)$link['customer_id'];
                $actualDealerId = $link['actual_dealer_id'] !== null ? (int)$link['actual_dealer_id'] : null;
                if (($ownerType === 'direct' && $actualDealerId !== null)
                    || ($ownerType === 'dealer' && $actualDealerId !== $dealerId)) {
                    $errors++;
                    $warnings['ownership_conflict'][] = "Customer #$customerId ('$extUserId') belongs to a different owner locally; skipped to prevent mixing.";
                    continue;
                }
                if ($link['last_payload_hash'] === $hashPayload) {
                    q("UPDATE external_panel_customer_links SET last_synced_at = NOW() WHERE id = ?", [(int)$link['id']]);
                    $skipped++;
                    continue;
                }
                $applyCustomerUpdate($customerId, $name, $rawPhone, $address, $mappedPkgId, $expiry, $status);
                q(
                    "UPDATE external_panel_customer_links
                     SET external_package_raw = ?, last_payload_hash = ?, last_synced_at = NOW()
                     WHERE id = ?",
                    [$extPkgName !== '' ? $extPkgName : null, $hashPayload, (int)$link['id']]
                );
                $updated++;
                continue;
            }

            // Secondary safe match strictly within the SAME ownership boundary
            $existingSameOwner = $ownerType === 'direct'
                ? one("SELECT id FROM customers WHERE dealer_id IS NULL AND user_id = ? LIMIT 1", [mb_substr($extUserId, 0, 60)])
                : one("SELECT id FROM customers WHERE dealer_id = ? AND user_id = ? LIMIT 1", [$dealerId, mb_substr($extUserId, 0, 60)]);

            if ($existingSameOwner) {
                $customerId = (int)$existingSameOwner['id'];
                $applyCustomerUpdate($customerId, $name, $rawPhone, $address, $mappedPkgId, $expiry, $status);

                if ($hierarchyReady) {
                    q(
                        "INSERT INTO external_panel_customer_links
                            (connection_id, dealer_id, owner_type, external_dealer_id, owner_scope_key, external_user_id, customer_id, external_package_raw, last_payload_hash, last_synced_at)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
                         ON DUPLICATE KEY UPDATE
                            connection_id = VALUES(connection_id),
                            dealer_id = VALUES(dealer_id),
                            owner_type = VALUES(owner_type),
                            external_dealer_id = VALUES(external_dealer_id),
                            owner_scope_key = VALUES(owner_scope_key),
                            external_user_id = VALUES(external_user_id),
                            external_package_raw = VALUES(external_package_raw),
                            last_payload_hash = VALUES(last_payload_hash),
                            last_synced_at = NOW()",
                        [$connectionId, $dealerId, $ownerType, $extDealerId, $ownerScopeKey, $extUserId, $customerId, $extPkgName !== '' ? $extPkgName : null, $hashPayload]
                    );
                } else {
                    q(
                        "INSERT INTO external_panel_customer_links
                            (connection_id, dealer_id, external_user_id, customer_id, external_package_raw, last_payload_hash, last_synced_at)
                         VALUES (?, ?, ?, ?, ?, ?, NOW())
                         ON DUPLICATE KEY UPDATE
                            connection_id = VALUES(connection_id),
                            external_user_id = VALUES(external_user_id),
                            external_package_raw = VALUES(external_package_raw),
                            last_payload_hash = VALUES(last_payload_hash),
                            last_synced_at = NOW()",
                        [$connectionId, $dealerId, $extUserId, $customerId, $extPkgName !== '' ? $extPkgName : null, $hashPayload]
                    );
                }
                $updated++;
                continue;
            }

            // Collision guard for global UNIQUE KEY uq_user_id on customers.user_id
            $candidateUserId = mb_substr($extUserId, 0, 60);
            if ($existingGlobal = one("SELECT id, dealer_id FROM customers WHERE user_id = ? LIMIT 1", [$candidateUserId])) {
                $prefix = $ownerType === 'direct' ? 'main_' : ('dlr' . $dealerId . '_');
                $candidateUserId = $prefix . mb_substr($extUserId, 0, 60 - strlen($prefix));
                if (one("SELECT 1 FROM customers WHERE user_id = ? LIMIT 1", [$candidateUserId])) {
                    $candidateUserId = $prefix . substr(hash('sha1', $connectionId . ':' . $ownerScopeKey . ':' . $extUserId), 0, 12);
                }
                $warnings['userid_collision'][] = "External ID '$extUserId' collided with existing customer #{$existingGlobal['id']}; stored as '$candidateUserId'.";
            }

            $startedTx = false;
            if (!$pdo->inTransaction()) {
                $pdo->beginTransaction();
                $startedTx = true;
            }
            q(
                "INSERT INTO customers
                    (name, user_id, phone, cnic, address, package_id, dealer_id, start_date, expiry_date, status, notes)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [
                    $name,
                    $candidateUserId,
                    $insertPhone,
                    $cnic,
                    $address,
                    $mappedPkgId,
                    $dealerId,
                    date('Y-m-d'),
                    $expiry,
                    $status ?? 'active',
                    'Synced from external panel (' . $connection['isp_network'] . ' · ' . ($ownerType === 'direct' ? 'Direct' : "Dealer #$dealerId") . ')',
                ]
            );
            $newCustomerId = (int)$pdo->lastInsertId();
            if ($hierarchyReady) {
                q(
                    "INSERT INTO external_panel_customer_links
                        (connection_id, dealer_id, owner_type, external_dealer_id, owner_scope_key, external_user_id, customer_id, external_package_raw, last_payload_hash, last_synced_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())",
                    [$connectionId, $dealerId, $ownerType, $extDealerId, $ownerScopeKey, $extUserId, $newCustomerId, $extPkgName !== '' ? $extPkgName : null, $hashPayload]
                );
            } else {
                q(
                    "INSERT INTO external_panel_customer_links
                        (connection_id, dealer_id, external_user_id, customer_id, external_package_raw, last_payload_hash, last_synced_at)
                     VALUES (?, ?, ?, ?, ?, ?, NOW())",
                    [$connectionId, $dealerId, $extUserId, $newCustomerId, $extPkgName !== '' ? $extPkgName : null, $hashPayload]
                );
            }
            if ($startedTx) {
                $pdo->commit();
            }
            $imported++;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors++;
            $warnings['row_errors'][] = $extUserId . ': ' . mb_substr($e->getMessage(), 0, 180);
        }
    }

    return [
        'total_fetched' => count($records),
        'imported'      => $imported,
        'updated'       => $updated,
        'skipped'       => $skipped,
        'errors'        => $errors,
        'warnings'      => $warnings,
    ];
}

function panel_sync_merge_warnings(array &$target, array $source): void {
    foreach ($source as $bucket => $items) {
        if (!is_array($items)) continue;
        if (!isset($target[$bucket])) $target[$bucket] = [];
        foreach ($items as $k => $v) {
            if (is_string($k)) $target[$bucket][$k] = $v;
            else $target[$bucket][] = $v;
        }
    }
}

function panel_sync_run_hierarchy(array $conn, array $snapshot, int $logId): array {
    $connectionId = (int)$conn['id'];
    $intervalHours = max(1, min(168, (int)($conn['sync_interval_hours'] ?? 24)));

    $directRecords = (array)($snapshot['direct_customers'] ?? []);
    $dealerRecords = (array)($snapshot['dealers'] ?? []);
    $dealerCustomersMap = (array)($snapshot['dealer_customers'] ?? []);

    $warnings = [];
    if (!empty($snapshot['stage_warnings'])) {
        $warnings['stage_warnings'] = $snapshot['stage_warnings'];
    }

    // Step 1: Direct customers (dealer_id = NULL)
    $directStats = panel_sync_upsert_customers($conn, $directRecords, ['owner_type' => 'direct']);
    panel_sync_merge_warnings($warnings, $directStats['warnings']);

    // Step 2 & 3: Dealers / Sub-Dealers + Reported Customer Counts
    $dealerSync = panel_sync_upsert_dealers($connectionId, $dealerRecords);
    panel_sync_merge_warnings($warnings, $dealerSync['warnings']);

    $totalFetched = $directStats['total_fetched'];
    $totalImported = $directStats['imported'];
    $totalUpdated = $directStats['updated'];
    $totalSkipped = $directStats['skipped'];
    $totalErrors = $directStats['errors'] + $dealerSync['errors'];
    $dealerCustomersFetched = 0;

    // Step 4: Individual customers per synced dealer (strictly isolated)
    foreach ($dealerRecords as $dlr) {
        $extDealerId = trim((string)($dlr['external_dealer_id'] ?? ''));
        if ($extDealerId === '' || empty($dealerSync['dealer_map'][$extDealerId])) {
            continue;
        }
        $localDealerId = (int)$dealerSync['dealer_map'][$extDealerId];
        $dCustRecords = (array)($dealerCustomersMap[$extDealerId] ?? []);

        $dStats = panel_sync_upsert_customers($conn, $dCustRecords, [
            'owner_type'         => 'dealer',
            'dealer_id'          => $localDealerId,
            'external_dealer_id' => $extDealerId,
        ]);
        panel_sync_merge_warnings($warnings, $dStats['warnings']);

        $dealerCustomersFetched += $dStats['total_fetched'];
        $totalFetched += $dStats['total_fetched'];
        $totalImported += $dStats['imported'];
        $totalUpdated += $dStats['updated'];
        $totalSkipped += $dStats['skipped'];
        $totalErrors += $dStats['errors'];

        $actualSyncedCount = (int)val(
            "SELECT COUNT(*) FROM external_panel_customer_links
             WHERE connection_id = ? AND owner_type = 'dealer' AND dealer_id = ?",
            [$connectionId, $localDealerId]
        );
        q(
            "UPDATE external_panel_dealer_links
             SET synced_customer_count = ?, last_synced_at = NOW()
             WHERE connection_id = ? AND external_dealer_id = ?",
            [$actualSyncedCount, $connectionId, $extDealerId]
        );

        $reportedCount = $dlr['reported_customer_count'] !== null ? (int)$dlr['reported_customer_count'] : null;
        if ($reportedCount !== null && $reportedCount !== count($dCustRecords) && !empty($dCustRecords)) {
            $warnings['count_mismatch'][] = "Dealer '{$dlr['name']}': reported $reportedCount customer(s), fetched " . count($dCustRecords) . '.';
        }
    }

    $hasWarnings = !empty($warnings) || $totalErrors > 0;
    $status = $hasWarnings ? 'partial' : 'success';
    $summaryMsg = "Direct: {$directStats['total_fetched']} | Dealers: {$dealerSync['fetched']} (+{$dealerSync['imported']} new, {$dealerSync['updated']} upd) | Dealer Customers: {$dealerCustomersFetched} | Customers +{$totalImported} new, {$totalUpdated} upd, {$totalSkipped} skipped"
                . ($totalErrors > 0 ? " | Errors: {$totalErrors}" : '');

    $details = $warnings;
    if (!empty($snapshot['diagnostics'])) {
        $details['diagnostics'] = $snapshot['diagnostics'];
    }

    q(
        "UPDATE external_panel_connections
         SET last_sync_at = NOW(),
             next_sync_at = DATE_ADD(NOW(), INTERVAL ? HOUR),
             last_sync_status = ?,
             last_error = ?
         WHERE id = ?",
        [$intervalHours, $status, $status === 'success' ? null : mb_substr($summaryMsg, 0, 1000), $connectionId]
    );
    q(
        "UPDATE external_panel_sync_logs
         SET status = ?, direct_fetched = ?, dealers_fetched = ?, dealers_imported = ?,
             dealers_updated = ?, dealer_customers_fetched = ?,
             total_fetched = ?, imported_count = ?, updated_count = ?,
             skipped_count = ?, error_count = ?, error_message = ?, details_json = ?, finished_at = NOW()
         WHERE id = ?",
        [
            $status,
            $directStats['total_fetched'],
            $dealerSync['fetched'],
            $dealerSync['imported'],
            $dealerSync['updated'],
            $dealerCustomersFetched,
            $totalFetched,
            $totalImported,
            $totalUpdated,
            $totalSkipped,
            $totalErrors,
            $status === 'success' ? null : $summaryMsg,
            $details ? json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            $logId,
        ]
    );

    return [true, $summaryMsg];
}

function panel_sync_run_connection(int $connectionId, string $triggerType = 'manual'): array {
    if (!panel_sync_tables_ready()) {
        return [false, 'Database tables for External Panel Sync are not installed yet.'];
    }
    $conn = one("SELECT * FROM external_panel_connections WHERE id = ?", [$connectionId]);
    if (!$conn) {
        return [false, 'Panel connection not found.'];
    }
    if (!in_array($triggerType, ['manual', 'cron'], true)) {
        $triggerType = 'manual';
    }

    $hierarchyReady = panel_sync_hierarchy_ready();
    $scope = ($hierarchyReady && ($conn['connection_scope'] ?? 'dealer') === 'master') ? 'master' : 'dealer';
    $logDealerId = !empty($conn['dealer_id']) ? (int)$conn['dealer_id'] : null;

    if ($scope === 'dealer' && ($logDealerId === null || $logDealerId < 1)) {
        return [false, 'Dealer-scoped connection is missing a dealer ID.'];
    }

    $intervalHours = max(1, min(168, (int)($conn['sync_interval_hours'] ?? 24)));
    $started = now();

    q(
        "INSERT INTO external_panel_sync_logs (connection_id, dealer_id, trigger_type, status, started_at)
         VALUES (?, ?, ?, 'running', ?)",
        [$connectionId, $logDealerId, $triggerType, $started]
    );
    $logId = (int)db()->lastInsertId();
    q("UPDATE external_panel_connections SET last_sync_status = 'running' WHERE id = ?", [$connectionId]);

    $password = '';
    try {
        $password = panel_sync_decrypt((string)$conn['password_enc']);
        $adapter = panel_sync_adapter((string)$conn['panel_type']);

        if ($scope === 'master') {
            $snapshot = $adapter->fetchHierarchySnapshot($conn, $password);
            if (empty($snapshot['ok'])) {
                $err = panel_sync_redact((string)($snapshot['message'] ?? 'Master Panel sync failed.'), [$password]);
                $isPending = !empty($snapshot['pending']);
                $nextSyncExpr = ($triggerType === 'cron' && !$isPending)
                    ? 'DATE_ADD(NOW(), INTERVAL 1 HOUR)'
                    : "DATE_ADD(NOW(), INTERVAL {$intervalHours} HOUR)";
                q(
                    "UPDATE external_panel_connections
                     SET last_sync_status = 'failed', last_error = ?, next_sync_at = {$nextSyncExpr}
                     WHERE id = ?",
                    [$err, $connectionId]
                );
                q(
                    "UPDATE external_panel_sync_logs
                     SET status = 'failed', error_message = ?, details_json = ?, finished_at = NOW()
                     WHERE id = ?",
                    [
                        $err,
                        !empty($snapshot['diagnostics']) ? json_encode(['diagnostics' => $snapshot['diagnostics']], JSON_UNESCAPED_UNICODE) : null,
                        $logId,
                    ]
                );
                return [false, $err];
            }
            return panel_sync_run_hierarchy($conn, $snapshot, $logId);
        }

        // Legacy / single-dealer sync path
        $fetch = $adapter->fetchCustomers($conn, $password);
        if (empty($fetch['ok'])) {
            $err = panel_sync_redact((string)($fetch['message'] ?? 'Sync failed.'), [$password]);
            $isPending = !empty($fetch['pending']);
            $nextSyncExpr = ($triggerType === 'cron' && !$isPending)
                ? 'DATE_ADD(NOW(), INTERVAL 1 HOUR)'
                : "DATE_ADD(NOW(), INTERVAL {$intervalHours} HOUR)";
            q(
                "UPDATE external_panel_connections
                 SET last_sync_status = 'failed', last_error = ?,
                     next_sync_at = {$nextSyncExpr}
                 WHERE id = ?",
                [$err, $connectionId]
            );
            q(
                "UPDATE external_panel_sync_logs
                 SET status = 'failed', error_message = ?, details_json = ?, finished_at = NOW()
                 WHERE id = ?",
                [
                    $err,
                    !empty($fetch['diagnostics']) ? json_encode(['diagnostics' => $fetch['diagnostics']], JSON_UNESCAPED_UNICODE) : null,
                    $logId,
                ]
            );
            return [false, $err];
        }

        $stats = panel_sync_upsert_customers($conn, (array)($fetch['records'] ?? []), [
            'owner_type' => 'dealer',
            'dealer_id'  => $logDealerId,
        ]);
        $hasWarnings = !empty($stats['warnings']) || $stats['errors'] > 0;
        $status = $hasWarnings ? 'partial' : 'success';
        $summaryMsg = "Fetched {$stats['total_fetched']}, imported {$stats['imported']}, updated {$stats['updated']}, skipped {$stats['skipped']}."
                    . ($stats['errors'] > 0 ? " Row errors: {$stats['errors']}." : '');

        $details = $stats['warnings'];
        if (!empty($fetch['diagnostics'])) {
            $details['diagnostics'] = $fetch['diagnostics'];
        }

        q(
            "UPDATE external_panel_connections
             SET last_sync_at = NOW(),
                 next_sync_at = DATE_ADD(NOW(), INTERVAL ? HOUR),
                 last_sync_status = ?,
                 last_error = ?
             WHERE id = ?",
            [$intervalHours, $status, $status === 'success' ? null : $summaryMsg, $connectionId]
        );
        q(
            "UPDATE external_panel_sync_logs
             SET status = ?, total_fetched = ?, imported_count = ?, updated_count = ?,
                 skipped_count = ?, error_count = ?, error_message = ?, details_json = ?, finished_at = NOW()
             WHERE id = ?",
            [
                $status,
                $stats['total_fetched'],
                $stats['imported'],
                $stats['updated'],
                $stats['skipped'],
                $stats['errors'],
                $status === 'success' ? null : $summaryMsg,
                $details ? json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                $logId,
            ]
        );
        return [true, $summaryMsg];
    } catch (Throwable $e) {
        $err = panel_sync_redact($e->getMessage(), [$password]);
        $nextSyncExpr = $triggerType === 'cron'
            ? 'DATE_ADD(NOW(), INTERVAL 1 HOUR)'
            : "COALESCE(next_sync_at, DATE_ADD(NOW(), INTERVAL {$intervalHours} HOUR))";
        q(
            "UPDATE external_panel_connections
             SET last_sync_status = 'failed', last_error = ?, next_sync_at = {$nextSyncExpr}
             WHERE id = ?",
            [$err, $connectionId]
        );
        q(
            "UPDATE external_panel_sync_logs
             SET status = 'failed', error_message = ?, finished_at = NOW()
             WHERE id = ?",
            [$err, $logId]
        );
        return [false, $err];
    }
}

function auto_run_panel_sync_if_due(): ?array {
    if (!panel_sync_tables_ready()) {
        return null;
    }
    if ((int)val("SELECT GET_LOCK('isp_billing_panel_sync', 0)") !== 1) {
        return null;
    }
    try {
        $due = all(
            "SELECT id FROM external_panel_connections
             WHERE is_active = 1 AND auto_sync_enabled = 1
               AND (next_sync_at IS NULL OR next_sync_at <= NOW())
               AND last_sync_status <> 'running'
             ORDER BY COALESCE(next_sync_at, '2000-01-01') ASC, id ASC
             LIMIT 5"
        );
        if (!$due) {
            return null;
        }
        $sum = ['checked' => count($due), 'ok' => 0, 'failed' => 0];
        foreach ($due as $row) {
            [$ok] = panel_sync_run_connection((int)$row['id'], 'cron');
            $sum[$ok ? 'ok' : 'failed']++;
        }
        return $sum;
    } finally {
        val("SELECT RELEASE_LOCK('isp_billing_panel_sync')");
    }
}

/* -------------------------------------------------------------------------
 * Authorized Browser Extension Import (Read-only Panel Listing Ingestion)
 * ---------------------------------------------------------------------- */

function panel_sync_sanitize_browser_row(array $raw): ?array {
    $extId = mb_substr(trim((string)($raw['external_user_id'] ?? '')), 0, 120);
    $name  = mb_substr(trim((string)($raw['name'] ?? '')), 0, 150);
    if ($extId === '' && $name === '') {
        return null;
    }
    if ($extId === '') {
        $extId = mb_substr(preg_replace('/\s+/', '_', strtolower($name)), 0, 120);
    }

    $phone = mb_substr(trim((string)($raw['phone'] ?? '')), 0, 30);
    $pkg   = mb_substr(trim((string)($raw['package_name'] ?? '')), 0, 150);
    $addr  = mb_substr(trim((string)($raw['address'] ?? '')), 0, 500);

    $expRaw = trim((string)($raw['expiry_date'] ?? ''));
    $expNorm = null;
    if ($expRaw !== '' && !in_array($expRaw, ['-', '—', 'N/A', 'n/a'], true)) {
        if (function_exists('parse_dt')) {
            $expNorm = parse_dt($expRaw);
        }
        if ($expNorm === null) {
            $ts = strtotime(str_replace('/', '-', $expRaw));
            if ($ts !== false) {
                $hasTime = (bool)preg_match('/\d{1,2}:\d{2}/', $expRaw);
                $timeStr = $hasTime ? date('H:i:s', $ts) : '11:59:00';
                $expNorm = date('Y-m-d', $ts) . ' ' . $timeStr;
            }
        }
    }

    $statRaw = strtolower(trim((string)($raw['status'] ?? '')));
    $statCompact = preg_replace('/[^a-z0-9]+/', '', $statRaw);
    $status = null;
    if ($statCompact !== '' && !in_array($statRaw, ['-', '—', 'n/a'], true)) {
        if (str_contains($statCompact, 'inact') || str_contains($statCompact, 'disable') || str_contains($statCompact, 'suspend')
            || str_contains($statCompact, 'terminat') || str_contains($statCompact, 'expir') || str_contains($statCompact, 'block')
            || str_contains($statCompact, 'violation') || str_contains($statCompact, 'off') || $statCompact === '0') {
            $status = 'inactive';
        } elseif (str_contains($statCompact, 'act') || str_contains($statCompact, 'enable') || str_contains($statCompact, 'online')
            || str_contains($statCompact, 'valid') || $statCompact === '1') {
            $status = 'active';
        }
    }

    // Strict allowlist only — CNIC, passwords, cookies, notes, bills, payments are never collected/imported
    return [
        'external_user_id' => $extId,
        'name'             => $name !== '' ? $name : $extId,
        'phone'            => $phone,
        'package_name'     => $pkg,
        'expiry_date'      => $expNorm,
        'status'           => $status,
        'address'          => $addr,
        'cnic'             => null,
    ];
}

function panel_sync_import_browser_batch(int $connectionId, array $rawRows, array $options = []): array {
    if (!panel_sync_tables_ready()) {
        return ['ok' => false, 'code' => 409, 'error' => 'External panel sync tables from schema.sql are not installed. Apply the current schema first.'];
    }
    $conn = one("SELECT * FROM external_panel_connections WHERE id = ?", [$connectionId]);
    if (!$conn) {
        return ['ok' => false, 'code' => 404, 'error' => 'Selected panel connection was not found.'];
    }
    if (empty($rawRows)) {
        return ['ok' => false, 'code' => 400, 'error' => 'No customer rows were provided for import.'];
    }

    $hierarchyReady = panel_sync_hierarchy_ready();
    $connScope = ($hierarchyReady && ($conn['connection_scope'] ?? 'dealer') === 'master') ? 'master' : 'dealer';
    $requestedOwner = ($options['ownership_mode'] ?? '') === 'direct' ? 'direct' : (($options['ownership_mode'] ?? '') === 'dealer' ? 'dealer' : $connScope);

    if ($connScope === 'dealer' && $requestedOwner === 'direct') {
        return ['ok' => false, 'code' => 422, 'error' => 'Dealer-scoped connections cannot import Direct customers. Select a Master connection or choose Dealer ownership.'];
    }

    $ownerType = $requestedOwner === 'direct' ? 'direct' : 'dealer';
    if ($ownerType === 'direct' && !$hierarchyReady) {
        return ['ok' => false, 'code' => 409, 'error' => 'Direct Customer import (dealer_id = NULL) requires the Master Panel hierarchy fields in schema.sql. Apply the current schema, or choose a Dealer-owned connection.'];
    }

    $targetDealerId = null;
    $extDealerId = null;
    if ($ownerType === 'dealer') {
        $targetDealerId = $connScope === 'dealer'
            ? (int)($conn['dealer_id'] ?? 0)
            : (int)($options['dealer_id'] ?? 0);
        if ($targetDealerId < 1 || !one("SELECT 1 FROM dealers WHERE id = ?", [$targetDealerId])) {
            return ['ok' => false, 'code' => 422, 'error' => 'Select a valid local dealer for dealer-owned customer import.'];
        }
        if ($hierarchyReady) {
            $dLink = one("SELECT external_dealer_id FROM external_panel_dealer_links WHERE connection_id = ? AND dealer_id = ? LIMIT 1", [$connectionId, $targetDealerId]);
            $extDealerId = $dLink ? (string)$dLink['external_dealer_id'] : ('local_' . $targetDealerId);
        } else {
            $extDealerId = 'local_' . $targetDealerId;
        }
    }

    $sanitized = [];
    $seenIds = [];
    foreach ($rawRows as $row) {
        if (!is_array($row)) continue;
        $clean = panel_sync_sanitize_browser_row($row);
        if ($clean === null) continue;
        $k = strtolower($clean['external_user_id']);
        if (isset($seenIds[$k])) continue;
        $seenIds[$k] = true;
        $sanitized[] = $clean;
    }

    if (!$sanitized) {
        return ['ok' => false, 'code' => 400, 'error' => 'None of the submitted rows contained a usable username/user ID or customer name.'];
    }

    $logDealerId = $ownerType === 'dealer' ? $targetDealerId : null;
    $started = now();
    q(
        "INSERT INTO external_panel_sync_logs (connection_id, dealer_id, trigger_type, status, started_at)
         VALUES (?, ?, 'manual', 'running', ?)",
        [$connectionId, $logDealerId, $started]
    );
    $logId = (int)db()->lastInsertId();

    try {
        $stats = panel_sync_upsert_customers($conn, $sanitized, [
            'owner_type'         => $ownerType,
            'dealer_id'          => $targetDealerId,
            'external_dealer_id' => $extDealerId,
            'preserve_manual'    => true,
        ]);

        if ($hierarchyReady && $ownerType === 'dealer' && $targetDealerId > 0) {
            $actualSyncedCount = (int)val(
                "SELECT COUNT(*) FROM external_panel_customer_links
                 WHERE connection_id = ? AND owner_type = 'dealer' AND dealer_id = ?",
                [$connectionId, $targetDealerId]
            );
            q(
                "UPDATE external_panel_dealer_links
                 SET synced_customer_count = ?, last_synced_at = NOW()
                 WHERE connection_id = ? AND dealer_id = ?",
                [$actualSyncedCount, $connectionId, $targetDealerId]
            );
        }

        $hasWarnings = !empty($stats['warnings']) || $stats['errors'] > 0;
        $status = $hasWarnings ? 'partial' : 'success';
        $pageCount = max(1, (int)($options['page_count'] ?? 1));
        $ownerLabel = $ownerType === 'direct' ? 'Direct Customers' : "Dealer #{$targetDealerId}";
        $summaryMsg = "Browser Extension ({$ownerLabel}, {$pageCount} page(s)): Fetched {$stats['total_fetched']}, imported {$stats['imported']}, updated {$stats['updated']}, skipped {$stats['skipped']}."
                    . ($stats['errors'] > 0 ? " Errors: {$stats['errors']}." : '');

        $sourceSafe = '';
        if (!empty($options['source_url'])) {
            $p = @parse_url((string)$options['source_url']);
            if ($p && !empty($p['scheme']) && !empty($p['host'])) {
                $sourceSafe = strtolower($p['scheme']) . '://' . $p['host'] . ($p['path'] ?? '/');
            }
        }

        $details = $stats['warnings'];
        $details['browser_extension'] = [
            'pages_fetched'    => $pageCount,
            'ownership_mode'   => $ownerType,
            'dealer_id'        => $targetDealerId,
            'source_page'      => mb_substr($sourceSafe, 0, 250),
            'detected_headers' => array_slice(array_values(array_map('strval', (array)($options['detected_headers'] ?? []))), 0, 20),
            'manual_preserved' => true,
        ];

        $intervalHours = max(1, min(168, (int)($conn['sync_interval_hours'] ?? 24)));
        q(
            "UPDATE external_panel_connections
             SET last_sync_at = NOW(),
                 next_sync_at = COALESCE(next_sync_at, DATE_ADD(NOW(), INTERVAL ? HOUR)),
                 last_sync_status = ?,
                 last_error = ?
             WHERE id = ?",
            [$intervalHours, $status, $status === 'success' ? null : mb_substr($summaryMsg, 0, 1000), $connectionId]
        );

        if ($hierarchyReady) {
            q(
                "UPDATE external_panel_sync_logs
                 SET status = ?, direct_fetched = ?, dealer_customers_fetched = ?,
                     total_fetched = ?, imported_count = ?, updated_count = ?,
                     skipped_count = ?, error_count = ?, error_message = ?, details_json = ?, finished_at = NOW()
                 WHERE id = ?",
                [
                    $status,
                    $ownerType === 'direct' ? $stats['total_fetched'] : 0,
                    $ownerType === 'dealer' ? $stats['total_fetched'] : 0,
                    $stats['total_fetched'],
                    $stats['imported'],
                    $stats['updated'],
                    $stats['skipped'],
                    $stats['errors'],
                    $status === 'success' ? null : $summaryMsg,
                    json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    $logId,
                ]
            );
        } else {
            q(
                "UPDATE external_panel_sync_logs
                 SET status = ?, total_fetched = ?, imported_count = ?, updated_count = ?,
                     skipped_count = ?, error_count = ?, error_message = ?, details_json = ?, finished_at = NOW()
                 WHERE id = ?",
                [
                    $status,
                    $stats['total_fetched'],
                    $stats['imported'],
                    $stats['updated'],
                    $stats['skipped'],
                    $stats['errors'],
                    $status === 'success' ? null : $summaryMsg,
                    json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    $logId,
                ]
            );
        }

        return [
            'ok'       => true,
            'code'     => 200,
            'status'   => $status,
            'message'  => $summaryMsg,
            'summary'  => [
                'total_fetched'  => $stats['total_fetched'],
                'imported'       => $stats['imported'],
                'updated'        => $stats['updated'],
                'skipped'        => $stats['skipped'],
                'errors'         => $stats['errors'],
                'ownership_mode' => $ownerType,
                'dealer_id'      => $targetDealerId,
            ],
            'warnings' => $stats['warnings'],
            'log_id'   => $logId,
        ];
    } catch (Throwable $e) {
        $err = panel_sync_redact($e->getMessage());
        q(
            "UPDATE external_panel_sync_logs
             SET status = 'failed', error_message = ?, finished_at = NOW()
             WHERE id = ?",
            [$err, $logId]
        );
        return ['ok' => false, 'code' => 500, 'error' => $err];
    }
}
