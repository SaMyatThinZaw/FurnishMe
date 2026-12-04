<?php

declare(strict_types=1);

require_once __DIR__ . '/cashbook_dates.php';
require_once __DIR__ . '/cashbook_money.php';

const CASHBOOK_ORDINARY_ENTRY_TYPES = ['operating_expense', 'inventory_purchase', 'owner_contribution', 'owner_withdrawal'];
const CASHBOOK_EXPENSE_CATEGORIES = ['delivery_transport', 'rent', 'utilities', 'supplies', 'marketing', 'other'];
const CASHBOOK_INTENT_VERSION = 'cashbook-request-v1';
const CASHBOOK_INTENT_KEYS = [
    'version', 'action', 'actor_id', 'cashbook_id', 'target_entry_id', 'entry_type', 'expense_category', 'amount_cents',
    'business_date', 'description', 'reference', 'correction_reason', 'name', 'currency', 'business_timezone', 'start_date',
];

function cashbook_validate_ordinary_entry_type(mixed $entryType): string
{
    if (!in_array($entryType, CASHBOOK_ORDINARY_ENTRY_TYPES, true)) {
        throw new InvalidArgumentException('Invalid Cashbook ordinary entry type.');
    }

    return $entryType;
}

function cashbook_validate_expense_category(mixed $entryType, mixed $category): ?string
{
    if ($entryType !== 'opening_balance') {
        cashbook_validate_ordinary_entry_type($entryType);
    }
    if ($entryType === 'operating_expense' && in_array($category, CASHBOOK_EXPENSE_CATEGORIES, true)) {
        return $category;
    }
    if ($entryType !== 'operating_expense' && $category === null) {
        return null;
    }

    throw new InvalidArgumentException('An allowed expense category is required only for operating expenses.');
}

/** @internal Validates the raw value before trimming only U+0020. */
function cashbook_intent_scalar(mixed $value, string $field): string
{
    if (!is_string($value) || strlen($value) > 4096 || preg_match('//u', $value) !== 1
        || preg_match('/[\p{Cc}\x{2028}\x{2029}\x{FEFF}]/u', $value) !== 0
    ) {
        throw new InvalidArgumentException("Invalid Cashbook value for $field.");
    }

    return trim($value, ' ');
}

/** @internal Counts Unicode scalar values in a validated, trimmed field. */
function cashbook_intent_text(string $value, int $maxLength, string $field): string
{
    $length = preg_match_all('/./us', $value);
    if ($length === false || $length < 1 || $length > $maxLength) {
        throw new InvalidArgumentException("Invalid Cashbook text length for $field.");
    }

    return $value;
}

/** @internal Canonicalizes an already trimmed ID without casting digit strings to numbers. */
function cashbook_intent_id(string $value): string
{
    $digits = ltrim($value, '0');
    if (preg_match('/\A[0-9]{1,10}\z/', $value) !== 1 || $digits === ''
        || (strlen($digits) === 10 && strcmp($digits, '4294967295') > 0)
    ) {
        throw new InvalidArgumentException('Invalid Cashbook ID.');
    }

    return $digits;
}

/**
 * Normalizes only decoded intent fields. The transport supplies the trusted actor ID separately.
 * Dates are checked for syntax and representation here. Relative date checks belong after replay lookup.
 *
 * @return array<string, string|null>
 */
