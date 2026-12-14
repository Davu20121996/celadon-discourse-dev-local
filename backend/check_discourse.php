<?php
require __DIR__.'/vendor/autoload.php';
$app = require_once __DIR__.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$conn = \App\Models\ServiceConnection::find('discourse_miniapp');
if ($conn) {
    echo "=== discourse_miniapp ===\n";
    echo "base_url: " . $conn->base_url . "\n";
    $creds = $conn->credentials;
    echo "api_key: " . (isset($creds['api_key']) ? substr($creds['api_key'],0,12).'...' : 'NOT SET') . "\n";
    echo "api_username: " . ($creds['api_username'] ?? 'NOT SET') . "\n";
    echo "category_version: " . ($creds['category_version'] ?? 'NOT SET') . "\n";
    echo "categories: " . json_encode($creds['categories'] ?? [], JSON_UNESCAPED_UNICODE) . "\n";
} else {
    echo "No discourse_miniapp connection\n";
}

$disc = \App\Models\ServiceConnection::find('discourse');
if ($disc) {
    echo "\n=== discourse ===\n";
    echo "base_url: " . $disc->base_url . "\n";
    $dc = $disc->credentials;
    echo "api_key: " . (isset($dc['api_key']) ? substr($dc['api_key'],0,12).'...' : 'NOT SET') . "\n";
    echo "api_username: " . ($dc['api_username'] ?? 'NOT SET') . "\n";
} else {
    echo "No discourse connection\n";
}
