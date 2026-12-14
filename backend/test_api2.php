<?php
define('LARAVEL_START', microtime(true));
require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

$connKey = App\Models\ServiceConnection::settings('discourse')['credentials']['api_key'] ?? null;

// Test with internal URL (Docker network)
$internalUrl = config('services.discourse.internal_url');
echo "internal_url: $internalUrl\n";

// Test reaching Discourse internally
$ch = curl_init(rtrim($internalUrl,'/') . '/site.json');
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_TIMEOUT, 5);
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'Host: forum.alnataplus.com',
    'X-Forwarded-Proto: https',
    'Accept: application/json',
]);
$resp = curl_exec($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$err = curl_error($ch);
echo "Internal site.json HTTP: $code\n";
if ($err) echo "Curl error: $err\n";

// Test with key via internal
if ($code === 200) {
    $ch2 = curl_init(rtrim($internalUrl,'/') . '/u/user2.json');
    curl_setopt($ch2, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch2, CURLOPT_TIMEOUT, 5);
    curl_setopt($ch2, CURLOPT_HTTPHEADER, [
        'Host: forum.alnataplus.com',
        'X-Forwarded-Proto: https',
        'Api-Key: ' . $connKey,
        'Api-Username: user2',
        'Accept: application/json',
    ]);
    $resp2 = curl_exec($ch2);
    $code2 = curl_getinfo($ch2, CURLINFO_HTTP_CODE);
    echo "Internal user lookup HTTP: $code2\n";
    $data2 = json_decode($resp2, true);
    echo "Error type: " . ($data2['error_type'] ?? 'none') . "\n";
    if (isset($data2['user'])) echo "User found, admin=" . ($data2['user']['admin'] ? 'yes' : 'no') . "\n";
}
