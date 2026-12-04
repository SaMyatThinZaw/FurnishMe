<?php

/** Loaded by the deployed PHP handler before public scripts. */
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('zend.exception_ignore_args', '1');
ob_start();
$requestBufferLevel = ob_get_level();

set_exception_handler(static function (Throwable $exception) use ($requestBufferLevel): void {
    for ($level = ob_get_level(); $level >= $requestBufferLevel; --$level) {
        if (!ob_end_clean()) {
            break;
        }
    }

    $databaseUnavailable = $exception instanceof DatabaseConnectionUnavailable || $exception instanceof SessionUnavailable;
    $status = $databaseUnavailable ? 503 : 500;
    error_log(sprintf(
        'FurnishMe HTTP %d (%s) at %s:%d',
        $status,
        get_class($exception),
        $exception->getFile(),
        $exception->getLine()
    ));

    header_remove('Location');
    header_remove('Content-Length');
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    http_response_code($status);

    if ($databaseUnavailable) {
        header('Retry-After: 60');
        echo 'FurnishMe is temporarily unavailable. Please try again later.';
        return;
    }

    echo 'FurnishMe could not complete this request.';
});
