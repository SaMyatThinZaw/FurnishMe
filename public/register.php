<?php
require __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/password_policy.php';

$error_message = '';
$success_message = '';
$username = '';
$email = '';
$account_inserted = false;
$inserted_account_id = null;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $csrf_token = $_POST['csrf_token'] ?? null;

    if (!is_string($csrf_token) || !csrf_verify($csrf_token)) {
        http_response_code(403);
        $error_message = 'Your session expired or the security token was invalid. Please reload this page and try again.';
    } elseif (isset($_POST['click'])) {
        require_abuse_budget('register');
        $submitted_username = $_POST['username'] ?? null;
        $submitted_email = $_POST['email'] ?? null;
        $password = $_POST['password'] ?? null;
        $password_confirm = $_POST['password_confirm'] ?? null;

        if (
            !is_string($submitted_username) ||
            !is_string($submitted_email) ||
            !is_string($password) ||
            !is_string($password_confirm)
        ) {
            $error_message = 'Please enter valid registration details.';
        } else {
            $username = trim($submitted_username);
            $email = trim($submitted_email);

            if ($username === '') {
                $error_message = 'Please enter a username.';
            } elseif (mb_strlen($username, 'UTF-8') > 100) {
                $error_message = 'Username must be 100 characters or fewer.';
            } elseif ($email === '') {
                $error_message = 'Please enter an email address.';
            } elseif (mb_strlen($email, 'UTF-8') > 190) {
                $error_message = 'Email address must be 190 characters or fewer.';
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $error_message = 'Please enter a valid email address.';
            } elseif ($password === '') {
                $error_message = 'Please enter a password.';
            } elseif ($password !== $password_confirm) {
                $error_message = 'Passwords do not match.';
            } elseif (($password_input_error = new_password_input_error($password)) !== null) {
                $error_message = $password_input_error;
            } else {
                $password_hash = new_password_hash($password);
                if ($password_hash === null) {
                    throw new RuntimeException('Password hashing is unavailable.');
                }
                $identity_lock_name = account_identity_lock_name($pdo);
                $identity_lock_acquired = $identity_lock_name !== null &&
                    account_identity_lock_acquire($pdo, $identity_lock_name, 10);

                if (!$identity_lock_acquired) {
                    $error_message = 'Registration is temporarily busy. Please try again in a moment.';
                } else {
                    try {
                        $check_user = $pdo->prepare(
                            'SELECT id FROM users
                            WHERE (username = :username_value OR email = :username_value_again)
                                OR (username = :email_value OR email = :email_value_again)
                            LIMIT 1'
                        );
                        $check_user->execute([
                            ':username_value' => $username,
                            ':username_value_again' => $username,
                            ':email_value' => $email,
                            ':email_value_again' => $email,
                        ]);

                        if ($check_user->fetch()) {
                            $error_message = 'That username or email is already registered.';
                        } else {
                            $insert_user = $pdo->prepare(
                                'INSERT INTO users (username, email, password_hash) VALUES (:username, :email, :password_hash)'
                            );

                            try {
                                $insert_user->execute([
                                    ':username' => $username,
                                    ':email' => $email,
                                    ':password_hash' => $password_hash,
                                ]);
                                $account_inserted = true;
                            } catch (PDOException $exception) {
                                $error_info = $exception->errorInfo;
                                if (
                                    $exception->getCode() === '23000' &&
                                    isset($error_info[1]) &&
                                    (int) $error_info[1] === 1062
                                ) {
                                    $error_message = 'That username or email is already registered.';
                                } else {
                                    $error_message = 'Registration could not be completed. Please try again.';
                                }
                            }

                            // Must run before any further SQL (including RELEASE_LOCK), which resets the driver's insert ID.
                            if ($account_inserted) {
                                try {
                                    $inserted_account_id = normalize_session_account_id($pdo->lastInsertId());
                                } catch (Throwable $exception) {
                                    $inserted_account_id = null;
                                }
                            }
                        }
                    } catch (PDOException $exception) {
                        $error_message = 'Registration could not be completed. Please try again.';
                    } finally {
                        if (!account_identity_lock_release($pdo, $identity_lock_name)) {
                            error_log('FurnishMe registration identity lock release could not be confirmed; any completed insert remains committed.');
                        }
                    }
                }
            }
        }
    }
}

