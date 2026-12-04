<?php

declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';
require __DIR__ . '/_adjustment.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    admin_stock_error(405, 'Open a stock adjustment form to submit an adjustment.');
    return;
}

$csrfToken = $_POST['csrf_token'] ?? null;
if (!is_string($csrfToken) || !csrf_verify($csrfToken)) {
    admin_stock_error(403, 'The form security check failed. Reopen the stock adjustment and try again.');
    return;
}

$step = $_POST['step'] ?? '';
if (!in_array($step, ['review', 'apply', 'edit', 'lookup'], true)) {
    admin_stock_error(400, 'Choose an action from the stock adjustment form.');
    return;
}

$input = admin_stock_form_input($_POST);
$validation = validate_stock_adjustment_fields($input);
$values = $validation['values'];
$errors = $validation['errors'];
if ($errors !== []) {
    http_response_code(422);
    $message = $values['product_id'] === null ? 'Select a valid product from the stock overview.' : null;
    if (isset($errors['operation_id']) || $step !== 'review') {
        admin_stock_error(422, 'This adjustment form is invalid. Reopen the adjustment and review it again.');
    } else {
        admin_stock_show_form($pdo, $values['product_id'], $input, $errors, $message);
    }
    return;
}

$token = admin_stock_review_token($stockAdminId, $input);
$submittedToken = $_POST['review_token'] ?? null;
if ($step !== 'review' && (!is_string($submittedToken) || !hash_equals($token, $submittedToken))) {
    admin_stock_error(409, 'This submission does not match the reviewed adjustment. Open a stock adjustment form and review the intended values.');
    return;
}

if ($step === 'edit') {
    admin_stock_show_form($pdo, $values['product_id'], $input);
    return;
}

if ($step === 'review') {
    $schemaState = admin_stock_schema_state($pdo);
    if (!stock_manual_schema_ready($schemaState)) {
        admin_stock_error(503, admin_stock_schema_message($schemaState));
        return;
    }
    try {
        $product = admin_stock_product($pdo, $values['product_id']);
    } catch (Throwable) {
        admin_stock_error(503, 'The product could not be loaded. Please try again later.');
        return;
    }
    if ($product === null) {
        admin_stock_error(404, 'This product could not be found. Select a product from the stock overview.');
        return;
    }
    admin_stock_show_review($product, $values, $token);
    return;
}

$result = $step === 'lookup'
    ? lookup_stock_adjustment($pdo, $stockAdminId, $input)
    : apply_manual_stock_adjustment($pdo, $stockAdminId, $input);

if ($result['discard_connection']) {
    $pdo = null;
    if ($step === 'apply') {
        try {
            $pdo = createDatabaseConnection($config);
            $result = lookup_stock_adjustment($pdo, $stockAdminId, $input);
        } catch (Throwable) {
            admin_stock_show_lookup($values, $token);
            return;
        }
        if (!in_array($result['status'], ['replayed', 'operation_conflict'], true)) {
            admin_stock_show_lookup($values, $token);
            return;
        }
    }
}

$status = $result['status'];
if (in_array($status, ['applied', 'replayed'], true)) {
    header('Location: ' . admin_stock_url('history.php', ['movement_id' => $result['movement']['id']]), true, 303);
} elseif ($status === 'operation_conflict') {
    admin_stock_error(409, 'This operation was already used for a different adjustment. Check Stock Movement History before continuing.');
} elseif ($step === 'lookup' || $status === 'duplicate_operation') {
    admin_stock_show_lookup($values, $token);
} elseif (in_array($status, ['insufficient_stock', 'stock_overflow'], true)) {
    http_response_code(422);
    $message = $status === 'insufficient_stock'
        ? 'There is not enough current stock for this reduction. Review the latest quantity and try again.'
        : 'This addition would exceed the maximum stock quantity. Review the latest quantity and try again.';
    admin_stock_show_form($pdo, $values['product_id'], $input, [], $message);
} elseif ($status === 'product_not_found') {
    admin_stock_error(404, 'This product could not be found. Select a product from the stock overview.');
} elseif ($status === 'invalid_admin') {
    admin_stock_error(403, 'Current administrator authorization could not be verified.');
} elseif (str_starts_with($status, 'schema_')) {
    $serviceState = substr($status, strlen('schema_'));
    admin_stock_error(503, admin_stock_schema_message(admin_stock_schema_state($pdo, $serviceState)));
} else {
    admin_stock_error(503, 'The adjustment could not be recorded. Please try again later.');
}
