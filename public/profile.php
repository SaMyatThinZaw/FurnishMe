<?php
require __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/password_policy.php';
retire_identifier_cookie();

$currentAccount = current_session_account();

if ($currentAccount['status'] === 'error') {
    authorization_unavailable();
}

if ($currentAccount['status'] !== 'active') {
    if (session_has_authentication_state($_SESSION)) {
        clear_session_authentication();
    }
    header('Location: ' . app_url('login.php?return_to=profile'));
    exit;
}

$_SESSION['role'] = $currentAccount['role'];
$userId = (int) $currentAccount['id'];
$successMessage = '';
$errorMessage = '';
$username = '';
$email = '';
$memberSince = null;
$memberSinceLabel = 'Unavailable';
$attemptedUsername = '';

try {
    $userStatement = $pdo->prepare(
        'SELECT username, email, is_active, created_at
         FROM users
         WHERE id = :user_id
         LIMIT 1'
    );
    $userStatement->execute(['user_id' => $userId]);
    $user = $userStatement->fetch(PDO::FETCH_ASSOC);
    if ($user === false) {
        $errorMessage = 'Your account could not be loaded.';
    } else {
        $username = (string) ($user['username'] ?? '');
        $email = (string) ($user['email'] ?? '');
        $memberSince = $user['created_at'] ?? null;
        $createdAtValue = trim((string) ($memberSince ?? ''));
        if ($createdAtValue !== '') {
            try {
                $memberSinceDate = new DateTimeImmutable((string) $memberSince);
                $memberSinceLabel = $memberSinceDate->format('F j, Y');
            } catch (Exception $exception) {
                $memberSinceLabel = 'Unavailable';
            }
        }
    }
} catch (PDOException $exception) {
    $errorMessage = 'Your profile could not be loaded at this time.';
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? null;
    if (!is_string($csrfToken) || !csrf_verify($csrfToken)) {
        http_response_code(403);
        $errorMessage = 'Your session expired or the security token was invalid. Please reload this page and try again.';
    } else {
        require_abuse_budget('profile', (string) $userId);
        $submittedUsername = $_POST['username'] ?? null;
        $currentPassword = $_POST['current_password'] ?? null;

        if (!is_string($submittedUsername) || !verification_password_valid($currentPassword)) {
            $errorMessage = 'Please provide a valid username and current password.';
        } else {
            $attemptedUsername = trim($submittedUsername);
            $newUsername = $attemptedUsername;
            if ($newUsername === '') {
                $errorMessage = 'Please enter a username.';
            } elseif (mb_strlen($newUsername, 'UTF-8') > 100) {
                $errorMessage = 'Username must be 100 characters or fewer.';
            } else {
                $userLookup = $pdo->prepare(
                    'SELECT id, username, email, password_hash, is_active
                     FROM users
                     WHERE id = :user_id
                     LIMIT 1'
                );
                $userLookup->execute(['user_id' => $userId]);
                $currentUser = $userLookup->fetch(PDO::FETCH_ASSOC);

                if ($currentUser === false) {
                    $errorMessage = 'Your account could not be found.';
                } elseif ((int) ($currentUser['is_active'] ?? 0) !== 1) {
                    $errorMessage = 'This account is inactive and cannot be updated.';
                } elseif (!password_verify($currentPassword, (string) ($currentUser['password_hash'] ?? ''))) {
                    $errorMessage = 'The current password is incorrect.';
                } else {
                    $normalizedUsername = $newUsername;
                    if ($normalizedUsername === (string) ($currentUser['username'] ?? '')) {
                        $successMessage = 'Your username is already up to date.';
                        $username = $normalizedUsername;
                    } else {
                        $identityLockName = account_identity_lock_name($pdo);
                        $identityLockAcquired = $identityLockName !== null &&
                            account_identity_lock_acquire($pdo, $identityLockName, 10);

                        if (!$identityLockAcquired) {
                            $errorMessage = 'Your username could not be saved right now. Please try again.';
                        } else {
                            try {
                                $lockedLookup = $pdo->prepare(
                                    'SELECT id, username, email, is_active
                                     FROM users
                                     WHERE id = :user_id
                                     LIMIT 1'
                                );
                                $lockedLookup->execute(['user_id' => $userId]);
                                $lockedUser = $lockedLookup->fetch(PDO::FETCH_ASSOC);

                                if ($lockedUser === false) {
                                    $errorMessage = 'Your account could not be found.';
                                } elseif ((int) ($lockedUser['is_active'] ?? 0) !== 1) {
                                    $errorMessage = 'This account is inactive and cannot be updated.';
                                } else {
                                    $duplicateCheck = $pdo->prepare(
                                        'SELECT id FROM users
                                         WHERE id != :user_id
                                             AND (username = :username_check OR email = :username_check_again)
                                         LIMIT 1'
                                    );
                                    $duplicateCheck->execute([
                                        ':user_id' => $userId,
                                        ':username_check' => $normalizedUsername,
                                        ':username_check_again' => $normalizedUsername,
                                    ]);
                                    if ($duplicateCheck->fetch() !== false) {
                                        $errorMessage = 'That username is already in use. Please choose a different one.';
                                    } else {
                                        $updateStatement = $pdo->prepare(
                                            'UPDATE users SET username = :username, updated_at = CURRENT_TIMESTAMP WHERE id = :user_id AND is_active = 1'
                                        );
                                        $updateStatement->execute([
                                            'username' => $normalizedUsername,
                                            'user_id' => $userId,
                                        ]);

                                        if ($updateStatement->rowCount() === 0) {
                                            $errorMessage = 'This username could not be saved. Please try again.';
                                        } else {
                                            // The UPDATE is committed. A later session failure must not invite another write.
                                            $_SESSION['username'] = $normalizedUsername;
                                            try {
                                                app_session_persist();
                                            } catch (SessionUnavailable $exception) {
                                                session_unavailable('Your username was saved, but your session could not be refreshed. Please sign in again later. Do not repeat the update.');
                                            }

                                            $username = (string) $normalizedUsername;
                                            $email = (string) ($currentUser['email'] ?? '');
                                            $successMessage = 'Your username was updated successfully.';
                                        }
                                    }
                                }
                            } catch (PDOException $exception) {
                                $errorInfo = $exception->errorInfo;
                                if ($exception->getCode() === '23000' && isset($errorInfo[1]) && (int) $errorInfo[1] === 1062) {
                                    $errorMessage = 'That username is already in use. Please choose a different one.';
                                } else {
                                    $errorMessage = 'Your username could not be updated. Please try again.';
                                }
                            } finally {
                                if (!account_identity_lock_release($pdo, $identityLockName)) {
                                    error_log('FurnishMe profile identity lock release could not be confirmed; any completed update remains committed.');
                                }
                            }
                        }
                    }
                }
            }
        }
    }
}

