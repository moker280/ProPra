<?php

declare(strict_types=1);

return [
    'db' => [
        'host' => 'хост',
        'port' => 'порт',
        'name' => 'назв_БД',
        'user' => 'ник',
        'pass' => 'пароль',
        'charset' => 'utf8mb4',
        'tls' => [
            'enabled' => false,
            'ca' => '',
            'verify' => false,
        ],
    ],
    'app' => [
        'timezone' => 'Europe/Moscow',
        'idle_seconds' => 1800,
        'demo_mode' => true,
        'captcha_order' => [1, 2, 3, 4],
    ],
    'security' => [
        'otp_ttl' => 300,
        'max_attempts' => 3,
        'lock_seconds' => 3600,
        'password_days' => 90,
        'data_key' => '0000000000000000000000000000000000000000000000000000000000000000',
        'api_token' => 'REPLACE_WITH_RANDOM_API_TOKEN',
    ],
    'pdf' => [
        'font' => '',
        'fonts' => [
            'fonts/DejaVuSans.ttf',
            'fonts/LiberationSans-Regular.ttf',
            'fonts/arial.ttf',
            '/usr/share/fonts/dejavu/DejaVuSans.ttf',
            '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
            '/usr/share/fonts/TTF/DejaVuSans.ttf',
            '/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf',
            'C:/Windows/Fonts/arial.ttf',
        ],
    ],
];
