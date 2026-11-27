<?php
/** Database-backed report test. All synthetic rows live in one transaction and are rolled back. */
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/sales_analytics.php';

$config = ff_config();
if (!in_array($config['app']['environment'], ['local', 'test'], true)) throw new RuntimeException('Refusing analytics fixtures outside local/test mode.');
$pdo = db();
$databaseName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
if ($databaseName !== 'fragrance_flair_crm') throw new RuntimeException('Refusing to run fixtures outside the expected local database.');
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$basePeriod = sales_analytics_period('this_month');
$fixedNow = new DateTimeImmutable('2026-11-27 13:30:00', new DateTimeZone('Africa/Lagos'));
$period3 = sales_analytics_period('last_3_months', $fixedNow);
$period6 = sales_analytics_period('last_6_months', $fixedNow);
$period9 = sales_analytics_period('last_9_months', $fixedNow);
$periodYear = sales_analytics_period('this_year', $fixedNow);
$assert($period3['start']->format('Y-m-d') === '2026-09-01', 'Last 3 months must include the current month and two prior months.');
$assert($period6['start']->format('Y-m-d') === '2026-06-01', 'Last 6 months boundary is incorrect.');
$assert($period9['start']->format('Y-m-d') === '2026-03-01', 'Last 9 months boundary is incorrect.');
$assert($periodYear['start']->format('Y-m-d') === '2026-01-01', 'This Year boundary is incorrect.');
$assert($period3['end_exclusive']->format('s') === '01', 'Exclusive end must include the current reporting second.');
$assert(sales_analytics_can_view(['role'=>'admin']) && sales_analytics_can_view(['role'=>'manager']) && !sales_analytics_can_view(['role'=>'staff']), 'Role policy is incorrect.');
$assert(sales_analytics_csv_cell('=SUM(A1:A2)') === "'=SUM(A1:A2)", 'CSV formula injection was not neutralized.');
$assert(sales_analytics_safe_image('../private.php') === null && sales_analytics_safe_image('img/product.webp') === 'img/product.webp', 'Image path allowlist failed.');

