<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/bootstrap.php';

if (!FaoximaPay\Config::installed()) {
    fwrite(STDERR, "Connector is not installed.\n");
    exit(1);
}

$sent = FaoximaPay\Notifier::deliverDue(50);
fwrite(STDOUT, 'Notifications attempted: ' . $sent . "\n");
