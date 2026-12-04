<?php

require_once __DIR__ . '/url.php';

final class SessionUnavailable extends RuntimeException {}

function session_unavailable(string $message = 'Your session is temporarily unavailable. Please retry later.'): never
{
    error_log('FurnishMe session operation could not be confirmed.');
    http_response_code(503);
    header_remove('Location');
    header('Cache-Control: no-store');
    header('Retry-After: 60');
    exit($message);
}

/** Reopen the session and check its marker because write_close can succeed despite a handler write failure. */
function app_session_persist(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        throw new SessionUnavailable('Session is inactive.');
    }
    $_SESSION['_write_marker'] = bin2hex(random_bytes(16));
    $expected = $_SESSION['_write_marker'];
    if (!session_write_close() || !session_start() || ($_SESSION['_write_marker'] ?? null) !== $expected) {
        throw new SessionUnavailable('Session persistence could not be confirmed.');
    }
}

function app_session_start(array $config): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_cookies', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        if (session_name('FurnishMe' . substr(hash('sha256', app_base_path()), 0, 12)) === false) {
            throw new SessionUnavailable('Session name configuration failed.');
        }
        if (!session_set_cookie_params([
            'lifetime' => 0, 'path' => app_base_path() === '' ? '/' : app_base_path() . '/',
            'secure' => in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['on', '1'], true),
            'httponly' => true, 'samesite' => 'Lax',
        ]) || ini_get('session.use_strict_mode') !== '1' || ini_get('session.use_cookies') !== '1'
            || ini_get('session.use_only_cookies') !== '1' || ini_get('session.use_trans_sid') !== '0') {
            throw new SessionUnavailable('Session cookie configuration failed.');
        }
        if (!session_start()) {
            throw new SessionUnavailable('Session initialization failed.');
        }
    }
    $now = time();
    if (isset($_SESSION['user_id']) && (($now - ($_SESSION['_last_seen'] ?? $now)) >= $config['SESSION_IDLE_SECONDS']
        || ($now - ($_SESSION['_auth_started'] ?? $now)) >= $config['SESSION_ABSOLUTE_SECONDS'])) {
        app_session_end();
        if (!session_start()) {
            throw new SessionUnavailable('Session expiration failed.');
        }
    }
    if (!empty($_SESSION['_revoked'])) {
        $_SESSION = [];
    }
    if (isset($_SESSION['user_id'])) {
        $_SESSION['_auth_started'] ??= $now;
        $_SESSION['_last_seen'] = $now;
    }
}

/** Cart and CSRF state can belong to a guest. These keys indicate prior authority. */
function session_has_authentication_state(array $session): bool
{
    foreach ([
        'user_id', 'username', 'email', 'role', 'is_active', '_auth_started', '_last_seen',
        'checkout_token', 'checkout_intent', 'refund_attempts', 'stock_review_key', 'delivery_saved_order_id',
    ] as $key) {
        if (array_key_exists($key, $session)) {
            return true;
        }
    }

    return false;
}

/** Guest shopping operations survive login; account switches carry no prior authority. */
function app_session_login(array $user): void
{
    $old = $_SESSION;
    $oldId = $old['user_id'] ?? null;
    $same = (is_int($oldId) || is_string($oldId)) && (string) $oldId === (string) $user['id'];
    $keep = $same ? $old : array_intersect_key($old, array_flip(['contact_message_cooldown_until']));
    if (!session_has_authentication_state($old) && $user['role'] === 'customer') {
        $keep += array_intersect_key($old, array_flip(['cart', 'cart_revision', 'cart_add_secret', 'cart_add_receipts']));
    }
    // Persist a tombstone before rotation so failure cannot revive the old authority.
    $_SESSION = ['_revoked' => true];
    app_session_persist();
    if (!session_regenerate_id(true)) {
        throw new SessionUnavailable('Session rotation failed.');
    }
    $_SESSION = $keep;
    unset($_SESSION['_revoked']);
    foreach (['id' => 'user_id', 'username' => 'username', 'email' => 'email', 'role' => 'role'] as $field => $key) {
        $_SESSION[$key] = $user[$field];
    }
    // Retire tokens from forms rendered under the previous session authority.
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    $_SESSION['_auth_started'] = time();
    $_SESSION['_last_seen'] = time();
    app_session_persist();
}

function app_session_end(): void
{
    $_SESSION = ['_revoked' => true];
    app_session_persist();
    if (!session_destroy()) {
        throw new SessionUnavailable('Session destruction failed.');
    }
    $_SESSION = [];
    $params = session_get_cookie_params();
    unset($params['lifetime']);
    if (!setcookie(session_name(), '', ['expires' => time() - 3600] + $params)) {
        throw new SessionUnavailable('Session cookie could not be cleared.');
    }
    session_id('');
}

function retire_identifier_cookie(): void
{
    if (isset($_COOKIE['username_or_email'])) {
        foreach (array_unique(['/', app_base_path() . '/']) as $path) {
            setcookie('username_or_email', '', ['expires' => time() - 3600, 'path' => $path,
                'secure' => session_get_cookie_params()['secure'], 'httponly' => true, 'samesite' => 'Lax']);
        }
    }
}
