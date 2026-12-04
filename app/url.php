<?php
require_once __DIR__ . '/config.php';

/** Paths use ASCII URL segments; suffixes remain byte-for-byte intact. */
function validate_app_path(string $path): void
{
    if (preg_match('/[\x00-\x20\x7f]/', $path) || str_contains($path, '\\')
        || str_starts_with($path, '//') || str_contains($path, ':')
        || preg_match('/[^a-zA-Z0-9\/_.%~\-]/', $path)) {
        throw new RuntimeException('Invalid application path.');
    }
    $decoded = rawurldecode($path);
    if (str_contains($decoded, '%') || preg_match('/[\x00-\x20\x7f\\\\:?#]/', $decoded)
        || str_starts_with($decoded, '//')) {
        throw new RuntimeException('Invalid encoded application path.');
    }
    foreach (explode('/', $decoded) as $segment) {
        if ($segment === '.' || $segment === '..') {
            throw new RuntimeException('Invalid application path segment.');
        }
    }
}

function app_base_path(): string
{
    $base = app_config()['APP_BASE_PATH'];
    if ($base !== '' && !str_starts_with($base, '/')) {
        throw new RuntimeException('Invalid application prefix.');
    }
    validate_app_path($base);
    return rtrim($base, '/');
}

function app_url(string $path = ''): string
{
    if (preg_match('/[\x00-\x1f\x7f]/', $path)) {
        throw new RuntimeException('Invalid URL control character.');
    }
    $cut = strcspn($path, '?#');
    $part = substr($path, 0, $cut);
    validate_app_path($part);
    $suffix = substr($path, $cut);
    $base = app_base_path();
    return $part === '' && $suffix === '' ? ($base === '' ? '/' : $base)
        : $base . '/' . ltrim($part, '/') . $suffix;
}

/** Keep storefront, admin and print consumers on the same stylesheet version. */
function shared_stylesheet_url(): string
{
    return app_url('css/style.css?v=' . (int) filemtime(__DIR__ . '/../public/css/style.css'));
}
