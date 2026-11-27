<?php
/** Add separate product/delivery payment states and transaction storage. Safe to rerun. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../config/database.php';

$pdo = db();
$columnExists = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=:table_name AND COLUMN_NAME=:column_name');
$columnExists->execute(['table_name' => 'orders', 'column_name' => 'payment_status']);
if ((int) $columnExists->fetchColumn() === 0) throw new RuntimeException('orders.payment_status is missing; apply the order migrations first.');

$productPaymentStatusAdded = false;
$columnExists->execute(['table_name' => 'orders', 'column_name' => 'product_payment_status']);
if ((int) $columnExists->fetchColumn() === 0) {
    $pdo->exec("ALTER TABLE orders ADD COLUMN product_payment_status ENUM('unpaid','pending','paid','failed','refunded') NOT NULL DEFAULT 'unpaid' AFTER payment_status");
    $productPaymentStatusAdded = true;
}
$columnExists->execute(['table_name' => 'orders', 'column_name' => 'delivery_payment_status']);
if ((int) $columnExists->fetchColumn() === 0) {
    $pdo->exec("ALTER TABLE orders ADD COLUMN delivery_payment_status ENUM('not_confirmed','pending','paid','failed','refunded') NOT NULL DEFAULT 'not_confirmed' AFTER product_payment_status");
}

// Preserve legacy known payment states while ensuring historical quote requests stay unpaid.
if ($productPaymentStatusAdded) {
    $pdo->exec("UPDATE orders SET product_payment_status=CASE WHEN order_status='quote_requested' THEN 'unpaid' ELSE payment_status END");
}

$pdo->exec(file_get_contents(__DIR__ . '/../schema/005_paystack_product_payments.sql'));
$columns = $pdo->query('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME="payment_transactions"')->fetchAll(PDO::FETCH_COLUMN);
$indexes = $pdo->query('SELECT INDEX_NAME,SEQ_IN_INDEX,COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME="payment_transactions" ORDER BY INDEX_NAME,SEQ_IN_INDEX')->fetchAll();
$indexColumns = [];
foreach ($indexes as $index) $indexColumns[$index['INDEX_NAME']][] = $index['COLUMN_NAME'];

// Fail closed on an unexpected partial table instead of silently accepting weak uniqueness.
foreach ([
    'uq_payment_transactions_reference' => ['reference'],
    'uq_payment_transactions_provider_id' => ['provider', 'provider_transaction_id'],
] as $name => $expectedColumns) {
    if (($indexColumns[$name] ?? null) !== $expectedColumns) {
        throw new RuntimeException('Payment transaction uniqueness is incomplete; inspect the table before retrying the migration.');
    }
}
foreach (['order_id','customer_id','payment_type','provider','mode','reference','amount_kobo','currency','status','provider_transaction_id','authorization_url','failure_reason','verified_at','created_at','updated_at'] as $required) {
    if (!in_array($required, $columns, true)) throw new RuntimeException('The payment transaction table is incomplete; inspect it before retrying the migration.');
}

fwrite(STDOUT, "Paystack test-mode payment schema is ready. Existing orders were preserved; historical quote requests remain unpaid.\n");
