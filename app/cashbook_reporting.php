<?php

declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/cashbook_calculations.php';
require_once __DIR__ . '/cashbook_pending_tokens.php';
require_once __DIR__ . '/cashbook_schema.php';
require_once __DIR__ . '/refunds.php';

const CASHBOOK_REPORT_DATE_FIELDS = [
    'daily' => ['date'], 'weekly' => ['date'], 'month' => ['month'], 'yearly' => ['year'],
    'all' => [], 'custom' => ['from', 'to'],
];

final class CashbookReportingService
{
    private const PAYMENT_TIMESTAMP_MAX = 2147483647;
    private const SOURCE_ID_MAX = 4294967295;
    private const DIAGNOSTIC_LIMIT = 10;

    /**
     * The factory supplies an exclusive, fresh, nonpersistent MySQL PDO with
     * exception mode, native prepares, UTC (+00:00) and REPEATABLE READ.
     * Configuration and reviewed deployment evidence are server-controlled.
     *
     * @param Closure(): PDO $openConnection
     * @param array{CASHBOOK_ENABLED?: bool, DB_NAME?: string} $config
     * @param array{approved?: bool, reviewed_restricted_profile?: bool} $deployment
     */
    public function __construct(
        private readonly Closure $openConnection,
        private readonly array $config = [],
        private readonly array $deployment = []
    ) {
    }

