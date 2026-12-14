<?php

return [
    'installed' => false,
    'app' => [
        'secret' => 'generated-by-the-installer',
    ],
    'public' => [
        'origin' => 'https://pay.example.com',
        'prefix' => '',
    ],
    'db' => [
        'host' => 'localhost',
        'port' => 3306,
        'name' => 'cpaneluser_fxpay',
        'user' => 'cpaneluser_fxpay',
        'pass' => 'database-password',
    ],
    'admin' => [
        'username' => 'admin',
        'password_hash' => '',
        'session_version' => 1,
    ],
    'connector' => [
        'key_hash' => '',
        'key_hint' => '',
    ],
    'notifications' => [
        'enabled' => true,
        'secret' => '',
    ],
    'sandbox' => [
        'currencies' => ['IRR'],
        'ttl_minutes' => 30,
        'next_create' => 'normal',
        'wrong_amount' => false,
    ],
];