function cashbook_normalize_intent(array $input, mixed $trustedActorId): array
{
    $action = cashbook_intent_scalar($input['action'] ?? null, 'action');
    $required = match ($action) {
        'setup' => ['amount', 'description', 'name', 'currency', 'business_timezone', 'start_date'],
        'post_entry' => ['entry_type', 'amount', 'business_date', 'description'],
        'reverse_entry' => ['target_entry_id', 'correction_reason'],
        'replace_entry' => ['target_entry_id', 'correction_reason', 'entry_type', 'amount', 'description'],
        'correct_opening' => ['target_entry_id', 'correction_reason', 'amount', 'description'],
        default => throw new InvalidArgumentException('Invalid Cashbook action.'),
    };

    $allowed = ['action', ...$required];
    if ($action !== 'reverse_entry') {
        $allowed[] = 'reference';
    }
    if ($action === 'post_entry' || $action === 'replace_entry') {
        $allowed[] = 'expense_category';
    }

    $fields = [];
    foreach ($input as $field => $rawValue) {
        if (!in_array($field, $allowed, true)) {
            throw new InvalidArgumentException('Unexpected Cashbook intent field.');
        }
        if ($field !== 'action') {
            $fields[$field] = cashbook_intent_scalar($rawValue, $field);
        }
    }
    foreach ($required as $field) {
        if (!array_key_exists($field, $fields)) {
            throw new InvalidArgumentException("Missing Cashbook intent field $field.");
        }
    }

    $entryType = match ($action) {
        'setup', 'correct_opening' => 'opening_balance',
        'post_entry', 'replace_entry' => cashbook_validate_ordinary_entry_type($fields['entry_type']),
        'reverse_entry' => null,
    };
    $actor = is_int($trustedActorId) ? (string) $trustedActorId : $trustedActorId;
    $intent = array_fill_keys(CASHBOOK_INTENT_KEYS, null);
    $intent['version'] = CASHBOOK_INTENT_VERSION;
    $intent['action'] = $action;
    $intent['actor_id'] = cashbook_intent_id(cashbook_intent_scalar($actor, 'actor_id'));
    $intent['cashbook_id'] = '1';
    $intent['entry_type'] = $entryType;

    if (isset($fields['target_entry_id'])) {
        $intent['target_entry_id'] = cashbook_intent_id($fields['target_entry_id']);
    }
    if ($entryType !== null) {
        $intent['expense_category'] = cashbook_validate_expense_category($entryType, $fields['expense_category'] ?? null);
    }
    if (isset($fields['amount'])) {
        $intent['amount_cents'] = (string) cashbook_parse_entry_amount($fields['amount'], $entryType === 'opening_balance');
    }
    if (isset($fields['business_date'])) {
        $intent['business_date'] = cashbook_validate_business_date($fields['business_date']);
    }
    foreach (['description' => 255, 'correction_reason' => 255, 'name' => 80] as $field => $maxLength) {
        if (isset($fields[$field])) {
            $intent[$field] = cashbook_intent_text($fields[$field], $maxLength, $field);
        }
    }
    if (($fields['reference'] ?? '') !== '') {
        $intent['reference'] = cashbook_intent_text($fields['reference'], 100, 'reference');
    }
    if ($action === 'setup') {
        if ($fields['currency'] !== 'USD' || $fields['business_timezone'] !== CASHBOOK_BUSINESS_TIMEZONE) {
            throw new InvalidArgumentException('Cashbook setup requires USD and the approved Asia/Yangon timezone.');
        }
        cashbook_setup_start_utc($fields['start_date']);
        $intent['currency'] = $fields['currency'];
        $intent['business_timezone'] = $fields['business_timezone'];
        $intent['start_date'] = $fields['start_date'];
    }

    return $intent;
}

/** Serializes the ordered string/null array returned by cashbook_normalize_intent(). */
function cashbook_intent_json(array $intent): string
{
    if (array_keys($intent) !== CASHBOOK_INTENT_KEYS || $intent['version'] !== CASHBOOK_INTENT_VERSION
        || $intent['cashbook_id'] !== '1'
    ) {
        throw new InvalidArgumentException('Invalid Cashbook canonical intent shape.');
    }
    foreach ($intent as $value) {
        if ($value !== null && !is_string($value)) {
            throw new InvalidArgumentException('Canonical Cashbook values must be strings or null.');
        }
    }

    return json_encode($intent, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR, 512);
}

function cashbook_intent_hash(array $intent): string
{
    return hash('sha256', cashbook_intent_json($intent));
}
