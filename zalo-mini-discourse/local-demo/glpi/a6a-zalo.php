<?php

declare(strict_types=1);

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');

function stopZaloLogin(int $status, string $message): never
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    exit($message);
}

if (!function_exists('a6aGlpiIssueSessionBinding')) {
    stopZaloLogin(503, 'GLPI chưa nạp cấu hình xác thực Zalo cho mỗi yêu cầu.');
}

header('X-A6A-GLPI-Session-Binding: active');

function finishGlpiBrowserLogin(string $username, bool $https): void
{
    if (($_SESSION['glpiname'] ?? null) !== $username || ($_SESSION['glpi_remote_user'] ?? null) !== $username) {
        return;
    }

    $destination = null;
    $cookies = [];
    $sessionCookie = 'Set-Cookie: ' . session_name() . '=';
    $sessionCookieFound = false;
    foreach (headers_list() as $header) {
        if (stripos($header, 'Location: ') === 0) {
            $path = substr($header, strlen('Location: '));
            if (preg_match('~\A/(?!/)[A-Za-z0-9._/-]+(?:\?[^#\x00-\x20\x7F]*)?\z~', $path)) {
                $destination = $path;
            }
        }
        if (stripos($header, 'Set-Cookie: ') !== 0) {
            continue;
        }
        if (stripos($header, $sessionCookie) === 0) {
            $header = preg_replace('/;\s*(?:SameSite=[^;]+|Secure|HttpOnly)(?=;|$)/i', '', $header);
            $header .= '; HttpOnly; SameSite=Lax' . ($https ? '; Secure' : '');
            $sessionCookieFound = true;
        }
        $cookies[] = $header;
    }

    if ($destination === null || !$sessionCookieFound) {
        return;
    }
    if (session_status() === PHP_SESSION_ACTIVE && !session_write_close()) {
        return;
    }

    header_remove('Set-Cookie');
    foreach ($cookies as $cookie) {
        header($cookie, false);
    }
    if (!a6aGlpiIssueSessionBinding($username, $https)) {
        return;
    }

    // Let the WebView store the authenticated cookie before it follows a new GET.
    header_remove('Location');
    header('X-GLPI-Next: ' . $destination);
    header('HTTP/1.1 204 No Content', true, 204);
}

