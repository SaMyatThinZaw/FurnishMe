<?php

if (PHP_SAPI !== 'cli') {
    exit;
}

$projectRoot = __DIR__ . '/..';
$staticDirectory = $projectRoot . '/public/static';
$uploadDirectory = $projectRoot . '/public/uploads/products';
$configFile = $projectRoot . '/config/config.local.php';

try {
    if (!is_file($configFile)) {
        throw new RuntimeException();
    }

    $config = require $configFile;
    if (!is_array($config)) {
        throw new RuntimeException();
    }

    require_once $projectRoot . '/app/database.php';
    require_once $projectRoot . '/app/product_image.php';

    $pdo = createDatabaseConnection($config);

    foreach ([$staticDirectory, $uploadDirectory] as $directory) {
        if (!is_dir($directory) || is_link($directory)) {
            throw new RuntimeException();
        }
    }
    $readImageFiles = static function (string $directory, string $relativePrefix) use (&$readImageFiles): array {
        $entries = scandir($directory);
        if ($entries === false) {
            throw new RuntimeException();
        }

        $files = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === '.gitkeep') {
                continue;
            }

            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            if (is_link($path)) {
                continue;
            }

            $relativePath = $relativePrefix . '/' . $entry;
            if (is_dir($path)) {
                $expected = realpath($directory) . DIRECTORY_SEPARATOR . $entry;
                if (str_starts_with($relativePath, 'static/') && realpath($path) === $expected) {
                    $files += $readImageFiles($path, $relativePath);
                }
            } elseif (resolve_product_image_path($relativePath) !== null) {
                $files[$relativePath] = true;
            }
        }

        return $files;
    };

    $staticFiles = $readImageFiles($staticDirectory, 'static');
    $uploadFiles = $readImageFiles($uploadDirectory, 'uploads/products');

    $products = $pdo->query(
        'SELECT id, name, image_path FROM products ORDER BY id ASC'
    )->fetchAll(PDO::FETCH_ASSOC);

    $productCount = count($products);
    $productsWithoutImage = 0;
    $existingUploadReferences = [];
    $missingUploadReferences = [];
    $staticReferences = [];
    $invalidReferences = [];

    foreach ($products as $product) {
        $imagePath = $product['image_path'];
        if ($imagePath === null || trim((string) $imagePath) === '') {
            $productsWithoutImage++;
            continue;
        }

        $productReference = [
            'id' => $product['id'],
            'name' => $product['name'],
            'path' => $imagePath,
        ];

        $relativePath = product_image_path_policy($imagePath);
        if ($relativePath !== null && str_starts_with($relativePath, 'uploads/products/')) {
            if (isset($uploadFiles[$relativePath])) {
                $existingUploadReferences[$relativePath][] = $productReference;
            } else {
                $missingUploadReferences[] = $productReference;
            }
            continue;
        }

        if ($relativePath !== null && str_starts_with($relativePath, 'static/')) {
            $staticReferences[$relativePath]['products'][] = $productReference;
            $staticReferences[$relativePath]['exists'] = isset($staticFiles[$relativePath]);
            continue;
        }

        $invalidReferences[] = $productReference;
    }

    $referencedUploadFiles = array_fill_keys(array_keys($existingUploadReferences), true);
    $unreferencedUploadFiles = array_diff_key($uploadFiles, $referencedUploadFiles);

    $sharedUploadReferences = [];
    foreach ($existingUploadReferences as $filename => $references) {
        if (count($references) > 1) {
            $sharedUploadReferences[$filename] = $references;
        }
    }

    $existingStaticReferences = 0;
    $missingStaticReferences = 0;
    $sharedStaticReferences = [];
    foreach ($staticReferences as $filename => $reference) {
        $referenceCount = count($reference['products']);
        if ($reference['exists']) {
            $existingStaticReferences += $referenceCount;
        } else {
            $missingStaticReferences += $referenceCount;
        }

        if ($referenceCount > 1) {
            $sharedStaticReferences[$filename] = $reference['products'];
        }
    }

    $encode = static function ($value): string {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    };

    echo "Product image audit (read-only)\n";
    echo "Product count: {$productCount}\n";
    echo "Products with no image: {$productsWithoutImage}\n";
    echo "Existing referenced uploads: " . array_sum(array_map('count', $existingUploadReferences)) . "\n";
    echo "Missing referenced uploads: " . count($missingUploadReferences) . "\n";
    echo "Unreferenced upload candidates: " . count($unreferencedUploadFiles) . "\n";
    echo "Uploaded images referenced by multiple products: " . count($sharedUploadReferences) . "\n";
    echo "Bundled static-image references: " . array_sum(array_map(
        static function (array $reference): int {
            return count($reference['products']);
        },
        $staticReferences
    )) . " (existing: {$existingStaticReferences}, missing: {$missingStaticReferences})\n";
    echo "Shared bundled static images (informational): " . count($sharedStaticReferences) . "\n";
    echo "Invalid or unsupported path references: " . count($invalidReferences) . "\n";

    if ($unreferencedUploadFiles !== []) {
        echo "\nUnreferenced upload candidates for review:\n";
        foreach (array_keys($unreferencedUploadFiles) as $filename) {
            echo "  " . $encode($filename) . "\n";
        }
    }

    if ($sharedUploadReferences !== []) {
        echo "\nUploads referenced by multiple products:\n";
        foreach ($sharedUploadReferences as $filename => $references) {
            echo "  " . $encode($filename) . ": ";
            echo implode(', ', array_map(
                static function (array $reference): string {
                    return '#' . $reference['id'];
                },
                $references
            )) . "\n";
        }
    }

    if ($missingUploadReferences !== []) {
        echo "\nMissing upload references:\n";
        foreach ($missingUploadReferences as $reference) {
            echo "  " . $encode($reference) . "\n";
        }
    }

    if ($invalidReferences !== []) {
        echo "\nInvalid or unsupported references:\n";
        foreach ($invalidReferences as $reference) {
            echo "  " . $encode($reference) . "\n";
        }
    }

    if ($missingStaticReferences > 0) {
        echo "\nMissing bundled static-image references:\n";
        foreach ($staticReferences as $filename => $reference) {
            if (!$reference['exists']) {
                echo "  " . $encode($filename) . ": ";
                echo implode(', ', array_map(
                    static function (array $productReference): string {
                        return '#' . $productReference['id'];
                    },
                    $reference['products']
                )) . "\n";
            }
        }
    }

    if ($sharedStaticReferences !== []) {
        echo "\nShared bundled static images are informational:\n";
        foreach ($sharedStaticReferences as $filename => $references) {
            echo "  " . $encode($filename) . ": ";
            echo implode(', ', array_map(
                static function (array $reference): string {
                    return '#' . $reference['id'];
                },
                $references
            )) . "\n";
        }
    }
} catch (PDOException $exception) {
    fwrite(STDERR, "Image audit could not connect to or read the configured database.\n");
    exit(1);
} catch (Throwable $exception) {
    fwrite(STDERR, "Image audit could not load local configuration or inspect expected image locations.\n");
    exit(1);
}
