<?php
/** Protected CRM landing page; the dashboard counts provide a safe first connection check. */
declare(strict_types=1);
require_once __DIR__ . '/../backend/includes/bootstrap.php';
require_once __DIR__ . '/../backend/includes/product_performance.php';
$admin = require_admin();
$canManageCatalogue = in_array($admin['role'], ['admin', 'manager'], true);
$isOwnerAdmin = $admin['role'] === 'admin';

// Use fixed table queries so no request value can become an SQL table or column name.
$metrics = $canManageCatalogue ? [
    ['label' => 'Customers', 'sql' => 'SELECT COUNT(*) FROM customers', 'icon' => 'bi-people'],
    ['label' => 'Catalogue products', 'sql' => "SELECT COUNT(*) FROM products WHERE status IN ('active','coming_soon')", 'icon' => 'bi-droplet'],
    ['label' => 'Open follow-ups', 'sql' => "SELECT COUNT(*) FROM follow_ups WHERE status = 'pending'", 'icon' => 'bi-calendar-check'],
    ['label' => 'New enquiries', 'sql' => "SELECT COUNT(*) FROM inquiries WHERE status = 'new'", 'icon' => 'bi-chat-left-text'],
 ] : [
    ['label' => 'My open orders', 'sql' => "SELECT COUNT(*) FROM orders WHERE assigned_to=:staff AND order_status NOT IN ('delivered','cancelled')", 'icon' => 'bi-bag-check'],
    ['label' => 'My active enquiries', 'sql' => "SELECT COUNT(*) FROM inquiries WHERE assigned_to=:staff AND status IN ('new','in_progress')", 'icon' => 'bi-chat-left-text'],
    ['label' => 'Enquiries awaiting my first response', 'sql' => "SELECT COUNT(*) FROM inquiries WHERE assigned_to=:staff AND status IN ('new','in_progress') AND last_responded_at IS NULL", 'icon' => 'bi-hourglass-split'],
    ['label' => 'My logged responses', 'sql' => "SELECT COUNT(*) FROM inquiry_responses WHERE admin_user_id=:staff", 'icon' => 'bi-chat-square-text'],
];
foreach ($metrics as &$metric) {
    $statement = db()->prepare($metric['sql']);
    $statement->execute($canManageCatalogue ? [] : ['staff' => $admin['id']]);
    $metric['value'] = (int) $statement->fetchColumn();
}
unset($metric);

// Activity summaries use the same role boundaries as the order and enquiry workspace.
$activityScope = $canManageCatalogue ? '' : ' AND admin_user_id=:staff_id';
$followupScope = $canManageCatalogue ? '' : ' AND assigned_to=:staff_id';
$activityParams = $canManageCatalogue ? [] : ['staff_id' => $admin['id']];
$activityMetrics = [
    ['label' => 'Interactions this week', 'sql' => 'SELECT COUNT(*) FROM interactions WHERE occurred_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)' . $activityScope, 'icon' => 'bi-chat-dots'],
    ['label' => 'Overdue follow-ups', 'sql' => "SELECT COUNT(*) FROM follow_ups WHERE status='pending' AND due_at < NOW()" . $followupScope, 'icon' => 'bi-alarm'],
    ['label' => 'Follow-ups due in 7 days', 'sql' => "SELECT COUNT(*) FROM follow_ups WHERE status='pending' AND due_at >= NOW() AND due_at < DATE_ADD(NOW(), INTERVAL 7 DAY)" . $followupScope, 'icon' => 'bi-calendar-week'],
];
foreach ($activityMetrics as &$metric) {
    $statement = db()->prepare($metric['sql']);
    $statement->execute($activityParams);
    $metric['value'] = (int) $statement->fetchColumn();
}
unset($metric);

$recentActivitySql = 'SELECT i.interaction_type, i.subject, i.occurred_at, c.first_name, c.last_name FROM interactions i INNER JOIN customers c ON c.id=i.customer_id WHERE 1=1' . ($canManageCatalogue ? '' : ' AND i.admin_user_id=:staff_id') . ' ORDER BY i.occurred_at DESC, i.id DESC LIMIT 5';
$recentActivity = db()->prepare($recentActivitySql);
$recentActivity->execute($activityParams);
$recentInteractions = $recentActivity->fetchAll();

