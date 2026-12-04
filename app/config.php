<?php

/**
 * Load private, request-scoped configuration outside the web root.
 * Database consumers validate connection settings separately from URL and session callers.
 */
function app_config(): array
{
    static $config;
    if ($config === null) {
        $file = __DIR__ . '/../config/config.local.php';
        if (!is_file($file)) {
            throw new RuntimeException('Application configuration is unavailable.');
        }
        $loaded = require $file;
        if (!is_array($loaded) || !isset($loaded['APP_BASE_PATH']) || !is_string($loaded['APP_BASE_PATH'])) {
            throw new RuntimeException('Application configuration is invalid.');
        }
        $candidate = $loaded + [
            'SESSION_IDLE_SECONDS' => 1800, 'SESSION_ABSOLUTE_SECONDS' => 28800,
            'ABUSE_STORAGE_PATH' => dirname(__DIR__) . '/storage/security',
            'STOCK_AUTO_MOVEMENTS_ENABLED' => false,
        ];
        foreach (['SESSION_IDLE_SECONDS', 'SESSION_ABSOLUTE_SECONDS'] as $key) {
            if (!is_int($candidate[$key]) || $candidate[$key] < 60 || $candidate[$key] > 604800) {
                throw new RuntimeException('Session lifetime configuration is invalid.');
            }
        }
        if (!is_string($candidate['ABUSE_STORAGE_PATH']) || $candidate['ABUSE_STORAGE_PATH'] === '') {
            throw new RuntimeException('Abuse storage configuration is invalid.');
        }
        $config = $candidate;
    }
    return $config;
}

function validate_database_config(array $config): void
{
    foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'] as $key) {
        if (!isset($config[$key]) || !is_string($config[$key]) || str_contains($config[$key], "\0")
            || ($key !== 'DB_PASSWORD' && $config[$key] === '')) {
            throw new RuntimeException('Database configuration is invalid.');
        }
    }
    if (preg_match('/[;\r\n]/', $config['DB_HOST'] . $config['DB_NAME'])
        || !filter_var($config['DB_PORT'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]])) {
        throw new RuntimeException('Database configuration is invalid.');
    }
}
