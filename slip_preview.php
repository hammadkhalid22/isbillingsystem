<?php
/* Settings: WhatsApp slip design ka preview (aakhri payment ka data, warna sample) */
require __DIR__ . '/lib.php';
require_login();
require_super_admin();
$style = isset(SLIP_STYLES[get('style')]) ? get('style') : 'classic';
$p = one("SELECT id, customer_id FROM payments ORDER BY id DESC LIMIT 1");
if ($p && get('kind') !== 'bill') $d = slip_data((int)$p['customer_id'], (int)$p['id']);
elseif ($cid = (int)val("SELECT id FROM customers ORDER BY id DESC LIMIT 1")) $d = slip_data($cid);
else {
    $s = settings();
    $d = ['company' => $s['company_name'], 'company_phone' => $s['company_phone'], 'company_address' => $s['company_address'], 'title' => 'PAYMENT RECEIPT',
          'no' => 'P-00001', 'date' => fdt(now()), 'customer' => 'Sample Customer', 'phone' => '03001234567', 'cid' => 0, 'user_id' => 'sample1',
          'package' => 'Standard 20 Mbps', 'expiry' => fdt(add_month(now())), 'received' => 3000.0, 'method' => 'Cash', 'by' => 'Admin',
          'pending' => 0.0, 'next' => 3000.0, 'total' => 3000.0, 'footer' => $s['slip_footer'], 'cur' => $s['currency'], 'width' => 80];
}
$d['style'] = $style;
$png = slip_png($d);
if ($png === null) { http_response_code(500); exit('GD extension is disabled on this server.'); }
header('Content-Type: image/png');
header('Cache-Control: no-store');
echo $png;