$dueFollowupsSql = "SELECT f.title, f.due_at, f.status, c.first_name, c.last_name FROM follow_ups f INNER JOIN customers c ON c.id=f.customer_id WHERE f.status='pending' AND f.due_at < DATE_ADD(NOW(), INTERVAL 7 DAY)" . $followupScope . ' ORDER BY f.due_at ASC LIMIT 5';
$dueFollowupsQuery = db()->prepare($dueFollowupsSql);
$dueFollowupsQuery->execute($activityParams);
$dueFollowups = $dueFollowupsQuery->fetchAll();

// Product demand belongs to the admin/manager workspace; staff see only assigned customer work.
$productPerformance = $canManageCatalogue ? product_performance_summary(db()) : null;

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
  <?php require __DIR__ . '/partials/sidebar.php'; ?>
  <main class="container-fluid px-lg-5 py-4">
    <div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4"><div><p class="admin-kicker mb-1">CUSTOMER RELATIONSHIP MANAGEMENT</p><h1 class="h2 mb-1">Dashboard</h1><p class="text-secondary mb-0">Welcome, <?= h($admin['name']) ?>. Here is the current CRM overview.</p></div><span class="badge text-bg-light">Customer activity</span></div>
    <section aria-label="CRM overview metrics" class="row g-3 mb-4">
      <?php foreach ($metrics as $metric): ?><div class="col-12 col-sm-6 col-xl-3"><article class="card metric-card h-100"><div class="card-body d-flex justify-content-between align-items-start"><div><p class="text-secondary small mb-2"><?= h($metric['label']) ?></p><p class="display-6 fw-semibold mb-0"><?= number_format($metric['value']) ?></p></div><span class="metric-icon"><i class="bi <?= h($metric['icon']) ?>" aria-hidden="true"></i></span></div></article></div><?php endforeach; ?>
    </section>
    <!-- Current CRM activity is summarized before the deeper queue and catalogue links. -->
    <section aria-labelledby="activity-summary-title" class="mb-4">
      <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3"><div><p class="admin-kicker mb-1">CUSTOMER FOLLOW-THROUGH</p><h2 class="h5 mb-0" id="activity-summary-title">Activity summary</h2></div><a class="btn btn-sm btn-outline-dark" href="activity.php">Open customer activity</a></div>
      <div class="row g-3 mb-3"><?php foreach ($activityMetrics as $metric): ?><div class="col-12 col-sm-6 col-xl-4"><article class="card metric-card h-100"><div class="card-body d-flex justify-content-between align-items-start"><div><p class="text-secondary small mb-2"><?= h($metric['label']) ?></p><p class="h2 fw-semibold mb-0"><?= number_format($metric['value']) ?></p></div><span class="metric-icon"><i class="bi <?= h($metric['icon']) ?>" aria-hidden="true"></i></span></div></article></div><?php endforeach; ?></div>
      <div class="row g-3"><section class="col-12 col-xl-6" aria-labelledby="recent-interactions-title"><div class="card h-100"><div class="card-body"><h3 class="h6" id="recent-interactions-title">Recent conversations</h3><?php if ($recentInteractions): ?><div class="list-group list-group-flush"><?php foreach ($recentInteractions as $interaction): ?><div class="list-group-item px-0"><div class="d-flex justify-content-between gap-2"><strong><?= h($interaction['first_name'] . ' ' . $interaction['last_name']) ?></strong><span class="small text-secondary text-nowrap"><?= h($interaction['occurred_at']) ?></span></div><div class="small text-secondary"><?= h(ucwords(str_replace('_', ' ', $interaction['interaction_type']))) ?> · <?= h($interaction['subject']) ?></div></div><?php endforeach; ?></div><?php else: ?><p class="text-secondary small mb-0">No customer conversations have been logged yet.</p><?php endif; ?></div></div></section>
        <section class="col-12 col-xl-6" aria-labelledby="due-followups-title"><div class="card h-100"><div class="card-body"><h3 class="h6" id="due-followups-title">Overdue and upcoming follow-ups</h3><?php if ($dueFollowups): ?><div class="list-group list-group-flush"><?php foreach ($dueFollowups as $followup): $isOverdue = strtotime((string) $followup['due_at']) < time(); ?><div class="list-group-item px-0"><div class="d-flex justify-content-between gap-2"><strong><?= h($followup['title']) ?></strong><span class="badge <?= $isOverdue ? 'text-bg-danger' : 'text-bg-light' ?>"><?= $isOverdue ? 'Overdue' : 'Upcoming' ?></span></div><div class="small text-secondary"><?= h($followup['first_name'] . ' ' . $followup['last_name']) ?> · <?= h($followup['due_at']) ?></div></div><?php endforeach; ?></div><?php else: ?><p class="text-secondary small mb-0">No pending follow-ups are due in the next 7 days.</p><?php endif; ?></div></div></section></div>
    </section>
    <?php if ($productPerformance): ?>
    <!-- Product demand gives the catalogue team a quick restock and review signal. -->
    <section aria-labelledby="product-performance-title" class="mb-4">
      <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3"><div><p class="admin-kicker mb-1">CATALOGUE DEMAND</p><h2 class="h5 mb-0" id="product-performance-title">Product performance</h2></div><a class="btn btn-sm btn-outline-dark" href="product-performance.php">Open product performance</a></div>
      <p class="small text-secondary">Order quantities include non-cancelled requests. Payment is disabled, so these are demand signals rather than paid sales.</p>
      <div class="row g-3 mb-3"><div class="col-12 col-sm-6 col-xl-4"><article class="card metric-card h-100"><div class="card-body"><p class="text-secondary small mb-2">Non-cancelled order units</p><p class="h2 fw-semibold mb-0"><?= number_format($productPerformance['order_units']) ?></p></div></article></div><div class="col-12 col-sm-6 col-xl-4"><article class="card metric-card h-100"><div class="card-body"><p class="text-secondary small mb-2">Products with no orders in 90 days</p><p class="h2 fw-semibold mb-0"><?= number_format($productPerformance['underperforming_count']) ?></p></div></article></div><div class="col-12 col-sm-6 col-xl-4"><article class="card metric-card h-100"><div class="card-body"><p class="text-secondary small mb-2">Marked out of stock</p><p class="h2 fw-semibold mb-0"><?= number_format($productPerformance['out_of_stock_count']) ?></p></div></article></div></div>
      <div class="card"><div class="card-body"><h3 class="h6">Most ordered products</h3><?php if ($productPerformance['best_sellers']): ?><div class="list-group list-group-flush"><?php foreach (array_slice($productPerformance['best_sellers'], 0, 3) as $product): ?><div class="list-group-item px-0 d-flex flex-wrap justify-content-between gap-2"><strong><?= h($product['name']) ?></strong><span class="small text-secondary"><?= number_format((int) $product['order_units']) ?> units across <?= number_format((int) $product['order_count']) ?> non-cancelled orders</span></div><?php endforeach; ?></div><?php else: ?><p class="text-secondary small mb-0">No non-cancelled orders are recorded yet.</p><?php endif; ?></div></div>
    </section>
    <?php endif; ?>
    <div class="row g-3">
      <section class="col-12 col-xl-7" aria-labelledby="collections-title"><div class="card h-100"><div class="card-body"><p class="admin-kicker mb-1"><?= $canManageCatalogue?'STOREFRONT CATALOGUE':'MY WORK QUEUE' ?></p><h2 class="h5" id="collections-title"><?= $canManageCatalogue?'Collections ready for admin products':'Your assigned customer work' ?></h2><p class="text-secondary"><?= $canManageCatalogue ? 'Manage incoming orders and customer enquiries, view team activity, and update products.' : 'Open your assigned orders to update fulfilment status, or respond to assigned customer enquiries and complaints.' ?></p><div class="d-flex flex-wrap gap-2"><a class="btn btn-dark" href="orders.php"><?= $canManageCatalogue?'Open order queue':'View my orders' ?></a><a class="btn btn-outline-dark" href="inquiries.php"><?= $canManageCatalogue?'Open enquiry inbox':'View my enquiries' ?></a><?php if($canManageCatalogue):?><a class="btn btn-outline-dark" href="performance.php">View staff performance</a><?php endif;?></div><?php if($canManageCatalogue):?><div class="list-group list-group-flush mt-3"><?php foreach ($upcomingCategories as $category): ?><div class="list-group-item px-0 d-flex justify-content-between align-items-center"><span><?= h($category['name']) ?></span><span class="badge rounded-pill text-bg-light"><?= number_format((int) $category['product_count']) ?> products</span></div><?php endforeach; ?></div><?php endif;?></div></div></section>
      <section class="col-12 col-xl-5" aria-labelledby="next-title"><div class="card h-100"><div class="card-body"><p class="admin-kicker mb-1">CRM WORKSPACE</p><h2 class="h5" id="next-title">Customer records connected</h2><ul class="mb-0 text-secondary"><li>Customer profiles keep contact details, categories and fragrance interests together.</li><li>Conversation history and follow-up tasks keep the next customer contact visible.</li><li>Published products continue to power the public catalogue and product pages.</li></ul></div></div></section>
    </div>
  </main></div>
</body>
</html>
