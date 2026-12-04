<?php

declare(strict_types=1);

require_once __DIR__ . '/cashbook_schema.php';
require_once __DIR__ . '/cashbook_pending_tokens.php';
require_once __DIR__ . '/cashbook_calculations.php';

/**
 * The HTTP boundary must verify current-session CSRF and pass the decoded
 * intent and authenticated session actor. Only server code assembles the
 * connection factory, config, deployment evidence and pending-token store.
 */
final class CashbookPostingService
{
    /**
     * The factory transfers exclusive ownership of a new, nonpersistent PDO
     * for the same reviewed deployment on each call. It sets the dedicated
     * connection's UTC session and never returns the shared bootstrap PDO.
     *
     * $deployment carries separately reviewed approval, grant profile and, for
     * new setup, the owner's approved start date and exact signed opening amount.
     *
     * @param Closure(): PDO $openConnection
     * @param array{approved?: bool, reviewed_restricted_profile?: bool, approved_start_date?: string,
     *     approved_opening_amount?: string} $deployment
     */
    public function __construct(
        private readonly Closure $openConnection,
        private readonly array $config = [],
        private readonly array $deployment = []
    ) {
    }

    /** Corrections return ordered entries in addition to the part 1 entry and ID. */
    public function submit(
        array $input,
        mixed $operationId,
        mixed $sessionActorId,
        ?CashbookPendingTokens $pending = null
    ): array {
        return $this->run($input, $operationId, $sessionActorId, $pending, 'submit');
    }

    /**
     * Look up the original token and intent after an uncertain result, including
     * in a replacement session. An inconclusive lookup leaves the result pending.
     */
    public function resolve(
        array $input,
        mixed $operationId,
        mixed $sessionActorId,
        ?CashbookPendingTokens $pending = null
    ): array {
        return $this->run($input, $operationId, $sessionActorId, $pending, 'resolve');
    }

    private function run(array $input, mixed $operationId, mixed $sessionActorId, ?CashbookPendingTokens $pending,
        string $mode): array
    {
        if (($this->config['CASHBOOK_ENABLED'] ?? false) !== true
            || ($this->deployment['approved'] ?? false) !== true
            || ($this->deployment['reviewed_restricted_profile'] ?? false) !== true) {
            return self::outcome('rejected', 'activation_required');
        }
        if (PHP_INT_SIZE < 8) {
            return self::outcome('rejected', 'session_incompatible');
        }
        $actorId = normalize_session_account_id($sessionActorId);
        if ($actorId === null || $actorId > 4294967295) {
            return self::outcome('rejected', 'admin_required');
        }
        if (!cashbook_operation_id_valid($operationId)) {
            return self::outcome('rejected', 'invalid_operation_id');
        }
        try {
            $intent = cashbook_normalize_intent($input, $actorId);
            $hash = cashbook_intent_hash($intent);
        } catch (InvalidArgumentException | OverflowException | JsonException) {
            return self::outcome('rejected', 'invalid_intent');
        }
        $action = $intent['action'];

        $priorHash = $pending?->unresolvedHash($operationId, $actorId, $action);
        $connection = null;
        $serverIdentity = null;
        $result = $this->attempt(
            $intent, $operationId, $hash, $actorId, $pending, $priorHash, $mode, $connection, $serverIdentity
        );

        if (($result['reason'] ?? null) === 'commit_uncertain') {
            $pending?->rememberUncertain($operationId, $actorId, $action, $hash);
            $resolved = $this->attempt(
                $intent, $operationId, $hash, $actorId, $pending, $hash, 'resolve', $connection, $serverIdentity
            );
            $result = $resolved['status'] === 'committed' ? $resolved : self::outcome('unknown_pending', 'commit_unresolved');
        } elseif (($result['reason'] ?? null) === 'duplicate_constraint' && $mode === 'submit') {
            $result = $this->attempt(
                $intent, $operationId, $hash, $actorId, $pending, $priorHash, 'duplicate', $connection, $serverIdentity
            );
        }

        if ($result['status'] === 'committed') {
            $pending?->retire($operationId, $actorId, $action);
        }
        return $result + ['operation_id' => $operationId];
    }

