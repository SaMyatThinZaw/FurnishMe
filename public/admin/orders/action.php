<?php
require __DIR__ . '/../../../app/bootstrap.php';

require_admin();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: index.php');
    exit;
}
$csrfToken = $_POST['csrf_token'] ?? null;
$action = $_POST['action'] ?? 'status';
if ($action !== 'record_refund' && (!is_string($csrfToken) || !csrf_verify($csrfToken))) {
    http_response_code(403);
    exit;
}
if (!is_string($action) || !in_array($action, ['status', 'confirm_payment', 'record_refund'], true)) {
    http_response_code(404);
    require __DIR__ . '/../../errors/404.php';
    exit;
}
$orderId = isset($_POST['order_id']) && is_string($_POST['order_id']) ? filter_var($_POST['order_id'], FILTER_VALIDATE_INT) : false;
if ($orderId === false || $orderId < 1) {
    http_response_code(404);
    require __DIR__ . '/../../errors/404.php';
    exit;
}

$detailUrl = 'detail.php?id=' . (int) $orderId;
if (isset($_GET['cashbook'])) {
    require_once __DIR__ . '/../cashbook/_navigation.php';
    $cashContext = admin_cash_activity_order_context($_GET);
    if ($cashContext !== []) {
        $detailUrl .= '&' . http_build_query($cashContext);
    }
}

if ($action === 'record_refund') {
    $attempt = submit_order_refund($pdo, (int) $orderId, $_SESSION['user_id'] ?? null, $_POST,
        $_SESSION['refund_attempts'][$orderId] ?? []);
    if ($attempt === null) {
        http_response_code(403);
        exit;
    }
    $_SESSION['refund_attempts'][$orderId] = $attempt;
    header('Location: ' . $detailUrl, true, 303);
    exit;
}

if ($action === 'confirm_payment') {
    $result = 'failed';
    try {
        if (commerce_schema_state($pdo) !== 'ready') {
            $result = 'unavailable';
        } else {
            $result = record_full_cod_payment($pdo, (int) $orderId, (int) ($_SESSION['user_id'] ?? 0));
        }
    } catch (Throwable $exception) {
        $result = 'failed';
    }

    header('Location: ' . $detailUrl . '&result=' . rawurlencode($result));
    exit;
}

$targetStatus = $_POST['target_status'] ?? '';
if (!is_string($targetStatus) || !in_array($targetStatus, ['processing', 'completed', 'cancelled'], true)) {
    http_response_code(404);
    require __DIR__ . '/../../errors/404.php';
    exit;
}

$result = 'failed';
try {
    if (commerce_schema_state($pdo) !== 'ready') {
        $result = 'unavailable';
    } elseif ($targetStatus === 'cancelled') {
        $result = cancel_order_and_restore_stock(
            $pdo, (int) $orderId, (int) $_SESSION['user_id'], stock_automatic_tracking_enabled($config)
        );
    } else {
        $result = update_order_status($pdo, (int) $orderId, $targetStatus);
    }
} catch (Throwable $exception) {
    $result = 'failed';
}

header('Location: ' . $detailUrl . '&result=' . rawurlencode($result));
exit;
