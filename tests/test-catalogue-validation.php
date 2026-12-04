<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/category_validation.php';
require_once __DIR__ . '/../app/product_image.php';
require_once __DIR__ . '/../app/request_size.php';

function catalogue_check(bool $result, string $description): void
{
    if (!$result) {
        throw new RuntimeException($description);
    }
    echo "PASS $description\n";
}

function catalogue_image_rejected(string $file, string $mime, int $width, int $height): bool
{
    try {
        validate_product_image_decode($file, $mime, $width, $height, filesize($file));
        return false;
    } catch (RuntimeException $exception) {
        return str_contains($exception->getMessage(), 'damaged, incomplete');
    }
}

catalogue_check(category_validation_error(str_repeat('猫', 120), str_repeat('a', 150), str_repeat('x', CATEGORY_DESCRIPTION_MAX_LENGTH), '0') === null,
    'category accepts exact name, slug and description boundaries');
catalogue_check(str_contains(category_validation_error("\xff", 'valid', '') ?? '', 'name must contain valid UTF-8'),
    'category rejects an invalid UTF-8 name with a field error');
catalogue_check(str_contains(category_validation_error('Valid', 'valid', "\xff") ?? '', 'description must contain valid UTF-8'),
    'category rejects an invalid UTF-8 description with a field error');
catalogue_check(str_contains(category_validation_error(str_repeat('猫', 121), 'valid', '') ?? '', '120 characters'),
    'category rejects a name over the Unicode character limit');
catalogue_check(str_contains(category_validation_error('Valid', str_repeat('x', 151), '') ?? '', '150 characters'),
    'category rejects an overlong slug');
catalogue_check(str_contains(category_validation_error('Valid', 'valid', str_repeat('x', CATEGORY_DESCRIPTION_MAX_LENGTH + 1)) ?? '', '5,000 characters'),
    'category rejects an overlong description');
$categoryFields = ['csrf_token' => str_repeat('a', 64), 'name' => str_repeat("\u{1F600}", 120),
    'slug' => str_repeat('a', 150), 'is_active' => '0'];
foreach ([
    'three-byte text' => str_repeat('猫', CATEGORY_DESCRIPTION_MAX_LENGTH),
    'supplementary symbols' => str_repeat("\u{1F600}", intdiv(CATEGORY_DESCRIPTION_MAX_LENGTH, 2)),
    'reserved characters' => str_repeat('&=%+', intdiv(CATEGORY_DESCRIPTION_MAX_LENGTH, 4)),
    'line breaks' => 'a' . str_repeat("\r\n", CATEGORY_DESCRIPTION_MAX_LENGTH - 2) . 'z',
] as $kind => $description) {
    $body = http_build_query($categoryFields + ['description' => $description], '', '&');
    parse_str($body, $posted);
    catalogue_check(strlen($body) <= FORM_POST_MAX_BYTES
        && $posted['description'] === $description
        && category_validation_error($posted['name'], $posted['slug'], $posted['description'], $posted['is_active']) === null
        && category_validation_error($posted['name'], $posted['slug'], $posted['description'] . 'x', $posted['is_active']) !== null,
        "category form envelope and shared length boundary for $kind");
}
catalogue_check(str_contains(category_validation_error('Valid', 'valid', '', '2') ?? '', 'status'),
    'category rejects invalid status');
catalogue_check(product_image_path_policy('uploads/products/legacy.v2.WEBP') !== null
    && !is_generated_product_upload('uploads/products/legacy.v2.WEBP')
    && is_generated_product_upload('uploads/products/' . str_repeat('a', 32) . '.webp'),
    'legacy image paths remain readable and generated uploads have a stricter cleanup policy');
catalogue_check(product_image_path_policy('uploads/products/../outside.png') === null
    && product_image_path_policy('uploads/products/hello.php') === null
    && product_image_path_policy('static/catalog/products/sofas/%2e%2e.png') === null
    && product_image_path_policy("static/a.png\0") === null, 'invalid product image paths are rejected');

if (!function_exists('gd_info') || !gd_info()['JPEG Support'] || !gd_info()['PNG Support'] || !gd_info()['WebP Support']) {
    throw new RuntimeException('The GD JPEG, PNG and WebP decoders are required for image tests.');
}
$file = tempnam(sys_get_temp_dir(), 'fm-catalogue-');
if ($file === false) {
    throw new RuntimeException('Cannot create an isolated image fixture.');
}
$image = imagecreatetruecolor(3, 2);
try {
    foreach (['jpeg', 'png', 'webp'] as $format) {
        $writer = 'image' . $format;
        if (!$writer($image, $file)) {
            throw new RuntimeException('Cannot encode synthetic ' . $format);
        }
        clearstatcache(true, $file);
        $mime = 'image/' . $format;
        $complete = file_get_contents($file);
        validate_product_image_decode($file, $mime, 3, 2, strlen($complete));
        catalogue_check(true, "complete $format decodes");
        file_put_contents($file, substr($complete, 0, -12));
        clearstatcache(true, $file);
        catalogue_check(catalogue_image_rejected($file, $mime, 3, 2), "truncated $format is rejected");
        if ($format === 'webp') {
            // Repair the outer length and leave an incomplete compressed frame.
            $corruptFrame = substr_replace(substr($complete, 0, -12), pack('V', strlen($complete) - 20), 4, 4);
            file_put_contents($file, $corruptFrame);
            clearstatcache(true, $file);
            catalogue_check(catalogue_image_rejected($file, $mime, 3, 2),
                'malformed WebP frame is rejected even with a matching RIFF length');
            $chunk = static fn(string $type, string $payload): string =>
                pack('a4V', $type, strlen($payload)) . $payload . (strlen($payload) % 2 ? "\0" : '');
            $frameHeader = "\0\0\0\0\0\0\x02\0\0\x01\0\0\x40\0\0\0";
            $animation = 'WEBP' . $chunk('VP8X', "\x02\0\0\0\x02\0\0\x01\0\0")
                . $chunk('ANIM', str_repeat("\0", 6)) . $chunk('ANMF', $frameHeader . substr($complete, 12));
            $writeAnimation = static function (string $secondFrame) use ($file, $animation, $chunk, $frameHeader): int {
                $contents = $animation . $chunk('ANMF', $frameHeader . $secondFrame);
                return file_put_contents($file, 'RIFF' . pack('V', strlen($contents)) . $contents);
            };
            $size = $writeAnimation(substr($complete, 12));
            validate_product_image_decode($file, $mime, 3, 2, $size);
            catalogue_check(true, 'all frames of a complete animated WebP decode');
            $writeAnimation(substr($corruptFrame, 12));
            clearstatcache(true, $file);
            catalogue_check(catalogue_image_rejected($file, $mime, 3, 2),
                'animated WebP with a damaged later frame is rejected');
        }
    }
    if (ini_set('memory_limit', '32M') !== false) {
        catalogue_check(!decode_product_image_with_gd($file, 'image/webp', 5000, 5000, filesize($file)),
            'resource-intensive dimensions are refused before decode when memory is constrained');
    }
} finally {
    unlink($file);
}
