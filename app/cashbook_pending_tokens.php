<?php

declare(strict_types=1);

require_once __DIR__ . '/auth.php';

function cashbook_operation_id_valid(mixed $operationId): bool
{
    return is_string($operationId) && preg_match('/\A[0-9a-f]{64}\z/', $operationId) === 1;
}

/**
 * Wrap the server-owned session while its session lock is held. The caller
 * authenticates the administrator before issuing a token for a form.
 */
final class CashbookPendingTokens
{
    private const KEY = 'cashbook_pending_operations';
    private const LIMIT = 32;
    private const LIFETIME_SECONDS = 1800;

    private array $session;

    public function __construct(array &$session)
    {
        $this->session = &$session;
    }

    public function issue(mixed $sessionActorId, string $action): string
    {
        $actorId = normalize_session_account_id($sessionActorId);
        if ($actorId === null || $actorId > 4294967295
            || !in_array($action, ['setup', 'post_entry', 'reverse_entry', 'replace_entry', 'correct_opening'], true)) {
            throw new InvalidArgumentException('Invalid Cashbook pending-token binding.');
        }

        $now = time();
        $pending = array_filter($this->records(), static fn ($record): bool =>
            is_array($record) && is_int($record['expires_at'] ?? null)
                && ($record['expires_at'] > $now || cashbook_operation_id_valid($record['unresolved_hash'] ?? null)));
        do {
            $operationId = bin2hex(random_bytes(32));
        } while (isset($pending[$operationId]));
        $pending[$operationId] = ['actor_id' => $actorId, 'action' => $action, 'expires_at' => $now + self::LIFETIME_SECONDS];
        $this->session[self::KEY] = array_slice($pending, -self::LIMIT, null, true);

        return $operationId;
    }

    public function permits(string $operationId, int $actorId, string $action, string $hash): bool
    {
        $record = $this->boundRecord($operationId, $actorId, $action);
        return $record !== null && $record['expires_at'] > time()
            && (!isset($record['unresolved_hash']) || hash_equals($record['unresolved_hash'], $hash));
    }

    public function unresolvedHash(string $operationId, int $actorId, string $action): ?string
    {
        return $this->boundRecord($operationId, $actorId, $action)['unresolved_hash'] ?? null;
    }

    public function rememberUncertain(string $operationId, int $actorId, string $action, string $hash): void
    {
        if (cashbook_operation_id_valid($hash) && $this->boundRecord($operationId, $actorId, $action) !== null) {
            $this->session[self::KEY][$operationId]['unresolved_hash'] ??= $hash;
        }
    }

    public function retire(string $operationId, int $actorId, string $action): void
    {
        if ($this->boundRecord($operationId, $actorId, $action) !== null) {
            unset($this->session[self::KEY][$operationId]);
        }
    }

    private function records(): array
    {
        $records = $this->session[self::KEY] ?? null;
        return is_array($records) ? $records : [];
    }

    private function boundRecord(string $operationId, int $actorId, string $action): ?array
    {
        $record = $this->records()[$operationId] ?? null;
        if (!cashbook_operation_id_valid($operationId) || !is_array($record)
            || ($record['actor_id'] ?? null) !== $actorId || ($record['action'] ?? null) !== $action
            || !is_int($record['expires_at'] ?? null)
            || (isset($record['unresolved_hash']) && !cashbook_operation_id_valid($record['unresolved_hash']))) {
            return null;
        }

        return $record;
    }
}
