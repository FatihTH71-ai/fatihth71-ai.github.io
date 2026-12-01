<?php

declare(strict_types=1);

$GLOBALS['internspace_env'] = [];
$envFile = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '.env';
if (is_file($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) continue;
        [$key, $value] = array_map('trim', explode('=', $line, 2));
        $value = trim($value, "\"'");
        $GLOBALS['internspace_env'][$key] = $value;
        if (!array_key_exists($key, $_ENV)) $_ENV[$key] = $value;
    }
}

if (!function_exists('env_value')) {
    function env_value(string $key, mixed $default = null): mixed {
        $value = getenv($key);
        if ($value === false || $value === '') {
            $value = $GLOBALS['internspace_env'][$key] ?? $_ENV[$key] ?? null;
        }
        return $value === false || $value === '' || $value === null ? $default : $value;
    }
}

return [
    'NODE_ENV' => env_value('NODE_ENV', 'development'),
    'APP_URL' => rtrim((string) env_value('APP_URL', 'http://localhost:3000'), '/'),
    'FRONTEND_ORIGIN' => (string) env_value('FRONTEND_ORIGIN', 'http://localhost:3000'),
    'MYSQL_HOST' => (string) env_value('MYSQL_HOST', 'localhost'),
    'MYSQL_PORT' => (int) env_value('MYSQL_PORT', 3306),
    'MYSQL_USER' => (string) env_value('MYSQL_USER', 'bisdigul_internspace'),
    'MYSQL_PASSWORD' => (string) env_value('MYSQL_PASSWORD', ''),
    'MYSQL_DATABASE' => (string) env_value('MYSQL_DATABASE', 'bisdigul_db_internspace'),
    'UPLOAD_DIR' => (string) env_value('UPLOAD_DIR', dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '.private_uploads'),
    'SMTP_HOST' => env_value('SMTP_HOST'),
    'SMTP_PORT' => (int) env_value('SMTP_PORT', 587),
    'SMTP_USER' => env_value('SMTP_USER'),
    'SMTP_PASSWORD' => env_value('SMTP_PASSWORD'),
    'SMTP_FROM' => env_value('SMTP_FROM'),
    'MIDTRANS_SERVER_KEY' => env_value('MIDTRANS_SERVER_KEY'),
    'MIDTRANS_CLIENT_KEY' => env_value('MIDTRANS_CLIENT_KEY'),
    'MIDTRANS_IS_PRODUCTION' => env_value('MIDTRANS_IS_PRODUCTION', 'false') === 'true',
];
