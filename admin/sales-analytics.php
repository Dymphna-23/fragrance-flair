<?php
/** Admin and manager sales analytics, based only on verified live payment records. */
declare(strict_types=1);
require_once __DIR__ . '/../backend/includes/bootstrap.php';
require_once __DIR__ . '/../backend/includes/sales_analytics.php';

$admin = require_admin();
require_admin_role($admin, ['admin', 'manager']);
$pdo = db();
$period = sales_analytics_period($_GET['period'] ?? 'this_month');
$sort = $_GET['sort'] ?? 'revenue';
$export = $_GET['export'] ?? '';
$params = sales_analytics_time_params($pdo, $period);
$summary = sales_analytics_summary($pdo, $params);
$salesRows = sales_analytics_product_rows($pdo, $params);
$products = sales_analytics_catalogue_rows($pdo, $salesRows, array_sum(array_column($salesRows, 'revenue_kobo')) / 100);
$products = sales_analytics_sort_products($products, $sort);
$unallocated = sales_analytics_unallocated($pdo, $params);
$daily = sales_analytics_daily_series(sales_analytics_daily_revenue($pdo, $params), $period);
$monthly = sales_analytics_monthly($pdo, $params);
$categories = sales_analytics_product_category_rows($products);
$totalUnits = array_sum(array_column($salesRows, 'units_sold'));
$summary['units_sold'] = (int) $totalUnits;
$summary['attributed_product_revenue'] = array_sum(array_column($salesRows, 'revenue_kobo')) / 100;
$summary['unallocated_orders'] = $unallocated['orders'];
$summary['unallocated_revenue'] = $unallocated['revenue'];
$summary['total_catalogue_products'] = count($products);
$summary['no_sales_products'] = count(array_filter($products, static fn(array $row): bool => (int) $row['units_sold'] === 0));

if (in_array($export, ['summary', 'products', 'monthly'], true)) {
    $suffix = $period['key'];
    if ($export === 'summary') {
        sales_analytics_csv_download('fragrance-flair-sales-' . $suffix . '.csv', ['Metric', 'Value', 'Currency / note'], [
            ['Period', $period['label'], $period['timezone']],
            ['Gross verified product revenue', number_format((float) $summary['gross_product_revenue'], 2, '.', ''), 'NGN; live-mode verified product payments only'],
            ['Paid orders', (string) $summary['paid_orders'], 'Orders'],
            ['Units sold (item-attributed)', (string) $summary['units_sold'], 'Units'],
            ['Average order value', number_format((float) $summary['average_order_value'], 2, '.', ''), 'NGN'],
            ['Delivery fees collected', number_format((float) $summary['delivery_fees_collected'], 2, '.', ''), 'NGN; separate from product revenue'],
            ['Refund completions recorded', (string) $summary['recorded_refund_completions'], 'Count; amount unavailable in current schema'],
            ['Product revenue not attributable to valid item snapshots', number_format((float) $summary['unallocated_revenue'], 2, '.', ''), 'NGN'],
        ]);
    }
    if ($export === 'products') {
        $rows = array_map(static fn(array $p): array => [$p['name'], $p['category_name'], $p['units_sold'], number_format((float) $p['revenue'], 2, '.', ''), $p['orders_containing'], number_format((float) $p['revenue_share'], 2, '.', ''), $p['status']], $products);
        sales_analytics_csv_download('fragrance-flair-product-performance-' . $suffix . '.csv', ['Product', 'Category', 'Units sold', 'Product revenue NGN', 'Orders containing product', 'Revenue contribution percent', 'Catalogue status'], $rows);
    }
    $rows = [];
    foreach ($monthly as $key => $value) $rows[] = [$key, $value['orders'], $value['units'], number_format((float) $value['revenue'], 2, '.', ''), number_format((float) $value['delivery'], 2, '.', '')];
    sales_analytics_csv_download('fragrance-flair-monthly-sales-' . $suffix . '.csv', ['Month', 'Paid orders', 'Units sold', 'Gross product revenue NGN', 'Delivery fees collected NGN'], $rows);
}

$money = static fn(float|int $value): string => '₦' . number_format((float) $value, 2);
$hVal = static fn(mixed $value): string => h((string) $value);
$topProducts = array_slice(sales_analytics_sort_products($products, 'units'), 0, 10);
$dailyMax = max(1.0, ...array_map(static fn(array $r): float => (float) $r['revenue'], $daily));
$categoryMax = max(1.0, ...array_map(static fn(array $r): float => (float) $r['revenue'], array_values($categories)));
$topMax = max(1.0, ...array_map(static fn(array $r): float => (float) $r['units_sold'], $topProducts));
$rangeLabel = $period['start']->format('j M Y') . ' – ' . $period['now']->format('j M Y') . ' (' . $period['timezone'] . ')';
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Sales Analytics | Fragrance Flair CRM</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
  <link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Playfair+Display:wght@500;600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="assets/admin.css"><link rel="stylesheet" href="assets/sales-analytics.css">
