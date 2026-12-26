<?php
declare(strict_types=1);

define('RIIT_CMS', true);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

try {
    require_once __DIR__ . '/config/db.php';
    $pdo = riit_db();
    $ok = ((int) $pdo->query('SELECT 1')->fetchColumn()) === 1;
    http_response_code($ok ? 200 : 503);
    echo json_encode([
        'status' => $ok ? 'ok' : 'error',
        'db' => $ok ? 'connected' : 'unreachable',
        'php' => PHP_VERSION,
        'time' => gmdate('c'),
    ]);
} catch (Throwable $e) {
    http_response_code(503);
    echo json_encode([
        'status' => 'error',
        'db' => 'error',
    ]);
}