if ($attemptedUsername !== '' && $errorMessage !== '') {
    $username = $attemptedUsername;
} elseif ($username === '' && isset($user)) {
    $username = (string) ($user['username'] ?? '');
}

if ($currentAccount['role'] === 'admin'):
    $adminActiveSection = 'account';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Account Settings | FurnishMe Admin</title>
    <?php require_once __DIR__ . '/../components/favicon.php'; ?>
    <link rel="stylesheet" href="<?= htmlspecialchars(shared_stylesheet_url(), ENT_QUOTES, 'UTF-8') ?>">
    <link rel="stylesheet" href="css/admin.css?v=<?= (int) filemtime(__DIR__ . '/css/admin.css'); ?>">
</head>
<body class="admin-body">
    <div class="admin-shell">
        <?php require __DIR__ . '/../components/admin_sidebar.php'; ?>

        <main class="admin-main admin-account-settings">
            <header class="admin-dash-header admin-page-hero admin-account-header">
                <div class="admin-page-hero-copy">
                    <p class="admin-eyebrow">FurnishMe Admin</p>
                    <h1>Account Settings</h1>
                    <a class="admin-dashboard-link" href="<?= htmlspecialchars(app_url('admin/index.php'), ENT_QUOTES, 'UTF-8') ?>">Dashboard</a>
                </div>
            </header>

            <div class="admin-account-grid">
                <section class="admin-panel admin-account-card" aria-labelledby="admin-account-title">
                    <h2 id="admin-account-title">Change Username</h2>
                    <p class="admin-account-intro">Update the username used to sign in.</p>

                    <?php if ($errorMessage !== ''): ?>
                        <p class="admin-message admin-message-error" role="alert"><?= htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8') ?></p>
                    <?php endif; ?>
                    <?php if ($successMessage !== ''): ?>
                        <p class="admin-message admin-message-success" role="status"><?= htmlspecialchars($successMessage, ENT_QUOTES, 'UTF-8') ?></p>
                    <?php endif; ?>

                    <form class="admin-account-form" action="profile.php" method="post" novalidate>
                        <?= csrf_field(); ?>
                        <div class="admin-account-field">
                            <label for="profile-username">Username</label>
                            <input id="profile-username" type="text" name="username" maxlength="100" value="<?= htmlspecialchars($username, ENT_QUOTES, 'UTF-8') ?>" required>
                        </div>

                        <div class="admin-account-field">
                            <label for="current-password">Current Password</label>
                            <input id="current-password" type="password" name="current_password" autocomplete="current-password" aria-describedby="admin-account-password-help" required>
                            <p class="admin-account-help" id="admin-account-password-help">Required to confirm username changes.</p>
                        </div>

                        <div class="admin-account-actions">
                            <button type="submit" class="admin-btn admin-btn-primary">Save Username</button>
                        </div>
                    </form>
                </section>

                <section class="admin-panel admin-account-card admin-account-info" aria-labelledby="admin-account-info-title">
                    <h2 id="admin-account-info-title">Account Information</h2>
                    <dl class="admin-account-info-list">
                        <div class="admin-account-info-row">
                            <dt>Account Role</dt>
                            <dd><span class="admin-account-role">Administrator</span></dd>
                        </div>
                        <div class="admin-account-info-row">
                            <dt>Email</dt>
                            <dd><?= htmlspecialchars($email !== '' ? $email : 'Unavailable', ENT_QUOTES, 'UTF-8') ?></dd>
                        </div>
                        <div class="admin-account-info-row">
                            <dt>Member Since</dt>
                            <dd><?= htmlspecialchars($memberSinceLabel, ENT_QUOTES, 'UTF-8') ?></dd>
                        </div>
                    </dl>
                    <p class="admin-account-help admin-account-info-note">Account information is display-only.</p>
                </section>
            </div>
        </main>
    </div>
