<?php
/* WhatsApp slip image designs (GD). Style: classic (thermal) | modern | success | dark
 * Sab 2x par bana kar 1080px par chhota kiya jata hai — is se text aur kinare smooth aate hain. */

const SLIP_STYLES = [
    'classic' => 'Classic thermal (black & white)',
    'modern'  => 'Modern teal card',
    'success' => 'Green ticket (big amount)',
    'dark'    => 'Dark premium (navy & gold)',
];

function slip_style_png(array $d, string $style): ?string {
    if (!function_exists('imagecreatetruecolor') || !function_exists('imagettftext')) return null;
    $F = __DIR__ . '/assets/fonts/DejaVuSans.ttf';
    $FB = __DIR__ . '/assets/fonts/DejaVuSans-Bold.ttf';
    if (!is_file($F) || !is_file($FB)) return null;
    $S = 2; $W = 1080;                           // final width 1080px, draw at 2x
    $draw = fn(SlipDraw $G, int $H) => match ($style) {
        'success' => slip_draw_success($G, $d, $W, $H),
        'dark' => slip_draw_dark($G, $d, $W, $H),
        default => slip_draw_modern($G, $d, $W, $H),
    };
    // pehli dafa sirf height naapo, phir sahi height par dobara banao
    $tmp = imagecreatetruecolor($W * $S, 3200 * $S);
    $H = $draw(new SlipDraw($tmp, $S, $F, $FB), 3200);
    imagedestroy($tmp);
    $im = imagecreatetruecolor($W * $S, $H * $S);
    imagealphablending($im, true);
    $draw(new SlipDraw($im, $S, $F, $FB), $H);
    $out = imagecreatetruecolor($W, $H);
    imagecopyresampled($out, $im, 0, 0, 0, 0, $W, $H, $W * $S, $H * $S);
    imagedestroy($im);
    ob_start(); imagepng($out, null, 6); imagedestroy($out);
    return ob_get_clean();
}

