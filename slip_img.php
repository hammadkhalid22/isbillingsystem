<?php
/* Slip ki PNG image — WhatsApp API isi link se image uthati hai (login ki zaroorat nahi, sirf sahi token se khulti hai) */
require __DIR__ . '/lib.php';
$cid = (int)get('c', '0');
$pid = (int)get('p', '0');
if (!$cid || !hash_equals(slip_token($cid, $pid), get('t'))) { http_response_code(403); exit('Forbidden'); }
if (!one("SELECT 1 FROM customers WHERE id = ?", [$cid])) { http_response_code(404); exit('Not found'); }
$png = slip_png(slip_data($cid, $pid));
if ($png === null) { http_response_code(500); exit('GD extension is disabled'); }
header('Content-Type: image/png');
header('Content-Length: ' . strlen($png));
header('Cache-Control: private, max-age=300');
echo $png;