</head>
<body class="admin-dashboard-page sales-analytics-page">
<?php require __DIR__ . '/partials/sidebar.php'; ?>
<main class="container-fluid px-lg-5 py-4">
  <header class="analytics-header mb-4">
    <div><p class="admin-kicker mb-1">BUSINESS INTELLIGENCE</p><h1 class="h2 mb-1">Sales &amp; product analytics</h1><p class="text-secondary mb-0">Verified product collections and delivery transfers, reported separately.</p></div>
    <form class="analytics-filters" method="get" action="sales-analytics.php">
      <label class="visually-hidden" for="sales-period">Reporting period</label>
      <select class="form-select" id="sales-period" name="period" onchange="this.form.submit()">
        <?php foreach (['this_month'=>'This Month','last_3_months'=>'Last 3 Months','last_6_months'=>'Last 6 Months','last_9_months'=>'Last 9 Months','this_year'=>'This Year'] as $key=>$label): ?><option value="<?= h($key) ?>"<?= $period['key'] === $key ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
      </select>
      <label class="visually-hidden" for="sales-sort">Product sorting</label><select class="form-select" id="sales-sort" name="sort" onchange="this.form.submit()">
        <?php foreach (['revenue'=>'Highest revenue','units'=>'Most units sold','lowest'=>'Lowest sales','name'=>'Product name'] as $key=>$label): ?><option value="<?= h($key) ?>"<?= $sort === $key ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
      </select>
      <noscript><button class="btn btn-dark" type="submit">Apply</button></noscript>
    </form>
  </header>
  <div class="analytics-period-note"><i class="bi bi-calendar3" aria-hidden="true"></i><span><?= h($rangeLabel) ?></span><span class="analytics-period-label"><?= h($period['label']) ?></span></div>
  <div class="alert analytics-integrity-note" role="note"><strong>Revenue definition:</strong> product revenue below is <strong>gross verified live product payments</strong> only. Test, failed, pending, unpaid and cancelled orders are excluded. Delivery transfers are shown separately. The current refund schema records a verified refund decision but not a refund amount ledger, so net product revenue cannot be calculated reliably and is not presented.</div>
  <?php if ($summary['unallocated_orders'] > 0): ?><div class="alert alert-warning">Some verified payments could not be allocated to product snapshots safely. Their gross payments remain in the total; product-level figures exclude <?= number_format($summary['unallocated_orders']) ?> affected order(s), representing <?= h($money($summary['unallocated_revenue'])) ?>.</div><?php endif; ?>
  <section class="row g-3 mb-4" aria-label="Sales summary">
    <?php foreach ([['Gross product sales',$money($summary['gross_product_revenue']),'Verified live product payments'],['Paid orders',number_format($summary['paid_orders']),'Distinct paid orders'],['Units sold',number_format($summary['units_sold']),'Safely attributed from snapshots'],['Average order value',$money($summary['average_order_value']),'Gross product revenue ÷ paid orders'],['Delivery collected',$money($summary['delivery_fees_collected']),'Separate verified bank transfers']] as [$label,$value,$hint]): ?><div class="col-12 col-sm-6 col-xl"><article class="analytics-metric"><span><?= h($label) ?></span><strong><?= h($value) ?></strong><small><?= h($hint) ?></small></article></div><?php endforeach; ?>
  </section>
  <section class="row g-3 mb-4" aria-label="Sales charts">
    <div class="col-12 col-xl-7"><article class="analytics-panel h-100"><div class="analytics-panel-heading"><div><h2>Revenue over time</h2><p>Gross product payments · <?= h($period['timezone']) ?></p></div><i class="bi bi-graph-up" aria-hidden="true"></i></div>
      <?php if ((float) $summary['gross_product_revenue'] > 0): ?><div class="daily-bars" role="img" aria-label="Daily gross product revenue from <?= h($rangeLabel) ?>"><?php $dailyCount = count($daily); foreach ($daily as $dailyIndex => $point): $height = min(100, ((float) $point['revenue'] / $dailyMax) * 100); $showDate = $dailyCount <= 35 || $dailyIndex % 7 === 0 || $dailyIndex === $dailyCount - 1; ?><div class="daily-bar-wrap" title="<?= h($point['label'] . ': ' . $money($point['revenue'])) ?>"><span class="daily-bar" style="height:<?= number_format($height, 2, '.', '') ?>%"></span><?php if ($showDate): ?><small><?= h($point['label']) ?></small><?php endif; ?></div><?php endforeach; ?></div><?php else: ?><p class="analytics-empty">No verified live product payments in this period.</p><?php endif; ?>
    </article></div>
    <div class="col-12 col-xl-5"><article class="analytics-panel h-100"><div class="analytics-panel-heading"><div><h2>Sales by category</h2><p>Attributed gross product revenue</p></div><i class="bi bi-pie-chart" aria-hidden="true"></i></div>
      <?php $hasCategorySales = false; foreach ($categories as $category) if ($category['revenue'] > 0) $hasCategorySales = true; ?>
      <?php if ($hasCategorySales): ?><div class="analytics-bars"><?php foreach ($categories as $category): if ($category['revenue'] <= 0) continue; $width = min(100, ($category['revenue'] / $categoryMax) * 100); ?><div class="analytics-bar-row"><div><span><?= h($category['name']) ?></span><strong><?= h($money($category['revenue'])) ?></strong></div><div class="analytics-track"><span style="width:<?= number_format($width, 2, '.', '') ?>%"></span></div></div><?php endforeach; ?></div><?php else: ?><p class="analytics-empty">Category sales will appear after verified live product payments.</p><?php endif; ?>
    </article></div>
    <div class="col-12 col-xl-7"><article class="analytics-panel h-100"><div class="analytics-panel-heading"><div><h2>Top 10 best-selling products</h2><p>Sorted by units in the selected period</p></div><i class="bi bi-trophy" aria-hidden="true"></i></div>
      <?php $topProducts = array_values(array_filter($topProducts, static fn(array $p): bool => $p['units_sold'] > 0)); ?>
      <?php if ($topProducts): ?><div class="analytics-bars"><?php foreach ($topProducts as $product): $width = min(100, ((int) $product['units_sold'] / $topMax) * 100); ?><div class="analytics-bar-row"><div><span><?= h($product['name']) ?></span><strong><?= number_format((int) $product['units_sold']) ?> units</strong></div><div class="analytics-track"><span style="width:<?= number_format($width, 2, '.', '') ?>%"></span></div></div><?php endforeach; ?></div><?php else: ?><p class="analytics-empty">No product units can be attributed in this period.</p><?php endif; ?>
    </article></div>
    <div class="col-12 col-xl-5"><article class="analytics-panel h-100"><div class="analytics-panel-heading"><div><h2>Monthly comparison</h2><p>Product payments and delivery collections remain separate</p></div><i class="bi bi-calendar-range" aria-hidden="true"></i></div>
      <div class="table-responsive"><table class="table analytics-month-table align-middle mb-0"><thead><tr><th>Month</th><th>Orders</th><th>Units</th><th>Product revenue</th><th>Delivery</th></tr></thead><tbody><?php foreach ($monthly as $month=>$value): ?><tr><th scope="row"><?= h(DateTimeImmutable::createFromFormat('!Y-m', $month)?->format('M Y') ?? $month) ?></th><td><?= number_format($value['orders']) ?></td><td><?= number_format($value['units']) ?></td><td><?= h($money($value['revenue'])) ?></td><td><?= h($money($value['delivery'])) ?></td></tr><?php endforeach; ?></tbody></table></div>
    </article></div>
  </section>
  <section class="analytics-panel mb-4" aria-labelledby="product-performance-title"><div class="analytics-panel-heading analytics-table-heading"><div><h2 id="product-performance-title">Product performance</h2><p><?= number_format(count($products)) ?> catalogue and historical products · <?= number_format($summary['no_sales_products']) ?> with no sales this period</p></div><div class="dropdown"><button class="btn btn-outline-dark dropdown-toggle" data-bs-toggle="dropdown" type="button">Export CSV</button><ul class="dropdown-menu dropdown-menu-end"><li><a class="dropdown-item" href="?period=<?= h($period['key']) ?>&sort=<?= h((string) $sort) ?>&export=summary">Sales summary</a></li><li><a class="dropdown-item" href="?period=<?= h($period['key']) ?>&sort=<?= h((string) $sort) ?>&export=products">Product performance</a></li><li><a class="dropdown-item" href="?period=<?= h($period['key']) ?>&sort=<?= h((string) $sort) ?>&export=monthly">Monthly sales</a></li></ul></div></div>
    <?php if (!$products): ?><p class="analytics-empty">No catalogue products are available for this report.</p><?php else: ?><div class="table-responsive"><table class="table analytics-product-table align-middle mb-0"><thead><tr><th>Product</th><th>Category</th><th>Units sold</th><th>Product revenue</th><th>Orders</th><th>Revenue contribution</th><th>Period result</th></tr></thead><tbody><?php foreach ($products as $product): $image = sales_analytics_safe_image($product['image_path'] ?? null); ?><tr><td><div class="analytics-product-cell"><?php if ($image): ?><img src="../<?= h($image) ?>" alt="" loading="lazy"><?php else: ?><span class="analytics-product-placeholder"><i class="bi bi-droplet" aria-hidden="true"></i></span><?php endif; ?><span><strong><?= h($product['name']) ?></strong><small><?= h($product['slug']) ?></small></span></div></td><td><?= h($product['category_name']) ?></td><td><?= number_format((int) $product['units_sold']) ?></td><td><?= h($money($product['revenue'])) ?></td><td><?= number_format((int) $product['orders_containing']) ?></td><td><?= number_format((float) $product['revenue_share'], 2) ?>%</td><td><?php if ((int) $product['units_sold'] === 0): ?><span class="badge text-bg-light">No sales</span><?php else: ?><span class="badge text-bg-success">Sold</span><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
  </section>
  <footer class="analytics-footer-note">Reporting uses the period <?= h($rangeLabel) ?>. A verified refund count reflects CRM records marked completed by staff; no refund amount is stored in the current schema, so gross is shown and net is unavailable.</footer>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</div></body></html>
