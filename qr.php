<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';

$permRegNo = trim((string) ($_GET['reg'] ?? ''));
$sig = trim((string) ($_GET['sig'] ?? ''));

if ($permRegNo === '' || $sig === '') {
    http_response_code(400);
    exit('Invalid QR request.');
}

$pdo = riit_db();
$stmt = $pdo->prepare('SELECT roll_no FROM student_registrations WHERE permanent_reg_no = ? LIMIT 1');
$stmt->execute([$permRegNo]);
$rollNo = (string) ($stmt->fetchColumn() ?: '');

if ($rollNo === '' || !hash_equals(riit_slip_signature($permRegNo, $rollNo), $sig)) {
    http_response_code(403);
    exit('Invalid verification signature.');
}

$verifyUrl = riit_slip_verify_url($permRegNo, $rollNo);
$cacheDir = __DIR__ . '/uploads/qr';
if (!is_dir($cacheDir)) {
    mkdir($cacheDir, 0755, true);
}
$cacheFile = $cacheDir . '/' . hash('sha256', $verifyUrl) . '.png';

if (is_file($cacheFile) && filesize($cacheFile) > 200) {
    header('Content-Type: image/png');
    header('Cache-Control: public, max-age=86400');
    header('X-Content-Type-Options: nosniff');
    readfile($cacheFile);
    exit;
}

if (function_exists('curl_init')) {
    $qrApi = 'https://api.qrserver.com/v1/create-qr-code/?size=220x220&margin=6&ecc=M&data=' . rawurlencode($verifyUrl);
    $ch = curl_init($qrApi);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_FOLLOWLOCATION => true,
    ]);
    $png = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if (is_string($png) && $http === 200 && str_starts_with($png, "\x89PNG")) {
        file_put_contents($cacheFile, $png);
        header('Content-Type: image/png');
        header('Cache-Control: public, max-age=86400');
        header('X-Content-Type-Options: nosniff');
        echo $png;
        exit;
    }
}

// Clean offline fallback SVG badge (no broken image if server has no internet)
header('Content-Type: image/svg+xml; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
$hash = hash('sha256', $verifyUrl);
$cells = '';
for ($r = 0; $r < 11; $r++) {
    for ($c = 0; $c < 11; $c++) {
        $isFinder = ($r < 3 && $c < 3) || ($r < 3 && $c > 7) || ($r > 7 && $c < 3);
        $bit = hexdec($hash[($r * 11 + $c) % 64]) % 2 === 1;
        if ($isFinder || $bit) {
            $x = 12 + ($c * 14);
            $y = 12 + ($r * 14);
            $cells .= "<rect x=\"{$x}\" y=\"{$y}\" width=\"12\" height=\"12\" rx=\"2\" fill=\"#091c38\"/>";
        }
    }
}
$codeEsc = e($permRegNo);
echo <<<SVG
<?xml version="1.0" encoding="UTF-8"?>
<svg xmlns="http://www.w3.org/2000/svg" width="180" height="198" viewBox="0 0 180 198">
  <rect width="180" height="198" rx="10" fill="#ffffff" stroke="#cbd5e1" stroke-width="2"/>
  {$cells}
  <text x="90" y="186" text-anchor="middle" font-family="monospace" font-size="9.5" font-weight="700" fill="#0f766e">{$codeEsc}</text>
</svg>
SVG;
