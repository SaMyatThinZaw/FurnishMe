<?php

function product_image_path_policy($imagePath): ?string
{
    if (!is_string($imagePath)) {
        return null;
    }

    $candidate = trim($imagePath, " \t\r\n");
    return preg_match('~\A(?:static(?:/catalog/products(?:/(?:sofas|desks|side-tables|office-chairs|wardrobes))?)?|uploads/products)/[a-z0-9_-]+(?:\.[a-z0-9_-]+)*\.(?:jpe?g|png|webp|gif|avif)\z~i', $candidate) === 1
        ? $candidate : null;
}

function resolve_product_image_path($imagePath): ?string
{
    $candidate = product_image_path_policy($imagePath);
    $root = realpath(__DIR__ . '/../public');
    if ($candidate === null || $root === false) {
        return null;
    }

    // Inspect each link before resolving it. An unexpected canonical parent
    // also rejects directory junctions that PHP may not report as symlinks.
    $expected = str_replace('\\', '/', $root);
    foreach (explode('/', $candidate) as $part) {
        $expected .= '/' . $part;
        if (is_link($expected)) {
            return null;
        }
        $actual = realpath($expected);
        if ($actual === false) {
            return null;
        }
        $actual = str_replace('\\', '/', $actual);
        if (DIRECTORY_SEPARATOR === '\\' ? strcasecmp($expected, $actual) !== 0 : $expected !== $actual) {
            return null;
        }
    }

    return is_file($expected) ? $candidate : null;
}

function validate_product_image_decode(string $path, string $mime, int $width, int $height, int $size, ?string $phpCli = null): void
{
    $phpCli ??= in_array(PHP_SAPI, ['cli', 'cli-server'], true) ? PHP_BINARY
        : PHP_BINDIR . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'php.exe' : 'php');
    if (!is_file($phpCli) || !function_exists('proc_open')) {
        error_log('Product image decoder worker is unavailable.');
        throw new RuntimeException('Image uploads are temporarily unavailable.');
    }

    // Native decoders can stop the interpreter even on a malformed input.
    // Run GD with a fixed memory and time budget before starting any write.
    $sink = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $process = proc_open([
        $phpCli, '-d', 'memory_limit=192M', '-d', 'display_errors=0',
        __DIR__ . '/image_decode_worker.php', $path, $mime, (string) $width, (string) $height, (string) $size,
    ], [0 => ['pipe', 'r'], 1 => ['file', $sink, 'w'], 2 => ['file', $sink, 'w']], $pipes, null, null, ['bypass_shell' => true]);
    if (!is_resource($process)) {
        throw new RuntimeException('Image uploads are temporarily unavailable.');
    }
    fclose($pipes[0]);
    $deadline = hrtime(true) + 5_000_000_000;
    try {
        while (($status = proc_get_status($process))['running']) {
            if (hrtime(true) >= $deadline) {
                proc_terminate($process, 9);
                throw new RuntimeException('This image takes too long to process. Choose a smaller image.');
            }
            usleep(20000);
        }
    } finally {
        proc_close($process);
    }
    if ($status['exitcode'] === 2) {
        error_log('Product image CLI decoder is unavailable.');
        throw new RuntimeException('Image uploads are temporarily unavailable.');
    }
    if ($status['exitcode'] !== 0) {
        throw new RuntimeException('The selected image is damaged, incomplete or exceeds the decoding limits.');
    }
}