    private function attempt(array $intent, string $operationId, string $hash, int $actorId,
        ?CashbookPendingTokens $pending, ?string $priorHash, string $mode, ?WeakReference &$connection,
        ?array &$serverIdentity): array
    {
        $ownsTransaction = false;
        $commitAttempted = false;
        $unresolved = $mode === 'resolve' || $priorHash !== null;
        try {
            $pdo = ($this->openConnection)();
            if (!$pdo instanceof PDO || $pdo === $connection?->get()) {
                return self::unavailable($unresolved, 'connection_unavailable');
            }
            $connection = WeakReference::create($pdo);
            $session = $this->verifiedSession($pdo);
            if ($session === null) {
                return $unresolved ? self::unavailable(true, 'session_incompatible')
                    : self::outcome('rejected', 'session_incompatible');
            }
            $identity = [$session['db_name'], $session['account']];
            if ($serverIdentity !== null && $serverIdentity !== $identity) {
                return self::unavailable($unresolved, 'connection_unavailable');
            }
            $serverIdentity = $identity;

            $ownsTransaction = true;
            if (!$pdo->beginTransaction()) {
                return self::unavailable($unresolved, 'transaction_unavailable');
            }
            $schema = cashbook_classify_schema(cashbook_read_schema_metadata($pdo, true), $session['db_name'], null);
            if ($schema['state'] !== 'compatible') {
                $reason = 'schema_' . $schema['state'];
                return $unresolved || $schema['state'] === 'unavailable' ? self::unavailable($unresolved, $reason)
                    : self::outcome('rejected', $reason);
            }

            // In REPEATABLE READ an absent singleton lookup also protects the
            // insertion gap. The unique key still arbitrates competing setups.
            $header = self::lockBook($pdo);
            $admin = self::statement($pdo, 'SELECT id, username, role, is_active FROM users WHERE id = :id FOR UPDATE',
                ['id' => $actorId])->fetch(PDO::FETCH_ASSOC);
            if ($admin === false || self::unsignedId($admin['id'] ?? null) !== $actorId
                || ($admin['role'] ?? null) !== 'admin' || !in_array($admin['is_active'] ?? null, [1, '1'], true)) {
                return self::outcome('rejected', 'admin_required');
            }

            $targetId = $intent['target_entry_id'] === null ? null : (int) $intent['target_entry_id'];
            $target = $targetId === null ? false : self::statement($pdo,
                'SELECT * FROM cashbook_entries WHERE id = :id FOR UPDATE', ['id' => $targetId])->fetch(PDO::FETCH_ASSOC);
            $rows = self::lockOperation($pdo, $operationId);
            if ($rows !== []) {
                $row = $rows[0];
                $recordedBy = self::unsignedId($row['recorded_by'] ?? null);
                $storedHash = $row['request_hash'] ?? null;
                if ($recordedBy === null || !cashbook_operation_id_valid($storedHash)) {
                    return self::unavailable($unresolved, 'persisted_operation_invalid');
                }
                if ($recordedBy !== $actorId || !hash_equals($storedHash, $hash)) {
                    return self::outcome('rejected', 'operation_conflict');
                }
            } else {
                if ($priorHash !== null && !hash_equals($priorHash, $hash)) {
                    return self::outcome('rejected', 'operation_conflict');
                }
                if ($mode === 'resolve') {
                    return self::outcome('unknown_pending', 'operation_unresolved');
                }
                // Both current reads have resolved before a same-token retry
                // can reach new-write eligibility.
                $unresolved = false;
                if ($mode === 'submit' && !$pending?->permits($operationId, $actorId, $intent['action'], $hash)) {
                    return self::outcome('rejected', 'pending_token_required');
                }
                if ($mode === 'duplicate' && ($intent['action'] !== 'setup' || $header === false)) {
                    return self::outcome('retryable', 'duplicate_constraint');
                }
            }

            $setup = $intent['action'] === 'setup';
            if ($rows === [] && $setup && $header === false && !$this->approvedOpening($intent)) {
                return self::outcome('rejected', 'opening_approval_required');
            }
            if ($rows === [] && $targetId !== null && $target !== false && $header !== false
                && self::unsignedId($target['cashbook_id'] ?? null) === 1 && $target['reverses_entry_id'] === null
                && ($target['entry_type'] === 'opening_balance') === ($intent['action'] === 'correct_opening')) {
                if (self::statement($pdo, 'SELECT id FROM cashbook_entries WHERE reverses_entry_id = :id FOR UPDATE',
                    ['id' => $targetId])->fetchColumn() !== false) {
                    return self::outcome('rejected', 'target_already_reversed');
                }
                if (self::statement($pdo, 'SELECT id FROM cashbook_entries WHERE replaces_entry_id = :id FOR UPDATE',
                    ['id' => $targetId])->fetchColumn() !== false) {
                    return self::outcome('rejected', 'correction_target_ineligible');
                }
            }

            // Establish the nonlocking payment read view before taking its UTC cutoff.
            $pdo->query('SELECT SQL_NO_CACHE id FROM order_payments LIMIT 1')->closeCursor();
            $utc = $pdo->query('SELECT UTC_TIMESTAMP(0)')->fetchColumn();
            $asOf = cashbook_read_utc_instant($utc);
            $today = cashbook_business_date_from_instant($asOf);
            if ($rows === [] && $setup && $header === false && $intent['start_date'] > $today) {
                return self::outcome('rejected', 'business_date_out_of_range');
            }
            $readiness = self::readiness($pdo, $header, $asOf, $intent['start_date']);

            $deploymentApproved = $this->deployment['approved'] === true;
            if ($rows !== []) {
                if (!cashbook_activation_allowed($this->config, $deploymentApproved, $readiness, 'replay')) {
                    return self::unavailable($unresolved, 'cashbook_unavailable');
                }
                return self::verifiedResult($intent, $operationId, $hash, $actorId, $header, $target, $rows,
                    $readiness['opening_rows'] ?? [], $asOf, true)
                    ?? self::unavailable($unresolved, 'persisted_operation_invalid');
            }
            if ($readiness['state'] === 'unavailable') {
                return self::outcome('retryable', 'cashbook_unavailable');
            }
            if (!cashbook_activation_allowed($this->config, $deploymentApproved, $readiness, $intent['action'])) {
                return self::outcome('rejected', $setup ? 'already_initialized' : 'cashbook_uninitialized');
            }
            if ($targetId !== null) {
                if ($target === false) {
                    return self::outcome('rejected', 'correction_target_missing');
                }
                if (!self::validCorrectionTarget($target, $targetId, $intent['action'] === 'correct_opening', $header, $asOf)) {
                    return self::outcome('rejected', 'correction_target_ineligible');
                }
            }
            if ($intent['action'] === 'post_entry'
                && ($intent['business_date'] < $header['start_date'] || $intent['business_date'] > $today)) {
                return self::outcome('rejected', 'business_date_out_of_range');
            }
            if (!self::validUsername($admin['username'] ?? null)) {
                return self::outcome('rejected', 'invalid_admin_attribution');
            }
            if (!$pending?->permits($operationId, $actorId, $intent['action'], $hash)) {
                return self::outcome('rejected', 'pending_token_required');
            }

            $attribution = [
                'recorded_by_username' => $admin['username'],
                'recorded_at_utc' => $utc,
            ];
            if ($setup) {
                self::statement($pdo, 'INSERT INTO cashbooks
                    (id, name, currency, business_timezone, start_date, start_at_utc, created_by, created_by_username, created_at_utc)
                    VALUES (:id, :name, :currency, :business_timezone, :start_date, :start_at_utc, :created_by,
                        :created_by_username, :created_at_utc)', self::headerFields($intent, $actorId, $attribution));
            }
            $parts = self::operationFields($intent, $operationId, $hash, $actorId, $target, $today);
            foreach ($parts as $part) {
                self::statement($pdo, 'INSERT INTO cashbook_entries
                    (cashbook_id, entry_type, expense_category, direction, amount, business_date, description, reference,
                        recorded_by, recorded_by_username, recorded_at_utc, reverses_entry_id, replaces_entry_id,
                        operation_id, operation_part, request_hash)
                    VALUES (:cashbook_id, :entry_type, :expense_category, :direction, :amount, :business_date, :description,
                        :reference, :recorded_by, :recorded_by_username, :recorded_at_utc, :reverses_entry_id, :replaces_entry_id,
                        :operation_id, :operation_part, :request_hash)', $part + $attribution);
            }
            $written = self::lockOperation($pdo, $operationId);
            foreach ($parts as $index => $part) {
                if (!isset($written[$index]) || !self::fieldsMatch($written[$index], $part + $attribution)) {
                    return self::outcome('retryable', 'insert_verification_failed');
                }
            }
            $result = self::verifiedResult($intent, $operationId, $hash, $actorId,
                $setup ? self::lockBook($pdo) : $header, $target, $written, $readiness['opening_rows'] ?? [], $asOf, false);
            if ($result === null) {
                return self::outcome('retryable', 'insert_verification_failed');
            }

            $commitAttempted = true;
            return $pdo->commit() ? $result : self::outcome('unknown_pending', 'commit_uncertain');
        } catch (Throwable $exception) {
            if ($commitAttempted) {
                return self::outcome('unknown_pending', 'commit_uncertain');
            }
            return self::unavailable($unresolved, self::failureReason($exception));
        } finally {
            // With no COMMIT sent, closing our nonpersistent connection also
            // ends the InnoDB transaction if it could not be explicitly rolled back.
            if ($ownsTransaction && !$commitAttempted) {
                try {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                } catch (Throwable) {
                    // The factory transfers ownership, so this PDO is discarded on return.
                }
            }
        }
    }

    private function verifiedSession(PDO $pdo): ?array
    {
        if ($pdo->inTransaction() || $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
            || $pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION
            || $pdo->getAttribute(PDO::ATTR_PERSISTENT) || $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES)) {
            return null;
        }
        $session = cashbook_read_session($pdo);
        if (!cashbook_session_compatible($session) || $session['tx_isolation'] !== 'REPEATABLE-READ'
            || !is_string($session['db_name']) || $session['db_name'] === ''
            || (isset($this->config['DB_NAME']) && $this->config['DB_NAME'] !== $session['db_name'])
            || !is_string($session['account']) || $session['account'] === ''
            || $session['client_charset'] !== 'utf8mb4') {
            return null;
        }
        $settings = $pdo->query('SELECT @@SESSION.autocommit AS autocommit, @@SESSION.tx_read_only AS tx_read_only,
            @@SESSION.character_set_connection AS connection_charset, @@SESSION.character_set_results AS result_charset')
            ->fetch(PDO::FETCH_ASSOC);
        if ($settings === false || !in_array($settings['autocommit'], [1, '1'], true)
            || !in_array($settings['tx_read_only'], [0, '0'], true) || $settings['connection_charset'] !== 'utf8mb4'
            || $settings['result_charset'] !== 'utf8mb4') {
            return null;
        }

        return $session;
    }

    private function approvedOpening(array $intent): bool
    {
        if (($this->deployment['approved_start_date'] ?? null) !== $intent['start_date']) {
            return false;
        }
        try {
            return (string) cashbook_parse_entry_amount($this->deployment['approved_opening_amount'] ?? null, true)
                === $intent['amount_cents'];
        } catch (InvalidArgumentException | OverflowException) {
            return false;
        }
    }

    private static function lockBook(PDO $pdo): array|false
    {
        return $pdo->query('SELECT * FROM cashbooks WHERE id = 1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
    }

    private static function lockOperation(PDO $pdo, string $operationId): array
    {
        return self::statement($pdo, 'SELECT * FROM cashbook_entries WHERE operation_id = :operation_id
            ORDER BY operation_part FOR UPDATE', ['operation_id' => $operationId])->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function readiness(PDO $pdo, array|false $header, DateTimeImmutable $asOf, ?string $setupDate): array
    {
        try {
            if ($pdo->query('SELECT id FROM cashbooks WHERE id <> 1 LIMIT 1 LOCK IN SHARE MODE')->fetchColumn() !== false) {
                return ['state' => 'unavailable'];
            }
            if ($header === false) {
                if ($pdo->query('SELECT id FROM cashbook_entries LIMIT 1 LOCK IN SHARE MODE')->fetchColumn() !== false) {
                    return ['state' => 'unavailable'];
                }
                $start = $setupDate === null ? null : cashbook_setup_start_utc($setupDate);
                if ($start !== null && $start > $asOf) {
                    return ['state' => 'unavailable'];
                }
            } else {
                $opening = $pdo->query("SELECT e.* FROM cashbook_entries e WHERE e.operation_id IN (
                    SELECT root.operation_id FROM cashbook_entries root
                    WHERE root.entry_type = 'opening_balance' LOCK IN SHARE MODE
                ) ORDER BY e.id LOCK IN SHARE MODE")->fetchAll(PDO::FETCH_ASSOC);
                if (self::unsignedId($header['created_by'] ?? null) === null
                    || !self::validUsername($header['created_by_username'] ?? null)
                    || !self::validIntentText($header['name'] ?? null, 80)) {
                    return ['state' => 'unavailable'];
                }
                foreach ($opening as $row) {
                    if (self::unsignedId($row['id'] ?? null) === null || self::unsignedId($row['recorded_by'] ?? null) === null
                        || !self::validUsername($row['recorded_by_username'] ?? null)
                        || !self::validIntentText($row['description'] ?? null, 255)
                        || !array_key_exists('reference', $row)
                        || ($row['reference'] !== null && !self::validIntentText($row['reference'], 100))) {
                        return ['state' => 'unavailable'];
                    }
                }
                $start = cashbook_validate_opening_chain($header, $opening, $asOf);
            }

            $payments = $pdo->query('SELECT SQL_NO_CACHE id, paid_at, amount, currency, payment_method FROM order_payments');
            while ($row = $payments->fetch(PDO::FETCH_ASSOC)) {
                if (!cashbook_payment_row_valid($row, $asOf, $start)) {
                    $payments->closeCursor();
                    return ['state' => 'unavailable'];
                }
            }
            if ($header === false) {
                return ['state' => 'uninitialized', 'setup_source_verified' => $start !== null];
            }
            return ['state' => 'ready', 'opening_rows' => $opening];
        } catch (InvalidArgumentException | OverflowException) {
            return ['state' => 'unavailable'];
        }
    }

    private static function validCorrectionTarget(array $target, int $targetId, bool $opening, array $header,
        DateTimeImmutable $cutoff): bool
    {
        $type = $target['entry_type'];
        $replacesId = self::unsignedId($target['replaces_entry_id']);
        if (self::unsignedId($target['id']) !== $targetId || self::unsignedId($target['cashbook_id']) !== 1
            || $target['reverses_entry_id'] !== null || ($type === 'opening_balance') !== $opening
            || !self::fieldsMatch($target, ['operation_part' => $target['replaces_entry_id'] === null ? 1 : 2])
            || ($target['replaces_entry_id'] !== null && ($replacesId === null || $replacesId >= $targetId))) {
            return false;
        }
        try {
            cashbook_validate_expense_category($type, $target['expense_category']);
            $amount = cashbook_parse_entry_amount($target['amount'], $opening);
            $date = cashbook_validate_business_date($target['business_date']);
            $recordedAt = cashbook_read_utc_instant($target['recorded_at_utc']);
            $direction = $target['direction'];
            return $target['amount'] === cashbook_cents_to_decimal($amount) && $amount >= 0
                && ($opening ? ($direction === 'in' || ($direction === 'out' && $amount > 0))
                    : $direction === ($type === 'owner_contribution' ? 'in' : 'out'))
                && $date >= $header['start_date'] && (!$opening || $date === $header['start_date'])
                && $date <= cashbook_business_date_from_instant($recordedAt)
                && $recordedAt >= cashbook_read_utc_instant($header['created_at_utc']) && $recordedAt <= $cutoff;
        } catch (InvalidArgumentException | OverflowException) {
            return false;
        }
    }

    private static function operationFields(array $intent, string $operationId, string $hash, int $actorId,
        array|false $target, string $recordedDate): array
    {
        $identity = ['cashbook_id' => 1, 'recorded_by' => $actorId, 'operation_id' => $operationId, 'request_hash' => $hash];
        if ($target === false) {
            return [['cashbook_id' => 1] + self::entryFields($intent, $intent['start_date'] ?? $intent['business_date']) + [
                'recorded_by' => $actorId, 'reverses_entry_id' => null, 'replaces_entry_id' => null,
                'operation_id' => $operationId, 'operation_part' => 1, 'request_hash' => $hash,
            ]];
        }

        $targetId = (int) $intent['target_entry_id'];
        $date = $intent['action'] === 'correct_opening' ? $target['business_date'] : $recordedDate;
        $parts = [[
            'entry_type' => $target['entry_type'],
            'expense_category' => $target['expense_category'],
            'direction' => $target['direction'] === 'in' ? 'out' : 'in',
            'amount' => $target['amount'],
            'business_date' => $date,
            'description' => $intent['correction_reason'],
            'reference' => null,
            'reverses_entry_id' => $targetId,
            'replaces_entry_id' => null,
            'operation_part' => 1,
        ] + $identity];
        if ($intent['action'] !== 'reverse_entry') {
            $parts[] = self::entryFields($intent, $date) + $identity + [
                'reverses_entry_id' => null, 'replaces_entry_id' => $targetId, 'operation_part' => 2,
            ];
        }
        return $parts;
    }

    private static function entryFields(array $intent, string $date): array
    {
        $cents = (int) $intent['amount_cents'];
        $isIn = $intent['entry_type'] === 'opening_balance' ? $cents >= 0 : $intent['entry_type'] === 'owner_contribution';
        return [
            'entry_type' => $intent['entry_type'],
            'expense_category' => $intent['expense_category'],
            'direction' => $isIn ? 'in' : 'out',
            'amount' => cashbook_cents_to_decimal(abs($cents)),
            'business_date' => $date,
            'description' => $intent['description'],
            'reference' => $intent['reference'],
        ];
    }

    private static function headerFields(array $intent, int $actorId, array $entry): array
    {
        return [
            'id' => 1,
            'name' => $intent['name'],
            'currency' => $intent['currency'],
            'business_timezone' => $intent['business_timezone'],
            'start_date' => $intent['start_date'],
            'start_at_utc' => cashbook_setup_start_utc($intent['start_date'])->format('Y-m-d H:i:s'),
            'created_by' => $actorId,
            'created_by_username' => $entry['recorded_by_username'],
            'created_at_utc' => $entry['recorded_at_utc'],
        ];
    }

    private static function verifiedResult(array $intent, string $operationId, string $hash, int $actorId,
        array|false $header, array|false $target, array $rows, array $openingRows, DateTimeImmutable $asOf,
        bool $replayed): ?array
    {
        $openingCorrection = $intent['action'] === 'correct_opening';
        $correction = $intent['target_entry_id'] !== null;
        $expectedCount = $openingCorrection || $intent['action'] === 'replace_entry' ? 2 : 1;
        if ($header === false || count($rows) !== $expectedCount || ($correction && $target === false)) {
            return null;
        }
        $row = $rows[0];
        if (!self::validUsername($row['recorded_by_username'] ?? null)) {
            return null;
        }
        try {
            $recordedAt = cashbook_read_utc_instant($row['recorded_at_utc'] ?? null);
            $createdAt = cashbook_read_utc_instant($header['created_at_utc'] ?? null);
            $start = cashbook_setup_start_utc($header['start_date'] ?? null);
            $recordedDate = cashbook_business_date_from_instant($recordedAt);
            if ($start > $createdAt || $createdAt > $recordedAt || $recordedAt > $asOf
                || ($correction && !self::validCorrectionTarget($target, (int) $intent['target_entry_id'],
                    $openingCorrection, $header, $recordedAt))) {
                return null;
            }

            $attribution = ['recorded_by_username' => $row['recorded_by_username'], 'recorded_at_utc' => $row['recorded_at_utc']];
            $entries = [];
            $previousId = (int) $intent['target_entry_id'];
            foreach (self::operationFields($intent, $operationId, $hash, $actorId, $target, $recordedDate) as $index => $part) {
                $id = self::unsignedId($rows[$index]['id'] ?? null);
                if ($id === null || $id <= $previousId || !self::fieldsMatch($rows[$index], $part + $attribution)
                    || $part['business_date'] < $header['start_date'] || $part['business_date'] > $recordedDate) {
                    return null;
                }
                $entries[] = ['id' => $id] + $part + $attribution;
                $previousId = $id;
            }
            if ($openingCorrection) {
                if (!$replayed) {
                    $openingRows = [...$openingRows, ...$rows];
                    cashbook_validate_opening_chain($header, $openingRows, $asOf);
                }
                $restatement = self::openingRestatement($openingRows, $previousId);
                if ($restatement === null || $restatement['restated_cents'] !== (int) $intent['amount_cents']) {
                    return null;
                }
            }
        } catch (InvalidArgumentException | OverflowException) {
            return null;
        }
        $result = [
            'status' => 'committed',
            'replayed' => $replayed,
            'cashbook_id' => 1,
            'entry_id' => $entries[0]['id'],
            'entry' => $entries[0],
        ];
        if ($correction) {
            $result['entries'] = $entries;
        }
        if ($openingCorrection) {
            $result['opening_restatement'] = $restatement;
        }
        if ($intent['action'] === 'setup') {
            $expectedHeader = self::headerFields($intent, $actorId, $row);
            if (!self::fieldsMatch($header, $expectedHeader)) {
                return null;
            }
            $result['header'] = $expectedHeader;
        }
        return $result;
    }

    /** Use the whole opening chain as it stood at this operation, so replay keeps the same baseline. */
    private static function openingRestatement(array $rows, int $replacementId): ?array
    {
        $signedAmounts = [];
        foreach ($rows as $row) {
            $amount = cashbook_parse_entry_amount($row['amount'], true);
            $signedAmounts[] = $row['direction'] === 'out' ? -$amount : $amount;
            if ((int) $row['id'] === $replacementId) {
                return [
                    'root_entry_id' => (int) $rows[0]['id'],
                    'original_cents' => $signedAmounts[0],
                    'restated_cents' => cashbook_opening_balance($signedAmounts),
                ];
            }
        }
        return null;
    }

    private static function fieldsMatch(array $row, array $expected): bool
    {
        foreach ($expected as $key => $value) {
            if (!array_key_exists($key, $row)
                || ($row[$key] !== $value && !(is_int($value) && $row[$key] === (string) $value))) {
                return false;
            }
        }
        return true;
    }

    private static function unsignedId(mixed $value): ?int
    {
        $id = normalize_session_account_id($value);
        return $id !== null && $id <= 4294967295 ? $id : null;
    }

    private static function validUsername(mixed $username): bool
    {
        return is_string($username) && trim($username, ' ') !== ''
            && preg_match('/\A.{1,100}\z/us', $username) === 1;
    }

    private static function validIntentText(mixed $value, int $length): bool
    {
        return is_string($value) && cashbook_intent_scalar($value, 'persisted_text') === $value
            && cashbook_intent_text($value, $length, 'persisted_text') === $value;
    }

    private static function statement(PDO $pdo, string $sql, array $parameters): PDOStatement
    {
        $statement = $pdo->prepare($sql);
        if ($statement === false || !$statement->execute($parameters)) {
            throw new RuntimeException('Cashbook statement failed.');
        }
        return $statement;
    }

    private static function failureReason(Throwable $exception): string
    {
        if (!$exception instanceof PDOException) {
            return 'database_unavailable';
        }

        $state = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        return match (true) {
            (int) ($exception->errorInfo[1] ?? 0) === 1062 => 'duplicate_constraint',
            (int) ($exception->errorInfo[1] ?? 0) === 1205 => 'lock_timeout',
            (int) ($exception->errorInfo[1] ?? 0) === 1213 || $state === '40001' => 'deadlock',
            str_starts_with($state, '08') || in_array((int) ($exception->errorInfo[1] ?? 0), [1927, 2006, 2013, 2055], true)
                => 'connection_lost',
            default => 'database_error',
        };
    }

    private static function unavailable(bool $unresolved, string $reason): array
    {
        return self::outcome($unresolved ? 'unknown_pending' : 'retryable', $reason);
    }

    private static function outcome(string $status, string $reason): array
    {
        return ['status' => $status, 'reason' => $reason];
    }
}
