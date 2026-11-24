<?php
/** Summarize catalogue demand from CRM orders, excluding cancellations. */
declare(strict_types=1);

function product_performance_summary(PDO $pdo): array
{
    // Payment is not enabled, so these totals represent recorded order demand rather than paid sales.
    $sql = <<<'SQL'
SELECT p.id, p.slug, p.name, p.status, p.price, p.stock_quantity, c.name AS category_name,
       COALESCE(SUM(CASE WHEN o.id IS NOT NULL AND o.order_status <> 'cancelled' THEN oi.quantity ELSE 0 END), 0) AS order_units,
       COALESCE(SUM(CASE WHEN o.order_status = 'quote_requested' THEN oi.quantity ELSE 0 END), 0) AS quote_request_units,
       COALESCE(SUM(CASE WHEN o.id IS NOT NULL AND o.order_status <> 'cancelled' AND o.created_at >= DATE_SUB(NOW(), INTERVAL 90 DAY) THEN oi.quantity ELSE 0 END), 0) AS recent_order_units,
       COUNT(DISTINCT CASE WHEN o.id IS NOT NULL AND o.order_status <> 'cancelled' THEN o.id END) AS order_count,
       MAX(CASE WHEN o.id IS NOT NULL AND o.order_status <> 'cancelled' THEN o.created_at ELSE NULL END) AS last_order_at
FROM products p
INNER JOIN product_categories c ON c.id = p.category_id
LEFT JOIN order_items oi ON oi.product_id = p.id
LEFT JOIN orders o ON o.id = oi.order_id
WHERE p.status IN ('active', 'archived')
GROUP BY p.id, p.slug, p.name, p.status, p.price, p.stock_quantity, c.name
ORDER BY order_units DESC, recent_order_units DESC, p.name ASC
SQL;
    $products = $pdo->query($sql)->fetchAll();

    $bestSellers = array_values(array_filter($products, static fn(array $product): bool => (int) $product['order_units'] > 0));
    $underperforming = array_values(array_filter(
        $products,
        static fn(array $product): bool => $product['status'] === 'active' && (int) $product['recent_order_units'] === 0
    ));
    usort($underperforming, static fn(array $left, array $right): int =>
        (int) $left['order_units'] <=> (int) $right['order_units'] ?: strcasecmp($left['name'], $right['name'])
    );

    return [
        'products' => $products,
        'best_sellers' => array_slice($bestSellers, 0, 10),
        'underperforming' => array_slice($underperforming, 0, 10),
        'order_units' => array_sum(array_map(static fn(array $product): int => (int) $product['order_units'], $products)),
        'quote_request_units' => array_sum(array_map(static fn(array $product): int => (int) $product['quote_request_units'], $products)),
        'underperforming_count' => count($underperforming),
        'out_of_stock_count' => count(array_filter($products, static fn(array $product): bool => $product['stock_quantity'] !== null && (int) $product['stock_quantity'] === 0)),
    ];
}
