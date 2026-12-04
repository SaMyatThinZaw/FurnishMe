<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../app/cashbook_calculations.php';

$passed = 0;
$failed = 0;
$check = static function (string $label, mixed $expected, callable $operation) use (&$passed, &$failed): void {
    try {
        $actual = $operation();
    } catch (Throwable $exception) {
        $actual = $exception::class;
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

$invalid = InvalidArgumentException::class;
$overflow = OverflowException::class;
$utc = cashbook_utc_timezone();
$now = new DateTimeImmutable('2026-11-17 17:30:00', $utc);
$formatUtc = static fn (DateTimeImmutable $instant): string => $instant->format('Y-m-d H:i:s e');

foreach (['1000-01-01', '1600-02-29', '2000-02-29', '2024-02-29', '9999-12-31', '1942-05-01'] as $date) {
    $check("Valid calendar date $date", $date, static fn () => cashbook_validate_business_date($date));
}
foreach ([
    '0999-12-31', '10000-01-01', '0000-00-00', '2026-00-01', '2026-01-00', '2026-13-01',
    '2026-04-31', '2023-02-29', '1900-02-29', '2026-1-18', ' 2026-11-18', "2026-11-18\n",
    '2026-11-18T00:00:00', 20261118, null, [],
] as $date) {
    $check('Invalid calendar date ' . var_export($date, true), $invalid, static fn () => cashbook_validate_business_date($date));
}

$check('Approved timezone', 'Asia/Yangon', static fn () => cashbook_business_timezone()->getName());
$check('Yangon midnight in UTC', '2026-11-17 17:30:00 UTC',
    static fn () => $formatUtc(cashbook_business_midnight_utc('2026-11-18')));
$check('One second before midnight is on the previous date', '2026-11-17',
    static fn () => cashbook_business_date_from_instant($now->modify('-1 second')));
$check('Exact midnight belongs to the new date', '2026-11-18',
    static fn () => cashbook_business_date_from_instant($now));
$check('An explicitly zoned instant yields the same business date', '2026-11-18',
    static fn () => cashbook_business_date_from_instant($now->setTimezone(new DateTimeZone('America/New_York'))));
$check('Inclusive range gives UTC half-open endpoints', [
    'start_utc' => '2026-11-17 17:30:00 UTC',
    'end_utc_exclusive' => '2026-11-19 17:30:00 UTC',
], static fn () => array_map($formatUtc, cashbook_utc_date_range('2026-11-18', '2026-11-19')));
$range = cashbook_utc_date_range('2024-02-29', '2024-02-29');
$check('A leap-day interval includes its last second', '2024-02-29',
    static fn () => cashbook_business_date_from_instant($range['end_utc_exclusive']->modify('-1 second')));
$check('The leap-day exclusive boundary is on March 1', '2024-03-01',
    static fn () => cashbook_business_date_from_instant($range['end_utc_exclusive']));
$check('Reversed range is rejected', $invalid, static fn () => cashbook_utc_date_range('2026-11-19', '2026-11-18'));
$check('Range rejects an invalid end date', $invalid, static fn () => cashbook_utc_date_range('2026-11-18', '2026-11-31'));
$check('Lower business date converts with the historical second-level offset', '0999-12-31 17:35:13 UTC',
    static fn () => $formatUtc(cashbook_business_midnight_utc('1000-01-01')));
$check('Lower business-date boundary round trips', '1000-01-01',
    static fn () => cashbook_business_date_from_instant(cashbook_business_midnight_utc('1000-01-01')));
$check('Reject an instant before the supported business dates', $invalid,
    static fn () => cashbook_business_date_from_instant(cashbook_business_midnight_utc('1000-01-01')->modify('-1 second')));
$check('Setup rejects midnight below the UTC storage range', $invalid,
    static fn () => cashbook_setup_start_utc('1000-01-01'));
$check('Setup accepts the first representable business midnight', '1000-01-01 17:35:13 UTC',
    static fn () => $formatUtc(cashbook_setup_start_utc('1000-01-02')));
$check('Upper inclusive date has a representable exclusive UTC boundary', [
    'start_utc' => '9999-12-30 17:30:00 UTC',
    'end_utc_exclusive' => '9999-12-31 17:30:00 UTC',
], static fn () => array_map($formatUtc, cashbook_utc_date_range('9999-12-31', '9999-12-31')));
$upper = cashbook_utc_date_range('9999-12-31', '9999-12-31');
$check('The last supported local second is still on the upper date', '9999-12-31',
    static fn () => cashbook_business_date_from_instant($upper['end_utc_exclusive']->modify('-1 second')));
$check('Reject an instant beyond the supported business dates', $invalid,
    static fn () => cashbook_business_date_from_instant($upper['end_utc_exclusive']));
$check('Reject a skipped Yangon midnight instead of rolling forward', $invalid,
    static fn () => cashbook_business_midnight_utc('1942-05-01'));
$check('Reject a range whose next midnight was skipped', $invalid,
    static fn () => cashbook_utc_date_range('1942-04-30', '1942-04-30'));
$check('Range across a historical offset change uses each endpoint offset', [
    'start_utc' => '1942-04-29 17:30:00 UTC',
    'end_utc_exclusive' => '1942-05-01 15:00:00 UTC',
], static fn () => array_map($formatUtc, cashbook_utc_date_range('1942-04-30', '1942-05-01')));

$originalTimezone = date_default_timezone_get();
try {
    date_default_timezone_set('Pacific/Honolulu');
    $check('Host timezone does not affect midnight conversion', '2026-11-17 17:30:00 UTC',
        static fn () => $formatUtc(cashbook_setup_start_utc('2026-11-18')));
    $check('Host timezone does not affect the injected business date', '2026-11-18',
        static fn () => cashbook_business_date_from_instant($now));
    $check('Date helpers leave the host timezone untouched', 'Pacific/Honolulu', static fn () => date_default_timezone_get());
} finally {
    date_default_timezone_set($originalTimezone);
}

$setup = [
    'action' => 'setup', 'amount' => '500.00', 'description' => 'Opening cash', 'name' => 'Operating Cash',
    'currency' => 'USD', 'business_timezone' => 'Asia/Yangon', 'start_date' => '2026-11-18',
];
$post = [
    'action' => 'post_entry', 'entry_type' => 'operating_expense', 'expense_category' => 'delivery_transport',
    'amount' => '25.00', 'business_date' => '2026-11-18', 'description' => 'Delivery / transport',
];
$reverse = ['action' => 'reverse_entry', 'target_entry_id' => '42', 'correction_reason' => 'Duplicate entry'];
$replace = [
    'action' => 'replace_entry', 'target_entry_id' => '42', 'correction_reason' => 'Wrong amount/category',
    'entry_type' => 'operating_expense', 'expense_category' => 'supplies', 'amount' => '20.00',
    'description' => 'Packing supplies', 'reference' => 'INV-9',
];
$correct = [
    'action' => 'correct_opening', 'target_entry_id' => '1', 'correction_reason' => 'Count correction',
    'amount' => '480.00', 'description' => 'Reconciled opening',
];
$postSupplies = array_replace($post, ['expense_category' => 'supplies']);
$zero = array_replace($correct, ['amount' => '-0.00']);
$unicode = array_replace($post, ['expense_category' => 'other', 'amount' => '1.00', 'description' => 'Café / tea']);

// Published P13B.4 fixtures. Each expected JSON string contains its exact bytes.
$fixtures = [
    'S' => [$setup,
        '{"version":"cashbook-request-v1","action":"setup","actor_id":"7","cashbook_id":"1","target_entry_id":null,"entry_type":"opening_balance","expense_category":null,"amount_cents":"50000","business_date":null,"description":"Opening cash","reference":null,"correction_reason":null,"name":"Operating Cash","currency":"USD","business_timezone":"Asia/Yangon","start_date":"2026-11-18"}',
        'd48fd70db6b6fd705e75910017870bdea5eb6cb30713a3a9f60533047a383d8b'],
    'P' => [$post,
        '{"version":"cashbook-request-v1","action":"post_entry","actor_id":"7","cashbook_id":"1","target_entry_id":null,"entry_type":"operating_expense","expense_category":"delivery_transport","amount_cents":"2500","business_date":"2026-11-18","description":"Delivery / transport","reference":null,"correction_reason":null,"name":null,"currency":null,"business_timezone":null,"start_date":null}',
        'e77f3c0028a1f73c6441e9b6a93d5e8d04e3fe8a9a8e66601243df47f3c03363'],
    'R' => [$reverse,
        '{"version":"cashbook-request-v1","action":"reverse_entry","actor_id":"7","cashbook_id":"1","target_entry_id":"42","entry_type":null,"expense_category":null,"amount_cents":null,"business_date":null,"description":null,"reference":null,"correction_reason":"Duplicate entry","name":null,"currency":null,"business_timezone":null,"start_date":null}',
        '5e30240304e2a53965249fff63a19e3b7d83699587306ca5f2eba415cb3e510a'],
    'X' => [$replace,
        '{"version":"cashbook-request-v1","action":"replace_entry","actor_id":"7","cashbook_id":"1","target_entry_id":"42","entry_type":"operating_expense","expense_category":"supplies","amount_cents":"2000","business_date":null,"description":"Packing supplies","reference":"INV-9","correction_reason":"Wrong amount/category","name":null,"currency":null,"business_timezone":null,"start_date":null}',
        'bbca61714b33f88707b7f65fcfaefc5d976c644639d31ca0608444418cfb7215'],
    'O' => [$correct,
        '{"version":"cashbook-request-v1","action":"correct_opening","actor_id":"7","cashbook_id":"1","target_entry_id":"1","entry_type":"opening_balance","expense_category":null,"amount_cents":"48000","business_date":null,"description":"Reconciled opening","reference":null,"correction_reason":"Count correction","name":null,"currency":null,"business_timezone":null,"start_date":null}',
        'f9042ddaa239ec7186dca4b33ef574f6ebffb25632532deab9010ee3ed3d2622'],
    'P2' => [$postSupplies,
        '{"version":"cashbook-request-v1","action":"post_entry","actor_id":"7","cashbook_id":"1","target_entry_id":null,"entry_type":"operating_expense","expense_category":"supplies","amount_cents":"2500","business_date":"2026-11-18","description":"Delivery / transport","reference":null,"correction_reason":null,"name":null,"currency":null,"business_timezone":null,"start_date":null}',
        '0cf2ac11fae76cc002f1cd68881f34e06d0e0397f5c3e36b4ab63d739bd47209'],
    'Z' => [$zero,
        '{"version":"cashbook-request-v1","action":"correct_opening","actor_id":"7","cashbook_id":"1","target_entry_id":"1","entry_type":"opening_balance","expense_category":null,"amount_cents":"0","business_date":null,"description":"Reconciled opening","reference":null,"correction_reason":"Count correction","name":null,"currency":null,"business_timezone":null,"start_date":null}',
        '75382ac78d6926a9fd71665f6d9986296bdb4156544f72f19092954beef18000'],
    'U' => [$unicode,
        '{"version":"cashbook-request-v1","action":"post_entry","actor_id":"7","cashbook_id":"1","target_entry_id":null,"entry_type":"operating_expense","expense_category":"other","amount_cents":"100","business_date":"2026-11-18","description":"Café / tea","reference":null,"correction_reason":null,"name":null,"currency":null,"business_timezone":null,"start_date":null}',
        '1b39d97b03cef36e03a9650b02c3d04d42ae3f1f40f4783127956a974ee1b72a'],
];

$json = static fn (array $input, mixed $actor = 7): string => cashbook_intent_json(cashbook_normalize_intent($input, $actor));
$hash = static fn (array $input, mixed $actor = 7): string => cashbook_intent_hash(cashbook_normalize_intent($input, $actor));
foreach ($fixtures as $id => [$input, $expectedJson, $expectedHash]) {
    $check("Fixture $id JSON bytes", $expectedJson, static fn () => $json($input));
    $check("Fixture $id SHA-256", $expectedHash, static fn () => $hash($input));
}

$equivalents = [
    'P whole dollars' => ['P', array_replace($post, ['amount' => '25'])],
    'P tenths' => ['P', array_replace($post, ['amount' => '25.0', 'reference' => ''])],
    'P spaces, zero padding and blank reference' => ['P', array_replace($post, [
        'amount' => ' 00025.00 ', 'description' => ' Delivery / transport ', 'reference' => '    ',
    ])],
    'P request key order' => ['P', array_reverse($post, true)],
    'P trimmed action, type, category and date' => ['P', array_replace($post, [
        'action' => ' post_entry ', 'entry_type' => ' operating_expense ', 'expense_category' => ' delivery_transport ',
        'business_date' => ' 2026-11-18 ',
    ])],
    'R ID and reason trimming' => ['R', array_replace($reverse, ['target_entry_id' => ' 00042 ', 'correction_reason' => ' Duplicate entry '])],
    'Z signed whole zero' => ['Z', array_replace($zero, ['amount' => '-0'])],
    'Z padded signed zero' => ['Z', array_replace($zero, ['amount' => ' -00.0 '])],
    'Z unsigned zero' => ['Z', array_replace($zero, ['amount' => '0.00'])],
];
foreach ($equivalents as $label => [$id, $input]) {
    $check("Equivalent $label", [$fixtures[$id][1], $fixtures[$id][2]],
        static fn () => [$json($input), $hash($input)]);
}
$check('Trusted actor accepts an equivalent canonical ID', $fixtures['P'][2], static fn () => $hash($post, ' 0007 '));

$changed = [
    'P category' => ['P', $postSupplies, 7],
    'P amount' => ['P', array_replace($post, ['amount' => '25.01']), 7],
    'P business date' => ['P', array_replace($post, ['business_date' => '2026-11-19']), 7],
    'P actor' => ['P', $post, 8],
    'R target' => ['R', array_replace($reverse, ['target_entry_id' => '43']), 7],
    'R reason' => ['R', array_replace($reverse, ['correction_reason' => 'Other reason']), 7],
    'X description' => ['X', array_replace($replace, ['description' => 'Supplies']), 7],
    'X reference' => ['X', array_replace($replace, ['reference' => 'INV-10']), 7],
    'X reason and description swapped' => ['X', array_replace($replace, [
        'correction_reason' => $replace['description'], 'description' => $replace['correction_reason'],
    ]), 7],
    'U decomposed accent' => ['U', array_replace($unicode, ['description' => "Cafe\u{0301} / tea"]), 7],
    'P non-ASCII whitespace' => ['P', array_replace($post, ['description' => "\u{00A0}Delivery / transport"]), 7],
    'P internal spaces' => ['P', array_replace($post, ['description' => 'Delivery  / transport']), 7],
    'S submitted start date' => ['S', array_replace($setup, ['start_date' => '2026-11-19']), 7],
];
foreach ($changed as $label => [$id, $input, $actor]) {
    $check("Changed intent $label", true, static fn () => $hash($input, $actor) !== $fixtures[$id][2]);
}

foreach (['delivery_transport', 'rent', 'utilities', 'supplies', 'marketing', 'other'] as $category) {
    $check("Expense category $category", $category,
        static fn () => cashbook_normalize_intent(array_replace($post, ['expense_category' => $category]), 7)['expense_category']);
}
$check('Category validator rejects a non-string entry type', $invalid,
    static fn () => cashbook_validate_expense_category(1, null));
$withoutCategory = array_diff_key($post, ['expense_category' => true]);
foreach (['inventory_purchase', 'owner_contribution', 'owner_withdrawal'] as $type) {
    $input = array_replace($withoutCategory, ['entry_type' => $type]);
    $check("Ordinary type $type has null category", [$type, null], static function () use ($input): array {
        $intent = cashbook_normalize_intent($input, 7);
        return [$intent['entry_type'], $intent['expense_category']];
    });
    $check("Ordinary type $type rejects even a blank category field", $invalid,
        static fn () => $json($input + ['expense_category' => '']));
}

$badIntents = [
    'unknown action' => array_replace($post, ['action' => 'refund']),
    'case variant of an action' => array_replace($post, ['action' => 'POST_ENTRY']),
    'missing action' => array_diff_key($post, ['action' => true]),
    'client opening entry type' => array_replace($post, ['entry_type' => 'opening_balance']),
    'client COD entry type' => array_replace($post, ['entry_type' => 'cod_payment']),
    'missing expense category' => $withoutCategory,
    'unknown expense category' => array_replace($post, ['expense_category' => 'Misc']),
    'case variant of a category' => array_replace($post, ['expense_category' => 'Rent']),
    'blank expense category' => array_replace($post, ['expense_category' => '']),
    'null expense category' => array_replace($post, ['expense_category' => null]),
    'missing replacement expense category' => array_diff_key($replace, ['expense_category' => true]),
    'category on setup' => $setup + ['expense_category' => ''],
    'entry type on opening correction' => $correct + ['entry_type' => 'opening_balance'],
    'amount on reversal' => $reverse + ['amount' => ''],
    'description on reversal' => $reverse + ['description' => ''],
    'reference on reversal' => $reverse + ['reference' => ''],
    'server-assigned replacement date' => $replace + ['business_date' => '2026-11-18'],
    'server-assigned opening correction date' => $correct + ['business_date' => '2026-11-18'],
    'null optional reference' => $post + ['reference' => null],
    'forged actor' => $post + ['actor_id' => '7'],
    'client cashbook ID' => $post + ['cashbook_id' => '1'],
    'canonical cents as a submitted field' => $post + ['amount_cents' => '2500'],
    'bad timezone alias' => array_replace($setup, ['business_timezone' => 'Asia/Rangoon']),
    'case variant of currency' => array_replace($setup, ['currency' => 'usd']),
    'setup date outside UTC storage' => array_replace($setup, ['start_date' => '1000-01-01']),
    'invalid business date' => array_replace($post, ['business_date' => '2026-02-29']),
    'empty required description' => array_replace($post, ['description' => '  ']),
    'empty required reason' => array_replace($reverse, ['correction_reason' => '']),
    'missing required reason' => array_diff_key($replace, ['correction_reason' => true]),
    'missing required date' => array_diff_key($post, ['business_date' => true]),
    'missing required amount' => array_diff_key($correct, ['amount' => true]),
    'integer amount' => array_replace($post, ['amount' => 25]),
    'float amount' => array_replace($post, ['amount' => 25.0]),
    'array amount' => array_replace($post, ['amount' => ['25']]),
    'object description' => array_replace($post, ['description' => new stdClass()]),
    'boolean description' => array_replace($post, ['description' => true]),
    'integer browser ID' => array_replace($reverse, ['target_entry_id' => 42]),
    'ordinary zero' => array_replace($post, ['amount' => '0.00']),
    'ordinary negative' => array_replace($post, ['amount' => '-0.01']),
    'negative replacement' => array_replace($replace, ['amount' => '-1']),
    'entry amount beyond maximum' => array_replace($post, ['amount' => '10000000000.00']),
    'opening amount beyond minimum' => array_replace($setup, ['amount' => '-10000000000.00']),
    'posted operation token' => $post + ['operation_id' => str_repeat('9', 64)],
    'posted CSRF token' => $post + ['csrf_token' => 'example'],
    'posted direction' => $post + ['direction' => 'out'],
    'malformed key' => $post + ['reference[]' => ''],
    'numeric key' => $post + [0 => ''],
];
foreach ($badIntents as $label => $input) {
    $check("Reject $label", $invalid, static fn () => $json($input));
}

foreach (['0', '4294967296', '00000000042', '-1', '+1', '1e2', '1.0', "\u{0664}2"] as $id) {
    $check("Reject invalid target ID $id", $invalid, static fn () => $json(array_replace($reverse, ['target_entry_id' => $id])));
}
foreach ([7.0, true, [], null, '0', '4294967296'] as $actor) {
    $check('Reject invalid trusted actor ' . var_export($actor, true), $invalid, static fn () => $json($post, $actor));
}
$check('Accept maximum unsigned target and actor IDs', ['4294967295', '4294967295'], static function () use ($reverse): array {
    $intent = cashbook_normalize_intent(array_replace($reverse, ['target_entry_id' => '4294967295']), 4294967295);
    return [$intent['target_entry_id'], $intent['actor_id']];
});
$check('Negative opening values use signed decimal-string cents', '-999999999999',
    static fn () => cashbook_normalize_intent(array_replace($setup, ['amount' => '-9999999999.99']), 7)['amount_cents']);
$check('Ordinary date syntax can normalize before a later eligibility decision', '9999-12-31',
    static fn () => cashbook_normalize_intent(array_replace($post, ['business_date' => '9999-12-31']), 7)['business_date']);

$badText = [
    'malformed UTF-8' => "\xC3\x28", 'UTF-8 surrogate encoding' => "\xED\xA0\x80", 'NUL' => "\x00",
    'tab' => "\t", 'newline' => "\n", 'DEL' => "\x7F", 'C1 control' => "\u{0085}",
    'line separator' => "\u{2028}", 'paragraph separator' => "\u{2029}", 'BOM' => "\u{FEFF}",
];
foreach ($badText as $label => $value) {
    $check("Reject $label inside UTF-8 text", $invalid,
        static fn () => $json(array_replace($post, ['description' => "A" . $value . "B"])));
}
$check('Keep valid Unicode scalar values outside the disallowed set', "A\u{200D}B",
    static fn () => cashbook_normalize_intent(array_replace($post, ['description' => " A\u{200D}B "]), 7)['description']);

foreach ([
    ['description', 255, $post], ['correction_reason', 255, $reverse], ['reference', 100, $post], ['name', 80, $setup],
] as [$field, $max, $input]) {
    $text = str_repeat('🔧', $max);
    $check("$field accepts $max four-byte scalar values", $text,
        static fn () => cashbook_normalize_intent(array_replace($input, [$field => $text]), 7)[$field]);
    $check("$field rejects one scalar value above its limit", $invalid,
        static fn () => $json(array_replace($input, [$field => $text . 'a'])));
}
$check('Raw field can be 4096 bytes before trimming', $fixtures['P'][2], static fn () => $hash($post + ['reference' => str_repeat(' ', 4096)]));
$check('Raw field cannot exceed 4096 bytes even if trimmed away', $invalid,
    static fn () => $hash($post + ['reference' => str_repeat(' ', 4097)]));
$check('JSON encoding escapes quotes and backslashes while preserving slashes', true,
    static fn () => str_contains($json($post + ['reference' => 'A" / B\\C']), '"reference":"A\" / B\\\\C"'));
$canonical = cashbook_normalize_intent($post, 7);
$check('Canonical JSON rejects changed key order', $invalid, static fn () => cashbook_intent_json(array_reverse($canonical, true)));
$check('Canonical JSON rejects numeric cents', $invalid,
    static fn () => cashbook_intent_json(array_replace($canonical, ['amount_cents' => 2500])));
$check('Canonical encoder throws on a malformed UTF-8 value', JsonException::class,
    static fn () => cashbook_intent_json(array_replace($canonical, ['reference' => "\xFF"])));

$manual = static fn (string $type, string $direction, int $cents, ?string $category = null): array => [
    'entry_type' => $type, 'expense_category' => $category, 'direction' => $direction, 'amount_cents' => $cents,
];
$utilities = $manual('operating_expense', 'out', 2000, 'utilities');
$inventory = $manual('inventory_purchase', 'out', 1500);
$contribution = $manual('owner_contribution', 'in', 1000);
$withdrawal = $manual('owner_withdrawal', 'out', 500);
$firstDay = cashbook_movement_totals([5000], [$utilities]);
$secondDay = cashbook_movement_totals([], [$contribution, $inventory, $withdrawal]);
$lifetime = cashbook_movement_totals([5000], [$utilities, $contribution, $inventory, $withdrawal]);
$opening = cashbook_opening_balance([10000]);

$check('Opening is a standalone signed assertion', 10000, static fn () => $opening);
$check('Negative recorded opening is allowed', -1, static fn () => cashbook_opening_balance([-1]));
$check('Zero opening is allowed', 0, static fn () => cashbook_opening_balance([0]));
$check('No opening chain cannot substitute for zero', $invalid, static fn () => cashbook_opening_balance([]));
$check('Lifetime movement components include all six category nets', [
    'cod_received_cents' => 5000,
    'net_owner_contributions_cents' => 1000,
    'net_operating_expenses_cents' => 2000,
    'net_inventory_purchase_payments_cents' => 1500,
    'net_owner_withdrawals_cents' => 500,
    'expense_category_net_cents' => [
        'delivery_transport' => 0, 'rent' => 0, 'utilities' => 2000,
        'supplies' => 0, 'marketing' => 0, 'other' => 0,
    ],
    'gross_manual_in_cents' => 1000,
    'gross_manual_out_cents' => 4000,
], static fn () => $lifetime);
$check('Recorded balance matches the net and gross formulations', [12000, 12000],
    static fn () => [cashbook_recorded_balance($opening, $lifetime), cashbook_recorded_balance_from_gross($opening, $lifetime)]);
$check('Brought forward excludes selected-day movements', 13000,
    static fn () => cashbook_brought_forward_balance($opening, $firstDay));
$check('Second-day movement and closing include all categories', [-1000, 12000], static function () use ($opening, $firstDay, $secondDay): array {
    $movement = cashbook_period_movement($secondDay);
    $broughtForward = cashbook_brought_forward_balance($opening, $firstDay);
    return [$movement, cashbook_period_closing_balance($broughtForward, $movement)];
});
$check('First-day closing and lifetime balance are separate', [13000, 12000], static fn () => [
    cashbook_period_closing_balance($opening, cashbook_period_movement($firstDay)),
    cashbook_recorded_balance($opening, $lifetime),
]);
$check('Empty later period carries forward the previous balance', 12000, static fn () => cashbook_period_closing_balance(
    cashbook_brought_forward_balance($opening, $lifetime), cashbook_period_movement(cashbook_movement_totals([], []))
));
$check('Category breakdown leaves period closing and lifetime totals intact', [2000, 13000, 12000], static fn () => [
    $firstDay['expense_category_net_cents']['utilities'],
    cashbook_period_closing_balance($opening, cashbook_period_movement($firstDay)),
    cashbook_recorded_balance($opening, $lifetime),
]);
$check('Opening correction restates the baseline without adding period movement', [8000, -1000, 10000], static function () use ($firstDay, $secondDay): array {
    $correctedOpening = cashbook_opening_balance([10000, -10000, 8000]);
    $broughtForward = cashbook_brought_forward_balance($correctedOpening, $firstDay);
    $movement = cashbook_period_movement($secondDay);
    return [$correctedOpening, $movement, cashbook_period_closing_balance($broughtForward, $movement)];
});
$check('Opening reversal adds its signed offset before the replacement', -8000,
    static fn () => cashbook_opening_balance([-10000, 10000, -8000]));

$delivery = $manual('operating_expense', 'out', 2500, 'delivery_transport');
$deliveryReversal = $manual('operating_expense', 'in', 2500, 'delivery_transport');
$suppliesReplacement = $manual('operating_expense', 'out', 2000, 'supplies');
$reversed = cashbook_movement_totals([], [$delivery, $deliveryReversal]);
$check('Full reversal offsets the original category and type while retaining gross activity', [0, 0, 2500, 2500, 0],
    static fn () => [
        $reversed['net_operating_expenses_cents'], $reversed['expense_category_net_cents']['delivery_transport'],
        $reversed['gross_manual_in_cents'], $reversed['gross_manual_out_cents'], cashbook_period_movement($reversed),
    ]);
$replaced = cashbook_movement_totals([], [$delivery, $deliveryReversal, $suppliesReplacement]);
$check('Expense replacement uses its own category', [0, 2000, 2000, 8000],
    static fn () => [
        $replaced['expense_category_net_cents']['delivery_transport'], $replaced['expense_category_net_cents']['supplies'],
        $replaced['net_operating_expenses_cents'], cashbook_recorded_balance($opening, $replaced),
    ]);
$correctionDay = cashbook_movement_totals([], [$deliveryReversal, $suppliesReplacement]);
$check('A later correction can give a negative expense net for the period', [-2500, 2000, -500, 0, 500],
    static fn () => [
        $correctionDay['expense_category_net_cents']['delivery_transport'], $correctionDay['expense_category_net_cents']['supplies'],
        $correctionDay['net_operating_expenses_cents'], $correctionDay['net_owner_contributions_cents'],
        cashbook_period_movement($correctionDay),
    ]);
$changedType = cashbook_movement_totals([], [$delivery, $deliveryReversal, $inventory]);
$check('Changing replacement type leaves the original category fully reversed', [0, 1500, -1500],
    static fn () => [$changedType['net_operating_expenses_cents'], $changedType['net_inventory_purchase_payments_cents'],
        cashbook_period_movement($changedType)]);
$opposite = cashbook_movement_totals([], [
    $manual('owner_contribution', 'out', 1000), $manual('inventory_purchase', 'in', 1500), $manual('owner_withdrawal', 'in', 500),
]);
$check('Contribution, purchase and withdrawal reversals each reduce their own net', [-1000, -1500, -500, 1000],
    static fn () => [
        $opposite['net_owner_contributions_cents'], $opposite['net_inventory_purchase_payments_cents'],
        $opposite['net_owner_withdrawals_cents'], cashbook_period_movement($opposite),
    ]);
$check('Valid spending can leave negative recorded cash', -1,
    static fn () => cashbook_recorded_balance(1000, cashbook_movement_totals([], [$manual('owner_withdrawal', 'out', 1001)])));
$check('Equal-valued distinct receipts each count and COD stays outside manual gross', [5000, 0, 0],
    static function (): array {
        $totals = cashbook_movement_totals([12 => 2500, 13 => 2500, 14 => 0], []);
        return [$totals['cod_received_cents'], $totals['gross_manual_in_cents'], $totals['gross_manual_out_cents']];
    });

$rows = [$contribution, $delivery, $suppliesReplacement, $deliveryReversal];
$cod = [5000, 5000];
$totals = cashbook_movement_totals($cod, $rows);
$check('Calculations are repeatable and independent of record order', [$totals, $totals],
    static fn () => [cashbook_movement_totals($cod, $rows), cashbook_movement_totals(array_reverse($cod), array_reverse($rows))]);
$check('Calculations leave source input values intact', [$contribution, $delivery, $suppliesReplacement, $deliveryReversal],
    static fn () => $rows);
$check('Reject an opening row supplied as ordinary movement', $invalid,
    static fn () => cashbook_movement_totals([], [$manual('opening_balance', 'in', 10000)]));
$check('Reject a COD receipt supplied as ordinary movement', $invalid,
    static fn () => cashbook_movement_totals([], [$manual('cod_payment', 'in', 5000)]));
$check('Reject manual expense missing a category', $invalid,
    static fn () => cashbook_movement_totals([], [$manual('operating_expense', 'out', 2000)]));
$check('Reject a category on an inventory purchase', $invalid,
    static fn () => cashbook_movement_totals([], [$manual('inventory_purchase', 'out', 1500, 'supplies')]));
$check('Reject invalid direction on a manual row', $invalid,
    static fn () => cashbook_movement_totals([], [$manual('owner_withdrawal', 'debit', 1)]));
$check('Reject zero on an ordinary row', $invalid,
    static fn () => cashbook_movement_totals([], [$manual('owner_withdrawal', 'out', 0)]));
$check('Reject a numeric string manual amount', $invalid,
    static fn () => cashbook_movement_totals([], [array_replace($withdrawal, ['amount_cents' => '500'])]));
$check('Reject a negative COD receipt', $invalid, static fn () => cashbook_movement_totals([-1], []));
$check('Reject floating-point COD cents', $invalid, static fn () => cashbook_movement_totals([1.0], []));

$entryMax = 999999999999;
$aggregateMax = 9000000000000000;
$receipts = static function (int $last) use ($entryMax): Generator {
    for ($index = 0; $index < 9000; ++$index) {
        yield $entryMax;
    }
    yield $last;
};
$check('COD aggregate can reach the exact aggregate limit', $aggregateMax,
    static fn () => cashbook_movement_totals($receipts(9000), [])['cod_received_cents']);
$check('COD aggregate one cent beyond the limit throws', $overflow,
    static fn () => cashbook_movement_totals($receipts(9001), []));
$check('COD per-row maximum applies before aggregation', $overflow, static fn () => cashbook_movement_totals([$entryMax + 1], []));
$check('Opening row cannot exceed its entry maximum', $overflow, static fn () => cashbook_opening_balance([-$entryMax - 1]));
$check('Gross manual movements are bounded independently of their net', $overflow, static function () use ($receipts, $manual): array {
    $pairedRows = static function () use ($receipts, $manual): Generator {
        foreach ($receipts(9001) as $amount) {
            yield $manual('owner_contribution', 'in', $amount);
            yield $manual('owner_contribution', 'out', $amount);
        }
    };
    return cashbook_movement_totals([], $pairedRows());
});
$atLimit = cashbook_movement_totals($receipts(9000), [$manual('owner_withdrawal', 'out', 100)]);
$check('Both formulas stay exact at the limit when outflow offsets opening', [$aggregateMax, $aggregateMax],
    static fn () => [cashbook_recorded_balance(100, $atLimit), cashbook_recorded_balance_from_gross(100, $atLimit)]);
$check('Recorded balance above the limit throws', $overflow, static fn () => cashbook_recorded_balance(101, $atLimit));
$check('Directional recorded balance above the limit throws', $overflow,
    static fn () => cashbook_recorded_balance_from_gross(101, $atLimit));
$check('Closing may reach the negative aggregate limit', -$aggregateMax,
    static fn () => cashbook_period_closing_balance(-$aggregateMax + 1, -1));
$check('Closing below the aggregate limit throws', $overflow,
    static fn () => cashbook_period_closing_balance(-$aggregateMax, -1));
$check('Closing rejects a numeric string operand', $invalid, static fn () => cashbook_period_closing_balance('1', 1));

fwrite(STDOUT, "\n$passed passed, $failed failed\n");
exit($failed === 0 ? 0 : 1);
