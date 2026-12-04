<?php
require __DIR__ . '/../../../app/bootstrap.php';

require_admin();
$adminActiveSection = 'messages';

$allowedStatuses = ['all', 'new', 'read', 'archived'];
$selectedStatus = 'all';
$searchTerm = '';
$page = 1;
$messages = [];
$totalMessages = 0;
$totalPages = 1;
$pageSize = 20;
$errorMessage = '';

if (isset($_GET['status']) && is_string($_GET['status'])) {
    $statusValue = trim($_GET['status']);
    if (in_array($statusValue, $allowedStatuses, true)) {
        $selectedStatus = $statusValue;
    }
}

if (isset($_GET['search']) && is_string($_GET['search'])) {
    $searchTerm = trim($_GET['search']);
    if (mb_strlen($searchTerm) > 180) {
        $searchTerm = mb_substr($searchTerm, 0, 180);
    }
}

$pageInput = $_GET['page'] ?? '1';
if (is_scalar($pageInput) && !is_array($pageInput) && trim((string) $pageInput) !== '') {
    $validatedPage = filter_var((string) $pageInput, FILTER_VALIDATE_INT);
    if ($validatedPage !== false && $validatedPage >= 1) {
        $page = (int) $validatedPage;
    }
}

try {
    if (!contact_table_available($pdo)) {
        $errorMessage = 'The contact inbox is not ready because the contact_messages table is missing.';
    } else {
        $totalMessages = contact_count_messages($pdo, $selectedStatus, $searchTerm);
        $totalPages = $totalMessages > 0 ? (int) ceil($totalMessages / $pageSize) : 1;
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * $pageSize;
        $messages = contact_list_messages($pdo, [
            'status' => $selectedStatus,
            'search' => $searchTerm,
            'limit' => $pageSize,
            'offset' => $offset,
        ]);
    }
} catch (PDOException $exception) {
    error_log('Admin contact inbox query failed: ' . $exception->getMessage());
    $errorMessage = 'The inbox is temporarily unavailable. Please try again later.';
}

$result = isset($_GET['result']) && is_string($_GET['result']) ? $_GET['result'] : '';
$resultMessages = [
    'updated' => ['success', 'Message status updated.'],
    'invalid_transition' => ['warning', 'That status change is not allowed.'],
    'missing' => ['warning', 'The selected message was not found.'],
    'failed' => ['error', 'The requested status update could not be completed.'],
];

$baseQuery = [];
if ($selectedStatus !== 'all') {
    $baseQuery['status'] = $selectedStatus;
}
if ($searchTerm !== '') {
    $baseQuery['search'] = $searchTerm;
}

$detailContextQuery = ['inbox_page' => $page];
if ($selectedStatus !== 'all') {
    $detailContextQuery['inbox_status'] = $selectedStatus;
}
if ($searchTerm !== '') {
    $detailContextQuery['inbox_search'] = $searchTerm;
}

$paginationPrevUrl = http_build_query(array_merge($baseQuery, ['page' => max(1, $page - 1)]));
$paginationNextUrl = http_build_query(array_merge($baseQuery, ['page' => min($totalPages, $page + 1)]));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Contact Inbox</title>
    <?php require_once __DIR__ . '/../../../components/favicon.php'; ?>
    <link rel="stylesheet" href="<?= htmlspecialchars(shared_stylesheet_url(), ENT_QUOTES, 'UTF-8') ?>">
    <link rel="stylesheet" href="../../css/admin.css?v=<?= (int) filemtime(__DIR__ . '/../../css/admin.css'); ?>">