</body>
</html>
<?php else: ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Profile | FurnishMe</title>
    <?php include __DIR__ . '/../components/css.php'; ?>
    <link rel="stylesheet" href="<?= htmlspecialchars(app_url('css/customer-profile.css'), ENT_QUOTES, 'UTF-8') ?>?v=<?= (int) filemtime(__DIR__ . '/css/customer-profile.css') ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(app_url('css/auth-controls.css'), ENT_QUOTES, 'UTF-8') ?>?v=<?= (int) filemtime(__DIR__ . '/css/auth-controls.css') ?>">
    <script src="<?= htmlspecialchars(app_url('js/customer-profile.js'), ENT_QUOTES, 'UTF-8') ?>?v=<?= (int) filemtime(__DIR__ . '/js/customer-profile.js') ?>" defer></script>
</head>
<body class="storefront-page customer-profile-page">
    <?php include __DIR__ . '/../components/header.php'; ?>
    <?php include __DIR__ . '/../components/navbar.php'; ?>

    <main class="storefront-main customer-profile-main">
        <section class="storefront-page-header" aria-labelledby="profile-title">
            <div class="storefront-page-heading-row">
                <div><h1 class="storefront-page-title" id="profile-title">My Profile</h1><p class="storefront-page-description">Manage your profile information.</p></div>
                <a class="customer-profile-back" href="<?= htmlspecialchars(app_url('account.php'), ENT_QUOTES, 'UTF-8') ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i>Back to Account</a>
            </div>
        </section>

        <?php if ($errorMessage !== ''): ?>
            <p class="commerce-message commerce-message-error" role="alert"><?= htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>
        <?php if ($successMessage !== ''): ?>
            <p class="commerce-message commerce-message-success" role="status"><?= htmlspecialchars($successMessage, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>

        <div class="customer-profile-layout">
            <section class="customer-profile-panel customer-profile-edit" aria-labelledby="profile-edit-title">
                <h2 id="profile-edit-title"><i class="bi bi-pencil-square" aria-hidden="true"></i>Edit Username</h2>
                <form class="customer-profile-form" action="profile.php" method="post" novalidate>
                    <?= csrf_field(); ?>
                    <div class="customer-profile-field">
                        <div class="floating-field">
                            <input id="profile-username" type="text" name="username" autocomplete="username" maxlength="100" value="<?= htmlspecialchars($username, ENT_QUOTES, 'UTF-8') ?>" required placeholder=" ">
                            <label for="profile-username">Username</label>
                        </div>
                    </div>
                    <div class="customer-profile-field">
                        <div class="password-control floating-field">
                            <input id="current-password" type="password" name="current_password" autocomplete="current-password" aria-describedby="customer-profile-password-help" required placeholder=" ">
                            <label for="current-password">Current Password</label>
                            <button type="button" class="password-toggle" aria-controls="current-password" aria-label="Show password" hidden><i class="bi bi-eye" aria-hidden="true"></i></button>
                        </div>
                        <p class="customer-profile-help" id="customer-profile-password-help">Required to confirm your identity.</p>
                    </div>
                    <button type="submit" class="customer-profile-save">Save Username</button>
                </form>
            </section>
            <section class="customer-profile-panel customer-profile-info" aria-labelledby="profile-info-title">
                <h2 id="profile-info-title"><i class="bi bi-person-circle" aria-hidden="true"></i>Account Information</h2>
                <dl>
                    <div><dt>Email Address</dt><dd><?= htmlspecialchars($email !== '' ? $email : 'Unavailable', ENT_QUOTES, 'UTF-8') ?></dd></div>
                    <div><dt>Member Since</dt><dd><?= htmlspecialchars($memberSinceLabel, ENT_QUOTES, 'UTF-8') ?></dd></div>
                </dl>
                <p class="customer-profile-help">These account details are read-only.</p>
            </section>
        </div>
    </main>

    <?php include __DIR__ . '/../components/footer.php'; ?>
    <?php include __DIR__ . '/../components/js.php'; ?>
</body>
</html>
<?php endif; ?>
