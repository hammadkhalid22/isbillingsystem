<?php
/* Thermal printer slip (58 / 80 mm) — print + WhatsApp */
require __DIR__ . '/lib.php';
require_login();
check_csrf();
$cid = (int)get('c', '0');
$pid = (int)get('p', '0');
if ($pid && !$cid) $cid = (int)val("SELECT customer_id FROM payments WHERE id = ?", [$pid]);
$c = get_customer($cid);
$s = settings();
$back = $pid ? "receipt.php?id=$pid" : "customer.php?id=$cid";
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'send') {
    once_check("slip.php?c=$cid&p=$pid");
    if (!wa_configured($s, $c)) flash('WhatsApp is not connected for this customer account.', 'error');
    else {
        [$ok, $info, $mode, $note] = send_slip($cid, $pid);
        flash($ok ? ($mode === 'image' ? 'Slip (image) sent on WhatsApp.' : 'Slip sent on WhatsApp as text.') : 'Slip not sent: ' . $info, $ok ? 'success' : 'error');
        if ($ok && $note !== '') flash($note, 'error');
    }
    redirect("slip.php?c=$cid&p=$pid" . (get('back') ? '&back=1' : ''));
}
$d = slip_data($cid, $pid);
$w = $d['width'];
$flash = $_SESSION['flash'] ?? []; unset($_SESSION['flash']);
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Slip <?= e($d['no']) ?> · <?= e($s['company_name']) ?></title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap">
<link rel="stylesheet" href="assets/style.css?v=10"><link rel="stylesheet" href="assets/theme.css?v=27">
<style>
  body { background: #e9eef3; margin: 0; }
  .sl-bar { display: flex; gap: 8px; flex-wrap: wrap; justify-content: center; padding: 14px 12px; position: sticky; top: 0; background: rgba(233,238,243,.95); backdrop-filter: blur(6px); z-index: 2; }
  .sl-wrap { padding: 8px 12px 40px; display: grid; place-items: start center; }
  .sl-msg { max-width: 420px; margin: 0 auto 8px; padding: 0 12px; }
  .slip { background: #fff; color: #000; width: <?= $w ?>mm; max-width: 100%; padding: 4mm 3.5mm 6mm; font: <?= $w === 58 ? '11.5px' : '13px' ?>/1.45 "Consolas", "DejaVu Sans Mono", "Courier New", monospace;
          box-shadow: 0 10px 30px -12px rgba(0,0,0,.35); }
  .slip .c { text-align: center; } .slip .b { font-weight: 700; } .slip .big { font-size: 1.25em; }
  .slip .hr { border-top: 1px dashed #000; margin: 5px 0; }
  .slip .r { display: flex; justify-content: space-between; gap: 8px; } .slip .r span:last-child { text-align: right; white-space: nowrap; }
  .slip .r span:first-child { overflow: hidden; text-overflow: ellipsis; }
  .slip .muted2 { color: #333; font-size: .92em; }
  @media print {
    @page { size: <?= $w ?>mm auto; margin: 0; }
    body { background: #fff; } .sl-bar, .sl-msg { display: none !important; } .sl-wrap { padding: 0; display: block; }
    .slip { box-shadow: none; width: <?= $w ?>mm; padding: 2mm 3mm 4mm; }
  }
</style></head>
<body>
<div class="sl-bar">
  <a class="btn" href="<?= e($back) ?>"><?= icon('back') ?> Back</a>
  <button class="btn primary" onclick="window.print()"><?= icon('print') ?> Print (<?= $w ?>mm)</button>
  <?php if (wa_configured($s, $c)): ?><form class="inline" method="post" data-confirm="Send slip on WhatsApp?" data-text="The slip will be sent to <?= e($c['name']) ?> (<?= e(format_pakistan_mobile((string)$c['phone'])) ?>)." data-yes="Yes, send"><?= csrf_field() ?><?= once_field() ?><input type="hidden" name="action" value="send"><button class="btn wa"><?= icon('chat') ?> Send slip on WhatsApp</button></form><?php endif; ?>
  <?php $img = "slip_img.php?c=$cid&p=$pid&t=" . slip_token($cid, $pid); $fname = 'slip-' . $d['no'] . '.png'; ?>
  <a class="btn" id="imgbtn" href="<?= e($img) ?>" download="<?= e($fname) ?>"><?= icon('download') ?> Slip image</a>
</div>
<script>
// On a phone: the image opens the share sheet (WhatsApp). On a computer: the image is downloaded.
(function () {
  var a = document.getElementById('imgbtn');
  a.addEventListener('click', function (e) {
    if (!navigator.canShare || !window.fetch) return;
    e.preventDefault();
    fetch(a.href, { credentials: 'same-origin' }).then(function (r) { if (!r.ok) throw 0; return r.blob(); }).then(function (b) {
      var f = new File([b], a.getAttribute('download'), { type: 'image/png' });
      if (navigator.canShare({ files: [f] })) return navigator.share({ files: [f], title: a.getAttribute('download') });
      var u = URL.createObjectURL(b), t = document.createElement('a'); t.href = u; t.download = f.name; document.body.appendChild(t); t.click(); t.remove();
    }).catch(function () { location.href = a.href; });
  });
})();
</script>
<?php foreach ($flash as [$t, $m]): ?><div class="sl-msg"><div class="flash <?= e($t) ?>"><?= e($m) ?></div></div><?php endforeach; ?>
<div class="sl-wrap"><div class="slip">
<?php foreach (slip_lines($d) as [$t, $a, $b]):
    if ($t === 'line') echo '<div class="hr"></div>';
    elseif ($t === 'bold') echo '<div class="c b big">' . e($a) . '</div>';
    elseif ($t === 'center') echo '<div class="c muted2">' . e($a) . '</div>';
    else echo '<div class="r' . ($t === 'rowb' ? ' b' : '') . '"><span>' . e($a) . '</span><span>' . e($b) . '</span></div>';
endforeach; ?>
</div></div>
<?php if (get('print') === '1'): ?><script>window.addEventListener('load', function () { setTimeout(function () { window.print(); }, 300); });</script><?php endif; ?>
<?= ui_guard() ?>
</body></html>
