<?php

declare(strict_types=1);

require_once __DIR__ . '/cart.php';
require_once __DIR__ . '/cashbook_dates.php';
require_once __DIR__ . '/cashbook_money.php';

const CASH_ACTIVITY_TYPES = ['cod_payment' => 'COD Payment', 'customer_refund' => 'Customer Refund'];
const CASH_ACTIVITY_FILTERS = ['' => 'All', 'cod_payment' => 'COD Payments', 'customer_refund' => 'Customer Refunds'];

/** Read the Yangon tracking date and its UTC boundary from the singleton Cashbook header. */
function cash_activity_tracking_start(PDO $pdo): ?DateTimeImmutable
{
    $headers = $pdo->query('SELECT id, currency, business_timezone, start_date, start_at_utc, UTC_TIMESTAMP(0) AS as_of_utc
        FROM cashbooks LIMIT 2')->fetchAll(PDO::FETCH_ASSOC);
    if ($headers === []) {
        return null;
    }

    $header = $headers[0];
    $start = cashbook_setup_start_utc($header['start_date']);
    if (count($headers) !== 1 || (string) $header['id'] !== '1' || $header['currency'] !== 'USD'
        || $header['business_timezone'] !== CASHBOOK_BUSINESS_TIMEZONE
        || $header['start_at_utc'] !== $start->format('Y-m-d H:i:s')
        || $start > cashbook_read_utc_instant($header['as_of_utc'])) {
        throw new InvalidArgumentException('Invalid Cash Activity tracking start.');
    }
    return $start;
}

/**
 * Read payment and refund events in one statement snapshot.
 * The tracking boundary limits totals. History still includes earlier COD events.
 * Invalid event data makes the report unavailable so incomplete totals stay hidden.
 */
function cash_activity(PDO $pdo, string $type = '', int $page = 1, int $pageSize = 5): array
{
    try {
        $start = cash_activity_tracking_start($pdo);
        // paid_at is TIMESTAMP, so take its epoch directly. Payout DATETIME is stored in UTC.
        $events = $pdo->query("
            SELECT 'cod_payment' AS entry_type, p.id AS event_id, UNIX_TIMESTAMP(p.paid_at) AS event_epoch,
                UNIX_TIMESTAMP(p.paid_at) AS paid_epoch, UNIX_TIMESTAMP() AS now_epoch,
                o.id AS order_id, o.order_reference, p.amount, p.currency, p.payment_method,
                p.amount AS payment_amount, p.currency AS payment_currency, NULL AS payout_utc, NULL AS description
            FROM order_payments p LEFT JOIN orders o ON o.id = p.order_id
            UNION ALL
            SELECT 'customer_refund', r.id, TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', r.paid_out_at_utc),
                UNIX_TIMESTAMP(p.paid_at), UNIX_TIMESTAMP(),
                o.id, o.order_reference, r.amount, r.currency, p.payment_method,
                p.amount, p.currency, r.paid_out_at_utc, r.reason
            FROM order_refunds r LEFT JOIN order_payments p ON p.id = r.payment_id
            LEFT JOIN orders o ON o.id = p.order_id
            ORDER BY event_epoch DESC, entry_type DESC, event_id DESC
        ");

        $totals = ['cod_payment' => 0, 'customer_refund' => 0];
        $rows = [];
        $offset = ($page - 1) * $pageSize;
        $matches = 0;
        while ($event = $events->fetch(PDO::FETCH_ASSOC)) {
            $eventType = $event['entry_type'];
            $epoch = (int) $event['event_epoch'];
            $paidEpoch = (int) $event['paid_epoch'];
            $refund = $eventType === 'customer_refund';
            $amount = cashbook_parse_entry_amount($event['amount'], !$refund);
            if ($amount < 0 || $paidEpoch < 1 || $epoch < $paidEpoch || $epoch > (int) $event['now_epoch']
                || $event['payment_method'] !== 'cash_on_delivery' || $event['currency'] !== 'USD'
                || (int) $event['order_id'] < 1 || trim((string) $event['order_reference']) === ''
                || ($refund && ($event['payment_currency'] !== 'USD'
                    || $amount !== cashbook_parse_entry_amount($event['payment_amount'])
                    || $epoch !== cashbook_read_utc_instant($event['payout_utc'])->getTimestamp()))) {
                throw new InvalidArgumentException('Invalid recorded COD event.');
            }
            if ($start === null || $epoch >= $start->getTimestamp()) {
                $totals[$eventType] = cashbook_checked_add($totals[$eventType], $amount);
            }
            if ($type === '' || $type === $eventType) {
                if ($matches >= $offset && count($rows) < $pageSize) {
                    $rows[] = $event + [
                        'amount_cents' => $amount,
                        'occurred_at' => (new DateTimeImmutable('@' . $epoch))->setTimezone(cashbook_business_timezone()),
                    ];
                }
                $matches++;
            }
        }

        return [
            'state' => 'ok',
            'start' => $start?->setTimezone(cashbook_business_timezone()),
            'received_cents' => $totals['cod_payment'],
            'refund_cents' => $totals['customer_refund'],
            'net_cents' => cashbook_checked_subtract($totals['cod_payment'], $totals['customer_refund']),
            'rows' => $rows,
            'has_next' => $matches > $offset + $pageSize,
        ];
    } catch (PDOException | InvalidArgumentException | OverflowException $exception) {
        error_log('Cash Activity query failed: ' . $exception->getMessage());
        return ['state' => 'unavailable'];
    }
}

function cash_activity_format_usd(int $cents): string
{
    return ($cents < 0 ? '-' : '') . format_usd_cents(abs($cents));
}
