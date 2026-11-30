<?php

declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'db.php';

try {
    $pdo = db();
} catch (mysqli_sql_exception $e) {
    $errorCode = $e->getCode();
    if ($errorCode === 1045) {
        fwrite(STDERR, "MySQL rejected the configured account. Check MYSQL_USER and MYSQL_PASSWORD in the project .env file, and confirm the account has access to MYSQL_DATABASE.\n");
    } else {
        fwrite(STDERR, "Could not connect to MySQL. Check MYSQL_HOST, MYSQL_PORT, MYSQL_USER, MYSQL_PASSWORD, and MYSQL_DATABASE in .env.\n");
    }
    exit(1);
}
$migrationDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'server' . DIRECTORY_SEPARATOR . 'migrations';
$files = glob($migrationDir . DIRECTORY_SEPARATOR . '*.sql');
sort($files);

foreach ($files as $file) {
    $sql = file_get_contents($file);
    if ($sql === false) continue;
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
        if ($statement !== '') {
            try {
                $pdo->exec($statement);
            } catch (mysqli_sql_exception $e) {
                $code = $e->getCode();
                if (!in_array($code, [1060, 1061], true)) throw $e;
            }
        }
    }
    echo basename($file) . " applied\n";
}
