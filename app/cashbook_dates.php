<?php

declare(strict_types=1);

const CASHBOOK_BUSINESS_TIMEZONE = 'Asia/Yangon';

function cashbook_business_timezone(): DateTimeZone
{
    return new DateTimeZone(CASHBOOK_BUSINESS_TIMEZONE);
}

function cashbook_utc_timezone(): DateTimeZone
{
    return new DateTimeZone('UTC');
}

function cashbook_read_utc_instant(mixed $value): DateTimeImmutable
{
    if (!is_string($value) || preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/', $value) !== 1) {
        throw new InvalidArgumentException('Invalid Cashbook UTC timestamp.');
    }
    $instant = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, cashbook_utc_timezone());
    if ($instant === false || $instant->format('Y-m-d H:i:s') !== $value) {
        throw new InvalidArgumentException('Invalid Cashbook UTC timestamp.');
    }

    return $instant;
}

function cashbook_validate_business_date(mixed $date): string
{
    return cashbook_parse_calendar_date($date)->format('Y-m-d');
}

/** @internal Parses a civil date in UTC so local clock transitions cannot change the calendar check. */
function cashbook_parse_calendar_date(mixed $date): DateTimeImmutable
{
    if (!is_string($date) || preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}\z/', $date) !== 1) {
        throw new InvalidArgumentException('Cashbook dates must be YYYY-MM-DD in years 1000 through 9999.');
    }

    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, cashbook_utc_timezone());
    if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
        throw new InvalidArgumentException('Invalid Cashbook calendar date.');
    }

    return $parsed;
}

/** @internal Accepts dates formatted by the calendar parser, including the exclusive year-10000 sentinel. */
function cashbook_yangon_midnight_utc(string $calendarDate): DateTimeImmutable
{
    $midnight = DateTimeImmutable::createFromFormat('!X-m-d', $calendarDate, cashbook_business_timezone());
    if ($midnight === false || $midnight->format('x-m-d H:i:s') !== $calendarDate . ' 00:00:00') {
        throw new InvalidArgumentException('Local midnight does not exist on this Yangon date.');
    }

    return $midnight->setTimezone(cashbook_utc_timezone());
}

function cashbook_business_midnight_utc(mixed $date): DateTimeImmutable
{
    return cashbook_yangon_midnight_utc(cashbook_validate_business_date($date));
}

/** Converts a setup date to a midnight representable by the UTC DATETIME field. */
function cashbook_setup_start_utc(mixed $date): DateTimeImmutable
{
    $start = cashbook_business_midnight_utc($date);
    if (strcmp($start->format('Y'), '1000') < 0) {
        throw new InvalidArgumentException('Cashbook opening midnight is outside the supported UTC storage range.');
    }

    return $start;
}

/** @return array{start_utc: DateTimeImmutable, end_utc_exclusive: DateTimeImmutable} */
function cashbook_utc_date_range(mixed $firstDate, mixed $lastDate): array
{
    $first = cashbook_parse_calendar_date($firstDate);
    $last = cashbook_parse_calendar_date($lastDate);
    if ($first > $last) {
        throw new InvalidArgumentException('Cashbook date range starts after its end.');
    }

    // Advance the civil date before applying Yangon rules. The exclusive boundary can use year 10000 locally.
    $dayAfterLast = $last->modify('+1 day');
    return [
        'start_utc' => cashbook_yangon_midnight_utc($first->format('x-m-d')),
        'end_utc_exclusive' => cashbook_yangon_midnight_utc($dayAfterLast->format('x-m-d')),
    ];
}

/** Use a caller-supplied instant, including for business today. */
function cashbook_business_date_from_instant(DateTimeImmutable $instant): string
{
    $date = $instant->setTimezone(cashbook_business_timezone())->format('Y-m-d');
    return cashbook_validate_business_date($date);
}