/** Chhota drawing helper — sab coordinates 1x mein, andar $S se multiply */
final class SlipDraw {
    public function __construct(public $im, public int $S, public string $F, public string $FB) {}
    public function c(string $hex, int $alpha = 0) {
        $h = ltrim($hex, '#');
        return imagecolorallocatealpha($this->im, hexdec(substr($h, 0, 2)), hexdec(substr($h, 2, 2)), hexdec(substr($h, 4, 2)), $alpha);
    }
    public function rect($x1, $y1, $x2, $y2, string $col): void { imagefilledrectangle($this->im, (int)($x1 * $this->S), (int)($y1 * $this->S), (int)($x2 * $this->S) - 1, (int)($y2 * $this->S) - 1, $this->c($col)); }
    public function rrect($x1, $y1, $x2, $y2, $r, string $col, int $alpha = 0): void {
        $S = $this->S; $c = $this->c($col, $alpha);
        [$x1, $y1, $x2, $y2, $r] = [(int)($x1 * $S), (int)($y1 * $S), (int)($x2 * $S), (int)($y2 * $S), (int)($r * $S)];
        imagefilledrectangle($this->im, $x1 + $r, $y1, $x2 - $r - 1, $y2 - 1, $c);
        imagefilledrectangle($this->im, $x1, $y1 + $r, $x1 + $r - 1, $y2 - $r - 1, $c);
        imagefilledrectangle($this->im, $x2 - $r, $y1 + $r, $x2 - 1, $y2 - $r - 1, $c);
        foreach ([[$x1 + $r, $y1 + $r, 180], [$x2 - $r, $y1 + $r, 270], [$x2 - $r, $y2 - $r, 0], [$x1 + $r, $y2 - $r, 90]] as [$cx, $cy, $a])
            imagefilledarc($this->im, $cx, $cy, 2 * $r, 2 * $r, $a, $a + 90, $c, IMG_ARC_PIE);
    }
    /** Upar se neeche gradient (sirf upar ke kone gol) */
    public function gradTop($x1, $y1, $x2, $y2, $r, string $a, string $b): void {
        $S = $this->S;
        [$ar, $ag, $ab] = sscanf(ltrim($a, '#'), '%02x%02x%02x'); [$br, $bg, $bb] = sscanf(ltrim($b, '#'), '%02x%02x%02x');
        $X1 = (int)($x1 * $S); $X2 = (int)($x2 * $S); $Y1 = (int)($y1 * $S); $Y2 = (int)($y2 * $S); $R = (int)($r * $S);
        for ($x = $X1; $x < $X2; $x++) {
            $t = ($x - $X1) / max(1, $X2 - $X1);
            $col = imagecolorallocate($this->im, (int)($ar + ($br - $ar) * $t), (int)($ag + ($bg - $ag) * $t), (int)($ab + ($bb - $ab) * $t));
            $top = $Y1;
            if ($x < $X1 + $R) { $dx = $X1 + $R - $x; $top = $Y1 + $R - (int)sqrt(max(0, $R * $R - $dx * $dx)); }
            elseif ($x >= $X2 - $R) { $dx = $x - ($X2 - $R) + 1; $top = $Y1 + $R - (int)sqrt(max(0, $R * $R - $dx * $dx)); }
            imageline($this->im, $x, $top, $x, $Y2 - 1, $col);
        }
    }
    public function circle($cx, $cy, $r, string $col, int $alpha = 0): void { imagefilledellipse($this->im, (int)($cx * $this->S), (int)($cy * $this->S), (int)(2 * $r * $this->S), (int)(2 * $r * $this->S), $this->c($col, $alpha)); }
    public function line($x1, $y1, $x2, $y2, string $col, $th = 2): void {
        imagesetthickness($this->im, (int)max(1, $th * $this->S));
        imageline($this->im, (int)($x1 * $this->S), (int)($y1 * $this->S), (int)($x2 * $this->S), (int)($y2 * $this->S), $this->c($col));
        imagesetthickness($this->im, 1);
    }
    public function dashed($x1, $x2, $y, string $col, $dash = 14, $gap = 10, $th = 2): void { for ($x = $x1; $x < $x2; $x += $dash + $gap) $this->rect($x, $y, min($x + $dash, $x2), $y + $th, $col); }
    public function w(string $t, $size, bool $bold = false): float { $b = imagettfbbox($size * $this->S, 0, $bold ? $this->FB : $this->F, $t); return ($b[2] - $b[0]) / $this->S; }
    public function fit(string $t, $size, bool $bold, $max): string { while ($t !== '' && $this->w($t, $size, $bold) > $max) $t = mb_substr($t, 0, -1); return $t; }
    /** Text: $align = l | c | r ; $x = left / center / right edge. $y = baseline */
    public function text(string $t, $x, $y, $size, string $col, bool $bold = false, string $align = 'l', $max = 0): float {
        if ($max > 0 && $this->w($t, $size, $bold) > $max) $t = rtrim($this->fit($t, $size, $bold, $max - $this->w('…', $size, $bold))) . '…';
        $w = $this->w($t, $size, $bold);
        $X = $align === 'c' ? $x - $w / 2 : ($align === 'r' ? $x - $w : $x);
        imagettftext($this->im, $size * $this->S, 0, (int)($X * $this->S), (int)($y * $this->S), $this->c($col), $bold ? $this->FB : $this->F, $t);
        return $w;
    }
    /** Size chhota karo jab tak $max mein fit na ho */
    public function shrink(string $t, $size, bool $bold, $max, $min = 14) { while ($size > $min && $this->w($t, $size, $bold) > $max) $size -= 1; return $size; }
    public function check($cx, $cy, $s, string $col, $th): void { $this->line($cx - $s * .45, $cy + $s * .02, $cx - $s * .12, $cy + $s * .33, $col, $th); $this->line($cx - $s * .12, $cy + $s * .33, $cx + $s * .48, $cy - $s * .3, $col, $th); }
}

