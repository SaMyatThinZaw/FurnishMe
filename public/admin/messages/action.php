<?php
require __DIR__ . '/../../../app/bootstrap.php';

require_admin();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: index.php');
    exit;
}

$csrfToken = $_POST['csrf_token'] ?? null;
if (!is_string($csrfToken) || !csrf_verify($csrfToken)) {
    http_response_code(403);
    exit;
}

$messageId = isset($_POST['message_id']) && is_string($_POST['message_id']) ? filter_var($_POST['message_id'], FILTER_VALIDATE_INT) : false;
$targetStatus = $_POST['target_status'] ?? '';
$expectedStatus = $_POST['expected_status'] ?? '';
$statuses = contact_statuses();

if ($messageId === false || $messageId < 1 || !in_array($targetStatus, $statuses, true) || !in_array($expectedStatus, $statuses, true)) {
    http_response_code(404);
    require __DIR__ . '/../../errors/404.php';
    exit;
}

$result = 'failed';
try {
    $result = contact_update_message_status($pdo, (int) $messageId, $expectedStatus, $targetStatus);
    if ($result === 'stale' && contact_get_message($pdo, (int) $messageId) === null) {
        $result = 'missing';
    }
} catch (Throwable $exception) {
    $result = 'failed';
}

$redirectQuery = ['id' => (int) $messageId, 'result' => $result];
$inboxPage = isset($_POST['inbox_page']) && is_string($_POST['inbox_page'])
    ? filter_var($_POST['inbox_page'], FILTER_VALIDATE_INT)
    : false;
$redirectQuery['inbox_page'] = $inboxPage !== false && $inboxPage >= 1 ? $inboxPage : 1;
if (isset($_POST['inbox_status']) && is_string($_POST['inbox_status']) && in_array(trim($_POST['inbox_status']), contact_statuses(), true)) {
    $redirectQuery['inbox_status'] = trim($_POST['inbox_status']);
}
if (isset($_POST['inbox_search']) && is_string($_POST['inbox_search']) && mb_check_encoding($_POST['inbox_search'], 'UTF-8')) {
    $inboxSearch = trim($_POST['inbox_search']);
    if (mb_strlen($inboxSearch) > 180) {
        $inboxSearch = mb_substr($inboxSearch, 0, 180);
    }
    if ($inboxSearch !== '') {
        $redirectQuery['inbox_search'] = $inboxSearch;
    }
}

header('Location: detail.php?' . http_build_query($redirectQuery, '', '&', PHP_QUERY_RFC3986));
exit;
