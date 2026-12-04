<?php

require_once __DIR__ . '/../deployment/web-errors.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/request_size.php';
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/csrf.php';

enforce_post_size($acceptsProductUpload ?? false);
$config = app_config();
try {
    app_session_start($config);
} catch (SessionUnavailable $exception) {
    session_unavailable();
}