function slip_money(array $d, $n): string { return $d['cur'] . ' ' . money($n); }
/** Status pill: [text, color] */
function slip_status(array $d): array {
    if ($d['received'] !== null) {
        if ($d['pending'] < -0.5) return ['ADVANCE ' . slip_money($d, -$d['pending']), '#2563eb'];
        return $d['pending'] <= 0.5 ? ['PAID', '#16a34a'] : ['BALANCE ' . slip_money($d, $d['pending']), '#dc2626'];
    }
    return $d['total'] > 0.5 ? ['PAYMENT DUE', '#dc2626'] : ['CLEAR', '#16a34a'];
}
function slip_info_rows(array $d): array {
    $r = [['Customer', $d['customer']]];
    if ($d['user_id'] !== '') $r[] = ['User ID', $d['user_id']];
    $r[] = ['Phone', $d['phone']];
    $r[] = ['Package', $d['package']];
    $r[] = ['Expiry', $d['expiry']];
    if ($d['received'] !== null && $d['method']) $r[] = ['Method', $d['method']];
    return $r;
}
function slip_sum_rows(array $d): array {
    return [
        $d['pending'] < -0.5 ? ['Advance (credit)', slip_money($d, -$d['pending'])] : ['Pending Payment', slip_money($d, max(0, $d['pending']))],
        ['Next Month', slip_money($d, $d['next'])],
    ];
}

/* ------------------------------------------------------------ 2. Modern teal card */
function slip_draw_modern(SlipDraw $G, array $d, int $W, int $H): int {
    $bg = '#e9f1f3'; $ink = '#0f172a'; $mut = '#64748b'; $line = '#e2e8f0'; $teal = '#0f766e';
    $G->rect(0, 0, $W, $H, $bg);
    $L = 48; $R = $W - 48; $pad = 52;
    $G->rrect($L, 48, $R, $H - 48, 34, '#ffffff');
    $G->gradTop($L, 48, $R, 318, 34, '#0f766e', '#0e7490');
    $G->circle($R - 90, 90, 150, '#ffffff', 112); $G->circle($R - 20, 260, 90, '#ffffff', 118);
    $sz = $G->shrink(strtoupper($d['company']), 46, true, $R - $L - 2 * $pad);
    $G->text(strtoupper($d['company']), $L + $pad, 140, $sz, '#ffffff', true);
    $y = 186;
    if ($d['company_address']) { $G->text($d['company_address'], $L + $pad, $y, 22, '#d5f5f1', false, 'l', $R - $L - 2 * $pad); $y += 36; }
    if ($d['company_phone']) $G->text('☎  ' . $d['company_phone'], $L + $pad, $y, 22, '#d5f5f1');
    // title pill
    $tw = $G->w($d['title'], 22, true);
    $G->rrect($L + $pad, 252, $L + $pad + $tw + 48, 300, 24, '#ffffff', 0);
    $G->text($d['title'], $L + $pad + 24, 285, 22, $teal, true);
    // no + date
    $y = 384;
    $G->text($d['received'] !== null ? 'Receipt No' : 'Slip No', $L + $pad, $y, 20, $mut);
    $G->text('Date', $R - $pad, $y, 20, $mut, false, 'r');
    $G->text($d['no'], $L + $pad, $y + 42, 30, $ink, true);
    $G->text($d['date'], $R - $pad, $y + 42, 28, $ink, true, 'r');
    $y += 82; $G->rect($L + $pad, $y, $R - $pad, $y + 2, $line);
    // customer grid (2 columns)
    $y += 56; $colW = ($R - $L - 2 * $pad) / 2;
    $rows = slip_info_rows($d);
    foreach (array_merge([[array_shift($rows)]], array_chunk($rows, 2)) as $pair) {
        foreach ($pair as $i => [$k, $v]) {
            $x = $L + $pad + $i * $colW;
            $G->text(strtoupper($k), $x, $y, 18, $mut, true);
            $G->text($v, $x, $y + 42, $k === 'Customer' ? 32 : 29, $ink, $k === 'Customer', 'l', count($pair) === 1 ? 2 * $colW : $colW - 24);
        }
        $y += 100;
    }
    // received block
    if ($d['received'] !== null) {
        $G->rrect($L + $pad, $y, $R - $pad, $y + 128, 22, '#ecfdf5');
        $G->circle($L + $pad + 64, $y + 64, 34, '#16a34a');
        $G->check($L + $pad + 64, $y + 64, 34, '#ffffff', 6);
        $G->text('Amount Received', $L + $pad + 122, $y + 54, 22, '#15803d', true);
        $G->text($d['by'] ? 'by ' . $d['by'] : 'Thank you!', $L + $pad + 122, $y + 94, 20, '#4d7c6b', false, 'l', 360);
        $G->text(slip_money($d, $d['received']), $R - $pad - 28, $y + 84, 44, '#15803d', true, 'r');
        $y += 196;
    } else $y += 24;
    // summary
    foreach (slip_sum_rows($d) as [$k, $v]) {
        $G->text($k, $L + $pad, $y, 27, '#334155');
        $G->text($v, $R - $pad, $y, 27, $ink, true, 'r');
        $y += 58;
    }
    $y -= 10; $G->dashed($L + $pad, $R - $pad, $y, '#cbd5e1');
    $y += 30;
    $G->rrect($L + $pad, $y, $R - $pad, $y + 120, 22, '#f0fdfa');
    $G->text('Total Payment', $L + $pad + 32, $y + 74, 30, $teal, true);
    $G->text(slip_money($d, $d['total']), $R - $pad - 32, $y + 80, 46, $teal, true, 'r');
    $y += 170;
    [$st, $sc] = slip_status($d);
    $sw = $G->w($st, 22, true);
    $G->rrect($W / 2 - $sw / 2 - 30, $y, $W / 2 + $sw / 2 + 30, $y + 54, 27, $sc);
    $G->text($st, $W / 2, $y + 37, 22, '#ffffff', true, 'c');
    $y += 100;
    if ($d['footer'] !== '') { $G->text($d['footer'], $W / 2, $y, 23, $mut, false, 'c', $R - $L - 2 * $pad); $y += 40; }
    return (int)$y + 60;
}

