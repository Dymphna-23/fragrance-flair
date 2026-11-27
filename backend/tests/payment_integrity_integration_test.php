<?php
/** Disposable database-level tests for monotonic product-payment state updates. No provider calls. */
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/payments.php';

$pdo = db();
if ((string) $pdo->query('SELECT DATABASE()')->fetchColumn() !== 'fragrance_flair_crm') throw new RuntimeException('Refusing integration tests outside fragrance_flair_crm.');
$run = strtoupper(bin2hex(random_bytes(5)));
$customerId = 0;
$orderIds = [];
$transactionIds = [];
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };

function payment_fixture_order(PDO $pdo, int $customerId, string $run, int $n, string $payment = 'unpaid', string $productPayment = 'unpaid'): int
{
    $q = $pdo->prepare("INSERT INTO orders (order_number,customer_id,contact_name,contact_phone,shipping_address_line1,shipping_city,shipping_state_region,subtotal,discount_amount,delivery_fee,total_amount,currency,order_status,payment_status,product_payment_status,delivery_payment_status,quote_accepted_at_utc) VALUES (:number,:customer,'Temp Payment Test','08000000000','1 Test Street','Lagos','Lagos',33000,0,NULL,NULL,'NGN','quote_requested',:payment,:product_payment,'not_confirmed',UTC_TIMESTAMP())");
    $q->execute(['number' => 'FF-PI-' . $run . '-' . $n, 'customer' => $customerId, 'payment' => $payment, 'product_payment' => $productPayment]);
    return (int) $pdo->lastInsertId();
}

function payment_fixture_transaction(PDO $pdo, int $orderId, int $customerId, string $run, int $n): int
{
    $q = $pdo->prepare("INSERT INTO payment_transactions (order_id,customer_id,payment_type,provider,mode,reference,amount_kobo,currency,status) VALUES (:order_id,:customer_id,'product','paystack','test',:reference,3300000,'NGN','pending')");
    $q->execute(['order_id' => $orderId, 'customer_id' => $customerId, 'reference' => 'FFP-PI-' . $run . '-' . $n]);
    return (int) $pdo->lastInsertId();
}