if ($account_inserted && $inserted_account_id !== null) {
    try {
        app_session_login(['id' => $inserted_account_id, 'username' => $username, 'email' => $email, 'role' => 'customer']);
    } catch (SessionUnavailable $exception) {
        session_unavailable('Your account was created, but automatic sign-in could not be confirmed. Please sign in later. Do not register again.');
    }

    header('Location: index.php');
    exit;
}

if ($account_inserted) {
    error_log('FurnishMe registration created an account but its identifier could not be confirmed; automatic sign-in was skipped.');
    $success_message = 'Your account was created, but automatic sign-in could not be completed. Please sign in.';
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Register</title>
    <?php include(__DIR__ . '/../components/css.php'); ?>
    <link rel="stylesheet" href="<?= htmlspecialchars(app_url('css/auth-controls.css'), ENT_QUOTES, 'UTF-8') ?>?v=<?= (int) filemtime(__DIR__ . '/css/auth-controls.css') ?>">
    <script src="<?= htmlspecialchars(app_url('js/customer-profile.js'), ENT_QUOTES, 'UTF-8') ?>?v=<?= (int) filemtime(__DIR__ . '/js/customer-profile.js') ?>" defer></script>
</head>

<body>

    <?php include(__DIR__ . '/../components/header.php'); ?>
    <?php include(__DIR__ . '/../components/navbar.php'); ?>

    <!-- register form start  -->

    <div class="register-form">
        <form action="register.php" method="post">
            <h3>Create an Account</h3>
            <p class="auth-subtitle">Start shopping with FurnishMe.</p>
            <?php echo csrf_field(); ?>

            <!-- Display error message -->
            <?php if (!empty($error_message)) { ?>
                <div class="error-message auth-form-feedback auth-form-feedback-error">
                    <?php echo $error_message; ?>
                </div>
            <?php } ?>

            <!-- Display success message -->
            <?php if (!empty($success_message)) { ?>
                <div class="success-message auth-form-feedback auth-form-feedback-success">
                    <?php echo $success_message; ?>
                </div>
            <?php } ?>

            <div class="auth-form-field">
                <div class="floating-field">
                    <input type="text" id="register-username" name="username" class="box" value="<?php echo htmlspecialchars($username, ENT_QUOTES, 'UTF-8'); ?>" required autocomplete="username" placeholder=" ">
                    <label for="register-username">Username</label>
                </div>
            </div>
            <div class="auth-form-field">
                <div class="floating-field">
                    <input type="email" id="register-email" name="email" class="box" value="<?php echo htmlspecialchars($email, ENT_QUOTES, 'UTF-8'); ?>" required autocomplete="email" placeholder=" ">
                    <label for="register-email">Email</label>
                </div>
            </div>
            <div class="auth-form-field">
                <div class="password-control floating-field">
                    <input type="password" id="register-password" name="password" class="box" required minlength="8" autocomplete="new-password" aria-describedby="register-password-help" placeholder=" ">
                    <label for="register-password">Password</label>
                    <button type="button" class="password-toggle" aria-controls="register-password" aria-label="Show password" hidden><i class="bi bi-eye" aria-hidden="true"></i></button>
                </div>
                <small id="register-password-help">Use at least 8 characters.</small>
            </div>
            <div class="auth-form-field">
                <div class="password-control floating-field">
                    <input type="password" id="register-password-confirm" name="password_confirm" class="box" required autocomplete="new-password" placeholder=" ">
                    <label for="register-password-confirm">Confirm Password</label>
                    <button type="button" class="password-toggle" aria-controls="register-password-confirm" aria-label="Show password" hidden><i class="bi bi-eye" aria-hidden="true"></i></button>
                </div>
            </div>
            <input type="submit" value="Create Account" name="click" class="btn">
            <p class="auth-switch">Already have an account? <a href="login.php">Log In</a></p>
        </form>
    </div>

    <!-- register form end  -->

    <?php include(__DIR__ . '/../components/footer.php'); ?>
    <?php include(__DIR__ . '/../components/js.php'); ?>

</body>

</html>
