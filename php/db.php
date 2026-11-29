<?php

declare(strict_types=1);

function db(?PDO $override = null): PDO {
    static $pdo;
    if ($override) {
        $pdo = $override;
    }
    if (!isset($pdo)) {
        $config = require __DIR__ . DIRECTORY_SEPARATOR . 'config.php';
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $config['MYSQL_HOST'],
            $config['MYSQL_PORT'],
            $config['MYSQL_DATABASE']
        );
        $pdo = new PDO($dsn, $config['MYSQL_USER'], $config['MYSQL_PASSWORD'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }
    return $pdo;
}