/* ------------------------------------------------------------ 3. Green ticket (big amount) */
function slip_draw_success(SlipDraw $G, array $d, int $W, int $H): int {
    $paid = $d['received'] !== null;
    $acc = $paid ? '#16a34a' : '#ea580c'; $soft = $paid ? '#dcfce7' : '#ffedd5';
    $bg = $paid ? '#16a34a' : '#ea580c';
    $ink = '#111827'; $mut = '#6b7280';
    $G->rect(0, 0, $W, $H, $bg);
    $G->circle(110, 120, 220, '#ffffff', 115); $G->circle($W - 60, 420, 160, '#ffffff', 118);
    $L = 70; $R = $W - 70; $pad = 56;
    $G->rrect($L, 170, $R, $H - 70, 36, '#ffffff');
    // icon
    $G->circle($W / 2, 170, 92, '#ffffff');
    $G->circle($W / 2, 170, 74, $acc);
    if ($paid) $G->check($W / 2, 170, 74, '#ffffff', 11);
    else $G->text('!', $W / 2, 205, 74, '#ffffff', true, 'c');
    $y = 330;
    $G->text($paid ? 'Payment Received' : 'Bill Due', $W / 2, $y, 34, $ink, true, 'c');
    $amt = slip_money($d, $paid ? $d['received'] : $d['total']);
    $G->text($amt, $W / 2, $y + 108, $G->shrink($amt, 76, true, $R - $L - 80), $acc, true, 'c');
    $G->text($d['date'] . '  ·  ' . $d['no'], $W / 2, $y + 164, 22, $mut, false, 'c');
    $sz = $G->shrink($d['company'], 26, true, $R - $L - 2 * $pad);
    $G->text($d['company'], $W / 2, $y + 214, $sz, '#374151', true, 'c');
    // ticket notches + dashed
    $y += 268;
    $G->circle($L, $y, 30, $bg); $G->circle($R, $y, 30, $bg);
    $G->dashed($L + 46, $R - 46, $y - 1, '#d1d5db', 16, 12, 3);
    $y += 74;
    foreach (slip_info_rows($d) as [$k, $v]) {
        $G->text($k, $L + $pad, $y, 26, $mut);
        $G->text($v, $R - $pad, $y, 27, $ink, $k === 'Customer', 'r', ($R - $L) - 2 * $pad - 220);
        $y += 56;
    }
    $y += 6; $G->rect($L + $pad, $y - 30, $R - $pad, $y - 28, '#e5e7eb'); $y += 30;
    foreach (slip_sum_rows($d) as [$k, $v]) {
        $G->text($k, $L + $pad, $y, 26, $mut);
        $G->text($v, $R - $pad, $y, 27, $ink, true, 'r');
        $y += 56;
    }
    $G->rrect($L + $pad - 16, $y - 18, $R - $pad + 16, $y + 82, 20, $soft);
    $G->text('Total Payment', $L + $pad + 10, $y + 46, 29, $ink, true);
    $G->text(slip_money($d, $d['total']), $R - $pad - 10, $y + 48, 38, $acc, true, 'r');
    $y += 140;
    [$st, $sc] = slip_status($d);
    $G->text($st, $W / 2, $y, 23, $sc, true, 'c');
    $y += 50;
    $contact = trim(($d['company_phone'] ? '☎ ' . $d['company_phone'] : '') . ($d['company_address'] ? '   ' . $d['company_address'] : ''));
    if ($contact !== '') { $G->text($contact, $W / 2, $y, 20, $mut, false, 'c', $R - $L - 2 * $pad); $y += 40; }
    if ($d['footer'] !== '') { $G->text($d['footer'], $W / 2, $y, 22, '#374151', false, 'c', $R - $L - 2 * $pad); $y += 40; }
    return (int)$y + 90;
}

