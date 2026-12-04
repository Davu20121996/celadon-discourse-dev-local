<?php

declare(strict_types=1);

const A6A_GLPI_BINDING_COOKIE = 'a6a_glpi_sso';

function a6aGlpiBindingSignature(string $name, string $sessionId, string $username): ?string
{
    $key = (string) getenv('GLPI_ZALO_HANDOFF_KEY');
    if (!preg_match('/\A[0-9a-f]{64}\z/', $key)
        || !preg_match('/\Aglpi_[A-Za-z0-9_]{1,250}\z/', $name)
        || !preg_match('/\A[A-Za-z0-9,-]{16,256}\z/', $sessionId)
        || !preg_match('/\Azalo-[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $username)) {
        return null;
    }

    return hash_hmac('sha256', 'glpi-remote-user:' . $name . ':' . $sessionId . ':' . $username, $key);
}

function a6aGlpiBindingCookieOptions(bool $https): array
{
    return ['path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax'];
}

function a6aGlpiIssueSessionBinding(string $username, bool $https): bool
{
    $name = session_name();
    $signature = a6aGlpiBindingSignature($name, session_id(), $username);
    if ($signature === null) {
        return false;
    }

    return setcookie(A6A_GLPI_BINDING_COOKIE, $name . '.' . $username . '.' . $signature, a6aGlpiBindingCookieOptions($https));
}

function a6aGlpiRestoreRemoteUser(): void
{
    $binding = $_COOKIE[A6A_GLPI_BINDING_COOKIE] ?? null;
    if (!is_string($binding)) {
        return;
    }

    $path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    $path = rawurldecode($path);
    if (preg_match('~(?:^|/)logout(?:\.php)?(?:/|$)~i', $path)) {
        $options = a6aGlpiBindingCookieOptions(($_SERVER['HTTPS'] ?? '') === 'on');
        setcookie(A6A_GLPI_BINDING_COOKIE, '', $options + ['expires' => 1]);

        return;
    }

    // A binding can restore the identity of an existing GLPI session only.
    if (isset($_SERVER['REMOTE_USER']) || preg_match('~(?:^|/)login(?:\.php)?(?:/|$)~i', $path)) {
        return;
    }

    $parts = explode('.', $binding);
    if (count($parts) !== 3) {
        return;
    }
    [$name, $username, $signature] = $parts;
    $sessionId = $_COOKIE[$name] ?? null;
    $expected = is_string($sessionId) ? a6aGlpiBindingSignature($name, $sessionId, $username) : null;
    if ($expected !== null && hash_equals($expected, $signature)) {
        $_SERVER['REMOTE_USER'] = $username;
    }
}

a6aGlpiRestoreRemoteUser();
