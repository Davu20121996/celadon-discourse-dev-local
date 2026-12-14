<?php
define('LARAVEL_START', microtime(true));
require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

// Get the interactions key
$interKey = config('services.discourse.interactions_api_key');
$connKey = App\Models\ServiceConnection::settings('discourse')['credentials']['api_key'] ?? null;
$connUser = App\Models\ServiceConnection::settings('discourse')['credentials']['api_username'] ?? null;

echo "interactions_api_key from config: " . (filled($interKey) ? substr($interKey,0,16).'...' : 'EMPTY') . "\n";
echo "discourse connection api_key: " . ($connKey ? substr($connKey,0,16).'...' : 'NOT SET') . "\n";
echo "discourse connection api_username: " . ($connUser ?? 'NOT SET') . "\n";

// Test the key on a public endpoint
$ch = curl_init('https://forum.alnataplus.com/u/user2.json');
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'Api-Key: ' . $connKey,
    'Api-Username: ' . $connUser,
    'Accept: application/json',
]);
$resp = curl_exec($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
echo "Test request HTTP status: $code\n";
$data = json_decode($resp, true);
echo "Response error: " . ($data['error_type'] ?? 'none') . "\n";
if (isset($data['user'])) {
    echo "User admin: " . ($data['user']['admin'] ? 'true' : 'false') . "\n";
    echo "User groups: " . implode(', ', array_column($data['user']['groups'] ?? [], 'name')) . "\n";
}