/** Run in the bounded CLI worker. */
function decode_product_image_with_gd(string $path, string $mime, int $width, int $height, int $size): bool
{
    $decoder = match ($mime) {
        'image/jpeg' => 'imagecreatefromjpeg',
        'image/png' => 'imagecreatefrompng',
        'image/webp' => 'imagecreatefromwebp',
    };
    if (!function_exists($decoder)) {
        throw new LogicException('GD decoder unavailable.');
    }

    $budget = ini_parse_quantity((string) ini_get('memory_limit'));
    $requiredBytes = $width * $height * 6 + $size * 2 + 16 * 1024 * 1024;
    if ($budget > 0 && $requiredBytes > $budget - memory_get_usage(true)) {
        return false;
    }

    $handle = fopen($path, 'rb');
    if ($handle === false) {
        return false;
    }
    try {
        $complete = match ($mime) {
            'image/jpeg' => fseek($handle, -2, SEEK_END) === 0 && fread($handle, 2) === "\xff\xd9",
            'image/png' => fseek($handle, -12, SEEK_END) === 0 && fread($handle, 12) === "\0\0\0\0IEND\xae\x42\x60\x82",
            'image/webp' => fread($handle, 8) === 'RIFF' . pack('V', $size - 8),
        };
    } finally {
        fclose($handle);
    }
    if (!$complete) {
        return false;
    }

    // GD can return a partial image and emit a warning for damaged input.
    $warning = false;
    set_error_handler(static function () use (&$warning): bool {
        $warning = true;
        return true;
    }, E_WARNING | E_NOTICE);
    try {
        $webpHeader = $mime === 'image/webp' ? file_get_contents($path, false, null, 0, 21) : '';
        if (is_string($webpHeader) && strlen($webpHeader) === 21
            && substr($webpHeader, 12, 4) === 'VP8X' && (ord($webpHeader[20]) & 2) !== 0) {
            return decode_animated_product_webp(file_get_contents($path), $width, $height) && !$warning;
        }
        $decoded = $decoder($path);
    } finally {
        restore_error_handler();
    }
    return !$warning && $decoded !== false && imagesx($decoded) === $width && imagesy($decoded) === $height;
}

/** Yield RIFF chunks within their declared container, including the padding rule. */
function product_webp_chunks(string $data, int $offset): Generator
{
    $end = strlen($data);
    while ($offset < $end) {
        if ($end - $offset < 8) {
            throw new UnexpectedValueException('Incomplete WebP chunk header.');
        }
        $type = substr($data, $offset, 4);
        $length = unpack('V', $data, $offset + 4)[1];
        $start = $offset + 8;
        $offset = $start + $length + ($length % 2);
        if ($offset > $end) {
            throw new UnexpectedValueException('Incomplete WebP chunk data.');
        }
        yield $type => substr($data, $start, $length);
    }
}

/** Decode the still bitstream of every animation frame using the same bounded worker. */
function decode_animated_product_webp(string $data, int $width, int $height): bool
{
    $uint24 = static fn(string $buffer, int $offset): int => unpack('V', substr($buffer, $offset, 3) . "\0")[1];
    $animation = false;
    $frames = 0;
    foreach (product_webp_chunks($data, 12) as $type => $chunk) {
        if ($type === 'ANIM') {
            if ($animation || strlen($chunk) !== 6) {
                return false;
            }
            $animation = true;
        } elseif ($type === 'ANMF') {
            if (!$animation || strlen($chunk) < 24) {
                return false;
            }
            $frameWidth = $uint24($chunk, 6) + 1;
            $frameHeight = $uint24($chunk, 9) + 1;
            if (2 * $uint24($chunk, 0) + $frameWidth > $width || 2 * $uint24($chunk, 3) + $frameHeight > $height) {
                return false;
            }
            $alpha = $bitstream = '';
            foreach (product_webp_chunks($chunk, 16) as $part => $payload) {
                if ($part === 'ALPH') {
                    if ($payload === '' || $alpha !== '' || $bitstream !== '') {
                        return false;
                    }
                    $alpha = pack('a4V', $part, strlen($payload)) . $payload . (strlen($payload) % 2 ? "\0" : '');
                } elseif ($part === 'VP8 ' || $part === 'VP8L') {
                    if ($payload === '' || $bitstream !== '' || ($part === 'VP8L' && $alpha !== '')) {
                        return false;
                    }
                    $bitstream = pack('a4V', $part, strlen($payload)) . $payload . (strlen($payload) % 2 ? "\0" : '');
                }
            }
            if ($bitstream === '') {
                return false;
            }
            $extended = $alpha === '' ? '' : 'VP8X' . pack('V', 10) . "\x10\0\0\0"
                . substr($chunk, 6, 6);
            $contents = 'WEBP' . $extended . $alpha . $bitstream;
            $frame = imagecreatefromstring('RIFF' . pack('V', strlen($contents)) . $contents);
            if ($frame === false || imagesx($frame) !== $frameWidth || imagesy($frame) !== $frameHeight) {
                return false;
            }
            unset($frame);
            ++$frames;
        }
    }
    return $frames > 0;
}

/**
 * Validates and stores an optional product image upload.
 *
 * Returns null when no image was selected, or the database-relative path
 * when an image was successfully stored.
 */