    /**
     * Pass the authenticated session's account ID. History uses 1-based pages.
     * range: daily or weekly (date), month (defaults to the current month),
     * yearly (year), all, or custom (inclusive dates). current_month is a legacy alias.
     * history_view: movements (default) or opening. Type/category narrow movements only.
     * Money uses integer cents in summaries and exact decimal strings in history.
     * Text fields are raw data for escaping at the presentation boundary.
     *
     * @param array{range?: string, date?: string, month?: string, year?: string, from?: string, to?: string,
     *     history_view?: string, entry_type?: string, expense_category?: string,
     *     page?: int|string, page_size?: int|string} $filters
     */
    public function report(mixed $sessionActorId, array $filters = []): array
    {
        $actorId = self::id($sessionActorId);
        if ($actorId === null) {
            return self::failure('admin_required');
        }
        if (($this->config['CASHBOOK_ENABLED'] ?? false) !== true) {
            return self::failure('disabled');
        }
        if (($this->deployment['approved'] ?? false) !== true
            || ($this->deployment['reviewed_restricted_profile'] ?? false) !== true) {
            return self::failure('deployment_clearance_required');
        }

        $started = false;
        try {
            $pdo = ($this->openConnection)();
            $session = $this->verifiedSession($pdo);
            if ($session === null) {
                return self::failure('connection_unverified');
            }
            if ($pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') === false) {
                return self::failure('snapshot_failed');
            }
            $started = true;
            if ($pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY') === false) {
                return self::failure('snapshot_failed');
            }
            $utc = $pdo->query('SELECT UTC_TIMESTAMP(0)')->fetchColumn();
            $asOf = cashbook_read_utc_instant($utc);
            if (!$pdo->inTransaction()) {
                return self::failure('snapshot_failed');
            }

            $result = self::readSnapshot($pdo, $session['db_name'], $actorId, $filters, $asOf);
            if ($pdo->exec('ROLLBACK AND NO CHAIN NO RELEASE') === false || $pdo->inTransaction()) {
                return self::failure('snapshot_failed');
            }
            $started = false;
            return $result;
        } catch (Throwable) {
            return self::failure('snapshot_failed');
        } finally {
            if ($started) {
                try {
                    if ($pdo->inTransaction()) {
                        $pdo->exec('ROLLBACK AND NO CHAIN NO RELEASE');
                    }
                } catch (Throwable) {
                    // The factory surrendered this connection. Never reuse it after cleanup fails.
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
            || (array_key_exists('DB_NAME', $this->config) && $this->config['DB_NAME'] !== $session['db_name'])
            || !is_string($session['account']) || $session['account'] === '' || $session['client_charset'] !== 'utf8mb4') {
            return null;
        }
        $settings = $pdo->query('SELECT @@SESSION.autocommit AS autocommit,
            @@SESSION.character_set_connection AS connection_charset,
            @@SESSION.character_set_results AS result_charset')->fetch(PDO::FETCH_ASSOC);

        return $settings !== false && in_array($settings['autocommit'], [1, '1'], true)
            && $settings['connection_charset'] === 'utf8mb4' && $settings['result_charset'] === 'utf8mb4' ? $session : null;
    }

    private static function readSnapshot(PDO $pdo, string $database, int $actorId, array $filters, DateTimeImmutable $asOf): array
    {
        $account = resolve_session_account($pdo, $actorId);
        if ($account['status'] === 'error') {
            return cashbook_probe_table($pdo, 'users') === 'absent'
                ? cashbook_schema_result('incompatible', 'The required users table is missing.')
                : self::failure('authorization_unavailable');
        }
        if ($account['status'] !== 'active' || $account['role'] !== 'admin') {
            return self::failure('admin_required');
        }

        $reason = 'metadata_unavailable';
        $hidden = [];
        $context = ['as_of_utc' => $asOf->format('Y-m-d H:i:s')];
        try {
            // Use the existing restricted schema classifier. The report needs a
            // complete diagnostic scan and the validated rows in this same view.
            $schema = cashbook_classify_schema(cashbook_read_schema_metadata($pdo, true), $database, null);
            if ($schema['state'] !== 'compatible') {
                return $schema + $context;
            }
            $hidden = $schema['not_verified_by_runtime'];

            $reason = 'opening_invalid';
            $headers = $pdo->query('SELECT * FROM cashbooks LIMIT 2')->fetchAll(PDO::FETCH_ASSOC);
            if (count($headers) > 1) {
                return self::failure($reason, $context, $hidden);
            }
            if ($headers === []) {
                if ($pdo->query('SELECT 1 FROM cashbook_entries LIMIT 1')->fetchColumn() !== false) {
                    return self::failure($reason, $context, $hidden);
                }
                $reason = 'payment_inspection_failed';
                $diagnostics = self::inspectPayments($pdo, $asOf, null);
                if ($diagnostics['count'] > 0) {
                    return self::failure('invalid_payment_source', $context + ['payment_diagnostics' => $diagnostics], $hidden);
                }
                $reason = 'refund_source_unavailable';
                self::refunds($pdo, $asOf, null);
                return cashbook_schema_result('uninitialized', 'Both Cashbook tables are empty.', $hidden) + $context;
            }

            $header = $headers[0];
            self::requireValid(self::id($header['created_by']) !== null && self::validUsername($header['created_by_username']));
            self::validateText($header['name'], 80);
            $reason = 'manual_source_invalid';
            [$entries, $reversals, $replacements] = self::manualEntries($pdo, $header, $asOf);
            $opening = array_filter($entries, static fn (array $entry): bool => $entry['entry_type'] === 'opening_balance');
            $reason = 'opening_invalid';
            $start = cashbook_validate_opening_chain($header, array_values($opening), $asOf);
            $openingCents = cashbook_opening_balance(array_map(self::signedCents(...), $opening));
            $today = cashbook_business_date_from_instant($asOf);
            $book = [
                'id' => 1, 'name' => $header['name'], 'currency' => 'USD', 'business_timezone' => CASHBOOK_BUSINESS_TIMEZONE,
                'start_date' => $header['start_date'], 'start_at_utc' => $header['start_at_utc'], 'business_today' => $today,
            ];
            try {
                $selection = self::selection($filters, $start, $today);
            } catch (InvalidArgumentException) {
                return self::failure('invalid_filters', $context + ['book' => $book], $hidden);
            }

            $reason = 'payment_inspection_failed';
            $diagnostics = self::inspectPayments($pdo, $asOf, $start);
            if ($diagnostics['count'] > 0) {
                return self::failure('invalid_payment_source', $context + ['payment_diagnostics' => $diagnostics], $hidden);
            }

            $reason = 'payment_aggregation_failed';
            $payments = self::paymentTotals($pdo, $start, $context['as_of_utc'], $selection);
            $reason = 'refund_source_unavailable';
            $refunds = self::refunds($pdo, $asOf, $start);
            $refundTotals = self::refundTotals($refunds, $selection);
            $reason = 'calculation_failed';
            $lifetime = self::movements($entries, $payments['lifetime']) + ['customer_refunds_cents' => $refundTotals['lifetime']];
            $recorded = cashbook_recorded_balance($openingCents, $lifetime);
            $period = array_intersect_key($selection, array_flip(['range', 'anchor', 'status', 'requested_from', 'requested_to']));
            if ($selection['status'] !== 'before_opening') {
                $earlier = self::movements($entries, $payments['earlier'], before: $selection['from'])
                    + ['customer_refunds_cents' => $refundTotals['earlier']];
                $period += self::movements($entries, $payments['period'], $selection['from'], $selection['to'])
                    + ['customer_refunds_cents' => $refundTotals['period']];
                $forward = cashbook_brought_forward_balance($openingCents, $earlier);
                $movement = cashbook_period_movement($period);
                $period += [
                    'from' => $selection['from'], 'to' => $selection['to'],
                    'brought_forward_cents' => $forward, 'movement_cents' => $movement,
                    'closing_balance_cents' => cashbook_period_closing_balance($forward, $movement),
                ];
            }

            $reason = 'history_unavailable';
            $history = self::history($pdo, $selection, $asOf, $entries, $reversals, $replacements, $refunds);
            return cashbook_schema_result('ready', 'Cashbook report is ready.', $hidden) + $context + [
                'book' => $book,
                'opening' => [
                    'original_entry_id' => array_key_first($opening), 'current_entry_id' => array_key_last($opening),
                    'original_cents' => self::signedCents(reset($opening)), 'current_cents' => $openingCents,
                    'corrected' => count($opening) > 1,
                ],
                'lifetime' => $lifetime + ['opening_balance_cents' => $openingCents, 'recorded_balance_cents' => $recorded],
                'period' => $period,
                'history' => $history,
            ];
        } catch (OverflowException) {
            return self::failure('money_overflow', $context, $hidden);
        } catch (Throwable) {
            return self::failure($reason, $context, $hidden);
        }
    }

    private static function selection(array $input, DateTimeImmutable $start, string $today): array
    {
        foreach ($input as $value) {
            self::requireValid($value !== null);
        }
        $range = $input['range'] ?? 'month';
        if ($range === 'current_month') {
            self::requireValid(!isset($input['month']));
            $range = 'month';
        }
        self::requireValid(is_string($range) && isset(CASHBOOK_REPORT_DATE_FIELDS[$range]));
        $allowed = ['range', 'history_view', 'entry_type', 'expense_category', 'page', 'page_size', ...CASHBOOK_REPORT_DATE_FIELDS[$range]];
        self::requireValid(array_diff(array_keys($input), $allowed) === []);

        $todayDate = cashbook_parse_calendar_date($today);
        $openingDate = cashbook_parse_calendar_date(cashbook_business_date_from_instant($start));
        $month = $input['month'] ?? substr($today, 0, 7);
        $year = $input['year'] ?? null;
        $anchor = match ($range) {
            'daily', 'weekly' => cashbook_parse_calendar_date($input['date'] ?? null),
            'month' => cashbook_parse_calendar_date(is_string($month) ? $month . '-01' : null),
            'yearly' => cashbook_parse_calendar_date(is_string($year) ? $year . '-01-01' : null),
            'all' => $openingDate,
            'custom' => cashbook_parse_calendar_date($input['from'] ?? null),
        };
        $first = $range === 'weekly' ? $anchor->modify('monday this week') : $anchor;
        $last = match ($range) {
            'daily' => $first,
            'weekly' => $first->modify('+6 days'),
            'month' => $first->modify('last day of this month'),
            'yearly' => $first->modify('+1 year -1 day'),
            'all' => $todayDate,
            'custom' => cashbook_parse_calendar_date($input['to'] ?? null),
        };
        self::requireValid($first <= $last && ($range !== 'custom' || ($openingDate <= $first && $last <= $todayDate)));

        $status = match (true) {
            $last < $openingDate => 'before_opening',
            $first > $todayDate => 'future',
            default => 'tracked',
        };
        $effectiveFirst = max($openingDate, $first);
        $effectiveLast = $status === 'future' ? $last : min($todayDate, $last);
        $from = $effectiveFirst->format('x-m-d');
        $to = $effectiveLast->format('x-m-d');
        $startUtc = $effectiveFirst == $openingDate ? $start : cashbook_yangon_midnight_utc($from);
        $endUtc = $status === 'tracked' ? cashbook_yangon_midnight_utc($effectiveLast->modify('+1 day')->format('x-m-d')) : $startUtc;

        $view = $input['history_view'] ?? 'movements';
        $type = $input['entry_type'] ?? null;
        $category = $input['expense_category'] ?? null;
        self::requireValid(in_array($view, ['movements', 'opening'], true)
            && ($type === null || in_array($type, ['cod_payment', 'customer_refund', ...CASHBOOK_ORDINARY_ENTRY_TYPES], true))
            && ($category === null || (in_array($category, CASHBOOK_EXPENSE_CATEGORIES, true)
                && ($type === null || $type === 'operating_expense')))
            && ($view !== 'opening' || ($type === null && $category === null)));
        $page = normalize_session_account_id($input['page'] ?? 1);
        $size = normalize_session_account_id($input['page_size'] ?? 25);
        self::requireValid($page !== null && $page <= 3 * self::SOURCE_ID_MAX + 1 && $size !== null && $size <= 100);

        return compact('range', 'status', 'from', 'to', 'view', 'type', 'category', 'page', 'size') + [
            'anchor' => $anchor->format('Y-m-d'),
            'requested_from' => $first->format('x-m-d'), 'requested_to' => $last->format('x-m-d'),
            'start_utc' => $startUtc, 'end_utc_exclusive' => $endUtc,
        ];
    }

    private static function inspectPayments(PDO $pdo, DateTimeImmutable $asOf, ?DateTimeImmutable $start): array
    {
        $count = 0;
        $samples = [];
        $statement = $pdo->query('SELECT id, receipt_reference, paid_at, amount, currency, payment_method
            FROM order_payments ORDER BY id');
        while ($row = $statement->fetch(PDO::FETCH_ASSOC)) {
            if (cashbook_payment_row_valid($row, $asOf, $start)) {
                continue;
            }
            $count++;
            if (count($samples) < self::DIAGNOSTIC_LIMIT) {
                $reason = self::paymentProblem($row, $asOf);
                $samples[] = [
                    'payment_id' => (int) $row['id'], 'receipt_reference' => $row['receipt_reference'],
                    'reason' => $reason, 'raw_paid_at' => $row['paid_at'],
                    'raw_value' => $row[match ($reason) {
                        'invalid_currency' => 'currency', 'invalid_method' => 'payment_method',
                        'invalid_amount' => 'amount', default => 'paid_at',
                    }],
                ];
            }
        }
        return ['count' => $count, 'samples' => $samples, 'truncated' => $count > count($samples)];
    }

    private static function paymentProblem(array $row, DateTimeImmutable $asOf): string
    {
        try {
            $paid = cashbook_read_utc_instant($row['paid_at']);
        } catch (InvalidArgumentException) {
            return 'invalid_timestamp';
        }
        if ($paid->getTimestamp() < 1 || $paid->getTimestamp() > self::PAYMENT_TIMESTAMP_MAX) {
            return 'invalid_timestamp';
        }
        return match (true) {
            $paid > $asOf => 'future_timestamp',
            $row['currency'] !== 'USD' => 'invalid_currency',
            $row['payment_method'] !== 'cash_on_delivery' => 'invalid_method',
            default => 'invalid_amount',
        };
    }

    private static function paymentTotals(PDO $pdo, DateTimeImmutable $start, string $utc, array $selection): array
    {
        // The whole-source gate has already checked every visible timestamp and
        // all qualifying values. This query reads each qualifying payment once.
        $row = self::statement($pdo, 'SELECT
            COALESCE(SUM(CAST(amount AS DECIMAL(32,2))), 0.00) AS lifetime,
            COALESCE(SUM(CASE WHEN paid_at < CAST(:before_utc AS DATETIME)
                THEN CAST(amount AS DECIMAL(32,2)) END), 0.00) AS earlier,
            COALESCE(SUM(CASE WHEN paid_at >= CAST(:first_utc AS DATETIME) AND paid_at < CAST(:end_utc AS DATETIME)
                THEN CAST(amount AS DECIMAL(32,2)) END), 0.00) AS period
            FROM order_payments WHERE paid_at >= CAST(:book_utc AS DATETIME) AND paid_at <= CAST(:as_of_utc AS DATETIME)', [
            'before_utc' => $selection['start_utc']->format('Y-m-d H:i:s'),
            'first_utc' => $selection['start_utc']->format('Y-m-d H:i:s'),
            'end_utc' => $selection['end_utc_exclusive']->format('Y-m-d H:i:s'),
            'book_utc' => $start->format('Y-m-d H:i:s'), 'as_of_utc' => $utc,
        ])->fetch(PDO::FETCH_ASSOC);
        self::requireValid(is_array($row));

        return array_map(cashbook_parse_aggregate_amount(...), $row);
    }

    private static function refunds(PDO $pdo, DateTimeImmutable $asOf, ?DateTimeImmutable $start): array
    {
        $statement = $pdo->query('SELECT r.id, r.payment_id, r.operation_id, r.amount, r.currency, r.reason,
                r.paid_out_at_utc, r.recorded_by, u.username, p.amount AS payment_amount, p.currency AS payment_currency,
                p.payment_method, p.paid_at, p.receipt_reference, o.id AS order_id, o.order_reference
            FROM order_refunds r LEFT JOIN order_payments p ON p.id = r.payment_id
            LEFT JOIN orders o ON o.id = p.order_id LEFT JOIN users u ON u.id = r.recorded_by');
        $refunds = $paymentIds = $operations = $refundIds = [];
        while ($row = $statement->fetch(PDO::FETCH_ASSOC)) {
            $id = self::id($row['id']);
            $paymentId = self::id($row['payment_id']);
            $operation = $row['operation_id'];
            $payout = cashbook_read_utc_instant($row['paid_out_at_utc']);
            $paid = cashbook_read_utc_instant($row['paid_at']);
            $cents = refund_amount_cents($row['amount']);
            self::requireValid($id !== null && $paymentId !== null && refund_operation_valid($operation)
                && !isset($refundIds[$id]) && !isset($paymentIds[$paymentId]) && !isset($operations[$operation])
                && $paid->getTimestamp() > 0 && $paid->getTimestamp() <= self::PAYMENT_TIMESTAMP_MAX
                && $paid <= $payout && $payout <= $asOf
                && refund_currency_valid($row['currency']) && $row['currency'] === $row['payment_currency']
                && $cents === refund_amount_cents($row['payment_amount']) && $row['payment_method'] === 'cash_on_delivery'
                && self::id($row['order_id']) !== null && self::id($row['recorded_by']) !== null
                && self::validUsername($row['username']) && refund_reason($row['reason']) === $row['reason']
                && is_string($row['reason']) && is_string($row['order_reference']) && trim($row['order_reference']) !== ''
                && is_string($row['receipt_reference']) && trim($row['receipt_reference']) !== '');
            $refundIds[$id] = $paymentIds[$paymentId] = $operations[$operation] = true;
            if ($start !== null && $payout < $start) {
                continue;
            }
            self::requireValid($start === null || $row['currency'] === 'USD');
            $refunds[$id] = $row + ['amount_cents' => $cents, 'business_date' => cashbook_business_date_from_instant($payout)];
        }

        return $refunds;
    }

    private static function refundTotals(array $refunds, array $selection): array
    {
        $totals = ['lifetime' => 0, 'earlier' => 0, 'period' => 0];
        foreach ($refunds as $refund) {
            $date = $refund['business_date'];
            $cents = $refund['amount_cents'];
            $totals['lifetime'] = cashbook_checked_add($totals['lifetime'], $cents);
            if ($date < $selection['from']) {
                $totals['earlier'] = cashbook_checked_add($totals['earlier'], $cents);
            } elseif ($date <= $selection['to']) {
                $totals['period'] = cashbook_checked_add($totals['period'], $cents);
            }
        }
        return $totals;
    }

    private static function manualEntries(PDO $pdo, array $header, DateTimeImmutable $asOf): array
    {
        $entries = $operations = $reversals = $replacements = [];
        $created = cashbook_read_utc_instant($header['created_at_utc']);
        $statement = $pdo->query('SELECT * FROM cashbook_entries ORDER BY id');
        while ($entry = $statement->fetch(PDO::FETCH_ASSOC)) {
            $entry = self::validateManualRow($entry, $header['start_date'], $created, $asOf);
            $id = $entry['id'];
            $part = $entry['operation_part'];
            $token = $entry['operation_id'];
            self::requireValid(!isset($entries[$id]) && !isset($operations[$token][$part]));
            $entries[$id] = $entry;
            $operations[$token][$part] = $id;
        }

        foreach ($entries as $id => $entry) {
            $reverse = $entry['reverses_entry_id'];
            $replace = $entry['replaces_entry_id'];
            $parts = $operations[$entry['operation_id']];
            if ($reverse === null && $replace === null) {
                self::requireValid(count($parts) === 1);
                continue;
            }
            $targetId = $reverse ?? $replace;
            $target = $entries[$targetId] ?? null;
            self::requireValid($target !== null && $targetId < $id && $target['reverses_entry_id'] === null
                && ($target['entry_type'] === 'opening_balance') === ($entry['entry_type'] === 'opening_balance')
                && $target['business_date'] <= $entry['business_date'] && $target['recorded_at_utc'] <= $entry['recorded_at_utc']);
            if ($reverse !== null) {
                self::requireValid(!isset($reversals[$targetId]) && $entry['entry_type'] === $target['entry_type']
                    && $entry['expense_category'] === $target['expense_category'] && $entry['direction'] !== $target['direction']
                    && $entry['amount_cents'] === $target['amount_cents'] && $entry['reference'] === null);
                $reversals[$targetId] = $id;
                continue;
            }
            $partOne = $entries[$parts[1] ?? 0] ?? null;
            self::requireValid(!isset($replacements[$targetId]) && $partOne !== null && $partOne['id'] < $id
                && $partOne['reverses_entry_id'] === $targetId);
            foreach (['business_date', 'recorded_at_utc', 'recorded_by', 'recorded_by_username', 'request_hash'] as $field) {
                self::requireValid($partOne[$field] === $entry[$field]);
            }
            $replacements[$targetId] = $id;
        }

        return [$entries, $reversals, $replacements];
    }

    private static function validateManualRow(array $entry, string $start, DateTimeImmutable $created, DateTimeImmutable $asOf): array
    {
        foreach (['id', 'recorded_by', 'reverses_entry_id', 'replaces_entry_id'] as $field) {
            if ($entry[$field] !== null || $field === 'id' || $field === 'recorded_by') {
                $entry[$field] = self::id($entry[$field]);
                self::requireValid($entry[$field] !== null);
            }
        }
        $type = $entry['entry_type'];
        $opening = $type === 'opening_balance';
        cashbook_validate_expense_category($type, $entry['expense_category']);
        $amount = cashbook_check_row_cents(cashbook_parse_aggregate_amount($entry['amount']));
        $recorded = cashbook_read_utc_instant($entry['recorded_at_utc']);
        $recordedDate = cashbook_business_date_from_instant($recorded);
        $date = cashbook_validate_business_date($entry['business_date']);
        $reversal = $entry['reverses_entry_id'] !== null;
        $replacement = $entry['replaces_entry_id'] !== null;
        $part = $replacement ? 2 : 1;
        $normalIn = $type === 'owner_contribution';
        self::requireValid((string) $entry['cashbook_id'] === '1' && $recorded >= $created && $recorded <= $asOf
            && $date >= $start && $date <= $recordedDate && (!$opening || $date === $start)
            && ($opening || (!$reversal && !$replacement) || $date === $recordedDate)
            && (!$reversal || !$replacement) && in_array($entry['operation_part'], [$part, (string) $part], true)
            && cashbook_operation_id_valid($entry['operation_id']) && cashbook_operation_id_valid($entry['request_hash'])
            && $entry['amount'] === cashbook_cents_to_decimal($amount)
            && ($opening ? $amount >= 0 && in_array($entry['direction'], ['in', 'out'], true)
                : $amount > 0 && $entry['direction'] === ($normalIn !== $reversal ? 'in' : 'out'))
            && self::validUsername($entry['recorded_by_username']));
        self::validateText($entry['description'], 255);
        if ($entry['reference'] !== null) {
            self::validateText($entry['reference'], 100);
        }
        $entry['operation_part'] = $part;
        $entry['amount_cents'] = $amount;

        return $entry;
    }

    private static function movements(array $entries, int $cod, ?string $from = null, ?string $to = null, ?string $before = null): array
    {
        $manual = static function () use ($entries, $from, $to, $before): Generator {
            foreach ($entries as $entry) {
                $date = $entry['business_date'];
                if ($entry['entry_type'] !== 'opening_balance'
                    && ($from === null || $date >= $from) && ($to === null || $date <= $to)
                    && ($before === null || $date < $before)) {
                    yield $entry;
                }
            }
        };

        return ['cod_received_cents' => $cod] + cashbook_movement_totals([], $manual());
    }

    private static function history(PDO $pdo, array $selection, DateTimeImmutable $asOf, array $entries, array $reversals,
        array $replacements, array $refunds): array
    {
        $utc = $asOf->format('Y-m-d H:i:s');
        $queries = $parameters = [];
        $opening = $selection['view'] === 'opening';
        $type = $selection['type'];
        $category = $selection['category'];
        if (!in_array($type, ['cod_payment', 'customer_refund'], true)) {
            $manual = "SELECT 'cashbook_entry' AS source_kind, id AS source_id, business_date, recorded_at_utc
                FROM cashbook_entries WHERE cashbook_id = 1 AND entry_type " . ($opening ? '=' : '<>') . " 'opening_balance'";
            if (!$opening) {
                $manual .= ' AND business_date BETWEEN :manual_first AND :manual_last';
                $parameters += ['manual_first' => $selection['from'], 'manual_last' => $selection['to']];
                if ($type !== null) {
                    $manual .= ' AND entry_type = :entry_type';
                    $parameters['entry_type'] = $type;
                }
                if ($category !== null) {
                    $manual .= " AND entry_type = 'operating_expense' AND expense_category = :expense_category";
                    $parameters['expense_category'] = $category;
                }
            }
            $queries[] = $manual;
        }
        if (!$opening && $category === null && ($type === null || $type === 'cod_payment')) {
            // MariaDB 10.4 TIMESTAMP spans a single Yangon offset. Derive it
            // from PHP's IANA data and avoid depending on installed SQL tz tables.
            $transitions = cashbook_business_timezone()->getTransitions(1, self::PAYMENT_TIMESTAMP_MAX + 1);
            self::requireValid(is_array($transitions) && count($transitions) === 1);
            $queries[] = "SELECT 'cod_payment' AS source_kind, id AS source_id,
                DATE(TIMESTAMPADD(SECOND, :business_offset, CAST(paid_at AS DATETIME))) AS business_date,
                CAST(paid_at AS DATETIME) AS recorded_at_utc FROM order_payments
                WHERE paid_at >= CAST(:history_first AS DATETIME) AND paid_at < CAST(:history_end AS DATETIME)
                  AND paid_at <= CAST(:history_as_of AS DATETIME)";
            $parameters += [
                'business_offset' => $transitions[0]['offset'], 'history_first' => $selection['start_utc']->format('Y-m-d H:i:s'),
                'history_end' => $selection['end_utc_exclusive']->format('Y-m-d H:i:s'), 'history_as_of' => $utc,
            ];
        }
        if (!$opening && $category === null && ($type === null || $type === 'customer_refund')) {
            $transitions = cashbook_business_timezone()->getTransitions(1, $asOf->getTimestamp() + 1);
            self::requireValid(is_array($transitions) && count($transitions) === 1);
            $queries[] = "SELECT 'refund' AS source_kind, id AS source_id,
                DATE(TIMESTAMPADD(SECOND, :refund_offset, paid_out_at_utc)) AS business_date,
                paid_out_at_utc AS recorded_at_utc FROM order_refunds
                WHERE paid_out_at_utc >= CAST(:refund_first AS DATETIME) AND paid_out_at_utc < CAST(:refund_end AS DATETIME)
                  AND paid_out_at_utc <= CAST(:refund_as_of AS DATETIME)";
            $parameters += [
                'refund_offset' => $transitions[0]['offset'], 'refund_first' => $selection['start_utc']->format('Y-m-d H:i:s'),
                'refund_end' => $selection['end_utc_exclusive']->format('Y-m-d H:i:s'), 'refund_as_of' => $utc,
            ];
        }

        $page = $selection['page'];
        $size = $selection['size'];
        $parameters += ['page_limit' => $size + 1, 'page_offset' => ($page - 1) * $size];
        $keys = implode(' UNION ALL ', $queries);
        $rows = self::statement($pdo, "SELECT h.*, p.amount, p.order_id, p.receipt_reference, p.recorded_by,
                o.order_reference, u.username
            FROM ($keys ORDER BY business_date DESC, recorded_at_utc DESC, source_kind ASC, source_id DESC
                LIMIT :page_limit OFFSET :page_offset) h
            LEFT JOIN order_payments p ON h.source_kind = 'cod_payment' AND p.id = h.source_id
            LEFT JOIN orders o ON o.id = p.order_id LEFT JOIN users u ON u.id = p.recorded_by
            ORDER BY h.business_date DESC, h.recorded_at_utc DESC, h.source_kind ASC, h.source_id DESC", $parameters)
            ->fetchAll(PDO::FETCH_ASSOC);

        $hasNext = count($rows) > $size;
        if ($hasNext) {
            array_pop($rows);
        }
        $items = [];
        foreach ($rows as $row) {
            $id = self::id($row['source_id']);
            self::requireValid($id !== null);
            $common = ['source_kind' => $row['source_kind'], 'source_id' => $id, 'source_key' => $row['source_kind'] . ':' . $id,
                'business_date' => $row['business_date'], 'recorded_at_utc' => $row['recorded_at_utc']];
            if ($row['source_kind'] === 'cashbook_entry') {
                $entry = $entries[$id];
                $items[] = $common + [
                    'entry_type' => $entry['entry_type'], 'expense_category' => $entry['expense_category'],
                    'description' => $entry['description'], 'reference' => $entry['reference'],
                    'cash_in' => $entry['direction'] === 'in' ? $entry['amount'] : '0.00',
                    'cash_out' => $entry['direction'] === 'out' ? $entry['amount'] : '0.00',
                    'administrator' => ['id' => $entry['recorded_by'], 'username' => $entry['recorded_by_username'], 'name_kind' => 'snapshot'],
                    'correction' => ['reverses_entry_id' => $entry['reverses_entry_id'], 'replaces_entry_id' => $entry['replaces_entry_id'],
                        'reversed_by_entry_id' => $reversals[$id] ?? null, 'replaced_by_entry_id' => $replacements[$id] ?? null],
                    'order' => null,
                ];
                continue;
            }
            $isRefund = $row['source_kind'] === 'refund';
            $source = $isRefund ? ($refunds[$id] ?? []) : $row;
            $orderId = self::id($source['order_id'] ?? null);
            $recordedBy = self::id($source['recorded_by'] ?? null);
            self::requireValid($orderId !== null && $recordedBy !== null && self::validUsername($source['username'])
                && is_string($source['receipt_reference']) && is_string($source['order_reference']) && is_string($source['amount']));
            $items[] = $common + [
                'entry_type' => $isRefund ? 'customer_refund' : 'cod_payment', 'expense_category' => null,
                'description' => $isRefund ? $source['reason'] : null, 'reference' => $source['receipt_reference'],
                'cash_in' => $isRefund ? '0.00' : $source['amount'], 'cash_out' => $isRefund ? $source['amount'] : '0.00',
                'administrator' => ['id' => $recordedBy, 'username' => $source['username'], 'name_kind' => 'current'],
                'correction' => null,
                'order' => ['id' => $orderId, 'reference' => $source['order_reference'], 'receipt_reference' => $source['receipt_reference']],
            ];
        }
        return ['view' => $selection['view'], 'page' => $page, 'page_size' => $size, 'has_next' => $hasNext,
            'entry_type' => $type, 'expense_category' => $category, 'rows' => $items];
    }

    private static function statement(PDO $pdo, string $sql, array $parameters): PDOStatement
    {
        $statement = $pdo->prepare($sql);
        foreach ($parameters as $name => $value) {
            $statement->bindValue(':' . $name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        if (!$statement->execute()) {
            throw new RuntimeException('Cashbook report query failed.');
        }
        return $statement;
    }

    private static function signedCents(array $entry): int
    {
        return $entry['direction'] === 'in' ? $entry['amount_cents'] : -$entry['amount_cents'];
    }

    private static function id(mixed $value): ?int
    {
        $id = normalize_session_account_id($value);
        return $id !== null && $id <= self::SOURCE_ID_MAX ? $id : null;
    }

    private static function validUsername(mixed $value): bool
    {
        return is_string($value) && trim($value, ' ') !== '' && preg_match('/\A.{1,100}\z/us', $value) === 1;
    }

    private static function validateText(mixed $value, int $length): void
    {
        self::requireValid(is_string($value) && cashbook_intent_scalar($value, 'stored_text') === $value
            && cashbook_intent_text($value, $length, 'stored_text') === $value);
    }

    private static function requireValid(bool $condition): void
    {
        if (!$condition) {
            throw new InvalidArgumentException('Invalid Cashbook report data.');
        }
    }

    private static function failure(string $reason, array $context = [], array $hidden = []): array
    {
        return cashbook_schema_result('unavailable', 'Cashbook report is unavailable.', $hidden) + ['reason' => $reason] + $context;
    }
}
