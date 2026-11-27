<?php
/** Aggregated sales reporting from verified live product payments and saved order snapshots. */
declare(strict_types=1);

function sales_analytics_can_view(array $user): bool
{
    return in_array((string) ($user['role'] ?? ''), ['admin', 'manager'], true);
}

/** Reporting periods use the application's configured timezone and an exclusive end boundary. */
function sales_analytics_period(mixed $requested, ?DateTimeImmutable $now = null): array
{
    // Keep report boundaries explicit even when a CLI test or endpoint has not bootstrapped PHP's timezone.
    $timezone = new DateTimeZone('Africa/Lagos');
    $now = ($now ?? new DateTimeImmutable('now', $timezone))->setTimezone($timezone);
    $period = is_string($requested) ? $requested : '';
    $months = match ($period) {
        'last_3_months' => 3,
        'last_6_months' => 6,
        'last_9_months' => 9,
        default => null,
    };

    if ($period === 'this_year') {
        $start = $now->setDate((int) $now->format('Y'), 1, 1)->setTime(0, 0, 0);
        $label = 'This Year';
    } elseif ($months !== null) {
        // Includes the current month to date plus the previous N-1 calendar months.
        $start = $now->modify('first day of this month')->setTime(0, 0, 0)->modify('-' . ($months - 1) . ' months');
        $label = 'Last ' . $months . ' Months';
    } else {
        $period = 'this_month';
        $start = $now->modify('first day of this month')->setTime(0, 0, 0);
        $label = 'This Month';
    }

    return [
        'period' => $period,
        'key' => $period,
        'label' => $label,
        'timezone' => $timezone->getName(),
        'start' => $start,
        'end_exclusive' => $now->modify('+1 second'),
        'now' => $now,
    ];
}

/**
 * Convert application-local boundaries to the MariaDB session's wall-clock time.
 * payment_transactions.verified_at is DATETIME and the existing payment writer uses NOW().
 * The current database offset therefore has to be applied explicitly when comparing it.
 */
function sales_analytics_database_offset(PDO $pdo): string
{
    $difference = (string) $pdo->query('SELECT TIMEDIFF(NOW(), UTC_TIMESTAMP())')->fetchColumn();
    if (!preg_match('/^(-?)(\d{2}):(\d{2}):(\d{2})$/', $difference, $match)) {
        throw new RuntimeException('The database timezone offset could not be determined safely.');
    }
    $hours = (int) $match[2];
    $minutes = (int) $match[3];
    if ($hours > 14 || $minutes > 59) {
        throw new RuntimeException('The database timezone offset is outside the supported range.');
    }
    return ($match[1] === '-' ? '-' : '+') . sprintf('%02d:%02d', $hours, $minutes);
}

function sales_analytics_offset_seconds(string $offset): int
{
    if (!preg_match('/^([+-])(\d{2}):(\d{2})$/', $offset, $match)) {
        throw new InvalidArgumentException('A valid numeric timezone offset is required.');
    }
    $seconds = ((int) $match[2] * 3600) + ((int) $match[3] * 60);
    return $match[1] === '-' ? -$seconds : $seconds;
}

function sales_analytics_database_wall_time(DateTimeImmutable $localTime, string $databaseOffset): string
{
    $utc = $localTime->setTimezone(new DateTimeZone('UTC'));
    return $utc->modify(sprintf('%+d seconds', sales_analytics_offset_seconds($databaseOffset)))->format('Y-m-d H:i:s');
}

/** Build only server-validated time parameters; caller-supplied strings are never SQL fragments. */
function sales_analytics_time_params(PDO $pdo, array $period): array
{
    $databaseOffset = sales_analytics_database_offset($pdo);
    $appOffset = $period['now']->format('P');
    return [
        'period' => $period,
        'database_start' => sales_analytics_database_wall_time($period['start'], $databaseOffset),
        'database_end' => sales_analytics_database_wall_time($period['end_exclusive'], $databaseOffset),
        'utc_start' => $period['start']->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        'utc_end' => $period['end_exclusive']->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        'database_offset' => $databaseOffset,
        'app_offset' => $appOffset,
    ];
}

