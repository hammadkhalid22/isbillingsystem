<?php
require __DIR__ . '/lib.php';
if (is_dealer_impersonation()) {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        close_dealer_impersonation('logged_out', 'logout.php', 'logout');
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
$_SESSION = [];
session_destroy();
redirect('login.php');
