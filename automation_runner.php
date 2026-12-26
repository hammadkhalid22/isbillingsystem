<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI execution only.');
}
require __DIR__ . '/lib.php';
require_once __DIR__ . '/invoice_automation.php';

$force = in_array('--force', $argv ?? [], true);
$retry = in_array('--retry-failed', $argv ?? [], true);
if ((int)val("SELECT GET_LOCK('isp_billing_invoice_automation', 0)") !== 1) {
    echo '[' . now() . '] Another invoice automation run is active.' . PHP_EOL;
    exit(0);
}
try {
    if ($retry) q("UPDATE invoice_automation_deliveries SET status = 'pending', attempts = 0, next_attempt_at = NULL WHERE status IN ('failed','unsupported')");
    $result = automation_run($force, $retry);
    set_setting('last_automation_execution', now());
    echo '[' . now() . '] Dealer invoices: ' . $result['dealer_generated']
        . ', customer invoices: ' . $result['customer_generated']
        . ', deliveries sent: ' . $result['delivery']['sent']
        . ', failed: ' . $result['delivery']['failed']
        . ', unsupported: ' . $result['delivery']['unsupported'] . PHP_EOL;
} catch (Throwable $e) {
    error_log('Invoice automation runner failed: ' . $e->getMessage());
    fwrite(STDERR, '[' . now() . '] Invoice automation failed. Check the PHP error log.' . PHP_EOL);
    exit(1);
} finally {
    val("SELECT RELEASE_LOCK('isp_billing_invoice_automation')");
}