/** One authoritative ledger row per order: its saved order reference must match exactly. */
function sales_analytics_verified_orders_cte(): string
{
    return <<<'SQL'
verified_orders AS (
    SELECT o.id AS order_id, o.subtotal, o.discount_amount, o.currency,
           pt.amount_kobo, pt.verified_at
    FROM orders o
    INNER JOIN payment_transactions pt
      ON pt.order_id = o.id
     AND pt.customer_id = o.customer_id
     AND pt.reference = o.payment_reference
     AND pt.amount_kobo = ROUND(o.subtotal * 100)
     AND pt.currency = o.currency
    WHERE o.order_status <> 'cancelled'
      AND o.payment_status = 'paid'
      AND o.product_payment_status = 'paid'
      AND o.currency = 'NGN'
      AND pt.payment_type = 'product'
      AND pt.provider = 'paystack'
      AND pt.mode = 'live'
      AND pt.status = 'success'
      AND pt.verified_at IS NOT NULL
      AND pt.verified_at >= :database_start
      AND pt.verified_at < :database_end
)
SQL;
}

function sales_analytics_summary(PDO $pdo, array $params): array
{
    $sql = 'WITH ' . sales_analytics_verified_orders_cte() . ' SELECT COUNT(*) AS paid_orders, '
        . 'COALESCE(SUM(amount_kobo),0) AS gross_product_kobo FROM verified_orders';
    $statement = $pdo->prepare($sql);
    $statement->execute(['database_start' => $params['database_start'], 'database_end' => $params['database_end']]);
    $row = $statement->fetch(PDO::FETCH_ASSOC) ?: [];

    $delivery = $pdo->prepare(
        "SELECT COALESCE(SUM(c.amount),0) FROM order_delivery_payment_confirmations c "
        . "INNER JOIN orders o ON o.id=c.order_id "
        . "WHERE c.currency='NGN' AND o.order_status<>'cancelled' "
        . 'AND c.confirmed_at_utc>=:utc_start AND c.confirmed_at_utc<:utc_end'
    );
    $delivery->execute(['utc_start' => $params['utc_start'], 'utc_end' => $params['utc_end']]);

    $refunds = $pdo->prepare(
        "SELECT COUNT(*) FROM orders WHERE refund_status='completed_verified' "
        . 'AND refund_verified_at>=:utc_start AND refund_verified_at<:utc_end'
    );
    $refunds->execute(['utc_start' => $params['utc_start'], 'utc_end' => $params['utc_end']]);

    $grossKobo = (int) ($row['gross_product_kobo'] ?? 0);
    $orderCount = (int) ($row['paid_orders'] ?? 0);
    return [
        'gross_product_revenue' => $grossKobo / 100,
        'paid_orders' => $orderCount,
        'average_order_value' => $orderCount > 0 ? ($grossKobo / 100) / $orderCount : 0.0,
        'delivery_fees_collected' => (float) $delivery->fetchColumn(),
        'recorded_refund_completions' => (int) $refunds->fetchColumn(),
    ];
}

/**
 * Item-level revenue is allocated from each fully verified product subtotal in proportion
 * to saved line totals. Largest remainders receive residual cents so item revenue adds up
 * exactly to the order's saved discounted product payment.
 */
function sales_analytics_product_allocations_ctes(): string
{
    return sales_analytics_verified_orders_cte() . <<<'SQL'
,
item_weights AS (
    SELECT vo.order_id, vo.amount_kobo, vo.verified_at, oi.id AS item_id,
           oi.product_slug_snapshot, oi.product_name_snapshot, oi.category_slug_snapshot,
           oi.image_path_snapshot, oi.unit_price, oi.quantity,
           CAST(ROUND(oi.line_total * 100) AS UNSIGNED) AS item_cents,
           SUM(CAST(ROUND(oi.line_total * 100) AS UNSIGNED)) OVER (PARTITION BY vo.order_id) AS gross_item_cents,
           CAST(ROUND((vo.subtotal + vo.discount_amount) * 100) AS UNSIGNED) AS expected_item_cents,
           SUM(CASE WHEN CAST(ROUND(oi.unit_price * 100) AS UNSIGNED) * oi.quantity
                         <> CAST(ROUND(oi.line_total * 100) AS UNSIGNED) THEN 1 ELSE 0 END)
                OVER (PARTITION BY vo.order_id) AS invalid_item_count
    FROM verified_orders vo
    INNER JOIN order_items oi ON oi.order_id = vo.order_id
),
valid_item_weights AS (
    SELECT * FROM item_weights
    WHERE gross_item_cents > 0
      AND gross_item_cents = expected_item_cents
      AND invalid_item_count = 0
),
base_allocations AS (
    SELECT *,
           FLOOR(CAST(amount_kobo AS DECIMAL(30,0)) * item_cents / gross_item_cents) AS base_cents,
           MOD(CAST(amount_kobo AS DECIMAL(30,0)) * item_cents, gross_item_cents) AS remainder_numerator
    FROM valid_item_weights
),
ranked_allocations AS (
    SELECT *,
           ROW_NUMBER() OVER (PARTITION BY order_id ORDER BY remainder_numerator DESC, item_id ASC) AS remainder_rank,
           amount_kobo - SUM(base_cents) OVER (PARTITION BY order_id) AS remaining_cents
    FROM base_allocations
),
allocated_items AS (
    SELECT *, base_cents + CASE WHEN remainder_rank <= remaining_cents THEN 1 ELSE 0 END AS allocated_cents
    FROM ranked_allocations
)
SQL;
}

