<?php

declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/cashbook_money.php';
require_once __DIR__ . '/csrf.php';

function refund_reason(mixed $reason): ?string
{
    if (!is_string($reason) || strlen($reason) > 4096) {
        return null;
    }
    $reason = preg_replace('/\A\s+|\s+\z/u', '', $reason);
    return is_string($reason) && preg_match('/\A[^\p{Cc}]{1,255}\z/u', $reason) === 1 ? $reason : null;
}

function refund_operation_valid(mixed $operation): bool
{
    return is_string($operation) && preg_match('/\A[0-9a-f]{64}\z/', $operation) === 1;
}

function refund_currency_valid(mixed $currency): bool
{
    return is_string($currency) && preg_match('/\A[A-Z]{3}\z/', $currency) === 1;
}

function refund_amount_cents(mixed $amount): int
{
    if (!is_string($amount) || preg_match('/\A[0-9]{1,10}\.[0-9]{2}\z/', $amount) !== 1) {
        throw new InvalidArgumentException('Invalid refund amount.');
    }
    return cashbook_parse_entry_amount($amount);
}

function refund_payment_valid(array $payment): bool
{
    if (($payment['payment_method'] ?? null) !== 'cash_on_delivery'
        || !refund_currency_valid($payment['currency'] ?? null)
        || !is_string($payment['receipt_reference'] ?? null) || trim($payment['receipt_reference']) === ''
        || (int) ($payment['paid_epoch'] ?? 0) < 1
        || (int) $payment['paid_epoch'] > (int) ($payment['now_epoch'] ?? 0)) {
        return false;
    }
    try {
        refund_amount_cents($payment['amount'] ?? null);
        return true;
    } catch (InvalidArgumentException | OverflowException) {
        return false;
    }
}

/** Order views can continue showing the original receipt on an unmigrated install. */
function order_refund_state(PDO $pdo, int $paymentId): array
{
    try {
        $statement = $pdo->prepare(
            'SELECT r.id, r.amount, r.currency, r.reason, r.recorded_by, r.paid_out_at_utc, u.username
             FROM order_refunds r LEFT JOIN users u ON u.id = r.recorded_by WHERE r.payment_id = :payment_id'
        );
        $statement->execute(['payment_id' => $paymentId]);
        $refund = $statement->fetch(PDO::FETCH_ASSOC);
        if ($refund === false) {
            return ['state' => 'none', 'refund' => null];
        }
        if (!is_string($refund['username']) || $statement->fetch(PDO::FETCH_ASSOC) !== false) {
            return ['state' => 'unavailable', 'refund' => null];
        }
        return ['state' => 'refunded', 'refund' => $refund];
    } catch (PDOException $exception) {
        return ['state' => 'unavailable', 'refund' => null];
    }
}

/** Returns null for invalid CSRF; otherwise returns the attempt to retain for the redirect. */
function submit_order_refund(PDO $pdo, int $orderId, mixed $actor, array $post, array $prior): ?array
{
    $token = $post['csrf_token'] ?? null;
    if (!is_string($token) || !csrf_verify($token)) {
        return null;
    }
    $operation = $post['refund_operation'] ?? null;
    $reason = refund_reason($post['refund_reason'] ?? null);
    if (($post['payout_confirmed'] ?? null) !== 'yes' || $reason === null || !refund_operation_valid($operation)) {
        $status = 'refund_invalid';
    } elseif (isset($prior['operation']) && ($prior['operation'] !== $operation || $prior['reason'] !== $reason)) {
        $status = 'refund_uncertain';
    } else {
        $status = record_full_cod_refund($pdo, $orderId, $actor, $operation, $reason)['status'];
        if ($status === 'refund_uncertain') {
            $prior = ['operation' => $operation, 'reason' => $reason];
        } elseif (in_array($status, ['refund_recorded', 'refund_replayed', 'refund_duplicate'], true)) {
            $prior = [];
        }
    }
    return ['status' => $status] + $prior;
}

/**
 * Records an already-completed full cash payout for the authenticated Admin.
 * Owns the transaction and locks order, actor and payment in that order. Reuse
 * the operation ID after an uncertain result. Fulfilment and inventory are independent.
 */
