<?php
declare(strict_types=1);

ini_set('display_errors', '0');
header('X-Robots-Tag: noindex, nofollow');

if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><title>PHP قدیمی است</title></head><body style="font:15px/1.9 Tahoma,sans-serif;padding:30px">'
        . '<p>این کانکتور به PHP 8.1 یا بالاتر نیاز دارد. نسخهٔ فعلی: ' . htmlspecialchars(PHP_VERSION, ENT_QUOTES, 'UTF-8') . '. در cPanel بخش <b>Select PHP Version</b> یا <b>MultiPHP Manager</b> نسخه را تغییر دهید.</p></body></html>';
    exit;
}

$appDir = null;
$candidates = [dirname(__DIR__, 2) . '/faoxima-pay-app', dirname(__DIR__, 3) . '/faoxima-pay-app'];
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

if ($appDir === null) {
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><title>faoxima-pay-app پیدا نشد</title></head>'
        . '<body style="background:#1B1B1D;color:#ECEAF3;font:15px/1.9 Tahoma,sans-serif;display:grid;place-items:center;min-height:100vh;margin:0">'
        . '<div style="background:#232327;border:1px solid #36363E;border-radius:14px;padding:26px 30px;max-width:540px">'
        . '<h1 style="font-size:19px;margin:0 0 10px;color:#C4B5FD">پوشهٔ خصوصی faoxima-pay-app پیدا نشد</h1>'
        . '<p>پوشهٔ <code>faoxima-pay-app</code> را در File Manager کنار <code>public_html</code> آپلود کنید، یعنی در <code>/home/USER/faoxima-pay-app</code> و نه داخل public_html. سپس این صفحه را دوباره باز کنید.</p>'
        . '</div></body></html>';
    exit;
}

require $appDir . '/bootstrap.php';
(new FaoximaPay\Web\Installer(str_replace('\\', '/', __DIR__)))->run();