function sales_analytics_product_rows(PDO $pdo, array $params): array
{
    $sql = 'WITH ' . sales_analytics_product_allocations_ctes()
        . ' SELECT product_slug_snapshot, MAX(product_name_snapshot) AS product_name_snapshot, '
        . 'category_slug_snapshot, MAX(image_path_snapshot) AS image_path_snapshot, '
        . 'SUM(quantity) AS units_sold, SUM(allocated_cents) AS revenue_kobo, '
        . 'COUNT(DISTINCT order_id) AS order_count '
        . 'FROM allocated_items GROUP BY product_slug_snapshot, category_slug_snapshot';
    $statement = $pdo->prepare($sql);
    $statement->execute(['database_start' => $params['database_start'], 'database_end' => $params['database_end']]);
    return $statement->fetchAll(PDO::FETCH_ASSOC);
}

function sales_analytics_unallocated(PDO $pdo, array $params): array
{
    $sql = 'WITH ' . sales_analytics_verified_orders_cte() . <<<'SQL'
,
item_checks AS (
    SELECT vo.order_id,
           COUNT(oi.id) AS item_count,
           COALESCE(SUM(CAST(ROUND(oi.line_total * 100) AS UNSIGNED)),0) AS item_cents,
           COALESCE(SUM(CASE WHEN CAST(ROUND(oi.unit_price * 100) AS UNSIGNED) * oi.quantity
                                  <> CAST(ROUND(oi.line_total * 100) AS UNSIGNED) THEN 1 ELSE 0 END),0) AS invalid_items,
           MAX(CAST(ROUND((vo.subtotal + vo.discount_amount) * 100) AS UNSIGNED)) AS expected_cents
    FROM verified_orders vo
    LEFT JOIN order_items oi ON oi.order_id = vo.order_id
    GROUP BY vo.order_id
)
SELECT COUNT(*) AS unallocated_orders, COALESCE(SUM(vo.amount_kobo),0) AS unallocated_kobo
FROM verified_orders vo
INNER JOIN item_checks ic ON ic.order_id = vo.order_id
WHERE ic.item_count = 0 OR ic.item_cents <> ic.expected_cents OR ic.invalid_items <> 0
SQL;
    $statement = $pdo->prepare($sql);
    $statement->execute(['database_start' => $params['database_start'], 'database_end' => $params['database_end']]);
    $row = $statement->fetch(PDO::FETCH_ASSOC) ?: [];
    return ['orders' => (int) ($row['unallocated_orders'] ?? 0), 'revenue' => (int) ($row['unallocated_kobo'] ?? 0) / 100];
}

function sales_analytics_daily_revenue(PDO $pdo, array $params): array
{
    $sql = 'WITH ' . sales_analytics_verified_orders_cte()
        . " SELECT DATE(CONVERT_TZ(verified_at,:database_offset,:app_offset)) AS sales_date, "
        . 'SUM(amount_kobo) AS revenue_kobo FROM verified_orders GROUP BY sales_date ORDER BY sales_date';
    $statement = $pdo->prepare($sql);
    $statement->execute([
        'database_start' => $params['database_start'], 'database_end' => $params['database_end'],
        'database_offset' => $params['database_offset'], 'app_offset' => $params['app_offset'],
    ]);
    $daily = [];
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ($row['sales_date'] !== null) $daily[(string) $row['sales_date']] = (int) $row['revenue_kobo'] / 100;
    }
    return $daily;
}

