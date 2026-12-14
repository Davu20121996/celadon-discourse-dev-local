<?php
define('LARAVEL_START', microtime(true));
require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

$conn = App\Models\ServiceConnection::find('discourse');
if ($conn) {
    $c = $conn->credentials;
    echo $c['api_key'] . '|' . $c['api_username'] . "\n";
}
