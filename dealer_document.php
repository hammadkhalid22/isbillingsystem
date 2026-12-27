<?php
require __DIR__ . '/lib.php';
require_login();
require_admin();

$dealerId = (int)get('id', '0');
$side = get('side');
if ($dealerId <= 0 || !in_array($side, ['front', 'back'], true)) {
    http_response_code(404);
    exit;
}

$column = $side === 'front' ? 'cnic_front_image' : 'cnic_back_image';
$dealer = one("SELECT {$column} AS document_path FROM dealers WHERE id = ?", [$dealerId]);
$relative = (string)($dealer['document_path'] ?? '');
if (!preg_match('~^uploads/dealers/[A-Za-z0-9._-]+\.(?:jpe?g|png|webp)$~i', $relative)) {
    http_response_code(404);
    exit;
}

$base = realpath(__DIR__ . '/uploads/dealers');
$path = realpath(__DIR__ . '/' . $relative);
if ($base === false || $path === false || !str_starts_with($path, $base . DIRECTORY_SEPARATOR) || !is_file($path)) {
    http_response_code(404);
    exit;
}

$mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
    http_response_code(404);
    exit;
}

session_write_close();
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($path));
header('Content-Disposition: inline');
header('Cache-Control: private, no-store, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
readfile($path);