function sales_analytics_monthly(PDO $pdo, array $params): array
{
    $sql = 'WITH ' . sales_analytics_verified_orders_cte()
        . " SELECT DATE_FORMAT(CONVERT_TZ(verified_at,:database_offset,:app_offset),'%Y-%m') AS month_key, "
        . 'COUNT(*) AS paid_orders, SUM(amount_kobo) AS revenue_kobo FROM verified_orders '
        . 'GROUP BY month_key ORDER BY month_key';
    $statement = $pdo->prepare($sql);
    $statement->execute([
        'database_start' => $params['database_start'], 'database_end' => $params['database_end'],
        'database_offset' => $params['database_offset'], 'app_offset' => $params['app_offset'],
    ]);
    $months = [];
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $months[(string) $row['month_key']] = ['revenue' => (int) $row['revenue_kobo'] / 100, 'orders' => (int) $row['paid_orders'], 'units' => 0, 'delivery' => 0.0];
    }

    $allocationSql = 'WITH ' . sales_analytics_product_allocations_ctes()
        . " SELECT DATE_FORMAT(CONVERT_TZ(verified_at,:database_offset,:app_offset),'%Y-%m') AS month_key, "
        . 'SUM(quantity) AS units FROM allocated_items GROUP BY month_key';
    $units = $pdo->prepare($allocationSql);
    $units->execute([
        'database_start' => $params['database_start'], 'database_end' => $params['database_end'],
        'database_offset' => $params['database_offset'], 'app_offset' => $params['app_offset'],
    ]);
    foreach ($units->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $months[(string) $row['month_key']]['units'] = (int) $row['units'];
    }

    $delivery = $pdo->prepare(
        "SELECT DATE_FORMAT(CONVERT_TZ(c.confirmed_at_utc,'+00:00',:app_offset),'%Y-%m') AS month_key, "
        . 'SUM(c.amount) AS delivery_total FROM order_delivery_payment_confirmations c '
        . "INNER JOIN orders o ON o.id=c.order_id WHERE c.currency='NGN' AND o.order_status<>'cancelled' "
        . 'AND c.confirmed_at_utc>=:utc_start AND c.confirmed_at_utc<:utc_end GROUP BY month_key'
    );
    $delivery->execute(['app_offset' => $params['app_offset'], 'utc_start' => $params['utc_start'], 'utc_end' => $params['utc_end']]);
    foreach ($delivery->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (!isset($months[(string) $row['month_key']])) $months[(string) $row['month_key']] = ['revenue' => 0.0, 'orders' => 0, 'units' => 0, 'delivery' => 0.0];
        $months[(string) $row['month_key']]['delivery'] = (float) $row['delivery_total'];
    }

    $startMonth = $params['period']['start']->modify('first day of this month')->setTime(0, 0, 0);
    $endMonth = $params['period']['now']->modify('first day of this month')->setTime(0, 0, 0);
    $complete = [];
    for ($cursor = $startMonth; $cursor <= $endMonth; $cursor = $cursor->modify('+1 month')) {
        $key = $cursor->format('Y-m');
        $complete[$key] = $months[$key] ?? ['revenue' => 0.0, 'orders' => 0, 'units' => 0, 'delivery' => 0.0];
    }
    return $complete;
}

function sales_analytics_period_range(array $period): array
{
    $startMonth = $period['start']->modify('first day of this month')->setTime(0, 0, 0);
    $endMonth = $period['now']->modify('first day of this month')->setTime(0, 0, 0);
    return [$startMonth, $endMonth];
}

function sales_analytics_catalogue_rows(PDO $pdo, array $salesRows, float $attributedRevenue): array
{
    $catalogue = $pdo->query(
        "SELECT p.slug,p.name,p.image_path,p.status,pc.slug AS category_slug,pc.name AS category_name "
        . 'FROM products p INNER JOIN product_categories pc ON pc.id=p.category_id'
    )->fetchAll(PDO::FETCH_ASSOC);
    $catalogueByKey = [];
    $imageBySlug = [];
    foreach ($catalogue as $product) {
        $imageBySlug[(string) $product['slug']] = $product['image_path'];
        if (in_array((string) $product['status'], ['active', 'archived'], true)) {
            $catalogueByKey[(string) $product['slug'] . '|' . (string) $product['category_slug']] = [
                'slug' => (string) $product['slug'], 'name' => (string) $product['name'],
                'category_slug' => (string) $product['category_slug'], 'category_name' => (string) $product['category_name'],
                'image_path' => $product['image_path'], 'status' => (string) $product['status'],
            ];
        }
    }

    $salesByKey = [];
    foreach ($salesRows as $row) {
        $slug = (string) $row['product_slug_snapshot'];
        $categorySlug = (string) $row['category_slug_snapshot'];
        $key = $slug . '|' . $categorySlug;
        $salesByKey[$key] = [
            'slug' => $slug, 'name' => (string) $row['product_name_snapshot'],
            'category_slug' => $categorySlug, 'category_name' => ucwords(str_replace(['-', '_'], ' ', $categorySlug)),
            'image_path' => $row['image_path_snapshot'] ?: ($imageBySlug[$slug] ?? null),
            'status' => $catalogueByKey[$key]['status'] ?? 'historical',
            'units_sold' => (int) $row['units_sold'],
            'revenue' => (int) $row['revenue_kobo'] / 100,
            'orders_containing' => (int) $row['order_count'],
        ];
        if (isset($catalogueByKey[$key])) $salesByKey[$key]['category_name'] = $catalogueByKey[$key]['category_name'];
    }

    $rows = [];
    foreach ($catalogueByKey as $key => $product) {
        $rows[] = $salesByKey[$key] ?? ($product + ['units_sold' => 0, 'revenue' => 0.0, 'orders_containing' => 0]);
    }
    foreach ($salesByKey as $key => $product) if (!isset($catalogueByKey[$key])) $rows[] = $product;

    foreach ($rows as &$row) {
        $row['revenue_share'] = $attributedRevenue > 0 ? ((float) $row['revenue'] / $attributedRevenue) * 100 : 0.0;
    }
    unset($row);
    return $rows;
}

