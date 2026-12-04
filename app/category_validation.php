<?php

// Keep even percent-encoded Unicode and the other fields within the 64 KiB form limit.
const CATEGORY_DESCRIPTION_MAX_LENGTH = 5000;

function category_validation_error(string $name, string $slug, string $description, ?string $status = null): ?string
{
    if ($name === '') {
        return 'Category name is required.';
    }
    $nameLength = preg_match_all('/./us', $name);
    if ($nameLength === false) {
        return 'Category name must contain valid UTF-8 text.';
    }
    if ($nameLength > 120) {
        return 'Category name must be 120 characters or fewer.';
    }
    if ($slug === '') {
        return 'Category slug is required.';
    }
    if (strlen($slug) > 150) {
        return 'Category slug must be 150 characters or fewer.';
    }
    if (!preg_match('/\A[a-z0-9-]+\z/', $slug)) {
        return 'Slug may contain only lowercase letters, numbers, and hyphens.';
    }
    // Match textarea maxlength, which counts UTF-16 units and treats CRLF as one line break.
    $description = str_replace("\r\n", "\n", $description);
    $characters = preg_match_all('/./us', $description);
    if ($characters === false) {
        return 'Category description must contain valid UTF-8 text.';
    }
    $surrogatePairs = preg_match_all('/[\x{10000}-\x{10FFFF}]/u', $description);
    if ($characters + $surrogatePairs > CATEGORY_DESCRIPTION_MAX_LENGTH) {
        return 'Category description must be ' . number_format(CATEGORY_DESCRIPTION_MAX_LENGTH) . ' characters or fewer. Some symbols count as two.';
    }
    if ($status !== null && !in_array($status, ['0', '1'], true)) {
        return 'Category status is invalid.';
    }
    return null;
}
