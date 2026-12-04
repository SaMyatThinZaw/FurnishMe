<?php
require __DIR__ . '/../app/bootstrap.php';

block_admin_from_customer_area();

if (!isset($_SESSION['user_id']) || !filter_var($_SESSION['user_id'], FILTER_VALIDATE_INT)) {
    header('Location: ' . app_url('login.php?return_to=account'));
    exit;
}

$userId = (int) $_SESSION['user_id'];
$account = [
    'id' => $userId,
    'username' => '',
    'email' => '',
    'created_at' => null,
    'is_active' => 1,
];
$memberSinceLabel = 'Unavailable';
$accountError = '';
$ordersError = '';
$schemaState = 'missing';
$orderSummary = [
    'total' => 0,
    'in_progress' => 0,
    'completed' => 0,
    'cancelled' => 0,
];

try {
    $accountStatement = $pdo->prepare(
        'SELECT id, username, email, is_active, created_at
         FROM users
         WHERE id = :user_id
         LIMIT 1'
    );
    $accountStatement->execute(['user_id' => $userId]);
    $account = $accountStatement->fetch(PDO::FETCH_ASSOC);
    if ($account === false) {
        $accountError = 'Your account could not be loaded.';
        $account = [
            'id' => $userId,
            'username' => '',
            'email' => '',
            'created_at' => null,
            'is_active' => 1,
        ];
    } else {
        $account['is_active'] = (int) ($account['is_active'] ?? 1);
        $createdAtValue = trim((string) ($account['created_at'] ?? ''));
        if ($createdAtValue !== '') {
            try {
                $memberSinceDate = new DateTimeImmutable((string) $account['created_at']);
                $memberSinceLabel = $memberSinceDate->format('F j, Y');
            } catch (Exception $exception) {
                $memberSinceLabel = 'Unavailable';
            }
        }
    }
} catch (PDOException $exception) {
    $accountError = 'Your account could not be loaded at this time.';
}

try {
    $schemaState = commerce_schema_state($pdo);
} catch (PDOException $exception) {
    $schemaState = 'error';
}

if ($schemaState === 'ready') {
    try {
        $summaryStatement = $pdo->prepare(
            'SELECT
                COUNT(*) AS total_orders,
                SUM(CASE WHEN status IN (\'pending\', \'processing\') THEN 1 ELSE 0 END) AS in_progress,
                SUM(CASE WHEN status = \'completed\' THEN 1 ELSE 0 END) AS completed,
                SUM(CASE WHEN status = \'cancelled\' THEN 1 ELSE 0 END) AS cancelled
             FROM orders
             WHERE user_id = :user_id'
        );
        $summaryStatement->execute(['user_id' => $userId]);
        $summaryRow = $summaryStatement->fetch(PDO::FETCH_ASSOC);

        if ($summaryRow === false) {
            throw new PDOException('Order overview query returned no result.');
        }
        $orderSummary['total'] = (int) $summaryRow['total_orders'];
        $orderSummary['in_progress'] = (int) ($summaryRow['in_progress'] ?? 0);
        $orderSummary['completed'] = (int) ($summaryRow['completed'] ?? 0);
        $orderSummary['cancelled'] = (int) ($summaryRow['cancelled'] ?? 0);
    } catch (PDOException $exception) {
        $ordersError = 'Order overview is temporarily unavailable. Please try again later.';
    }
} else {
    $ordersError = commerce_schema_message($schemaState, ($_SESSION['role'] ?? '') === 'admin');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Account | FurnishMe</title>
    <?php include __DIR__ . '/../components/css.php'; ?>
</head>
<body class="storefront-page customer-account-page">
    <?php include __DIR__ . '/../components/header.php'; ?>
    <?php include __DIR__ . '/../components/navbar.php'; ?>

    <main class="storefront-main customer-account-main">
        <section class="storefront-page-header" aria-labelledby="account-title">
            <h1 class="storefront-page-title" id="account-title">My Account</h1>
            <p class="storefront-page-description">Manage your personal information and view your order activity.</p>
        </section>

        <section class="customer-account-panel" aria-labelledby="account-information-title">
            <div class="customer-account-panel-heading">
                <h2 id="account-information-title"><i class="bi bi-person" aria-hidden="true"></i>Account Information</h2>
                <a class="customer-account-action customer-account-action-secondary" href="<?= htmlspecialchars(app_url('profile.php'), ENT_QUOTES, 'UTF-8') ?>"><i class="bi bi-pencil" aria-hidden="true"></i>Edit Profile</a>
            </div>
            <?php if ($accountError !== ''): ?>
                <p class="commerce-message commerce-message-error"><?= htmlspecialchars($accountError, ENT_QUOTES, 'UTF-8') ?></p>
            <?php else: ?>
                <dl class="customer-account-information">
                    <div><dt>Username</dt><dd><?= htmlspecialchars((string) $account['username'], ENT_QUOTES, 'UTF-8') ?></dd></div>
                    <div><dt>Email Address</dt><dd><?= htmlspecialchars((string) $account['email'], ENT_QUOTES, 'UTF-8') ?></dd></div>
                    <div><dt>Member Since</dt><dd><?= htmlspecialchars($memberSinceLabel, ENT_QUOTES, 'UTF-8') ?></dd></div>
                    <div><dt>Account Status</dt><dd><span class="customer-account-status <?= (int) $account['is_active'] === 1 ? 'customer-account-status-active' : 'customer-account-status-inactive' ?>"><?= (int) $account['is_active'] === 1 ? 'Active' : 'Inactive' ?></span></dd></div>
                </dl>
            <?php endif; ?>
        </section>

        <section class="customer-account-panel" aria-labelledby="account-orders-title">
            <div class="customer-account-panel-heading">
                <h2 id="account-orders-title"><i class="bi bi-bag" aria-hidden="true"></i>Order Overview</h2>
                <a class="customer-account-action customer-account-action-primary" href="<?= htmlspecialchars(app_url('orders.php'), ENT_QUOTES, 'UTF-8') ?>"><i class="bi bi-list-ul" aria-hidden="true"></i>View All Orders</a>
            </div>
            <?php if ($ordersError !== ''): ?>
                <p class="commerce-message commerce-message-warning"><?= htmlspecialchars($ordersError, ENT_QUOTES, 'UTF-8') ?></p>
            <?php else: ?>
                <div class="customer-account-stat-grid">
                    <?php foreach ([
                        ['total', 'Total Orders', 'neutral', 'bi-bag'],
                        ['in_progress', 'In Progress', 'amber', 'bi-clock'],
                        ['completed', 'Completed', 'green', 'bi-check-circle'],
                        ['cancelled', 'Cancelled', 'red', 'bi-x-circle'],
                    ] as [$key, $label, $tone, $icon]): ?>
                        <div class="customer-account-stat customer-account-stat-<?= $tone ?>">
                            <span><i class="bi <?= $icon ?>" aria-hidden="true"></i><?= $label ?></span>
                            <strong><?= (int) $orderSummary[$key] ?></strong>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <?php include __DIR__ . '/../components/footer.php'; ?>
    <?php include __DIR__ . '/../components/js.php'; ?>
</body>
</html>
