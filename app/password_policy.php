<?php

// bcrypt accepts at most 72 password bytes; hashing rejects NUL input.
const FURNISHME_NEW_PASSWORD_MAX_BYTES = 72;

function new_password_input_error(string $password): ?string
{
    if (str_contains($password, "\0")) {
        return 'Password contains an unsupported character. Please choose a different password.';
    }

    if (strlen($password) > FURNISHME_NEW_PASSWORD_MAX_BYTES) {
        return 'Password must be 72 bytes or fewer. Accented letters, emoji and other non-English characters can use several bytes each.';
    }

    if (mb_strlen($password, 'UTF-8') < 8) {
        return 'Password must be at least 8 characters.';
    }

    return null;
}

function new_password_hash(string $password): ?string
{
    if (new_password_input_error($password) !== null) {
        return null;
    }

    try {
        $hash = password_hash($password, PASSWORD_DEFAULT);
    } catch (Throwable $exception) {
        error_log('FurnishMe password hashing failed (' . get_class($exception) . ').');
        return null;
    }

    return is_string($hash) && $hash !== '' ? $hash : null;
}

/** Existing short passwords remain supported; reject ambiguous or oversized inputs. */
function verification_password_valid($password): bool
{
    return is_string($password) && $password !== '' && strlen($password) <= 4096 && !str_contains($password, "\0");
}
