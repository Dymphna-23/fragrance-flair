<?php
/** Read active checkout products from MySQL; browser cart values never set prices. */
declare(strict_types=1);

function storefront_products(?PDO $connection = null, bool $lockForOrder = false): array
{
    $connection ??= db();
    $sql = "SELECT p.slug, p.name, p.price, p.size_label, c.slug AS category_slug FROM products p INNER JOIN product_categories c ON c.id=p.category_id WHERE c.is_active=1 AND p.status='active' ORDER BY p.slug";
    // Order creation locks the catalogue rows until the order request commits.
    if ($lockForOrder && $connection->inTransaction()) $sql .= ' FOR UPDATE';
    $statement = $connection->query($sql);
    $products = [];
    foreach ($statement->fetchAll() as $row) {
        $products[$row['slug']] = [
            'slug' => $row['slug'],
            'name' => $row['name'],
            'price' => (float) $row['price'],
            'category' => $row['category_slug'],
            'size' => $row['size_label'],
        ];
    }
    return $products;
}
