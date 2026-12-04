<?php

function account_identity_lock_name(PDO $pdo): ?string
{
    try {
        $databaseName = $pdo->query('SELECT DATABASE()')->fetchColumn();
        if (
            !is_string($databaseName) ||
            preg_match('/\A.{1,64}\z/us', $databaseName) !== 1 ||
            str_contains($databaseName, '.') ||
            str_contains($databaseName, '/') ||
            str_contains($databaseName, '\\') ||
            str_contains($databaseName, "\0") ||
            str_ends_with($databaseName, ' ')
        ) {
            return null;
        }

        return 'furnishme_acct_id_' . substr(hash('sha256', $databaseName), 0, 40);
    } catch (Throwable $exception) {
        return null;
    }
}

function account_identity_lock_acquire(PDO $pdo, string $lockName, int $timeoutSeconds = 10): bool
{
    try {
        $statement = $pdo->prepare('SELECT GET_LOCK(:lock_name, :timeout)');
        if (!$statement->execute([
            ':lock_name' => $lockName,
            ':timeout' => $timeoutSeconds,
        ])) {
            return false;
        }

        return in_array($statement->fetchColumn(), [1, '1'], true);
    } catch (Throwable $exception) {
        return false;
    }
}

function account_identity_lock_release(PDO $pdo, string $lockName): bool
{
    try {
        $statement = $pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
        if (!$statement->execute([':lock_name' => $lockName])) {
            return false;
        }

        return in_array($statement->fetchColumn(), [1, '1'], true);
    } catch (Throwable $exception) {
        return false;
    }
}
