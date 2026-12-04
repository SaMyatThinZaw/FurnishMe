<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../app/cashbook_money.php';

$passed = 0;
$failed = 0;
$check = static function (string $label, mixed $expected, callable $operation) use (&$passed, &$failed): void {
    try {
        $actual = $operation();
    } catch (Throwable $exception) {
        $actual = [$exception::class];
    }

    if ($actual === $expected) {
        ++$passed;
        fwrite(STDOUT, "PASS $label\n");
        return;
    }

    ++$failed;
    fwrite(STDERR, "FAIL $label. Expected " . var_export($expected, true)
        . ', got ' . var_export($actual, true) . "\n");
};

$invalid = [InvalidArgumentException::class];
$overflow = [OverflowException::class];

$check('PHP supports 64-bit integers', true, static fn () => PHP_INT_SIZE >= 8);
if (PHP_INT_SIZE < 8) {
    $check('Money parser rejects unsupported PHP', [RuntimeException::class], static fn () => cashbook_parse_entry_amount('1'));
    fwrite(STDOUT, "\n$passed passed, $failed failed\n");
    exit(1);
}

$entryLimit = 999999999999;
$aggregateLimit = 9000000000000000;
$check('Both bounded operands fit in one integer result', true, static fn () => $aggregateLimit <= intdiv(PHP_INT_MAX, 2));

$entryCases = [
    ['Opening whole zero', '0', true, 0],
    ['Opening decimal zero', '0.00', true, 0],
    ['Opening signed zero', '-0', true, 0],
    ['Opening padded signed zero', ' -00.0 ', true, 0],
    ['Opening signed decimal zero', '-0.00', true, 0],
    ['Ordinary whole zero', '0', false, $invalid],
    ['Ordinary decimal zero', '0.00', false, $invalid],
    ['Ordinary signed zero', '-0', false, $invalid],
    ['Smallest ordinary entry', '0.01', false, 1],
    ['Ordinary negative entry', '-0.01', false, $invalid],
    ['Negative opening entry', '-0.01', true, -1],
    ['Whole dollars', '25', false, 2500],
    ['One fractional digit', '25.0', false, 2500],
    ['Nonzero tenths', '25.1', false, 2510],
    ['Leading zeros', '00025.00', false, 2500],
    ['ASCII-space trimming', ' 00025.00 ', false, 2500],
    ['Ten whole digits including leading zeros', '0000000025.00', false, 2500],
    ['Leading zeros still count toward ten digits', '00000000025.00', false, $invalid],
    ['Comma syntax', '1,000.00', false, $invalid],
    ['Currency syntax', '$25.00', false, $invalid],
    ['Exponent syntax', '1e2', false, $invalid],
    ['Explicit plus sign', '+25.00', true, $invalid],
    ['Missing whole digits', '.50', true, $invalid],
    ['Missing fractional digits', '1.', false, $invalid],
    ['Empty text', '', true, $invalid],
    ['Internal space', '2 5.00', false, $invalid],
    ['Tab', "\t25.00", false, $invalid],
    ['Final newline', "25.00\n", false, $invalid],
    ['NUL', "25.00\0", false, $invalid],
    ['Non-ASCII space', "\u{00A0}25.00", false, $invalid],
    ['Non-ASCII digit', "\u{0662}5.00", false, $invalid],
    ['Malformed UTF-8', "25.00\xFF", false, $invalid],
    ['Raw 4096-byte maximum', str_repeat(' ', 4095) . '1', false, 100],
    ['Raw size checked before trimming', str_repeat(' ', 4096) . '1', false, $invalid],
    ['Three fractional digits', '1.001', false, $invalid],
    ['No rounding or dropping excess zero', '1.000', false, $invalid],
    ['Maximum entry', '9999999999.99', false, $entryLimit],
    ['Minimum opening entry', '-9999999999.99', true, -$entryLimit],
    ['Entry one cent above maximum', '10000000000.00', false, $invalid],
    ['Opening one cent below minimum', '-10000000000.00', true, $invalid],
    ['Entry exceeds PHP range if coerced', '9223372036854775808.00', false, $invalid],
];

foreach ($entryCases as [$label, $decimal, $opening, $expected]) {
    $check("Entry - $label", $expected, static fn () => cashbook_parse_entry_amount($decimal, $opening));
}
$check('Entry mode defaults to ordinary', $invalid, static fn () => cashbook_parse_entry_amount('-0.01'));
$check('Opening mode requires an explicit boolean', $invalid, static fn () => cashbook_parse_entry_amount('-0.01', 'true'));

$aggregateCases = [
    ['Zero', '0.00', 0],
    ['Signed zero', '-0.00', 0],
    ['Positive cent', '0.01', 1],
    ['Negative cent', '-0.01', -1],
    ['Above the entry limit', '10000000000.00', $entryLimit + 1],
    ['Exact cents near ceiling', '89999999999999.99', $aggregateLimit - 1],
    ['Maximum', '90000000000000.00', $aggregateLimit],
    ['Minimum', '-90000000000000.00', -$aggregateLimit],
    ['One cent above maximum', '90000000000000.01', $overflow],
    ['One cent below minimum', '-90000000000000.01', $overflow],
    ['Exceeds PHP integer range if coerced', '92233720368547758.08', $overflow],
    ['Empty result', '', $invalid],
    ['Missing scale', '25', $invalid],
    ['One fractional digit', '25.0', $invalid],
    ['Three fractional digits', '25.000', $invalid],
    ['Whitespace', ' 25.00 ', $invalid],
    ['Explicit plus sign', '+25.00', $invalid],
    ['Comma syntax', '1,000.00', $invalid],
    ['Currency syntax', '$25.00', $invalid],
    ['Exponent syntax', '1e2', $invalid],
];

