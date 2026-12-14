<?php
define('LARAVEL_START', microtime(true));
require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

$conn = App\Models\ServiceConnection::find('discourse');
if ($conn) {
    $c = $conn->credentials;
    echo 'discourse base_url=' . $conn->base_url . "\n";
    echo 'api_key=' . (isset($c['api_key']) ? substr($c['api_key'], 0, 16).'...' : 'NOT SET') . "\n";
    echo 'api_username=' . ($c['api_username'] ?? 'NOT SET') . "\n";
} else {
    echo "discourse: not found\n";
}

$conn2 = App\Models\ServiceConnection::find('discourse_miniapp');
if ($conn2) {
    $c2 = $conn2->credentials;
    echo 'miniapp base_url=' . $conn2->base_url . "\n";
    echo 'miniapp api_key=' . (isset($c2['api_key']) ? substr($c2['api_key'], 0, 16).'...' : 'NOT SET') . "\n";
    echo 'miniapp api_username=' . ($c2['api_username'] ?? 'NOT SET') . "\n";
    echo 'category_version=' . ($c2['category_version'] ?? 'NOT SET') . "\n";
    echo 'categories=' . json_encode($c2['categories'] ?? [], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
} else {
    echo "discourse_miniapp: not found\n";
}
