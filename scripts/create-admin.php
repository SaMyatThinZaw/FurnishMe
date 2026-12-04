<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "This command can only be run from the command line.\n";
    exit(1);
}

if ($argc !== 2 || $argv[1] !== 'create') {
    fwrite(STDERR, "Usage: php scripts/create-admin.php create\n");
    exit(2);
}

function failAdminSetup(string $message, int $exitCode = 1): void
{
    fwrite(STDERR, "Administrator setup failed: {$message}\n");
    exit($exitCode);
}

function readInput(string $label): string
{
    fwrite(STDOUT, $label);
    $input = fgets(STDIN);

    if ($input === false) {
        failAdminSetup('Could not read input. Please run the command in an interactive terminal.');
    }

    return rtrim($input, "\r\n");
}

function characterCount(string $value): ?int
{
    $count = preg_match_all('/./us', $value);

    return $count === false ? null : $count;
}

/** Passwords travel only through a private pipe, never command arguments. */
function readSecret(string $label): string
{
    fwrite(STDOUT, $label);
    if (!function_exists('stream_isatty') || !stream_isatty(STDIN)) {
        failAdminSetup('Password entry requires a private interactive terminal.');
    }
    if (PHP_OS_FAMILY === 'Windows') {
        $command = ['powershell.exe', '-NoProfile', '-Command',
            '$s = Read-Host -AsSecureString; $p = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($s); try { [Console]::Out.Write([Runtime.InteropServices.Marshal]::PtrToStringBSTR($p)) } finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($p) }'];
        $process = proc_open($command, [0 => STDIN, 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
        if (!is_resource($process)) {
            failAdminSetup('Secure password entry is unavailable.');
        }
        $value = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($process) !== 0 || !is_string($value)) {
            failAdminSetup('Secure password entry failed.');
        }
        return $value;
    }
    if (!function_exists('stream_isatty') || !stream_isatty(STDIN)) {
        failAdminSetup('Password entry requires a private interactive terminal.');
    }
    $mode = shell_exec('stty -g');
    if (!is_string($mode) || trim($mode) === '' || !preg_match('/\A[0-9a-f:;]+\z/i', trim($mode))) {
        failAdminSetup('Secure terminal input is unavailable.');
    }
    try {
        exec('stty -echo', $unused, $status);
        if ($status !== 0) {
            failAdminSetup('Could not disable terminal echo.');
        }
        return readInput('');
    } finally {
        exec('stty ' . escapeshellarg(trim($mode)));
        fwrite(STDOUT, "\n");
    }
}

function adminExists(PDO $pdo): bool
{
    $query = $pdo->prepare('SELECT 1 FROM users WHERE role = :role LIMIT 1');
    $query->execute([':role' => 'admin']);

    return $query->fetchColumn() !== false;
}

function accountExists(PDO $pdo, string $username, string $email): bool
{
    $query = $pdo->prepare(
        'SELECT 1 FROM users
        WHERE (username = :username_value OR email = :username_value_again)
            OR (username = :email_value OR email = :email_value_again)
        LIMIT 1'
    );
    $query->execute([
        ':username_value' => $username,
        ':username_value_again' => $username,
        ':email_value' => $email,
        ':email_value_again' => $email,
    ]);

    return $query->fetchColumn() !== false;
}

$projectRoot = dirname(__DIR__);
$configPath = $projectRoot . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'config.local.php';

if (!is_file($configPath) || !is_readable($configPath)) {
    failAdminSetup(
        'config/config.local.php is missing or unreadable. Copy config/config.example.php ' .
        'to config/config.local.php and configure it first.'
    );
}

try {
    $config = require $configPath;
} catch (Throwable $exception) {
    failAdminSetup('Could not load config/config.local.php. Check the local configuration file.');
}

if (!is_array($config)) {
    failAdminSetup('config/config.local.php must return a configuration array.');
}

foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'] as $key) {
    if (!isset($config[$key]) || !is_string($config[$key])) {
        failAdminSetup("The {$key} setting is missing or invalid in config/config.local.php.");
    }
}

if (
    !isset($config['DB_PORT']) ||
    (!is_int($config['DB_PORT']) && !is_string($config['DB_PORT'])) ||
    filter_var(
        $config['DB_PORT'],
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1, 'max_range' => 65535]]
    ) === false
) {
    failAdminSetup('DB_PORT is missing or invalid in config/config.local.php.');
}

require_once $projectRoot . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'database.php';
require_once $projectRoot . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'account_identity.php';
require_once $projectRoot . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'password_policy.php';

try {
    $pdo = createDatabaseConnection($config);
} catch (PDOException $exception) {
    failAdminSetup('Could not connect to the configured database. Check the server and local configuration.');
}

try {
    $tableCheck = $pdo->prepare(
        "SELECT 1 FROM information_schema.TABLES " .
        "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name " .
        "AND TABLE_TYPE = 'BASE TABLE' LIMIT 1"
    );
    $tableCheck->execute([':table_name' => 'users']);

    if ($tableCheck->fetchColumn() === false) {
        failAdminSetup(
            'The users table was not found. Run php scripts/install.php install first.'
        );
    }

    if (adminExists($pdo)) {
        failAdminSetup(
            'An administrator account already exists. This command only creates the first administrator; no records were changed.'
        );
    }
} catch (PDOException $exception) {
    failAdminSetup('Could not verify the users table or administrator accounts.');
}

