<?php
/** Admin product demand and inventory snapshot for restock and catalogue decisions. */
declare(strict_types=1);
require_once __DIR__ . '/../backend/includes/bootstrap.php';
require_once __DIR__ . '/../backend/includes/product_performance.php';
$admin = require_admin();
require_admin_role($admin, ['admin', 'manager']);

$summary = product_performance_summary(db());
$search = trim((string) ($_GET['q'] ?? ''));
$products = $summary['products'];
if ($search !== '') {
    $products = array_values(array_filter($products, static fn(array $product): bool =>
        mb_stripos($product['name'], $search) !== false
        || mb_stripos($product['slug'], $search) !== false
        || mb_stripos($product['category_name'], $search) !== false
    ));
}
$stockLabel = static function (mixed $quantity): string {
    if ($quantity === null) return 'Not tracked';
    return (int) $quantity === 0 ? 'Out of stock' : 'In stock · ' . number_format((int) $quantity);
};
$stockClass = static fn(mixed $quantity): string => $quantity === null
    ? 'text-bg-secondary'
    : ((int) $quantity === 0 ? 'text-bg-danger' : 'text-bg-success');
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Product Performance | Fragrance Flair CRM</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
  <link rel="stylesheet" href="assets/admin.css">
</head>
<body class="admin-dashboard-page">
  <!-- Product demand is visible to catalogue managers only. -->
  <?php require __DIR__ . '/partials/sidebar.php'; ?>
  <main class="container-fluid px-lg-5 py-4">
    <header class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4"><div><p class="admin-kicker mb-1">CATALOGUE MANAGEMENT</p><h1 class="h2 mb-1">Product performance</h1><p class="text-secondary mb-0">Use order demand and stock notes to guide product reviews and restocking.</p></div><a class="btn btn-dark" href="products.php">Manage products</a></header>
    <div class="alert alert-light border" role="note"><strong>How to read this:</strong> product demand counts units on non-cancelled CRM orders, including quote requests. Online payment is not enabled, so these figures are not paid sales or revenue. “Underperforming” means an active product had no non-cancelled order units in the past 90 days.</div>

    <!-- Summary cards show demand, quote interest, low activity and stock status. -->
    <section class="row g-3 mb-4" aria-label="Product performance summary">
      <div class="col-12 col-sm-6 col-xl-3"><article class="card metric-card h-100"><div class="card-body"><p class="text-secondary small mb-2">Non-cancelled order units</p><p class="display-6 fw-semibold mb-0"><?= number_format($summary['order_units']) ?></p></div></article></div>
      <div class="col-12 col-sm-6 col-xl-3"><article class="card metric-card h-100"><div class="card-body"><p class="text-secondary small mb-2">Quote-request units</p><p class="display-6 fw-semibold mb-0"><?= number_format($summary['quote_request_units']) ?></p></div></article></div>
      <div class="col-12 col-sm-6 col-xl-3"><article class="card metric-card h-100"><div class="card-body"><p class="text-secondary small mb-2">Active products with no orders in 90 days</p><p class="display-6 fw-semibold mb-0"><?= number_format($summary['underperforming_count']) ?></p></div></article></div>
      <div class="col-12 col-sm-6 col-xl-3"><article class="card metric-card h-100"><div class="card-body"><p class="text-secondary small mb-2">Marked out of stock</p><p class="display-6 fw-semibold mb-0"><?= number_format($summary['out_of_stock_count']) ?></p></div></article></div>
    </section>

    <!-- Best seller recommendations are sorted by the clearest available demand signal. -->
    <section class="card mb-4" aria-labelledby="bestseller-title"><div class="card-body p-4">
      <div class="d-flex flex-wrap justify-content-between gap-2 mb-2"><h2 class="h5 mb-0" id="bestseller-title">Best sellers for repurchase review</h2><span class="small text-secondary">Top 10 by non-cancelled order units</span></div>
      <p class="small text-secondary">These products have the strongest recorded order demand. Check stock and supplier availability before placing a restock order.</p>
      <div class="table-responsive"><table class="table align-middle"><thead><tr><th>Product</th><th>Category</th><th>Order units</th><th>Quote-request units</th><th>Orders</th><th>Stock</th></tr></thead><tbody>
        <?php foreach ($summary['best_sellers'] as $product): ?><tr><td><strong><?= h($product['name']) ?></strong><div class="small text-secondary"><?= h($product['slug']) ?></div></td><td><?= h($product['category_name']) ?></td><td><?= number_format((int) $product['order_units']) ?></td><td><?= number_format((int) $product['quote_request_units']) ?></td><td><?= number_format((int) $product['order_count']) ?></td><td><span class="badge <?= $stockClass($product['stock_quantity']) ?>"><?= h($stockLabel($product['stock_quantity'])) ?></span></td></tr><?php endforeach; ?>
        <?php if (!$summary['best_sellers']): ?><tr><td colspan="6" class="text-center text-secondary py-4">No non-cancelled order activity is available yet.</td></tr><?php endif; ?>
      </tbody></table></div>
    </div></section>

    <!-- Zero order activity is a review prompt, not an automatic delisting decision. -->
    <section class="card mb-4" aria-labelledby="underperforming-title"><div class="card-body p-4">
      <div class="d-flex flex-wrap justify-content-between gap-2 mb-2"><h2 class="h5 mb-0" id="underperforming-title">Underperforming products</h2><span class="small text-secondary">No non-cancelled order units in the past 90 days</span></div>
      <p class="small text-secondary">Review customer feedback, product visibility and stock before deciding whether to continue or restock.</p>
      <div class="table-responsive"><table class="table align-middle"><thead><tr><th>Product</th><th>Category</th><th>Stock</th><th>Catalogue status</th><th></th></tr></thead><tbody>
        <?php foreach ($summary['underperforming'] as $product): ?><tr><td><strong><?= h($product['name']) ?></strong><div class="small text-secondary"><?= h($product['slug']) ?></div></td><td><?= h($product['category_name']) ?></td><td><span class="badge <?= $stockClass($product['stock_quantity']) ?>"><?= h($stockLabel($product['stock_quantity'])) ?></span></td><td><?= h(ucwords(str_replace('_', ' ', $product['status']))) ?></td><td class="text-end"><a class="btn btn-sm btn-outline-dark" href="products.php?edit=<?= (int) $product['id'] ?>">Review product</a></td></tr><?php endforeach; ?>
        <?php if (!$summary['underperforming']): ?><tr><td colspan="5" class="text-center text-secondary py-4">Every active product has recorded order activity within the last 90 days.</td></tr><?php endif; ?>
      </tbody></table></div>
    </div></section>

    <!-- Searchable full list makes individual stock and demand notes easy to compare. -->
    <section class="card" aria-labelledby="catalogue-performance-title"><div class="card-body p-4">
      <div class="d-flex flex-wrap justify-content-between gap-3 mb-3"><h2 class="h5 mb-0" id="catalogue-performance-title">Catalogue performance</h2><span class="small text-secondary"><?= count($products) ?> products shown</span></div>
      <form class="row g-2 mb-3" method="get" action="product-performance.php"><div class="col"><label class="visually-hidden" for="performance-search">Search product performance</label><input class="form-control" id="performance-search" name="q" value="<?= h($search) ?>" placeholder="Search product or category"></div><div class="col-auto"><button class="btn btn-outline-dark" type="submit">Search</button></div></form>
      <div class="table-responsive"><table class="table table-hover align-middle"><thead><tr><th>Product</th><th>Order units</th><th>Units in past 90 days</th><th>Quote requests</th><th>Last order</th><th>Stock status</th><th></th></tr></thead><tbody>
        <?php foreach ($products as $product): ?><tr><td><strong><?= h($product['name']) ?></strong><div class="small text-secondary"><?= h($product['category_name']) ?> · <?= h(ucwords(str_replace('_', ' ', $product['status']))) ?></div></td><td><?= number_format((int) $product['order_units']) ?></td><td><?= number_format((int) $product['recent_order_units']) ?></td><td><?= number_format((int) $product['quote_request_units']) ?></td><td><?= h($product['last_order_at'] ?: 'No orders') ?></td><td><span class="badge <?= $stockClass($product['stock_quantity']) ?>"><?= h($stockLabel($product['stock_quantity'])) ?></span></td><td class="text-end"><a class="btn btn-sm btn-outline-dark" href="products.php?edit=<?= (int) $product['id'] ?>">Edit stock</a></td></tr><?php endforeach; ?>
        <?php if (!$products): ?><tr><td colspan="7" class="text-center text-secondary py-4">No products match this search.</td></tr><?php endif; ?>
      </tbody></table></div>
    </div></section>
  </main>
</div>
</body>
</html>