</head>
<body class="admin-body">
    <div class="admin-shell">
        <?php require __DIR__ . '/../../../components/admin_sidebar.php'; ?>

        <main class="admin-main">
            <header class="admin-dash-header admin-orders-header admin-page-hero admin-messages-hero">
                <div class="admin-page-hero-copy">
                    <p class="admin-eyebrow">FurnishMe Admin</p>
                    <h1>Contact Inbox</h1>
                    <a class="admin-dashboard-link" href="<?= htmlspecialchars(app_url('admin/index.php'), ENT_QUOTES, 'UTF-8') ?>">Dashboard</a>
                </div>
            </header>
        <section class="admin-card admin-contact-page">

            <?php if (isset($resultMessages[$result])): ?>
                <?php $resultInfo = $resultMessages[$result]; ?>
                <p class="admin-message admin-message-<?= $resultInfo[0] === 'success' ? 'success' : ($resultInfo[0] === 'error' ? 'error' : 'warning') ?>"><?= htmlspecialchars($resultInfo[1], ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>

            <?php if ($errorMessage !== ''): ?>
                <p class="admin-message admin-message-warning"><?= htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8') ?></p>
            <?php else: ?>
                <form method="get" class="admin-filter-form" action="index.php">
                    <div>
                        <label for="status">Status</label>
                        <select id="status" name="status">
                            <?php foreach ($allowedStatuses as $statusOption): ?>
                                <option value="<?= htmlspecialchars($statusOption, ENT_QUOTES, 'UTF-8') ?>"<?= $selectedStatus === $statusOption ? ' selected' : '' ?>><?= htmlspecialchars($statusOption === 'all' ? 'All statuses' : contact_status_label($statusOption), ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="admin-inbox-search">
                        <label for="search">Search</label>
                        <input id="search" type="search" name="search" value="<?= htmlspecialchars($searchTerm, ENT_QUOTES, 'UTF-8') ?>" maxlength="180" placeholder="Name, email, or subject">
                    </div>
                    <button class="admin-btn admin-btn-secondary" type="submit">Search</button>
                </form>

                <?php if ($messages === []): ?>
                    <p class="admin-empty">No messages found<?= $searchTerm !== '' || $selectedStatus !== 'all' ? ' for this filter' : '' ?>.</p>
                <?php else: ?>
                    <div class="admin-table-wrap">
                        <table class="admin-table admin-record-table" role="table" aria-label="Contact Inbox">
                            <thead role="rowgroup">
                                <tr role="row">
                                    <th role="columnheader" scope="col">Sender</th>
                                    <th role="columnheader" scope="col">Email</th>
                                    <th role="columnheader" scope="col">Subject</th>
                                    <th role="columnheader" scope="col">Received</th>
                                    <th role="columnheader" scope="col">Status</th>
                                    <th role="columnheader" scope="col">Action</th>
                                </tr>
                            </thead>
                            <tbody role="rowgroup">
                                <?php foreach ($messages as $message): ?>
                                    <tr role="row">
                                        <td role="cell"><span class="admin-record-label" aria-hidden="true">Sender</span><?= htmlspecialchars((string) $message['sender_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td role="cell"><span class="admin-record-label" aria-hidden="true">Email</span><?= htmlspecialchars((string) $message['sender_email'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <th role="rowheader" scope="row" class="admin-record-title"><?= htmlspecialchars((string) $message['subject'], ENT_QUOTES, 'UTF-8') ?></th>
                                        <td role="cell"><span class="admin-record-label" aria-hidden="true">Received</span><?= htmlspecialchars((string) $message['created_at'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td role="cell"><span class="admin-record-label" aria-hidden="true">Status</span><span class="admin-status admin-status-<?= htmlspecialchars((string) $message['status'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(contact_status_label((string) $message['status']), ENT_QUOTES, 'UTF-8') ?></span></td>
                                        <td role="cell" class="admin-record-actions"><a class="admin-btn admin-btn-secondary admin-btn-compact" href="detail.php?<?= htmlspecialchars(http_build_query(array_merge(['id' => (int) $message['id']], $detailContextQuery), '', '&', PHP_QUERY_RFC3986), ENT_QUOTES, 'UTF-8') ?>" aria-label="View message from <?= htmlspecialchars((string) $message['sender_name'], ENT_QUOTES, 'UTF-8') ?>">View</a></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($totalPages > 1): ?>
                        <nav class="admin-pagination" aria-label="Inbox pagination">
                            <?php if ($page > 1): ?>
                                <a class="admin-btn admin-btn-secondary" href="index.php?<?= htmlspecialchars($paginationPrevUrl, ENT_QUOTES, 'UTF-8') ?>">Previous</a>
                            <?php endif; ?>
                            <span class="admin-pagination-label">Page <?= (int) $page ?> of <?= (int) $totalPages ?></span>
                            <?php if ($page < $totalPages): ?>
                                <a class="admin-btn admin-btn-secondary" href="index.php?<?= htmlspecialchars($paginationNextUrl, ENT_QUOTES, 'UTF-8') ?>">Next</a>
                            <?php endif; ?>
                        </nav>
                    <?php endif; ?>
                <?php endif; ?>
            <?php endif; ?>
        </section>
        </main>
    </div>
    <script>
        document.querySelectorAll('.admin-filter-form select').forEach(function (select) {
            select.addEventListener('change', function () {
                this.form.requestSubmit();
            });
        });
    </script>
</body>
</html>
