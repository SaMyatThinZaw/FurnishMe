<?php

function csrf_token(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        throw new RuntimeException('An active session is required to generate a CSRF token.');
    }

    $token = $_SESSION['csrf_token'] ?? null;
    if (
        !is_string($token) ||
        preg_match('/\A[0-9a-f]{64}\z/', $token) !== 1
    ) {
        $token = bin2hex(random_bytes(32));
        $_SESSION['csrf_token'] = $token;
    }

    return $token;
}

function csrf_verify(string $submittedToken): bool
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        throw new RuntimeException('An active session is required to verify a CSRF token.');
    }

    $storedToken = $_SESSION['csrf_token'] ?? null;
    if (
        !is_string($storedToken) ||
        preg_match('/\A[0-9a-f]{64}\z/', $storedToken) !== 1
    ) {
        return false;
    }

    return hash_equals($storedToken, $submittedToken);
}

function csrf_field(): string
{
    $token = htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8');

    return '<input type="hidden" name="csrf_token" value="' . $token . '">';
}
