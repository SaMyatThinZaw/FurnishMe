<?php
/**
 * Reusable administrator authorization helpers.
 */

/**
 * Normalises a session account identifier without lossy casting.
 *
 * Returns a positive integer or null when the value is absent, an array,
 * a malformed string, an out-of-range value or any other invalid type.
 */
function normalize_session_account_id($value): ?int
{
    if (is_int($value)) {
        return $value > 0 ? $value : null;
    }

    if (!is_string($value) || preg_match('/\A[1-9][0-9]*\z/', $value) !== 1) {
        return null;
    }

    $accountId = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($accountId === false || (string) $accountId !== $value) {
        return null;
    }

    return $accountId;
}

/**
 * Resolves the authenticated session account against the current users row.
 *
 * The session identifies the account; the current row decides its active
 * status and role. Only authorization-relevant columns are read.
 *
 * Returns an array with:
 *  - status: active | inactive | missing | invalid | invalid_session | error
 *  - id:     validated account id, or null
 *  - role:   validated current role, or null
 */
function resolve_session_account(PDO $pdo, $sessionUserId): array
{
    $accountId = normalize_session_account_id($sessionUserId);
    if ($accountId === null) {
        return ['status' => 'invalid_session', 'id' => null, 'role' => null];
    }

    try {
        $statement = $pdo->prepare(
            'SELECT id, role, is_active FROM users WHERE id = :id LIMIT 1'
        );
        if ($statement === false || !$statement->execute(['id' => $accountId])) {
            return ['status' => 'error', 'id' => null, 'role' => null];
        }
        $account = $statement->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $exception) {
        return ['status' => 'error', 'id' => null, 'role' => null];
    }

    if ($account === false) {
        return ['status' => 'missing', 'id' => null, 'role' => null];
    }

    $rowId = normalize_session_account_id($account['id'] ?? null);
    if ($rowId === null || $rowId !== $accountId) {
        return ['status' => 'invalid', 'id' => null, 'role' => null];
    }

    $role = $account['role'] ?? null;
    if (!is_string($role) || !in_array($role, ['admin', 'customer'], true)) {
        return ['status' => 'invalid', 'id' => $rowId, 'role' => null];
    }

    $isActive = $account['is_active'] ?? null;
    if (!in_array($isActive, [1, '1'], true)) {
        return ['status' => 'inactive', 'id' => $rowId, 'role' => $role];
    }

    return ['status' => 'active', 'id' => $rowId, 'role' => $role];
}

/**
 * Removes stale authentication identity and authority while preserving
 * unrelated public-form cooldowns. Shopping operations belong to the revoked identity.
 */
function clear_session_authentication(): void
{
    // Revoked identities must not become guests carrying account-specific operations.
    unset($_SESSION['user_id'], $_SESSION['username'], $_SESSION['email'], $_SESSION['role'], $_SESSION['is_active'],
        $_SESSION['cart'], $_SESSION['cart_revision'], $_SESSION['cart_add_secret'], $_SESSION['cart_add_receipts'],
        $_SESSION['checkout_token'], $_SESSION['checkout_intent'], $_SESSION['csrf_token'], $_SESSION['cart_flash'],
        $_SESSION['refund_attempts'], $_SESSION['stock_review_key'], $_SESSION['contact_success_message'], $_SESSION['delivery_saved_order_id'],
        $_SESSION['_auth_started'], $_SESSION['_last_seen']);
}

/**
 * Fails closed with a controlled generic response for authorization lookups.
 */
function authorization_unavailable(): void
{
    http_response_code(503);
    header('Content-Type: text/html; charset=UTF-8');
    header('Retry-After: 60');
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Service Unavailable | FurnishMe</title>
</head>
<body>
    <main>
        <h1>Service Unavailable</h1>
        <p>This area is temporarily unavailable. Please try again later.</p>
    </main>
</body>
</html>
    <?php
    exit;
}

function current_session_account(): array
{
    global $pdo;
    static $resolved = [];

    $accountId = normalize_session_account_id($_SESSION['user_id'] ?? null);
    if ($accountId === null) {
        return ['status' => 'invalid_session', 'id' => null, 'role' => null];
    }
    if (!($pdo instanceof PDO)) {
        return ['status' => 'error', 'id' => null, 'role' => null];
    }
    if (!isset($resolved[$accountId])) {
        $resolved[$accountId] = resolve_session_account($pdo, $accountId);
    }

    return $resolved[$accountId];
}

function current_account_role(): ?string
{
    $account = current_session_account();

    return $account['status'] === 'active' ? $account['role'] : null;
}

function block_admin_from_customer_area(?callable $respondToDenial = null): void
{
    if (!session_has_authentication_state($_SESSION)) {
        return;
    }

    $account = current_session_account();
    if ($account['status'] === 'error') {
        if ($respondToDenial !== null) {
            $respondToDenial(503, 'Your account status could not be verified. Try again shortly.');
        }
        authorization_unavailable();
    }

    $isReadRequest = in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true);
    if ($account['status'] !== 'active') {
        clear_session_authentication();
        // A revoked identity must not fall through to guest cart mutation on this request.
        if ($isReadRequest) {
            return;
        }
    } else {
        $_SESSION['role'] = $account['role'];
        if ($account['role'] === 'customer') {
            return;
        }
        if ($isReadRequest) {
            header('Location: ' . app_url('admin/index.php'));
            exit;
        }
    }

    if ($respondToDenial !== null) {
        $respondToDenial(403, 'This customer action is not available for your account. Reload the page before continuing.');
    }
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('This customer action is not available for your account.');
}

/**
 * Guards administrator requests using the current database role.
 */
function require_admin(): void
{
    global $pdo;

    if (!($pdo instanceof PDO)) {
        authorization_unavailable();
    }

    $account = resolve_session_account($pdo, $_SESSION['user_id'] ?? null);

    if ($account['status'] === 'error') {
        authorization_unavailable();
    }

    if (in_array($account['status'], ['invalid_session', 'inactive', 'missing', 'invalid'], true)) {
        if (session_has_authentication_state($_SESSION)) {
            clear_session_authentication();
        }
        header('Location: ' . app_url('login.php'));
        exit;
    }

    $_SESSION['role'] = $account['role'];

    if ($account['role'] === 'admin') {
        return;
    }

    require __DIR__ . '/../public/errors/403.php';
    exit;
}