function record_full_cod_refund(PDO $pdo, int $orderId, mixed $actorId, mixed $operation, mixed $reason): array
{
    $actor = normalize_session_account_id($actorId);
    $reason = refund_reason($reason);
    if ($actor === null) {
        return ['status' => 'refund_admin_required'];
    }
    if ($orderId < 1 || !refund_operation_valid($operation) || $reason === null) {
        return ['status' => 'refund_invalid'];
    }

    $started = false;
    $writing = false;
    $committing = false;
    try {
        if ($pdo->inTransaction() || !$pdo->beginTransaction()) {
            return ['status' => 'refund_failed'];
        }
        $started = true;
        // Match COD confirmation and cancellation: take the order lock first.
        $orderQuery = $pdo->prepare('SELECT id, status FROM orders WHERE id = :id FOR UPDATE');
        $orderQuery->execute(['id' => $orderId]);
        $order = $orderQuery->fetch(PDO::FETCH_ASSOC);
        $adminQuery = $pdo->prepare("SELECT id FROM users WHERE id = :id AND role = 'admin' AND is_active = 1 LOCK IN SHARE MODE");
        $adminQuery->execute(['id' => $actor]);
        if ($adminQuery->fetchColumn() === false) {
            return ['status' => 'refund_admin_required'];
        }
        if ($order === false) {
            return ['status' => 'refund_ineligible'];
        }

        $paymentQuery = $pdo->prepare(
            'SELECT id, receipt_reference, amount, currency, payment_method,
                UNIX_TIMESTAMP(paid_at) AS paid_epoch, UNIX_TIMESTAMP() AS now_epoch
             FROM order_payments WHERE order_id = :order_id FOR UPDATE'
        );
        $paymentQuery->execute(['order_id' => $orderId]);
        $payments = $paymentQuery->fetchAll(PDO::FETCH_ASSOC);
        $existingQuery = $pdo->prepare(
            'SELECT r.id, r.operation_id, r.recorded_by, r.reason, r.amount, r.currency, r.paid_out_at_utc, p.order_id
             FROM order_refunds r INNER JOIN order_payments p ON p.id = r.payment_id
             WHERE r.operation_id = :operation_id'
        );
        $existingQuery->execute(['operation_id' => $operation]);
        $existing = $existingQuery->fetch(PDO::FETCH_ASSOC);
        if ($existing !== false) {
            if ((int) $existing['order_id'] !== $orderId || (int) $existing['recorded_by'] !== $actor
                || $existing['reason'] !== $reason) {
                return ['status' => 'refund_conflict'];
            }
            return ['status' => 'refund_replayed', 'refund' => $existing];
        }

        if ($order['status'] === 'cancelled' || count($payments) !== 1 || !refund_payment_valid($payments[0])) {
            return ['status' => 'refund_ineligible'];
        }
        $payment = $payments[0];
        $duplicateQuery = $pdo->prepare('SELECT id FROM order_refunds WHERE payment_id = :payment_id');
        $duplicateQuery->execute(['payment_id' => $payment['id']]);
        if ($duplicateQuery->fetchColumn() !== false) {
            return ['status' => 'refund_duplicate'];
        }

        $insert = $pdo->prepare(
            'INSERT INTO order_refunds (payment_id, operation_id, recorded_by, reason, amount, currency, paid_out_at_utc)
             VALUES (:payment_id, :operation_id, :recorded_by, :reason, :amount, :currency, UTC_TIMESTAMP())'
        );
        $writing = true;
        if (!$insert->execute(['payment_id' => $payment['id'], 'operation_id' => $operation,
            'recorded_by' => $actor, 'reason' => $reason, 'amount' => $payment['amount'], 'currency' => $payment['currency']])) {
            throw new RuntimeException('Refund insert failed.');
        }
        $existingQuery->execute(['operation_id' => $operation]);
        $saved = $existingQuery->fetch(PDO::FETCH_ASSOC);
        if ($saved === false) {
            throw new RuntimeException('Refund insert could not be verified.');
        }
        $committing = true;
        if (!$pdo->commit()) {
            return ['status' => 'refund_uncertain'];
        }
        $started = false;
        return ['status' => 'refund_recorded', 'refund' => $saved];
    } catch (Throwable $exception) {
        if ($committing) {
            return ['status' => 'refund_uncertain'];
        }
        if ($writing) {
            try {
                if (!$pdo->inTransaction() || !$pdo->rollBack()) {
                    return ['status' => 'refund_uncertain'];
                }
                $started = false;
            } catch (Throwable) {
                return ['status' => 'refund_uncertain'];
            }
        }
        return ['status' => match ((int) ($exception instanceof PDOException ? ($exception->errorInfo[1] ?? 0) : 0)) {
            1062 => 'refund_conflict',
            1054, 1142, 1146 => 'refund_unavailable',
            default => 'refund_failed',
        }];
    } finally {
        if ($started) {
            try {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            } catch (Throwable) {
                // The request ends with this connection. A commit failure always stays uncertain.
            }
        }
    }
}
