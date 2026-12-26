<?php
/*
 * Reminders chalane wala file. 3 tareeqe:
 *  1) System browser mein khula ho to har page khud isay call karta hai (cron.php?auto=1, login zaroori)
 *  2) Windows Task Scheduler: run_reminders.bat (php cron.php)
 *  3) URL: cron.php?key=<Settings page wali key>
 */
require __DIR__ . '/lib.php';

if (PHP_SAPI === 'cli') {
    $r = auto_run_if_due(in_array('--force', $argv ?? [], true));
    $ps = auto_run_panel_sync_if_due();
    echo '[' . date('Y-m-d H:i') . '] ' . ($r === null ? 'Nothing to do (API off or already checked)' : "Sent {$r['sent']}, failed {$r['failed']}")
       . ($ps !== null ? " | Panel sync: {$ps['ok']} ok, {$ps['failed']} failed" : '') . PHP_EOL;
    exit;
}

header('Content-Type: application/json');
$key = get('key');
$runPanelSync = false;
if (!empty($_SESSION['user_id'])) {
    require_login();
    require_roles(['super_admin', 'admin'], (string)($_SESSION['user_role'] ?? ''));
    $authorized = true;
    $runPanelSync = panel_sync_access_allowed();
} else {
    $authorized = $key !== '' && hash_equals(settings()['cron_key'], $key);
    $runPanelSync = $authorized;
}
if (!$authorized) { http_response_code(403); echo json_encode(['error' => 'forbidden']); exit; }
session_write_close();   // doosre pages block na hon
$r = auto_run_if_due($key !== '' && get('force') === '1');
$ps = $runPanelSync ? auto_run_panel_sync_if_due() : null;
$result = ['ran' => $r !== null || $ps !== null, 'result' => $r, 'time' => date('Y-m-d H:i:s')];
if ($runPanelSync) $result['panel_sync'] = $ps;
echo json_encode($result);
