<?php

declare(strict_types=1);

// Секретный параметр берётся из окружения; без него модуль не запускается.
$secret = static function (string $name, int $length): string {
    $value = (string) getenv($name);
    if (strlen($value) < $length || trim($value, '0') === '') {
        throw new RuntimeException('Не задан параметр окружения ' . $name);
    }

    return $value;
};

return [
    'db' => [
        'host' => getenv('REPAIR_DB_HOST') ?: '127.0.0.1',
        'port' => getenv('REPAIR_DB_PORT') ?: '3306',
        'name' => getenv('REPAIR_DB_NAME') ?: 'repair',
        'user' => getenv('REPAIR_DB_USER') ?: 'repair_app',
        'pass' => $secret('REPAIR_DB_PASS', 12),
        'charset' => 'utf8mb4',
        'tls' => [
            'enabled' => true,
            'ca' => getenv('REPAIR_DB_CA') ?: '',
            'verify' => true,
        ],
    ],
    'app' => [
        'timezone' => 'Asia/Novokuznetsk',
        'idle_seconds' => 1800,
        'demo_mode' => false,
        'captcha_order' => [1, 2, 3, 4],
    ],
    'security' => [
        'otp_ttl' => 300,
        'otp_key' => $secret('REPAIR_OTP_KEY', 64),
        'resend_seconds' => 60,
        'max_attempts' => 3,
        'lock_seconds' => 3600,
        'password_days' => 90,
        'data_key' => $secret('REPAIR_DATA_KEY', 64),
        'api_token' => $secret('REPAIR_API_TOKEN', 32),
    ],
    'mail' => [
        'host' => getenv('REPAIR_SMTP_HOST') ?: '127.0.0.1',
        'port' => (int) (getenv('REPAIR_SMTP_PORT') ?: 25),
        'from' => getenv('REPAIR_SMTP_FROM') ?: 'repair@localhost',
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
