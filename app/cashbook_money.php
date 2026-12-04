<?php

declare(strict_types=1);

// Keep decimal limits as strings so they are exact even before the runtime check.
const CASHBOOK_ENTRY_MAX_CENTS = '999999999999';
const CASHBOOK_AGGREGATE_MAX_CENTS = '9000000000000000';

function cashbook_require_64_bit_php(): void
{
    if (PHP_INT_SIZE < 8) {
        throw new RuntimeException('Cashbook money requires 64-bit PHP.');
    }
}

/** Converts a browser entry amount to cents. Only opening balances can be zero or negative. */
function cashbook_parse_entry_amount(mixed $amount, mixed $openingBalance = false): int
{
    cashbook_require_64_bit_php();

    if (!is_bool($openingBalance)) {
        throw new InvalidArgumentException('Opening balance mode must be a boolean.');
    }

    if (!is_string($amount) || strlen($amount) > 4096
        || preg_match('/\A(-?)([0-9]{1,10})(?:\.([0-9]{1,2}))?\z/', trim($amount, ' '), $parts) !== 1
        || (!$openingBalance && $parts[1] === '-')
    ) {
        throw new InvalidArgumentException('Invalid Cashbook entry amount.');
    }

    $cents = cashbook_decimal_parts_to_cents($parts[1], $parts[2], $parts[3] ?? '', CASHBOOK_ENTRY_MAX_CENTS);
    if (!$openingBalance && $cents === 0) {
        throw new InvalidArgumentException('Cashbook entry amount must be positive.');
    }

    return $cents;
}

/** Converts a signed, two-place DECIMAL result string to cents. */
function cashbook_parse_aggregate_amount(mixed $amount): int
{
    cashbook_require_64_bit_php();

    if (!is_string($amount) || preg_match('/\A(-?)([0-9]+)\.([0-9]{2})\z/', $amount, $parts) !== 1) {
        throw new InvalidArgumentException('Invalid Cashbook aggregate amount.');
    }

    return cashbook_decimal_parts_to_cents($parts[1], $parts[2], $parts[3], CASHBOOK_AGGREGATE_MAX_CENTS);
}

/** @internal The parsers supply validated decimal parts and check the PHP integer size. */
function cashbook_decimal_parts_to_cents(string $sign, string $whole, string $fraction, string $limit): int
{
    $digits = ltrim($whole . str_pad($fraction, 2, '0'), '0');
    if ($digits === '') {
        return 0;
    }

    $length = strlen($digits);
    $limitLength = strlen($limit);
    if ($length > $limitLength || ($length === $limitLength && strcmp($digits, $limit) > 0)) {
        throw new OverflowException('Cashbook amount is outside the supported range.');
    }

    $magnitude = (int) $digits;
    return $sign === '-' ? -$magnitude : $magnitude;
}

/** @internal Rejects noninteger or out-of-range operands and results. */
function cashbook_check_cents(mixed $cents): int
{
    cashbook_require_64_bit_php();

    if (!is_int($cents)) {
        throw new InvalidArgumentException('Cashbook cents must be an integer.');
    }

    $limit = (int) CASHBOOK_AGGREGATE_MAX_CENTS;
    if ($cents < -$limit || $cents > $limit) {
        throw new OverflowException('Cashbook cents are outside the aggregate range.');
    }

    return $cents;
}

function cashbook_cents_to_decimal(mixed $cents): string
{
    $cents = cashbook_check_cents($cents);
    $sign = $cents < 0 ? '-' : '';
    $magnitude = abs($cents);
    $fraction = str_pad((string) ($magnitude % 100), 2, '0', STR_PAD_LEFT);

    return $sign . intdiv($magnitude, 100) . '.' . $fraction;
}

function cashbook_format_usd_cents(mixed $cents): string
{
    $decimal = cashbook_cents_to_decimal($cents);
    if ($decimal[0] === '-') {
        return '-$' . substr($decimal, 1) . ' USD';
    }

    return '$' . $decimal . ' USD';
}

function cashbook_checked_add(mixed $left, mixed $right): int
{
    $left = cashbook_check_cents($left);
    $right = cashbook_check_cents($right);

    // Twice the aggregate limit fits in a 64-bit integer. The same holds for subtraction.
    return cashbook_check_cents($left + $right);
}

function cashbook_checked_subtract(mixed $left, mixed $right): int
{
    $left = cashbook_check_cents($left);
    $right = cashbook_check_cents($right);

    return cashbook_check_cents($left - $right);
}
