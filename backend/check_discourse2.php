<?php
// Read encrypted credentials via Laravel's encryption using the app key from .env
$envFile = __DIR__.'/.env';
$lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
$env = [];
foreach ($lines as $line) {
    if (str_starts_with(trim($line), '#')) continue;
    if (!str_contains($line, '=')) continue;
    [$k, $v] = explode('=', $line, 2);
    $env[trim($k)] = trim($v, '"\'');
}

$key = $env['APP_KEY'] ?? '';
echo "APP_KEY: " . (str_starts_with($key, 'base64:') ? 'base64 key found' : 'NOT FOUND') . "\n";
echo "DB: " . ($env['DB_CONNECTION'] ?? 'not set') . "\n";

// Check SQLite directly
$dbPath = __DIR__.'/database/database.sqlite';
if (!file_exists($dbPath)) { echo "SQLite DB not found\n"; exit; }

try {
    $pdo = new PDO('sqlite:'.$dbPath);
    $rows = $pdo->query("SELECT service, base_url, credentials FROM service_connections WHERE service LIKE '%discourse%'")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        echo "\n=== " . $row['service'] . " ===\n";
        echo "base_url: " . $row['base_url'] . "\n";
        echo "credentials (raw, first 100): " . substr($row['credentials'], 0, 100) . "\n";
    }
} catch (Exception $e) {
    echo "PDO error: " . $e->getMessage() . "\n";
}
