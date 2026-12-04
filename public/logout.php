<?php
require __DIR__ . '/../app/session_bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit();
}

$csrfToken = $_POST['csrf_token'] ?? null;
if (!is_string($csrfToken) || !csrf_verify($csrfToken)) {
    http_response_code(403);
    exit();
}

try {
    app_session_end();
} catch (SessionUnavailable $exception) {
    session_unavailable();
}

header('Location: index.php');
exit();
?>