function store_product_image(array $uploadedFile, ?string $phpCli = null): ?string
{
    if (($uploadedFile['error'] ?? null) === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    if (!isset($uploadedFile['error']) || !is_int($uploadedFile['error']) || $uploadedFile['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('The image upload could not be processed. Please try again.');
    }

    $temporaryPath = $uploadedFile['tmp_name'] ?? '';
    if (!is_string($temporaryPath) || $temporaryPath === '' || !is_uploaded_file($temporaryPath)) {
        throw new RuntimeException('Please choose a valid image file.');
    }

    $fileSize = filesize($temporaryPath);
    if ($fileSize === false || $fileSize > 5 * 1024 * 1024) {
        throw new RuntimeException('Image files must be 5 MB or smaller.');
    }

    $fileInfo = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $fileInfo->file($temporaryPath);
    $extensionsByMimeType = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    if (!is_string($mimeType) || !isset($extensionsByMimeType[$mimeType])) {
        throw new RuntimeException('Please upload a JPEG, PNG, or WebP image.');
    }
    $clientName = $uploadedFile['name'] ?? '';
    $extension = is_string($clientName) ? strtolower(pathinfo($clientName, PATHINFO_EXTENSION)) : '';
    if (($extension === 'jpeg' ? 'jpg' : $extension) !== $extensionsByMimeType[$mimeType]) {
        throw new RuntimeException('The file extension must match the JPEG, PNG, or WebP image type.');
    }

    $imageDetails = @getimagesize($temporaryPath);
    if ($imageDetails === false || ($imageDetails['mime'] ?? null) !== $mimeType) {
        throw new RuntimeException('The selected file is not a valid image.');
    }

    if ($imageDetails[0] > 5000 || $imageDetails[1] > 5000) {
        throw new RuntimeException('Image dimensions must not exceed 5000 by 5000 pixels.');
    }
    validate_product_image_decode($temporaryPath, $mimeType, $imageDetails[0], $imageDetails[1], $fileSize, $phpCli);

    $publicRoot = realpath(__DIR__ . '/../public');
    if ($publicRoot === false) {
        throw new RuntimeException('The image could not be saved. Please try again.');
    }
    $uploadDirectory = str_replace('\\', '/', $publicRoot);
    foreach (['uploads', 'products'] as $part) {
        $uploadDirectory .= '/' . $part;
        if (is_link($uploadDirectory) || (!is_dir($uploadDirectory) && !@mkdir($uploadDirectory, 0755) && !is_dir($uploadDirectory))) {
            throw new RuntimeException('The image could not be saved. Please try again.');
        }
        $actualDirectory = realpath($uploadDirectory);
        if ($actualDirectory === false || str_replace('\\', '/', $actualDirectory) !== $uploadDirectory) {
            throw new RuntimeException('The image could not be saved. Please try again.');
        }
    }

    $filename = bin2hex(random_bytes(16)) . '.' . $extensionsByMimeType[$mimeType];
    if (!move_uploaded_file($temporaryPath, $uploadDirectory . '/' . $filename)) {
        throw new RuntimeException('The image could not be saved. Please try again.');
    }

    return 'uploads/products/' . $filename;
}

/**
 * Deletes only a single uploaded product image, never a seeded static image.
 */
function delete_product_image(?string $imagePath): void
{
    if (!is_generated_product_upload($imagePath) || resolve_product_image_path($imagePath) === null) {
        return;
    }

    @unlink(__DIR__ . '/../public/' . $imagePath);
}

function is_generated_product_upload(?string $imagePath): bool
{
    return $imagePath !== null && preg_match('~\Auploads/products/[a-f0-9]{32}\.(?:jpg|png|webp)\z~', $imagePath) === 1;
}

/**
 * Deletes a replaced or deleted product's upload only after a committed write,
 * and only when no product row still references it. Any doubt keeps the file.
 */
function delete_unreferenced_product_image(PDO $pdo, ?string $imagePath): void
{
    if (!is_generated_product_upload($imagePath)) {
        return;
    }

    try {
        $referenceStatement = $pdo->prepare(
            'SELECT 1
             FROM products
             WHERE image_path = :image_path
             LIMIT 1'
        );
        $referenceStatement->execute(['image_path' => $imagePath]);
        $isReferenced = $referenceStatement->fetchColumn() !== false;
    } catch (Throwable $exception) {
        error_log('Product image cleanup skipped; reference check failed for ' . $imagePath);
        return;
    }

    if ($isReferenced) {
        return;
    }

    delete_product_image($imagePath);
    if (is_file(__DIR__ . '/../public/' . $imagePath)) {
        error_log('Product image cleanup could not remove unreferenced upload ' . $imagePath);
    }
}