$pdo->beginTransaction();
try {
    $customer = $pdo->prepare("INSERT INTO customers (first_name,last_name,email,phone,source) VALUES ('Analytics','Fixture',:email,'08000000000','test')");
    $email = 'analytics-fixture-' . bin2hex(random_bytes(5)) . '@example.invalid';
    $customer->execute(['email'=>$email]);
    $customerId = (int) $pdo->lastInsertId();

    $insertOrder = $pdo->prepare("INSERT INTO orders (order_number,customer_id,contact_name,contact_email,contact_phone,shipping_address_line1,shipping_city,shipping_state_region,subtotal,discount_amount,delivery_fee,total_amount,currency,order_status,payment_status,product_payment_status,delivery_payment_status,payment_reference,created_at) VALUES (:number,:customer,'Analytics Fixture',:email,'08000000000','Test address','Lagos','Lagos',:subtotal,:discount,:delivery,:total,'NGN',:order_status,:payment_status,:product_status,:delivery_status,:reference,NOW())");
    $insertItem = $pdo->prepare('INSERT INTO order_items (order_id,product_id,product_name_snapshot,product_slug_snapshot,category_slug_snapshot,size_snapshot,image_path_snapshot,unit_price,quantity,line_total) VALUES (:order_id,NULL,:name,:slug,:category,NULL,NULL,:price,:quantity,:line_total)');
    $insertPayment = $pdo->prepare("INSERT INTO payment_transactions (order_id,customer_id,payment_type,provider,mode,reference,amount_kobo,currency,status,verified_at) VALUES (:order_id,:customer,'product','paystack',:mode,:reference,:amount,'NGN',:payment_state,:verified_at)");
    $insertOrder->execute(['number'=>'FF-AN-' . strtoupper(bin2hex(random_bytes(4))),'customer'=>$customerId,'email'=>$email,'subtotal'=>'100.00','discount'=>'20.00','delivery'=>'30.00','total'=>'130.00','order_status'=>'processing','payment_status'=>'paid','product_status'=>'paid','delivery_status'=>'paid','reference'=>'AN-VERIFIED-' . bin2hex(random_bytes(4))]);
    $paidOrderId = (int) $pdo->lastInsertId();
    $insertItem->execute(['order_id'=>$paidOrderId,'name'=>'Fixture Rose','slug'=>'analytics-fixture-rose','category'=>'fine-perfumes','price'=>'50.00','quantity'=>1,'line_total'=>'50.00']);
    $insertItem->execute(['order_id'=>$paidOrderId,'name'=>'Fixture Oud','slug'=>'analytics-fixture-oud','category'=>'bakhoor','price'=>'70.00','quantity'=>1,'line_total'=>'70.00']);
    $insertPayment->execute(['order_id'=>$paidOrderId,'customer'=>$customerId,'mode'=>'live','reference'=>$pdo->query('SELECT payment_reference FROM orders WHERE id=' . $paidOrderId)->fetchColumn(),'amount'=>10000,'payment_state'=>'success','verified_at'=>$pdo->query('SELECT NOW()')->fetchColumn()]);
    $duplicateRejected = false;
    try {
        $insertPayment->execute(['order_id'=>$paidOrderId,'customer'=>$customerId,'mode'=>'live','reference'=>$pdo->query('SELECT payment_reference FROM orders WHERE id=' . $paidOrderId)->fetchColumn(),'amount'=>10000,'payment_state'=>'success','verified_at'=>$pdo->query('SELECT NOW()')->fetchColumn()]);
    } catch (PDOException) { $duplicateRejected = true; }
    $assert($duplicateRejected, 'Unique payment reference did not prevent a duplicate ledger entry.');
    $deliveryConfirm = $pdo->prepare("INSERT INTO order_delivery_payment_confirmations (order_id,amount,currency,confirmed_by,confirmed_at_utc) VALUES (:order_id,30,'NGN',NULL,UTC_TIMESTAMP())");
    $deliveryConfirm->execute(['order_id'=>$paidOrderId]);

    // Unpaid, failed, test-mode, and cancelled transactions must not enter product revenue.
    foreach ([
        ['unpaid','unpaid','pending','live','pending'],
        ['paid','paid','failed','live','failed'],
        ['paid','paid','success','test','success'],
        ['paid','paid','success','live','cancelled'],
    ] as [$paymentStatus,$productStatus,$ledgerState,$mode,$orderStatus]) {
        $reference = 'AN-EXCLUDED-' . bin2hex(random_bytes(5));
        $insertOrder->execute(['number'=>'FF-AN-' . strtoupper(bin2hex(random_bytes(4))),'customer'=>$customerId,'email'=>$email,'subtotal'=>'25.00','discount'=>'0.00','delivery'=>null,'total'=>null,'order_status'=>$orderStatus,'payment_status'=>$paymentStatus,'product_status'=>$productStatus,'delivery_status'=>'not_confirmed','reference'=>$reference]);
        $excludedOrderId = (int) $pdo->lastInsertId();
        $insertPayment->execute(['order_id'=>$excludedOrderId,'customer'=>$customerId,'mode'=>$mode,'reference'=>$reference,'amount'=>2500,'payment_state'=>$ledgerState,'verified_at'=>$pdo->query('SELECT NOW()')->fetchColumn()]);
    }

    $params = sales_analytics_time_params($pdo, $basePeriod);
    $summary = sales_analytics_summary($pdo, $params);
    $assert((int)$summary['paid_orders'] === 1 && (float)$summary['gross_product_revenue'] === 100.0, 'Verified live product revenue did not filter excluded order states correctly: ' . json_encode([$summary,$params]));
    $assert((float)$summary['average_order_value'] === 100.0, 'Average order value must use verified product sales only.');
    $assert((float)$summary['delivery_fees_collected'] === 30.0, 'Delivery collection was not reported separately from product revenue.');
    $rows = sales_analytics_product_rows($pdo, $params);
    $assert(count($rows) === 2, 'Multiple saved order items were not allocated separately.');
    $attributed = array_sum(array_map(static fn(array $row): int => (int)$row['revenue_kobo'], $rows));
    $units = array_sum(array_map(static fn(array $row): int => (int)$row['units_sold'], $rows));
    $assert($attributed === 10000 && $units === 2, 'Discounted product revenue or unit allocation is incorrect.');
    $unallocated = sales_analytics_unallocated($pdo, $params);
    $assert($unallocated['orders'] === 0, 'Valid snapshot items were marked unallocated.');
    $daily = sales_analytics_daily_revenue($pdo, $params);
    $assert(abs(array_sum($daily) - 100.0) < 0.005, 'Daily revenue aggregation did not match the verified ledger.');
    $monthly = sales_analytics_monthly($pdo, $params);
    $assert(abs(array_sum(array_column($monthly, 'revenue')) - 100.0) < 0.005 && abs(array_sum(array_column($monthly, 'delivery')) - 30.0) < 0.005, 'Monthly comparison totals are incorrect.');

    // Completed refund decisions have no amount ledger; they must be reported only as counts, not subtracted.
    $refund = $pdo->prepare("UPDATE orders SET refund_status='completed_verified',refund_verified_at=UTC_TIMESTAMP() WHERE id=:id");
    $refund->execute(['id'=>$paidOrderId]);
    $afterRefund = sales_analytics_summary($pdo, $params);
    $assert((float)$afterRefund['gross_product_revenue'] === 100.0 && (int)$afterRefund['recorded_refund_completions'] === 1, 'Refund status incorrectly reduced gross revenue or was not counted.');

    // A future-only interval is a valid empty report.
    $future = $period3;
    $future['start'] = $future['now']->modify('+10 years')->setTime(0,0,0);
    $future['end_exclusive'] = $future['start']->modify('+1 month');
    $emptyParams = sales_analytics_time_params($pdo, $future);
    $emptySummary = sales_analytics_summary($pdo, $emptyParams);
    $assert((int)$emptySummary['paid_orders'] === 0 && (float)$emptySummary['gross_product_revenue'] === 0.0, 'Empty reporting interval did not return zero totals.');
    echo "PASS: reporting periods, roles, CSV safety, local image paths and report boundaries.\n";
    echo "PASS: verified live product payments, multi-item allocation, discounts, exclusions, delivery separation and empty periods.\n";
    echo "PASS: refund completion is counted separately without inventing a refund amount or reducing gross.\n";
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
}
echo "All sales analytics tests passed; synthetic rows were rolled back.\n";
