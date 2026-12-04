<?php

require_once __DIR__ . '/config.php';

/** Single-instance fixed windows under one advisory lock; never stores submitted text. */
function abuse_consume(string $directory, array $limits, ?int $now = null): int
{
    $now ??= time();
    if ((file_exists($directory) && !is_dir($directory)) || (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) || is_link($directory)) {
        throw new RuntimeException('Abuse storage unavailable.');
    }
    $file = $directory . '/limits.json';
    if (is_link($file)) {
        throw new RuntimeException('Invalid abuse storage.');
    }
    $handle = fopen($file, 'c+');
    if ($handle === false) {
        throw new RuntimeException('Abuse storage unavailable.');
    }
    try {
        if (!flock($handle, LOCK_EX) || fstat($handle)['size'] > 1048576) {
            throw new RuntimeException('Abuse storage unavailable.');
        }
        // Hold the same lock through read, validation and write so simultaneous requests share one budget.
        $raw = stream_get_contents($handle);
        $rows = $raw === '' ? [] : json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($rows)) {
            throw new RuntimeException('Invalid abuse storage.');
        }
        foreach ($rows as $key => $row) {
            if (!is_array($row) || !isset($row['until'], $row['count']) || !is_int($row['until']) || !is_int($row['count'])) {
                throw new RuntimeException('Invalid abuse counters.');
            }
            if ($row['until'] <= $now) {
                unset($rows[$key]);
            }
        }
        $retry = 0;
        foreach ($limits as [$identity, $maximum, $window]) {
            $key = hash('sha256', $identity);
            $row = $rows[$key] ?? ['until' => $now + $window, 'count' => 0];
            if ($row['count'] >= $maximum) {
                $retry = max($retry, $row['until'] - $now);
            }
        }
        if ($retry > 0) {
            return $retry;
        }
        foreach ($limits as [$identity, $maximum, $window]) {
            $key = hash('sha256', $identity);
            $rows[$key] ??= ['until' => $now + $window, 'count' => 0];
            ++$rows[$key]['count'];
        }
        if (count($rows) > 4096) {
            throw new RuntimeException('Abuse storage capacity reached.');
        }
        $encoded = json_encode($rows, JSON_THROW_ON_ERROR);
        rewind($handle);
        if (fwrite($handle, $encoded) !== strlen($encoded) || !ftruncate($handle, strlen($encoded)) || !fflush($handle)) {
            throw new RuntimeException('Abuse storage write failed.');
        }
        return 0;
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

function require_abuse_budget(string $action, string $account = ''): void
{
    // Only the actual peer address is trusted. A verified proxy must set REMOTE_ADDR upstream.
    $origin = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $limits = [[$action . ':origin:' . $origin, $action === 'login' ? 100 : 30, 900]];
    if ($account !== '') {
        $limits[] = [$action . ':account:' . mb_strtolower(trim($account), 'UTF-8'), 10, 900];
    }
    try {
        $retry = abuse_consume(app_config()['ABUSE_STORAGE_PATH'], $limits);
    } catch (Throwable $exception) {
        error_log('FurnishMe abuse protection unavailable (' . get_class($exception) . ').');
        http_response_code(503);
        header('Retry-After: 60');
        exit('This form is temporarily unavailable. Please try again later.');
    }
    if ($retry > 0) {
        http_response_code(429);
        header('Retry-After: ' . $retry);
        exit('Too many attempts. Please wait ' . $retry . ' seconds before trying again.');
    }
}
