<?php

/** Call inside the product write transaction to serialize with deactivation. */
function product_category_assignable(PDO $pdo, int $categoryId, ?int $currentCategoryId = null): bool
{
    $statement = $pdo->prepare('SELECT is_active FROM categories WHERE id = :id LOCK IN SHARE MODE');
    $statement->execute(['id' => $categoryId]);
    $active = $statement->fetchColumn();
    return $active !== false && ((int) $active === 1 || $categoryId === $currentCategoryId);
}

function product_duplicate_error(Throwable $exception): ?string
{
    if (!$exception instanceof PDOException || (int) ($exception->errorInfo[1] ?? 0) !== 1062) {
        return null;
    }
    $details = (string) ($exception->errorInfo[2] ?? '');
    return match (true) {
        str_contains($details, 'uq_products_sku') => 'Product SKU already exists.',
        str_contains($details, 'uq_products_slug') => 'Product slug already exists.',
        default => null,
    };
}

function product_stock_value(string $value): ?string
{
    if (preg_match('/\A[0-9]+\z/', $value) !== 1) {
        return null;
    }

    $digits = ltrim($value, '0');
    if (strlen($digits) > 10 || (strlen($digits) === 10 && strcmp($digits, '4294967295') > 0)) {
        return null;
    }

    return $digits === '' ? '0' : $digits;
}

function validate_product_fields(string $sku, string $name, string $slug, string $description, string $price, string $stockQuantity): array
{
    $errors = [];
    foreach (['sku' => [$sku, 'SKU', 50], 'name' => [$name, 'Product name', 180], 'slug' => [$slug, 'Slug', 200]] as $field => [$value, $label, $limit]) {
        if ($value === '') {
            $errors[$field] = $label . ' is required.';
        } else {
            $length = preg_match_all('/./us', $value);
            if ($length === false) {
                $errors[$field] = $label . ' must contain valid UTF-8 text.';
            } elseif ($length > $limit) {
                $errors[$field] = $label . ' must be no more than ' . $limit . ' characters.';
            }
        }
    }

    if (!isset($errors['slug']) && preg_match('/\A[a-z0-9-]+\z/', $slug) !== 1) {
        $errors['slug'] = 'Slug may contain only lowercase letters, numbers, and hyphens.';
    }

    if (strlen($description) > 65535) {
        $errors['description'] = 'Description must be no more than 65,535 bytes.';
    } elseif (preg_match('//u', $description) !== 1) {
        $errors['description'] = 'Description must contain valid UTF-8 text.';
    }

    if (preg_match('/\A([0-9]+)(?:\.[0-9]{1,2})?\z/', $price, $matches) !== 1 || strlen(ltrim($matches[1], '0')) > 8) {
        $errors['price'] = 'Price must be between 0 and 99,999,999.99, with no more than two decimal places.';
    }

    if (product_stock_value($stockQuantity) === null) {
        $errors['stock_quantity'] = 'Stock quantity must be a whole number between 0 and 4,294,967,295.';
    }

    return $errors;
}
