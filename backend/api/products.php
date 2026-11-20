<?php
/** Public, read-only product feed for cards and product detail pages. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/customer_auth.php';

$category = trim((string) ($_GET['category'] ?? ''));
$allowedCategories = ['fine-perfumes', 'bakhoor', 'perfume-oils', 'accessory', 'gift-sets', 'bakhoor-sets', 'body-care'];
if ($category !== '' && !in_array($category, $allowedCategories, true)) {
    customer_json(['ok' => false, 'message' => 'Unknown product category.'], 400);
}

try {
    $sql = 'SELECT p.slug, p.name, p.description, p.price, p.size_label, p.image_path, p.image_alt, p.status, c.slug AS category_slug FROM products p INNER JOIN product_categories c ON c.id = p.category_id WHERE c.is_active = 1 AND p.status IN (\'active\', \'coming_soon\')';
    $parameters = [];
    if ($category !== '') {
        $sql .= ' AND c.slug = :category';
        $parameters['category'] = $category;
    }
    $sql .= ' ORDER BY c.display_order, p.display_order, p.name';
    $statement = db()->prepare($sql);
    $statement->execute($parameters);
    $products = array_map(static function (array $row): array {
        $categorySlug = $row['category_slug'] === 'perfume-oils' ? 'oil' : $row['category_slug'];
        $root = dirname(__DIR__, 2);
        $finePage = $root . '/perfumes/' . $row['slug'] . '.html';
        $ritualPage = $root . '/' . $row['slug'] . '.html';
        $detailUrl = $row['category_slug'] === 'fine-perfumes' && is_file($finePage)
            ? 'perfumes/' . rawurlencode($row['slug']) . '.html'
            : (is_file($ritualPage) ? rawurlencode($row['slug']) . '.html' : 'product.php?slug=' . rawurlencode($row['slug']));
        return [
            'slug' => $row['slug'],
            'name' => $row['name'],
            'price' => (float) $row['price'],
            'description' => $row['description'] ?? '',
            'image' => $row['image_path'] ?? '',
            'imageAlt' => $row['image_alt'] ?? $row['name'],
            'category' => $categorySlug,
            'size' => $row['size_label'] ?? '',
            'availability' => $row['status'] === 'coming_soon' ? 'coming-soon' : 'available',
            'url' => $detailUrl,
        ];
    }, $statement->fetchAll());
    customer_json(['ok' => true, 'products' => $products]);
} catch (Throwable $exception) {
    error_log('Fragrance Flair public catalogue query failed: ' . $exception->getMessage());
    customer_json(['ok' => false, 'message' => 'The catalogue is temporarily unavailable.'], 503);
}