function prepareGlpiBrowserSession(): never
{
    $nonce = bin2hex(random_bytes(16));
    header('Content-Type: text/html; charset=utf-8');
    header('Referrer-Policy: same-origin');
    header("Content-Security-Policy: default-src 'none'; connect-src 'self'; form-action 'self'; script-src 'nonce-{$nonce}'; style-src 'nonce-{$nonce}'; base-uri 'none'; frame-ancestors 'none'");

    // Load GLPI's own login controller first so the browser receives its session cookie.
    echo <<<HTML
    <!doctype html>
    <html lang="vi">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Hỗ trợ cư dân</title>
        <style nonce="{$nonce}">
            html { color-scheme: light; background: #fbf8fc; color: #522447; }
            body {
                display: grid;
                min-height: 100vh;
                min-height: 100dvh;
                place-items: center;
                margin: 0;
                font: 15px/1.5 system-ui, sans-serif;
            }
            main { width: min(100% - 48px, 320px); text-align: center; }
            .service-spinner {
                box-sizing: border-box;
                width: 32px;
                height: 32px;
                margin: auto;
                border: 3px solid #eaddeb;
                border-top-color: #733465;
                border-radius: 50%;
                animation: service-spin .8s linear infinite;
            }
            @keyframes service-spin { to { transform: rotate(360deg); } }
            @media (prefers-reduced-motion: reduce) { .service-spinner { animation: none; } }
        </style>
    </head>
    <body>
    <main>
        <div id="loader" class="service-spinner" role="status" aria-label="Đang mở dịch vụ" hidden></div>
        <p id="status" role="alert" hidden></p>
        <noscript>Hãy bật JavaScript và mở lại cổng hỗ trợ từ Mini App Zalo.</noscript>
    </main>
    <script nonce="{$nonce}">
        const loader = document.getElementById('loader');

        function showError(message) {
            const status = document.getElementById('status');
            loader.hidden = true;
            status.textContent = message;
            status.hidden = false;
        }

        window.addEventListener('pageshow', (event) => {
            if (event.persisted) showError('Hãy mở lại cổng hỗ trợ từ Mini App Zalo.');
        });

        async function openHelpdesk() {
            const handoff = /^#([A-Za-z0-9_-]{43})\.([0-9a-f]{64})$/.exec(location.hash);
            if (!handoff) {
                showError('Hãy mở cổng hỗ trợ từ Mini App Zalo.');
                return;
            }

            history.replaceState(null, '', location.pathname + location.search);
            loader.hidden = false;
            const controller = new AbortController();
            const timer = setTimeout(() => controller.abort(), 25000);
            const options = { credentials: 'same-origin', cache: 'no-store', redirect: 'manual', signal: controller.signal };

            try {
                const initial = await fetch('/index.php?noAUTO=1', options);
                if (!initial.ok && initial.type !== 'opaqueredirect') {
                    showError('GLPI chưa tạo được phiên. Hãy mở lại từ Mini App Zalo.');
                    return;
                }

                const login = await fetch('/a6a-zalo.php', {
                    ...options,
                    method: 'POST',
                    body: new URLSearchParams({ ticket: handoff[1], proof: handoff[2] }),
                });
                const next = login.headers.get('X-GLPI-Next');
                if (login.status !== 204 || !next) {
                    showError(login.status === 410
                        ? 'Mã đăng nhập đã hết hạn. Hãy mở lại từ Mini App Zalo.'
                        : 'GLPI chưa hoàn tất đăng nhập. Hãy mở lại từ Mini App Zalo.');
                    return;
                }

                const sessionCheck = next === '/Helpdesk' ? '/a6a-zalo.php?verify=1' : next;
                const page = await fetch(sessionCheck, options);
                if (!page.ok) {
                    showError('WebView chưa giữ được phiên GLPI. Hãy mở lại từ Mini App Zalo.');
                    return;
                }

                window.location.replace(next);
            } catch {
                showError('Chưa kết nối được GLPI. Hãy mở lại từ Mini App Zalo.');
            } finally {
                clearTimeout(timer);
            }
        }

        openHelpdesk();
    </script>
    </body>
    </html>
    HTML;
    exit;
}

function prepareGlpiRequest(string $path): void
{
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = $path;
    $_SERVER['QUERY_STRING'] = '';
    $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';
    $_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/index.php';
    unset($_SERVER['CONTENT_LENGTH'], $_SERVER['CONTENT_TYPE']);
    $_GET = $_POST = $_REQUEST = [];
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method === 'GET' && ($_GET['start'] ?? null) === '1') {
    prepareGlpiBrowserSession();
}

if ($method === 'GET' && ($_GET['verify'] ?? null) === '1') {
    register_shutdown_function(static function (): void {
        if (!class_exists('Toolbox', false) || !defined('GLPI_LOG_DIR')) {
            return;
        }

        $cookie = $_COOKIE[session_name()] ?? null;
        $cookieStatus = is_string($cookie) && $cookie !== ''
            ? ($cookie === session_id() ? 'matched' : 'changed')
            : 'missing';
        Toolbox::logInFile('zalo-sso', sprintf(
            "Helpdesk verification HTTP %d; cookie=%s; session=%s; remote-user=%s\n",
            http_response_code(),
            $cookieStatus,
            empty($_SESSION['glpiID']) ? 'missing' : 'active',
            isset($_SERVER['REMOTE_USER']) ? 'present' : 'missing'
        ));
    });
    prepareGlpiRequest('/Helpdesk');
    require __DIR__ . '/index.php';
    exit;
}

if ($method !== 'POST') {
    header('Allow: POST');
    stopZaloLogin(405, 'Hãy mở cổng hỗ trợ từ Mini App Zalo.');
}

$bridgeUrl = rtrim((string) getenv('GLPI_ZALO_BRIDGE_URL'), '/');
$key = (string) getenv('GLPI_ZALO_HANDOFF_KEY');
if (!filter_var($bridgeUrl, FILTER_VALIDATE_URL)
    || !preg_match('~\Ahttps://(?:[a-z0-9-]+\.)+[a-z0-9-]+(?::[0-9]+)?\z~i', $bridgeUrl)
    || !preg_match('/\A[0-9a-f]{64}\z/', $key)) {
    stopZaloLogin(503, 'GLPI chưa được cấu hình kết nối với máy chủ Zalo.');
}

$bridge = parse_url($bridgeUrl);
$port = $bridge['port'] ?? 443;
$bridgeOrigin = 'https://' . strtolower($bridge['host']) . ($port === 443 ? '' : ':' . $port);
$ticket = $_POST['ticket'] ?? null;
if (!is_string($ticket) || !preg_match('/\A[A-Za-z0-9_-]{43}\z/', $ticket)) {
    stopZaloLogin(403, 'Yêu cầu đăng nhập không hợp lệ. Hãy mở lại từ Mini App Zalo.');
}

$origin = $_SERVER['HTTP_ORIGIN'] ?? null;
$proof = $_POST['proof'] ?? null;
$expectedProof = hash_hmac('sha256', 'glpi-browser-session:' . $ticket, $key);
if ($origin === $bridgeOrigin && $proof === null) {
    header('Location: /a6a-zalo.php?start=1#' . $ticket . '.' . $expectedProof, true, 303);
    exit;
}

$scheme = ($_SERVER['HTTPS'] ?? '') === 'on' ? 'https' : 'http';
$glpiOrigin = $scheme . '://' . strtolower($_SERVER['HTTP_HOST'] ?? '');
if ($origin !== $glpiOrigin || !is_string($proof) || !hash_equals($expectedProof, $proof)) {
    stopZaloLogin(403, 'Yêu cầu đăng nhập không hợp lệ. Hãy mở lại từ Mini App Zalo.');
}

$exchange = curl_init($bridgeUrl . '/api/v1/auth/glpi/handoff');
curl_setopt_array($exchange, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => json_encode(['ticket' => $ticket], JSON_THROW_ON_ERROR),
    CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json', 'Authorization: Bearer ' . $key],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_CONNECTTIMEOUT => 4,
    CURLOPT_TIMEOUT => 8,
]);
$response = curl_exec($exchange);
$status = curl_getinfo($exchange, CURLINFO_RESPONSE_CODE);
if ($status === 410) {
    stopZaloLogin(410, 'Liên kết đã hết hạn hoặc đã dùng. Hãy mở lại từ Mini App Zalo.');
}
$username = is_string($response) && $status === 200 ? (json_decode($response, true)['username'] ?? null) : null;
if (!is_string($username) || !preg_match('/\Azalo-[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $username)) {
    stopZaloLogin(503, 'GLPI chưa xác nhận được đăng nhập Zalo. Hãy mở lại từ Mini App.');
}

// Record the native outcome without storing the ticket or the resident's identity.
register_shutdown_function(static function (): void {
    if (!class_exists('Toolbox', false) || !defined('GLPI_LOG_DIR')) {
        return;
    }

    $redirect = '-';
    $sessionCookie = 'no';
    foreach (headers_list() as $header) {
        if (preg_match('/\A(?:Location|X-GLPI-Next): (.+)\z/i', $header, $target)) {
            $path = parse_url($target[1], PHP_URL_PATH);
            if (is_string($path) && preg_match('~\A/[a-z0-9._/-]+\z~i', $path)) {
                $redirect = $path;
            }
        }
        if (preg_match('/\ASet-Cookie:\s*glpi_/i', $header)) {
            $sessionCookie = 'yes';
        }
    }

    Toolbox::logInFile('zalo-sso', sprintf(
        "Native login HTTP %d; session=%s; set-cookie=%s; redirect=%s\n",
        http_response_code(),
        empty($_SESSION['glpiID']) ? 'missing' : 'active',
        $sessionCookie,
        $redirect
    ));
});

// Dispatch to GLPI's native external login with a server-verified identity.
header_register_callback(static fn () => finishGlpiBrowserLogin($username, $scheme === 'https'));
$_SERVER['REMOTE_USER'] = $username;
prepareGlpiRequest('/front/login.php');
require __DIR__ . '/index.php';
