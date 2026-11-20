<?php
/** Import the existing fine perfume and ritual-product price lists into MySQL. CLI only; intended for initial seeding. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../config/database.php';

function csv_records(string $path, string $delimiter): array
{
    $file = fopen($path, 'rb');
    if ($file === false) throw new RuntimeException('Could not open product list: ' . $path);
    $headers = fgetcsv($file, 0, $delimiter, '"', '\\');
    $rows = [];
    while (($values = fgetcsv($file, 0, $delimiter, '"', '\\')) !== false) {
        if (count($values) !== count($headers)) continue;
        $record = array_combine($headers, $values);
        if ($record !== false) $rows[] = $record;
    }
    fclose($file);
    return $rows;
}

function product_slug(string $name): string
{
    return trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(trim($name))) ?? '', '-');
}

function insert_product(PDOStatement $insert, array $categoryIds, array $product): void
{
    $category = $product['category'];
    if (!isset($categoryIds[$category])) throw new RuntimeException('Missing product category: ' . $category);
    $insert->execute([
        'category_id' => $categoryIds[$category], 'slug' => product_slug($product['name']), 'name' => $product['name'],
        'description' => $product['description'] ?: null, 'price' => $product['price'], 'size_label' => $product['size'] ?: null,
        'image_path' => $product['image'] ?: null, 'image_alt' => $product['image'] ? $product['name'] . ' product photo' : null,
        'status' => $product['status'], 'display_order' => $product['display_order'],
    ]);
}

$root = dirname(__DIR__, 2);
$pdo = db();
$categoryIds = [];
$categoryQuery = $pdo->query('SELECT id, slug FROM product_categories');
foreach ($categoryQuery->fetchAll() as $category) $categoryIds[$category['slug']] = (int) $category['id'];

$imageMap = [];
foreach (csv_records($root . '/data/product-image-map.csv', ',') as $row) {
    $key = strtolower(trim((string) ($row['sourceName'] ?? $row['name'] ?? '')));
    if ($key !== '') $imageMap[$key] = (string) ($row['localImage'] ?? '');
}

$fine = csv_records($root . '/data/perfumes.csv', '|');
$ritual = csv_records($root . '/data/ritual-products.csv', ',');
$insert = $pdo->prepare("INSERT INTO products (category_id, slug, name, description, price, currency, size_label, image_path, image_alt, status, display_order) VALUES (:category_id, :slug, :name, :description, :price, 'NGN', :size_label, :image_path, :image_alt, :status, :display_order) ON DUPLICATE KEY UPDATE category_id=VALUES(category_id), name=VALUES(name), description=VALUES(description), price=VALUES(price), currency=VALUES(currency), size_label=VALUES(size_label), image_path=VALUES(image_path), image_alt=VALUES(image_alt), status=VALUES(status), display_order=VALUES(display_order)");

try {
    $pdo->beginTransaction();
    foreach ($fine as $index => $row) {
        $name = trim((string) $row['name']);
        insert_product($insert, $categoryIds, [
            'name' => $name, 'description' => trim((string) $row['description']), 'price' => (float) $row['price'],
            'size' => '', 'image' => $imageMap[strtolower($name)] ?? '', 'category' => 'fine-perfumes', 'status' => 'active', 'display_order' => $index + 1,
        ]);
    }
    foreach ($ritual as $index => $row) {
        $category = (string) $row['category'];
        $category = $category === 'oil' ? 'perfume-oils' : $category;
        $status = match ((string) $row['availability']) {
            'available' => 'active', 'coming-soon' => 'coming_soon', default => 'draft',
        };
        insert_product($insert, $categoryIds, [
            'name' => trim((string) $row['name']), 'description' => '', 'price' => (float) $row['price'],
            'size' => trim((string) $row['size']), 'image' => trim((string) $row['image']), 'category' => $category,
            'status' => $status, 'display_order' => count($fine) + $index + 1,
        ]);
    }
    $pdo->commit();
    $count = (int) $pdo->query('SELECT COUNT(*) FROM products')->fetchColumn();
    fwrite(STDOUT, "Catalogue seed complete. {$count} products are in the database.\n");
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, 'Catalogue import failed: ' . $exception->getMessage() . "\n");
    exit(1);
}
