<?php
/** Protected CRM landing page; the dashboard counts provide a safe first connection check. */
declare(strict_types=1);
require_once __DIR__ . '/../backend/includes/bootstrap.php';
$admin = require_admin();

// Use fixed table queries so no request value can become an SQL table or column name.
$metrics = [
    ['label' => 'Customers', 'sql' => 'SELECT COUNT(*) FROM customers', 'icon' => 'bi-people'],
    ['label' => 'Catalogue products', 'sql' => "SELECT COUNT(*) FROM products WHERE status IN ('active','coming_soon')", 'icon' => 'bi-droplet'],
    ['label' => 'Open follow-ups', 'sql' => "SELECT COUNT(*) FROM follow_ups WHERE status = 'pending'", 'icon' => 'bi-calendar-check'],
    ['label' => 'New enquiries', 'sql' => "SELECT COUNT(*) FROM inquiries WHERE status = 'new'", 'icon' => 'bi-chat-left-text'],
];
foreach ($metrics as &$metric) {
    $statement = db()->prepare($metric['sql']);
    $statement->execute();
    $metric['value'] = (int) $statement->fetchColumn();
}
unset($metric);

$categoryQuery = db()->prepare('SELECT c.name, c.slug, COUNT(p.id) AS product_count FROM product_categories c LEFT JOIN products p ON p.category_id = c.id AND p.status IN (\'active\', \'coming_soon\') WHERE c.slug IN (:gift, :body, :sets) GROUP BY c.id, c.name, c.slug ORDER BY c.display_order');
$categoryQuery->execute(['gift' => 'gift-sets', 'body' => 'body-care', 'sets' => 'bakhoor-sets']);
$upcomingCategories = $categoryQuery->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <title>CRM Dashboard | Fragrance Flair</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
  <link rel="stylesheet" href="assets/admin.css">
</head>
<body class="admin-dashboard-page">
  <nav class="navbar navbar-expand-lg admin-topbar"><div class="container-fluid px-lg-5"><a class="admin-wordmark" href="index.php">FRAGRANCE <strong>FLAIR</strong> <span>CRM</span></a><div class="d-flex align-items-center gap-3"><span class="text-light small"><?= h($admin['name']) ?></span><form method="post" action="logout.php"><?= csrf_field() ?><button class="btn btn-sm btn-outline-light" type="submit">Sign out</button></form></div></div></nav>
  <main class="container-fluid px-lg-5 py-4">
    <div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4"><div><p class="admin-kicker mb-1">CUSTOMER RELATIONSHIP MANAGEMENT</p><h1 class="h2 mb-1">Dashboard</h1><p class="text-secondary mb-0">Welcome, <?= h($admin['name']) ?>. Here is the current CRM overview.</p></div><span class="badge text-bg-light">Phase 2 foundation</span></div>
    <section aria-label="CRM overview metrics" class="row g-3 mb-4">
      <?php foreach ($metrics as $metric): ?><div class="col-12 col-sm-6 col-xl-3"><article class="card metric-card h-100"><div class="card-body d-flex justify-content-between align-items-start"><div><p class="text-secondary small mb-2"><?= h($metric['label']) ?></p><p class="display-6 fw-semibold mb-0"><?= number_format($metric['value']) ?></p></div><span class="metric-icon"><i class="bi <?= h($metric['icon']) ?>" aria-hidden="true"></i></span></div></article></div><?php endforeach; ?>
    </section>
    <div class="row g-3">
      <section class="col-12 col-xl-7" aria-labelledby="collections-title"><div class="card h-100"><div class="card-body"><p class="admin-kicker mb-1">STOREFRONT CATALOGUE</p><div class="d-flex justify-content-between align-items-start gap-3"><h2 class="h5" id="collections-title">Collections ready for admin products</h2><a class="btn btn-sm btn-dark" href="products.php">Manage products</a></div><p class="text-secondary">Edit active collections and add future Gift Sets, Bakhoor Sets, and Body Care products from the database.</p><div class="list-group list-group-flush"><?php foreach ($upcomingCategories as $category): ?><div class="list-group-item px-0 d-flex justify-content-between align-items-center"><span><?= h($category['name']) ?></span><span class="badge rounded-pill text-bg-light"><?= number_format((int) $category['product_count']) ?> products</span></div><?php endforeach; ?></div></div></div></section>
      <section class="col-12 col-xl-5" aria-labelledby="next-title"><div class="card h-100"><div class="card-body"><p class="admin-kicker mb-1">NEXT CRM MODULES</p><h2 class="h5" id="next-title">Foundation is connected</h2><ul class="mb-0 text-secondary"><li>Published catalogue products now drive the public product cards and detail pages.</li><li>Customer, interaction and follow-up tables are ready for the next phase.</li><li>Product create, edit, publish and archive actions are available in Product Catalogue.</li></ul></div></div></section>
    </div>
  </main>
</body>
</html>