function sales_analytics_sort_products(array $products, mixed $sort): array
{
    $sortKey = in_array($sort, ['revenue', 'units', 'lowest', 'name'], true) ? $sort : 'revenue';
    usort($products, static function (array $left, array $right) use ($sortKey): int {
        if ($sortKey === 'name') return strnatcasecmp((string) $left['name'], (string) $right['name']);
        if ($sortKey === 'units') return (int) $right['units_sold'] <=> (int) $left['units_sold'] ?: (float) $right['revenue'] <=> (float) $left['revenue'] ?: strnatcasecmp((string) $left['name'], (string) $right['name']);
        if ($sortKey === 'lowest') return (int) $left['units_sold'] <=> (int) $right['units_sold'] ?: (float) $left['revenue'] <=> (float) $right['revenue'] ?: strnatcasecmp((string) $left['name'], (string) $right['name']);
        return (float) $right['revenue'] <=> (float) $left['revenue'] ?: (int) $right['units_sold'] <=> (int) $left['units_sold'] ?: strnatcasecmp((string) $left['name'], (string) $right['name']);
    });
    return $products;
}

function sales_analytics_product_category_rows(array $products): array
{
    $categories = [];
    foreach ($products as $product) {
        $key = (string) $product['category_slug'];
        if (!isset($categories[$key])) $categories[$key] = ['name' => (string) $product['category_name'], 'revenue' => 0.0, 'units' => 0];
        $categories[$key]['revenue'] += (float) $product['revenue'];
        $categories[$key]['units'] += (int) $product['units_sold'];
    }
    uasort($categories, static fn(array $a, array $b): int => $b['revenue'] <=> $a['revenue'] ?: strnatcasecmp($a['name'], $b['name']));
    return $categories;
}

function sales_analytics_daily_series(array $daily, array $period): array
{
    $series = [];
    $endDay = $period['now']->setTime(0, 0, 0);
    for ($cursor = $period['start']->setTime(0, 0, 0); $cursor <= $endDay; $cursor = $cursor->modify('+1 day')) {
        $key = $cursor->format('Y-m-d');
        $series[] = ['key' => $key, 'label' => $cursor->format('j M'), 'revenue' => (float) ($daily[$key] ?? 0.0)];
    }
    return $series;
}

/** Return a relative local image path only; block schemes, absolute paths and traversal. */
function sales_analytics_safe_image(mixed $value): ?string
{
    if (!is_string($value) || $value === '' || str_starts_with($value, '/') || str_starts_with($value, '\\')) return null;
    $parts = parse_url($value);
    if (!is_array($parts) || isset($parts['scheme']) || isset($parts['host']) || !isset($parts['path'])) return null;
    $decodedPath = rawurldecode($parts['path']);
    if (str_contains($decodedPath, '..') || str_contains($decodedPath, '\\') || !str_starts_with($decodedPath, 'img/')) return null;
    return $value;
}

function sales_analytics_csv_cell(mixed $value): string
{
    $text = (string) $value;
    if (preg_match('/^[\s\x00-\x1f]*[=+@-]/u', $text)) $text = "'" . $text;
    return $text;
}

function sales_analytics_csv_download(string $filename, array $headers, array $rows): never
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) . '"');
    header('Cache-Control: no-store, private');
    $output = fopen('php://output', 'wb');
    if ($output === false) throw new RuntimeException('The CSV export could not be opened.');
    fwrite($output, "\xEF\xBB\xBF");
    fputcsv($output, array_map('sales_analytics_csv_cell', $headers));
    foreach ($rows as $row) fputcsv($output, array_map('sales_analytics_csv_cell', $row));
    fclose($output);
    exit;
}
