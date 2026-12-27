<?php
require __DIR__ . '/lib.php';
require_login();
check_csrf();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('POST required.');
}

$action = post('action');

if ($action === 'start_dealer') {
    if (is_dealer_session() || is_dealer_impersonation()) {
        http_response_code(403);
        exit('Nested dealer impersonation is not allowed.');
    }

    require_admin();
    $adminId = (int)($_SESSION['user_id'] ?? 0);
    $admin = one("SELECT id, role FROM users WHERE id = ?", [$adminId]);
    if (!$admin) {
        http_response_code(403);
        exit('Administrator access required.');
    }
    require_roles(['super_admin', 'admin'], (string)$admin['role']);

    $dealerIdInput = post('dealer_id');
    if ($dealerIdInput === '' || !ctype_digit($dealerIdInput) || (int)$dealerIdInput < 1) {
        http_response_code(400);
        exit('Invalid dealer.');
    }
    $dealerId = (int)$dealerIdInput;
    $dealer = one("SELECT id, name, username FROM dealers
                   WHERE id = ? AND status = 'active' AND portal_enabled = 1", [$dealerId]);
    if (!$dealer) {
        http_response_code(404);
        exit('This dealer portal is not active and enabled.');
    }

    $adminSession = $_SESSION;
    $pdo = db();
    $pdo->beginTransaction();
    try {
        q("INSERT INTO dealer_impersonation_sessions (admin_user_id, dealer_id) VALUES (?, ?)", [$adminId, $dealerId]);
        $auditId = (int)$pdo->lastInsertId();
        log_dealer_impersonation_event($auditId, $adminId, $dealerId, 'started', 'dealers.php', 'start_dealer');
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    session_regenerate_id(true);
    $_SESSION = [
        'user_id' => $dealerId,
        'username' => (string)$dealer['username'],
        'full_name' => (string)$dealer['name'],
        'is_dealer' => true,
        'dealer_id' => $dealerId,
        'ua' => hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? ''),
        'last_seen' => time(),
        'dealer_impersonation' => [
            'audit_id' => $auditId,
            'admin_user_id' => $adminId,
            'dealer_id' => $dealerId,
            'admin_session' => $adminSession,
        ],
    ];
    redirect('customers.php');
}

if ($action === 'return_admin') {
    if (!is_dealer_session() || !is_dealer_impersonation()) {
        http_response_code(403);
        exit('There is no Admin impersonation session to restore.');
    }
    once_check('customers.php');

    $state = $_SESSION['dealer_impersonation'];
    $adminId = (int)($state['admin_user_id'] ?? 0);
    $adminSession = $state['admin_session'] ?? null;
    $admin = $adminId > 0 ? one("SELECT id, role FROM users WHERE id = ?", [$adminId]) : null;
    if (!$admin || !is_array($adminSession) || (int)($adminSession['user_id'] ?? 0) !== $adminId
        || is_dealer_session_context($adminSession)
        || (string)($adminSession['user_role'] ?? '') !== (string)$admin['role']
        || !in_array((string)$admin['role'], ['super_admin', 'admin'], true)) {
        http_response_code(403);
        exit('The original Admin account is no longer authorized to return to.');
    }
    require_roles(['super_admin', 'admin'], (string)$admin['role']);

    $pdo = db();
    $pdo->beginTransaction();
    try {
        if (!close_dealer_impersonation('returned', 'impersonate_dealer.php', 'return_admin')) {
            throw new RuntimeException('The impersonation audit session is missing or already closed.');
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    session_regenerate_id(true);
    $_SESSION = $adminSession;
    unset($_SESSION['dealer_impersonation'], $_SESSION['is_dealer'], $_SESSION['dealer_id']);
    $_SESSION['user_role'] = (string)$admin['role'];
    $_SESSION['ua'] = hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? '');
    $_SESSION['last_seen'] = time();
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
    unset($_SESSION['once'], $_SESSION['once_done']);
    $GLOBALS['__once'] = null;
    flash('Returned to Admin portal.');
    redirect('index.php');
}

http_response_code(400);
exit('Unknown impersonation action.');
