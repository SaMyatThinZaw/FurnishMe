<?php

declare(strict_types=1);

require_once __DIR__ . '/cashbook_intent.php';

/** @internal Validates the integer-cent magnitude of a projected source row. */
function cashbook_check_row_cents(mixed $value): int
{
    $cents = cashbook_check_cents($value);
    if (abs($cents) > (int) CASHBOOK_ENTRY_MAX_CENTS) {
        throw new OverflowException('Cashbook source amount is outside the per-entry range.');
    }

    return $cents;
}

/** @internal Adds bounded signed components without overflow caused solely by their order. */
function cashbook_sum_signed_cents(iterable $components): int
{
    $positives = [];
    $negatives = [];
    foreach ($components as $component) {
        $cents = cashbook_check_cents($component);
        if ($cents > 0) {
            $positives[] = $cents;
        } elseif ($cents < 0) {
            $negatives[] = $cents;
        }
    }

    $total = 0;
    while ($positives !== [] && $negatives !== []) {
        // Opposite signs keep each partial sum within the larger operand's magnitude.
        $next = $total > 0 ? array_pop($negatives) : array_pop($positives);
        $total = cashbook_checked_add($total, $next);
    }
    foreach ($positives ?: $negatives as $cents) {
        $total = cashbook_checked_add($total, $cents);
    }

    return $total;
}

/** Sums signed row cents from the verified opening chain, including reversals and replacements. */
function cashbook_opening_balance(iterable $openingEntryCents): int
{
    $assertions = [];
    foreach ($openingEntryCents as $signedCents) {
        $assertions[] = cashbook_check_row_cents($signedCents);
    }
    if ($assertions === []) {
        throw new InvalidArgumentException('Cashbook calculations require an opening assertion.');
    }

    return cashbook_sum_signed_cents($assertions);
}

/**
 * Totals for a caller-supplied snapshot or time slice. Provide one amount per qualifying COD payment ID.
 * Manual rows are verified ordinary movements. A reversal carries the original type and category and
 * its opposite direction. A replacement carries its own type, category and direction.
 *
 * @param iterable<int> $codReceiptCents Nonnegative integer cents per qualifying COD receipt.
 * @param iterable<array{entry_type: string, expense_category: ?string, direction: string, amount_cents: int}> $manualEntries
 * @return array{cod_received_cents: int, net_owner_contributions_cents: int, net_operating_expenses_cents: int,
 *     net_inventory_purchase_payments_cents: int, net_owner_withdrawals_cents: int,
 *     expense_category_net_cents: array<string, int>, gross_manual_in_cents: int, gross_manual_out_cents: int}
 */
function cashbook_movement_totals(iterable $codReceiptCents, iterable $manualEntries): array
{
    $codReceived = 0;
    foreach ($codReceiptCents as $receiptCents) {
        $cents = cashbook_check_row_cents($receiptCents);
        if ($cents < 0) {
            throw new InvalidArgumentException('A COD receipt cannot be negative.');
        }
        $codReceived = cashbook_checked_add($codReceived, $cents);
    }

    $gross = ['in' => 0, 'out' => 0];
    $net = array_fill_keys(CASHBOOK_ORDINARY_ENTRY_TYPES, 0);
    $expenseCategories = array_fill_keys(CASHBOOK_EXPENSE_CATEGORIES, 0);
    foreach ($manualEntries as $entry) {
        if (!is_array($entry)) {
            throw new InvalidArgumentException('Cashbook manual movements must be records.');
        }
        $type = cashbook_validate_ordinary_entry_type($entry['entry_type'] ?? null);
        $category = cashbook_validate_expense_category($type, $entry['expense_category'] ?? null);
        $cents = cashbook_check_row_cents($entry['amount_cents'] ?? null);
        $direction = $entry['direction'] ?? null;
        if ($cents <= 0 || ($direction !== 'in' && $direction !== 'out')) {
            throw new InvalidArgumentException('Invalid Cashbook manual amount or direction.');
        }

        $gross[$direction] = cashbook_checked_add($gross[$direction], $cents);
        $normalDirection = $type === 'owner_contribution' ? 'in' : 'out';
        $effect = $direction === $normalDirection ? $cents : -$cents;
        $net[$type] = cashbook_checked_add($net[$type], $effect);
        if ($category !== null) {
            $expenseCategories[$category] = cashbook_checked_add($expenseCategories[$category], $effect);
        }
    }

    return [
        'cod_received_cents' => $codReceived,
        'net_owner_contributions_cents' => $net['owner_contribution'],
        'net_operating_expenses_cents' => $net['operating_expense'],
        'net_inventory_purchase_payments_cents' => $net['inventory_purchase'],
        'net_owner_withdrawals_cents' => $net['owner_withdrawal'],
        'expense_category_net_cents' => $expenseCategories,
        'gross_manual_in_cents' => $gross['in'],
        'gross_manual_out_cents' => $gross['out'],
    ];
}

/** Pass all qualifying movements since opening, independent of history filters. */
function cashbook_recorded_balance(mixed $openingCents, array $lifetimeMovements): int
{
    return cashbook_sum_signed_cents([
        $openingCents,
        $lifetimeMovements['cod_received_cents'] ?? null,
        cashbook_checked_subtract(0, $lifetimeMovements['customer_refunds_cents'] ?? 0),
        $lifetimeMovements['net_owner_contributions_cents'] ?? null,
        cashbook_checked_subtract(0, $lifetimeMovements['net_operating_expenses_cents'] ?? null),
        cashbook_checked_subtract(0, $lifetimeMovements['net_inventory_purchase_payments_cents'] ?? null),
        cashbook_checked_subtract(0, $lifetimeMovements['net_owner_withdrawals_cents'] ?? null),
    ]);
}

/** Equivalent directional formula over the same since-opening movements. */
function cashbook_recorded_balance_from_gross(mixed $openingCents, array $lifetimeMovements): int
{
    return cashbook_sum_signed_cents([
        $openingCents,
        $lifetimeMovements['cod_received_cents'] ?? null,
        cashbook_checked_subtract(0, $lifetimeMovements['customer_refunds_cents'] ?? 0),
        $lifetimeMovements['gross_manual_in_cents'] ?? null,
        cashbook_checked_subtract(0, $lifetimeMovements['gross_manual_out_cents'] ?? null),
    ]);
}

/** Pass all qualifying movements strictly before the first report date. */
function cashbook_brought_forward_balance(mixed $openingCents, array $earlierMovements): int
{
    return cashbook_recorded_balance($openingCents, $earlierMovements);
}

/** Pass all categories of qualifying movements within the selected report dates. */
function cashbook_period_movement(array $periodMovements): int
{
    return cashbook_recorded_balance(0, $periodMovements);
}

function cashbook_period_closing_balance(mixed $broughtForwardCents, mixed $periodMovementCents): int
{
    return cashbook_checked_add($broughtForwardCents, $periodMovementCents);
}