foreach ($aggregateCases as [$label, $decimal, $expected]) {
    $check("Aggregate - $label", $expected, static fn () => cashbook_parse_aggregate_amount($decimal));
}

foreach ([25, 25.0, true, false, null, ['25.00'], new stdClass()] as $value) {
    $type = get_debug_type($value);
    $label = is_bool($value) ? var_export($value, true) : $type;
    $check("Entry rejects $label", $invalid, static fn () => cashbook_parse_entry_amount($value));
    $check("Aggregate rejects $label", $invalid, static fn () => cashbook_parse_aggregate_amount($value));
}
$check('Formatting rejects a numeric string', $invalid, static fn () => cashbook_cents_to_decimal('1'));
$check('Addition rejects a float', $invalid, static fn () => cashbook_checked_add(0, 1.0));
$check('Subtraction rejects a boolean', $invalid, static fn () => cashbook_checked_subtract(false, 0));

$arithmeticCases = [
    ['Add positives', 'cashbook_checked_add', 10, 5, 15],
    ['Add negatives', 'cashbook_checked_add', -10, -5, -15],
    ['Add across zero', 'cashbook_checked_add', 10, -11, -1],
    ['Add to maximum', 'cashbook_checked_add', $aggregateLimit - 1, 1, $aggregateLimit],
    ['Add to minimum', 'cashbook_checked_add', -$aggregateLimit + 1, -1, -$aggregateLimit],
    ['Cancel both extremes', 'cashbook_checked_add', $aggregateLimit, -$aggregateLimit, 0],
    ['Add above maximum', 'cashbook_checked_add', $aggregateLimit, 1, $overflow],
    ['Add below minimum', 'cashbook_checked_add', -$aggregateLimit, -1, $overflow],
    ['Reject out-of-range addend even when cancelled', 'cashbook_checked_add', -1, $aggregateLimit + 1, $overflow],
    ['Reject native integer overflow on addition', 'cashbook_checked_add', PHP_INT_MAX, 1, $overflow],
    ['Expense one cent above opening', 'cashbook_checked_subtract', 1000, 1001, -1],
    ['Subtract positive', 'cashbook_checked_subtract', 10, 5, 5],
    ['Subtract negative', 'cashbook_checked_subtract', -10, -15, 5],
    ['Subtract to maximum', 'cashbook_checked_subtract', $aggregateLimit - 1, -1, $aggregateLimit],
    ['Subtract to minimum', 'cashbook_checked_subtract', -$aggregateLimit + 1, 1, -$aggregateLimit],
    ['Subtract to zero', 'cashbook_checked_subtract', -$aggregateLimit, -$aggregateLimit, 0],
    ['Subtract above maximum', 'cashbook_checked_subtract', $aggregateLimit, -1, $overflow],
    ['Subtract below minimum', 'cashbook_checked_subtract', -$aggregateLimit, 1, $overflow],
    ['Reject out-of-range minuend even when cancelled', 'cashbook_checked_subtract', $aggregateLimit + 1, 1, $overflow],
    ['Reject native integer overflow on subtraction', 'cashbook_checked_subtract', 0, PHP_INT_MIN, $overflow],
];

foreach ($arithmeticCases as [$label, $operation, $left, $right, $expected]) {
    $check($label, $expected, static fn () => $operation($left, $right));
}

$formatCases = [
    [0, '0.00'],
    [1, '0.01'],
    [-1, '-0.01'],
    [-101, '-1.01'],
    [2500, '25.00'],
    [$entryLimit, '9999999999.99'],
    [$entryLimit + 1, '10000000000.00'],
    [$aggregateLimit - 1, '89999999999999.99'],
    [$aggregateLimit, '90000000000000.00'],
    [-$aggregateLimit, '-90000000000000.00'],
];

foreach ($formatCases as [$cents, $expected]) {
    $check("Format $cents cents", $expected, static fn () => cashbook_cents_to_decimal($cents));
    $check("Aggregate round trip for $cents cents", $cents,
        static fn () => cashbook_parse_aggregate_amount(cashbook_cents_to_decimal($cents)));
}

$check('Entry round trip for the minimum opening balance', -$entryLimit,
    static fn () => cashbook_parse_entry_amount(cashbook_cents_to_decimal(-$entryLimit), true));
$check('Formatting rejects out-of-range cents', $overflow, static fn () => cashbook_cents_to_decimal($aggregateLimit + 1));
$check('Formatting rejects PHP_INT_MIN before taking its magnitude', $overflow, static fn () => cashbook_cents_to_decimal(PHP_INT_MIN));
$check('USD display places the negative sign before the currency symbol', '-$0.01 USD', static fn () => cashbook_format_usd_cents(-1));
$check('USD display omits a negative sign for normalized zero', '$0.00 USD',
    static fn () => cashbook_format_usd_cents(cashbook_parse_entry_amount('-0.00', true)));

fwrite(STDOUT, "\n$passed passed, $failed failed\n");
exit($failed === 0 ? 0 : 1);
