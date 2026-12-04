<?php

/**
 * Diagnostic endpoint disabled.
 *
 * Nothing in the application references this file. Serve the generic 404 page
 * without starting a session or touching authentication state.
 */

http_response_code(404);
require __DIR__ . '/errors/404.php';
exit;
