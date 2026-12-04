<?php

declare(strict_types=1);

require_once __DIR__ . '/cashbook_posting.php';
require_once __DIR__ . '/csrf.php';

const CASHBOOK_HTTP_MAX_BODY_BYTES = 131072;
const CASHBOOK_HTTP_MAX_FIELDS = 12;
const CASHBOOK_HTTP_FIELDS = [
    'action', 'csrf_token', 'operation_id', 'target_entry_id', 'entry_type', 'expense_category', 'amount',
    'business_date', 'description', 'reference', 'correction_reason', 'name', 'currency', 'business_timezone', 'start_date',
];

function cashbook_http_accepts_content_type(mixed $contentType): bool
{
    return is_string($contentType) && preg_match(
        '~\A[ \t]*application/x-www-form-urlencoded(?:[ \t]*;[ \t]*charset=(?:utf-8|"utf-8"))?[ \t]*\z~i',
        $contentType
    ) === 1;
}

/** @return array<string, string> Decoded form fields for validation. */
function cashbook_parse_http_form(string $body): array
{
    if (strlen($body) > CASHBOOK_HTTP_MAX_BODY_BYTES) {
        throw new InvalidArgumentException('body_too_large');
    }
    $pairs = explode('&', $body, CASHBOOK_HTTP_MAX_FIELDS + 1);
    if (count($pairs) > CASHBOOK_HTTP_MAX_FIELDS) {
        throw new InvalidArgumentException('too_many_fields');
    }

    $fields = [];
    foreach ($pairs as $pair) {
        $parts = explode('=', $pair, 2);
        if (count($parts) !== 2 || preg_match('/%(?![0-9a-fA-F]{2})/', $pair) !== 0) {
            throw new InvalidArgumentException('malformed_form');
        }
        $name = urldecode($parts[0]);
        if (!in_array($name, CASHBOOK_HTTP_FIELDS, true) || isset($fields[$name])) {
            throw new InvalidArgumentException('malformed_form');
        }
        $fields[$name] = urldecode($parts[1]);
    }

    return $fields;
}

/** Validate decoded intent with v1 and keep the original strings for the posting service. */
function cashbook_validate_http_intent(array $form, int $actorId): array
{
    unset($form['csrf_token'], $form['operation_id']);
    cashbook_normalize_intent($form, $actorId);
    return $form;
}

/**
 * Handle a Cashbook POST while the authenticated PHP session is open. Pass the
 * SAPI's $_SERVER and a posting service assembled exclusively from server config
 * and deployment evidence. The auth connection is separate from the service's
 * dedicated connection factory. The service enforces activation, clearance,
 * locked re-authorization, pending-token eligibility and runtime readiness.
 *
 * Select $resolveOnly in route code for lookup-only recovery. $openBody is a
 * test seam that transfers ownership of a readable stream to this handler.
 * Results are for the server-side renderer. Keep same_operation in the recovery
 * form or server-side state, away from URLs and logs. A rejection describes only
 * the current attempt. The caller owns redirects.
 *
 * @param null|Closure(): resource|false $openBody
 */
function cashbook_handle_http_request(
    CashbookPostingService $service,
    PDO $authorizationConnection,
    array $server,
    bool $resolveOnly = false,
    ?Closure $openBody = null
): array {
    if (($server['REQUEST_METHOD'] ?? null) !== 'POST') {
        return ['status' => 'rejected', 'reason' => 'post_required'];
    }
    if (!cashbook_http_accepts_content_type($server['CONTENT_TYPE'] ?? null)) {
        return ['status' => 'rejected', 'reason' => 'unsupported_content_type'];
    }

    $stream = $openBody === null ? @fopen('php://input', 'rb') : $openBody();
    if (!is_resource($stream)) {
        return ['status' => 'rejected', 'reason' => 'body_unreadable'];
    }
    try {
        $body = @stream_get_contents($stream, CASHBOOK_HTTP_MAX_BODY_BYTES + 1);
        $atEnd = feof($stream);
    } finally {
        fclose($stream);
    }
    if ($body === false || (strlen($body) <= CASHBOOK_HTTP_MAX_BODY_BYTES && !$atEnd)) {
        return ['status' => 'rejected', 'reason' => 'body_unreadable'];
    }
    try {
        $form = cashbook_parse_http_form($body);
    } catch (InvalidArgumentException $exception) {
        return ['status' => 'rejected', 'reason' => $exception->getMessage()];
    }

    if (session_status() !== PHP_SESSION_ACTIVE || !isset($form['csrf_token']) || !csrf_verify($form['csrf_token'])) {
        return ['status' => 'rejected', 'reason' => 'invalid_csrf'];
    }
    $operationId = $form['operation_id'] ?? null;
    if (!cashbook_operation_id_valid($operationId)) {
        return ['status' => 'rejected', 'reason' => 'invalid_operation_id'];
    }
    $actorId = normalize_session_account_id($_SESSION['user_id'] ?? null);
    if ($actorId === null || $actorId > 4294967295) {
        return ['status' => 'rejected', 'reason' => 'admin_required'];
    }
    try {
        $intent = cashbook_validate_http_intent($form, $actorId);
    } catch (InvalidArgumentException | OverflowException) {
        return ['status' => 'rejected', 'reason' => 'invalid_intent'];
    }

    $account = resolve_session_account($authorizationConnection, $actorId);
    if ($account['status'] === 'error') {
        return ['status' => 'rejected', 'reason' => 'authorization_unavailable'];
    }
    if ($account['status'] !== 'active' || $account['role'] !== 'admin') {
        return ['status' => 'rejected', 'reason' => 'admin_required'];
    }

    // The service must check persisted operations before pending-token expiry.
    $pending = new CashbookPendingTokens($_SESSION);
    try {
        $result = $resolveOnly
            ? $service->resolve($intent, $operationId, $account['id'], $pending)
            : $service->submit($intent, $operationId, $account['id'], $pending);
    } catch (Throwable) {
        // Once dispatched, an unexpected error cannot prove rollback.
        $result = ['status' => 'unknown_pending'];
    }

    return match ($result['status']) {
        'committed' => ['status' => 'committed', 'entry_id' => $result['entry_id'], 'replayed' => $result['replayed']]
            + (isset($result['entries']) ? ['entry_ids' => array_column($result['entries'], 'id')] : []),
        'rejected' => ['status' => 'rejected', 'reason' => match ($result['reason']) {
            'activation_required', 'admin_required', 'invalid_admin_attribution', 'invalid_intent', 'invalid_operation_id',
            'operation_conflict', 'pending_token_required', 'opening_approval_required', 'target_already_reversed',
            'correction_target_ineligible', 'correction_target_missing', 'business_date_out_of_range',
            'already_initialized', 'cashbook_uninitialized' => $result['reason'],
            default => 'cashbook_unavailable',
        }],
        // Return only renderer-safe codes and the original data needed for same-token recovery.
        'retryable' => ['status' => 'retryable', 'reason' => 'cashbook_unavailable', 'same_operation' => [
            'operation_id' => $operationId, 'intent_fields' => $intent,
        ]],
        default => ['status' => 'unknown_pending', 'reason' => 'operation_unresolved', 'same_operation' => [
            'operation_id' => $operationId, 'intent_fields' => $intent,
        ]],
    };
}