try {
    $email = 'payment-integrity-' . strtolower($run) . '@example.test';
    $q = $pdo->prepare("INSERT INTO customers (first_name,last_name,email,phone,source) VALUES ('Temp','Payment Test',:email,'08000000000','payment-integrity-test')");
    $q->execute(['email' => $email]);
    $customerId = (int) $pdo->lastInsertId();
    $q = $pdo->prepare('INSERT INTO customer_accounts (customer_id,email,password_hash,is_active) VALUES (:id,:email,:hash,1)');
    $q->execute(['id' => $customerId, 'email' => $email, 'hash' => password_hash('Temp-Only-Password-123!', PASSWORD_DEFAULT)]);

    $orderIds[] = $successOrder = payment_fixture_order($pdo, $customerId, $run, 1);
    $pdo->prepare('UPDATE orders SET delivery_fee=5000.00,total_amount=38000.00 WHERE id=:id')->execute(['id' => $successOrder]);
    $transactionIds[] = $successTransaction = payment_fixture_transaction($pdo, $successOrder, $customerId, $run, 1);
    $q = $pdo->prepare('SELECT * FROM payment_transactions WHERE id=:id'); $q->execute(['id' => $successTransaction]); $transaction = $q->fetch();
    record_product_payment($pdo, $transaction, 'success', '900001', null, true);
    record_product_payment($pdo, $transaction, 'pending', '900001', null, false);
    record_product_payment($pdo, $transaction, 'failed', '900001', 'Stale synthetic result.', true);
    record_product_payment($pdo, $transaction, 'success', '900001', null, true);
    $q = $pdo->prepare('SELECT t.status,t.verified_at,o.product_payment_status,o.payment_status,o.order_status,o.payment_review_status,o.delivery_payment_status,o.delivery_fee,o.total_amount,o.payment_reference,o.subtotal,o.currency,o.customer_id,o.id FROM payment_transactions t INNER JOIN orders o ON o.id=t.order_id WHERE t.id=:id');
    $q->execute(['id' => $successTransaction]); $paid = $q->fetch();
    $assert($paid['status'] === 'success' && $paid['verified_at'] !== null, 'A verified successful transaction must not downgrade after pending/failed retries.');
    $assert($paid['product_payment_status'] === 'paid' && $paid['payment_status'] === 'paid', 'A verified product payment leaves both compatibility payment states paid.');
    $assert($paid['order_status'] === 'quote_requested', 'A verified product payment does not automatically change the CRM order status.');
    $assert($paid['delivery_payment_status'] === 'not_confirmed' && $paid['delivery_fee'] === '5000.00' && $paid['total_amount'] === '38000.00', 'Product payment preserves a separately-priced delivery fee and does not mark delivery paid.');
    $assert(order_product_payment_is_verified($pdo, $paid), 'The transaction ledger recognizes the verified order payment.');
    fwrite(STDOUT, "PASS: verified success is monotonic; duplicate success is safe; delivery remains independent.\n");

    $orderIds[] = $legacyOrder = payment_fixture_order($pdo, $customerId, $run, 2, 'paid', 'paid');
    $legacy = ['id' => $legacyOrder, 'customer_id' => $customerId, 'subtotal' => '33000.00', 'currency' => 'NGN', 'payment_status' => 'paid', 'product_payment_status' => 'paid', 'payment_reference' => null];
    $assert(order_product_payment_is_verified($pdo, $legacy), 'A legacy paid order with no transaction-ledger entry remains compatible.');
    fwrite(STDOUT, "PASS: legacy paid order compatibility retained.\n");

    $orderIds[] = $lateOrder = payment_fixture_order($pdo, $customerId, $run, 5);
    $pdo->prepare('UPDATE orders SET quote_accepted_at_utc=UTC_TIMESTAMP()-INTERVAL 50 HOUR WHERE id=:id')->execute(['id' => $lateOrder]);
    $transactionIds[] = $lateTransaction = payment_fixture_transaction($pdo, $lateOrder, $customerId, $run, 5);
    $q = $pdo->prepare('SELECT * FROM payment_transactions WHERE id=:id'); $q->execute(['id' => $lateTransaction]); $latePayment = $q->fetch();
    record_product_payment($pdo, $latePayment, 'success', '900005', null, true, gmdate('Y-m-d H:i:s'));
    record_product_payment($pdo, $latePayment, 'success', '900005', null, true, gmdate('Y-m-d H:i:s'));
    $q = $pdo->prepare('SELECT payment_status,product_payment_status,order_status,payment_review_status,refund_status,delivery_payment_status,delivery_fee,total_amount FROM orders WHERE id=:id'); $q->execute(['id' => $lateOrder]); $lateState = $q->fetch();
    $q = $pdo->prepare("SELECT COUNT(*) FROM order_payment_review_audit WHERE order_id=:id AND action='opened'"); $q->execute(['id' => $lateOrder]); $reviewEvents = (int) $q->fetchColumn();
    $assert($lateState['payment_status'] === 'paid' && $lateState['product_payment_status'] === 'paid', 'Late verified payment remains recorded as paid.');
    $assert($lateState['payment_review_status'] === 'pending' && $lateState['refund_status'] === 'not_required' && $reviewEvents === 1, 'Late payment opens one audited manual review without implying a refund.');
    $assert($lateState['order_status'] === 'quote_requested' && $lateState['delivery_payment_status'] === 'not_confirmed' && $lateState['delivery_fee'] === null && $lateState['total_amount'] === null, 'Late product payment leaves CRM workflow and separate delivery state unchanged.');
    fwrite(STDOUT, "PASS: late verified payment remains paid and opens one manual review.\n");

    $orderIds[] = $failedOrder = payment_fixture_order($pdo, $customerId, $run, 3);
    $transactionIds[] = $failedTransaction = payment_fixture_transaction($pdo, $failedOrder, $customerId, $run, 3);
    $q = $pdo->prepare('SELECT * FROM payment_transactions WHERE id=:id'); $q->execute(['id' => $failedTransaction]);
    record_product_payment($pdo, $q->fetch(), 'failed', null, 'Synthetic provider failure.', true);
    $q = $pdo->prepare('SELECT o.payment_status,o.product_payment_status FROM orders o WHERE o.id=:id'); $q->execute(['id' => $failedOrder]); $failed = $q->fetch();
    $assert($failed['payment_status'] === 'failed' && $failed['product_payment_status'] === 'failed', 'A confirmed failed transaction does not mark the order paid.');
    fwrite(STDOUT, "PASS: failed payment stays unpaid.\n");

    $orderIds[] = $raceOrder = payment_fixture_order($pdo, $customerId, $run, 4);
    $transactionIds[] = $raceTransaction = payment_fixture_transaction($pdo, $raceOrder, $customerId, $run, 4);
    $jobs = [];
    foreach (['success','pending'] as $status) {
        $pipes = [];
        $process = proc_open('"' . PHP_BINARY . '" "' . __DIR__ . '/payment_state_race_worker.php"', [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes, dirname(__DIR__, 2));
        if (!is_resource($process)) throw new RuntimeException('Unable to start payment-state worker.');
        fwrite($pipes[0], json_encode(['transaction_id' => $raceTransaction, 'status' => $status], JSON_THROW_ON_ERROR) . "\n");
        $ready = trim((string) fgets($pipes[1]));
        if ($ready !== 'READY') throw new RuntimeException('Payment-state worker did not reach the concurrency barrier.');
        $jobs[] = ['process' => $process, 'pipes' => $pipes];
    }
    foreach ($jobs as $job) fwrite($job['pipes'][0], "GO\n");
    foreach ($jobs as $job) {
        fclose($job['pipes'][0]);
        $workerOutput = trim((string) stream_get_contents($job['pipes'][1]));
        $workerError = trim((string) stream_get_contents($job['pipes'][2]));
        fclose($job['pipes'][1]); fclose($job['pipes'][2]);
        $workerExit = proc_close($job['process']);
        $assert($workerExit === 0 && $workerOutput === 'DONE', 'Concurrent payment worker failed: ' . $workerError);
    }
    $q = $pdo->prepare('SELECT t.status,o.product_payment_status,o.payment_status FROM payment_transactions t INNER JOIN orders o ON o.id=t.order_id WHERE t.id=:id');
    $q->execute(['id' => $raceTransaction]); $race = $q->fetch();
    $assert($race['status'] === 'success' && $race['product_payment_status'] === 'paid' && $race['payment_status'] === 'paid', 'Concurrent stale pending result cannot downgrade a successful transaction.');
    fwrite(STDOUT, "PASS: concurrent success/pending updates remain consistent.\n");
} finally {
    if ($transactionIds) $pdo->exec('DELETE FROM payment_transactions WHERE id IN (' . implode(',', array_map('intval', $transactionIds)) . ')');
    if ($orderIds) {
        $ids = implode(',', array_map('intval', $orderIds));
        $pdo->exec("DELETE FROM order_payment_review_audit WHERE order_id IN ({$ids})");
        $pdo->exec("DELETE FROM order_items WHERE order_id IN ({$ids})");
        $pdo->exec("DELETE FROM orders WHERE id IN ({$ids})");
    }
    if ($customerId) {
        $pdo->prepare('DELETE FROM customer_accounts WHERE customer_id=:id')->execute(['id' => $customerId]);
        $pdo->prepare('DELETE FROM customers WHERE id=:id')->execute(['id' => $customerId]);
    }
}

fwrite(STDOUT, "All payment integrity integration tests passed; temporary data was removed.\n");
