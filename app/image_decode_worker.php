<?php

if (PHP_SAPI !== 'cli' || $argc !== 6) {
    exit(2);
}

require_once __DIR__ . '/product_image.php';

[, $path, $mime, $width, $height, $size] = $argv;
try {
    exit(decode_product_image_with_gd($path, $mime, (int) $width, (int) $height, (int) $size) ? 0 : 1);
} catch (UnexpectedValueException) {
    exit(1);
} catch (LogicException) {
    exit(2);
}
