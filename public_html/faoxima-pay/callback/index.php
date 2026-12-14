<?php
declare(strict_types=1);

ini_set('display_errors', '0');

$appDir = null;
$candidates = [dirname(__DIR__, 3) . '/faoxima-pay-app', dirname(__DIR__, 4) . '/faoxima-pay-app'];
$home = getenv('HOME');
if (is_string($home) && $home !== '') {
    $candidates[] = rtrim($home, '/') . '/faoxima-pay-app';
}
foreach ($candidates as $candidate) {
    if (is_file($candidate . '/bootstrap.php')) {
        $appDir = $candidate;
        break;
    }
}

if ($appDir === null || PHP_VERSION_ID < 80100) {
    http_response_code(503);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo '{"error":{"code":"not_installed","message":"The payment connector is not installed correctly."}}';
    exit;
}

require $appDir . '/bootstrap.php';
(new FaoximaPay\Api())->callback();