/* ------------------------------------------------------------ 4. Dark premium (navy & gold) */
function slip_draw_dark(SlipDraw $G, array $d, int $W, int $H): int {
    $bg = '#0b1f33'; $card = '#12304d'; $gold = '#f5b942'; $wh = '#f8fafc'; $mut = '#94a3b8'; $ln = '#1e4468';
    $G->rect(0, 0, $W, $H, $bg);
    $G->circle($W - 80, 60, 260, $gold, 122); $G->circle(40, 900, 200, '#38bdf8', 124);
    $L = 64; $R = $W - 64;
    $y = 120;
    $sz = $G->shrink(strtoupper($d['company']), 44, true, $R - $L);
    $G->text(strtoupper($d['company']), $L, $y, $sz, $gold, true);
    $y += 46;
    $sub = trim(($d['company_address'] ?: '') . ($d['company_phone'] ? ($d['company_address'] ? '  ·  ' : '') . '☎ ' . $d['company_phone'] : ''));
    if ($sub !== '') { $G->text($sub, $L, $y, 21, $mut, false, 'l', $R - $L); $y += 20; }
    $y += 40; $G->rect($L, $y, $L + 90, $y + 5, $gold);
    $y += 76;
    $G->text($d['title'], $L, $y, 30, $wh, true);
    $G->text($d['date'], $R, $y, 24, $mut, false, 'r');
    $y += 42; $G->text($d['no'], $L, $y, 24, $gold, true);
    $y += 46;
    // info card
    $rows = slip_info_rows($d);
    $h = count($rows) * 62 + 40;
    $G->rrect($L, $y, $R, $y + $h, 26, $card);
    $yy = $y + 62;
    foreach ($rows as $i => [$k, $v]) {
        $G->text($k, $L + 40, $yy, 24, $mut);
        $G->text($v, $R - 40, $yy, 26, $wh, $k === 'Customer', 'r', $R - $L - 300);
        if ($i < count($rows) - 1) $G->rect($L + 40, $yy + 22, $R - 40, $yy + 23, $ln);
        $yy += 62;
    }
    $y += $h + 34;
    if ($d['received'] !== null) {
        $G->rrect($L, $y, $R, $y + 120, 26, '#123d35');
        $G->text('RECEIVED', $L + 40, $y + 52, 20, '#6ee7b7', true);
        $G->text($d['method'] ?: 'Payment', $L + 40, $y + 90, 22, '#a7f3d0');
        $G->text(slip_money($d, $d['received']), $R - 40, $y + 80, 44, '#34d399', true, 'r');
        $y += 176;
    }
    foreach (slip_sum_rows($d) as [$k, $v]) {
        $G->text($k, $L + 8, $y + 10, 26, $mut);
        $G->text($v, $R - 8, $y + 10, 27, $wh, true, 'r');
        $y += 58;
    }
    $y += 6;
    $G->rrect($L, $y, $R, $y + 140, 28, $gold);
    $G->text('TOTAL PAYMENT', $L + 40, $y + 60, 22, '#3b2a05', true);
    [$st] = slip_status($d);
    $G->text($st, $L + 40, $y + 102, 20, '#5b4510', false, 'l', 420);
    $G->text(slip_money($d, $d['total']), $R - 40, $y + 94, 50, '#0b1f33', true, 'r');
    $y += 200;
    if ($d['footer'] !== '') { $G->text($d['footer'], $W / 2, $y, 23, $mut, false, 'c', $R - $L); $y += 44; }
    return (int)$y + 40;
}
