<?php
require __DIR__ . '/../../../app/bootstrap.php';

require_admin();
$adminActiveSection = 'messages';

$messageId = isset($_GET['id']) && is_string($_GET['id']) ? filter_var($_GET['id'], FILTER_VALIDATE_INT) : false;
if ($messageId === false || $messageId < 1) {
    http_response_code(404);
    require __DIR__ . '/../../errors/404.php';
    exit;
}

$inboxStatus = '';
if (isset($_GET['inbox_status']) && is_string($_GET['inbox_status'])) {
    $inboxStatusValue = trim($_GET['inbox_status']);
    if (in_array($inboxStatusValue, contact_statuses(), true)) {
        $inboxStatus = $inboxStatusValue;
    }
}

$inboxSearch = '';
if (isset($_GET['inbox_search']) && is_string($_GET['inbox_search']) && mb_check_encoding($_GET['inbox_search'], 'UTF-8')) {
    $inboxSearch = trim($_GET['inbox_search']);
    if (mb_strlen($inboxSearch) > 180) {
        $inboxSearch = mb_substr($inboxSearch, 0, 180);
    }
}

$inboxPage = 1;
if (isset($_GET['inbox_page']) && is_string($_GET['inbox_page'])) {
    $validatedPage = filter_var($_GET['inbox_page'], FILTER_VALIDATE_INT);
    if ($validatedPage !== false && $validatedPage >= 1) {
        $inboxPage = $validatedPage;
    }
}

$inboxQuery = ['page' => $inboxPage];
if ($inboxStatus !== '') {
    $inboxQuery['status'] = $inboxStatus;
}
if ($inboxSearch !== '') {
    $inboxQuery['search'] = $inboxSearch;
}
$inboxUrl = app_url('admin/messages/index.php');
if ($inboxQuery !== []) {
    $inboxUrl .= '?' . http_build_query($inboxQuery, '', '&', PHP_QUERY_RFC3986);
}

$errorMessage = '';
$message = null;

try {
    $message = contact_get_message($pdo, (int) $messageId);
    if ($message === null) {
        http_response_code(404);
        require __DIR__ . '/../../errors/404.php';
        exit;
    }
} catch (PDOException $exception) {
    $errorMessage = 'Message details are temporarily unavailable. Please try again later.';
}

$result = isset($_GET['result']) && is_string($_GET['result']) ? $_GET['result'] : '';
$resultMessages = [
    'updated' => ['success', 'Message status updated.'],
    'invalid_transition' => ['warning', 'That status change is not allowed.'],
    'stale' => ['warning', 'This message was changed by another update before yours was saved. Refresh the page and try again.'],
    'missing' => ['warning', 'The selected message was not found.'],
    'failed' => ['error', 'The requested status update could not be completed.'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Message Detail</title>
    <?php require_once __DIR__ . '/../../../components/favicon.php'; ?>
    <link rel="stylesheet" href="<?= htmlspecialchars(app_url('vendor/bootstrap-icons/bootstrap-icons.min.css'), ENT_QUOTES, 'UTF-8') ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(shared_stylesheet_url(), ENT_QUOTES, 'UTF-8') ?>">
    <link rel="stylesheet" href="../../css/admin.css?v=<?= (int) filemtime(__DIR__ . '/../../css/admin.css'); ?>">
</head>
<body class="admin-body">
    <div class="admin-shell">
        <?php require __DIR__ . '/../../../components/admin_sidebar.php'; ?>

        <main class="admin-main">
        <section class="admin-card admin-contact-page admin-contact-detail admin-message-detail">
            <div class="admin-list-heading">
                <div>
                    <p class="admin-eyebrow">FurnishMe Admin</p>
                    <h1>Message Detail</h1>
                </div>
                <a class="admin-btn admin-btn-secondary" href="<?= htmlspecialchars($inboxUrl, ENT_QUOTES, 'UTF-8') ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i>Back to Inbox</a>
            </div>

            <?php if (isset($resultMessages[$result])): ?>
                <?php $resultInfo = $resultMessages[$result]; ?>
                <p class="admin-message admin-message-<?= $resultInfo[0] === 'success' ? 'success' : ($resultInfo[0] === 'error' ? 'error' : 'warning') ?>"><?= htmlspecialchars($resultInfo[1], ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>

            <?php if ($errorMessage !== ''): ?>
                <p class="admin-message admin-message-warning"><?= htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8') ?></p>
            <?php else: ?>
                <div class="admin-order-detail-header">
                    <div>
                        <strong><?= htmlspecialchars((string) $message['subject'], ENT_QUOTES, 'UTF-8') ?></strong>
                        <p>Received <?= htmlspecialchars((string) $message['created_at'], ENT_QUOTES, 'UTF-8') ?></p>
                    </div>
                    <span class="admin-status admin-status-<?= htmlspecialchars((string) $message['status'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(contact_status_label((string) $message['status']), ENT_QUOTES, 'UTF-8') ?></span>
                </div>

                <div class="admin-order-grid">
                    <div class="admin-order-panel">
                        <h2>Sender</h2>
                        <p><strong><?= htmlspecialchars((string) $message['sender_name'], ENT_QUOTES, 'UTF-8') ?></strong><br><?= htmlspecialchars((string) $message['sender_email'], ENT_QUOTES, 'UTF-8') ?></p>
                        <?php if (trim((string) $message['phone_number']) !== ''): ?>
                            <p><strong>Phone:</strong> <?= htmlspecialchars((string) $message['phone_number'], ENT_QUOTES, 'UTF-8') ?></p>
                        <?php endif; ?>
                    </div>
                    <div class="admin-order-panel">
                        <h2>Message</h2>
                        <p class="admin-message-body"><?= nl2br(htmlspecialchars((string) $message['message_body'], ENT_QUOTES, 'UTF-8')) ?></p>

                        <?php $nextStatuses = contact_status_transitions((string) $message['status']); ?>
                        <?php if ($nextStatuses !== []): ?>
                            <div class="admin-order-actions">
                                <h2>Update Status</h2>
                                <?php foreach ($nextStatuses as $nextStatus): ?>
                                    <form method="post" action="action.php">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="message_id" value="<?= (int) $message['id'] ?>">
                                        <input type="hidden" name="expected_status" value="<?= htmlspecialchars((string) $message['status'], ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="target_status" value="<?= htmlspecialchars($nextStatus, ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="inbox_page" value="<?= (int) $inboxPage ?>">
                                        <?php if ($inboxStatus !== ''): ?>
                                            <input type="hidden" name="inbox_status" value="<?= htmlspecialchars($inboxStatus, ENT_QUOTES, 'UTF-8') ?>">
                                        <?php endif; ?>
                                        <?php if ($inboxSearch !== ''): ?>
                                            <input type="hidden" name="inbox_search" value="<?= htmlspecialchars($inboxSearch, ENT_QUOTES, 'UTF-8') ?>">
                                        <?php endif; ?>
                                        <button class="admin-btn admin-btn-secondary" type="submit"><?= htmlspecialchars(contact_status_label($nextStatus), ENT_QUOTES, 'UTF-8') ?></button>
                                    </form>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        </section>
        </main>
    </div>
</body>
</html>
