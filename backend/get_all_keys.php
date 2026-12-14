<?php
define('LARAVEL_START', microtime(true));
require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

$all = App\Models\ServiceConnection::all();
foreach ($all as $conn) {
    echo "=== " . $conn->service . " ===\n";
    echo "base_url: " . $conn->base_url . "\n";
    $c = $conn->credentials;
    foreach ($c as $k => $v) {
        if (is_string($v) && strlen($v) > 20) {
            echo "$k: " . substr($v, 0, 20) . "...(len=" . strlen($v) . ")\n";
        } else {
            echo "$k: " . json_encode($v) . "\n";
        }
    }
    echo "\n";
}