fwrite(STDOUT, "Create the first FurnishMe administrator.\n");
$username = trim(readInput('Username: '));
$email = trim(readInput('Email: '));
$password = readSecret('Password: ');
$passwordConfirmation = readSecret('Confirm Password: ');

$usernameLength = characterCount($username);
if ($usernameLength === null || $usernameLength === 0) {
    failAdminSetup('Username is required.');
}
if ($usernameLength > 100) {
    failAdminSetup('Username must be 100 characters or fewer.');
}

$emailLength = characterCount($email);
if ($emailLength === null || $emailLength === 0) {
    failAdminSetup('Email is required.');
}
if ($emailLength > 190) {
    failAdminSetup('Email must be 190 characters or fewer.');
}
if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    failAdminSetup('Please enter a valid email address.');
}

$passwordLength = characterCount($password);
if ($passwordLength === null || $passwordLength < 12) {
    failAdminSetup('Password must be at least 12 characters.');
}
$passwordInputError = new_password_input_error($password);
if ($passwordInputError !== null) {
    failAdminSetup($passwordInputError);
}
if ($password !== $passwordConfirmation) {
    failAdminSetup('Passwords do not match.');
}

try {
    if (accountExists($pdo, $username, $email)) {
        failAdminSetup('That username or email is already registered.');
    }
} catch (PDOException $exception) {
    failAdminSetup('Could not check whether the username or email is already registered.');
}

$lockName = 'furnishme_first_admin_' . substr(hash('sha256', $config['DB_NAME']), 0, 32);
try {
    $lockQuery = $pdo->prepare('SELECT GET_LOCK(:lock_name, 10)');
    $lockAcquired = $lockQuery->execute([':lock_name' => $lockName]) &&
        in_array($lockQuery->fetchColumn(), [1, '1'], true);
} catch (Throwable $exception) {
    failAdminSetup('Could not safely verify that this is still the first administrator setup.');
}

if (!$lockAcquired) {
    failAdminSetup('Another administrator setup is in progress. Please try again.');
}

$identityLockAcquired = false;

$setupError = null;
$created = false;

try {
    $identityLockName = account_identity_lock_name($pdo);
    $identityLockAcquired = $identityLockName !== null &&
        account_identity_lock_acquire($pdo, $identityLockName, 10);
    if (!$identityLockAcquired) {
        $setupError = 'Another account operation is in progress. Please try again.';
    } else {
        if (adminExists($pdo)) {
            $setupError =
                'An administrator account was created while you were entering details. No records were changed.';
        } elseif (accountExists($pdo, $username, $email)) {
            $setupError = 'That username or email is already registered. No records were changed.';
        } else {
            $passwordHash = new_password_hash($password);

            if ($passwordHash === null) {
                $setupError = 'Could not securely hash the password. No records were changed.';
            } else {
                $insert = $pdo->prepare(
                    'INSERT INTO users (username, email, password_hash, role, is_active) ' .
                    'VALUES (:username, :email, :password_hash, :role, :is_active)'
                );
                $insert->execute([
                    ':username' => $username,
                    ':email' => $email,
                    ':password_hash' => $passwordHash,
                    ':role' => 'admin',
                    ':is_active' => 1,
                ]);
                $created = true;
            }
        }
    }
} catch (PDOException $exception) {
    $errorInfo = $exception->errorInfo;
    if (
        $exception->getCode() === '23000' &&
        isset($errorInfo[1]) &&
        (int) $errorInfo[1] === 1062
    ) {
        $setupError = 'That username or email is already registered. No records were changed.';
    } else {
        $setupError = 'Could not create the administrator account. No credentials or database details were displayed.';
    }
} finally {
    if ($identityLockAcquired && !account_identity_lock_release($pdo, $identityLockName)) {
        error_log('FurnishMe administrator identity lock release could not be confirmed; any completed insert remains committed.');
        if ($setupError === null) {
            $setupError = $created
                ? 'The account was created, but the identity lock could not be released cleanly. Do not repeat account creation.'
                : 'The identity lock could not be released cleanly. No account was created.';
        }
    }

    $setupLockReleased = false;
    try {
        $releaseLock = $pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
        if ($releaseLock->execute([':lock_name' => $lockName])) {
            $setupLockReleased = in_array($releaseLock->fetchColumn(), [1, '1'], true);
        }
    } catch (Throwable $exception) {
        $setupLockReleased = false;
    }

    if (!$setupLockReleased) {
        error_log('FurnishMe first-administrator lock release could not be confirmed; any completed insert remains committed.');
        if ($setupError === null) {
            $setupError = $created
                ? 'The account was created, but the setup lock could not be released cleanly. Do not repeat account creation.'
                : 'The setup lock could not be released cleanly. No account was created.';
        }
    }
}

if ($setupError !== null) {
    failAdminSetup($setupError);
}

if ($created) {
    fwrite(STDOUT, "Administrator account created successfully for username: {$username}\n");
}
