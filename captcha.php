<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';

riit_start_session();

if (isset($_GET['refresh']) || empty($_SESSION['riit_captcha'])) {
    $code = riit_generate_captcha();
} else {
    $code = (string) $_SESSION['riit_captcha'];
}

header('Content-Type: image/svg+xml; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

$width = 148;
$height = 48;
$colors = ['#0f2952', '#1e3a8a', '#0f766e', '#1d4ed8', '#1f2937', '#7c2d12'];

$lines = '';
for ($i = 0; $i < 5; $i++) {
    $x1 = random_int(0, $width);
    $y1 = random_int(0, $height);
    $x2 = random_int(0, $width);
    $y2 = random_int(0, $height);
    $alpha = number_format(random_int(12, 26) / 100, 2);
    $lines .= "<line x1=\"{$x1}\" y1=\"{$y1}\" x2=\"{$x2}\" y2=\"{$y2}\" stroke=\"rgba(71,85,105,{$alpha})\" stroke-width=\"1.1\" />";
}

$dots = '';
for ($i = 0; $i < 22; $i++) {
    $cx = random_int(3, $width - 3);
    $cy = random_int(3, $height - 3);
    $alpha = number_format(random_int(14, 30) / 100, 2);
    $dots .= "<circle cx=\"{$cx}\" cy=\"{$cy}\" r=\"0.9\" fill=\"rgba(51,65,85,{$alpha})\" />";
}

$charsSvg = '';
$len = strlen($code);
$padX = 14;
$step = ($width - ($padX * 2)) / max($len, 1);

for ($i = 0; $i < $len; $i++) {
    $ch = e($code[$i]);
    $x = round($padX + ($step * $i) + ($step / 2) + random_int(-1, 1), 1);
    $y = round(($height / 2) + 6 + random_int(-2, 3), 1);
    $angle = random_int(-16, 16);
    $size = random_int(19, 22);
    $color = $colors[random_int(0, count($colors) - 1)];
    $charsSvg .= "<text x=\"{$x}\" y=\"{$y}\" text-anchor=\"middle\" font-family=\"Verdana, Arial, sans-serif\" font-size=\"{$size}\" font-weight=\"700\" fill=\"{$color}\" transform=\"rotate({$angle} {$x} {$y})\">{$ch}</text>";
}

echo <<<SVG
<?xml version="1.0" encoding="UTF-8"?>
<svg xmlns="http://www.w3.org/2000/svg" width="{$width}" height="{$height}" viewBox="0 0 {$width} {$height}" role="img" aria-label="Security verification code">
  <defs>
    <linearGradient id="bg" x1="0%" y1="0%" x2="100%" y2="100%">
      <stop offset="0%" stop-color="#f6f8fb"/>
      <stop offset="100%" stop-color="#e9eff6"/>
    </linearGradient>
  </defs>
  <rect width="{$width}" height="{$height}" fill="url(#bg)"/>
  {$lines}
  {$dots}
  {$charsSvg}
  <path d="M6 27 Q 48 16, 76 28 T 142 21" fill="none" stroke="rgba(15,41,82,0.16)" stroke-width="1.15"/>
</svg>
SVG;
