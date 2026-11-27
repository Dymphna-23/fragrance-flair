<?php
/** Temporary local HTTP/database coverage for customer-owned order history. */
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/payments.php';
if (!extension_loaded('curl')) throw new RuntimeException('The PHP cURL extension is required.');
$baseUrl = rtrim((string) (getenv('FF_ORDER_HISTORY_TEST_URL') ?: 'http://127.0.0.1:8012'), '/');
$pdo = db();
if ((string) $pdo->query('SELECT DATABASE()')->fetchColumn() !== 'fragrance_flair_crm') {
    throw new RuntimeException('Refusing order-history integration tests outside fragrance_flair_crm.');
}

$runId = bin2hex(random_bytes(6));
$password = 'Tmp-History-' . bin2hex(random_bytes(8));
$customers = [];
$orders = [];
$items = [];
$clients = [];

function history_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function history_request(array &$client, string $path, ?array $fields = null): array
{
    $handle = curl_init($GLOBALS['baseUrl'] . $path);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIE => (string) ($client['cookie'] ?? ''),
        CURLOPT_HEADERFUNCTION => static function ($curl, string $header) use (&$client): int {
            if (preg_match('/^Set-Cookie:\s*([^;]+)/i', $header, $match)) $client['cookie'] = $match[1];
            return strlen($header);
        },
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ]);
    if ($fields !== null) {
        curl_setopt($handle, CURLOPT_POST, true);
        curl_setopt($handle, CURLOPT_POSTFIELDS, http_build_query($fields));
    }
    $body = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $error = curl_error($handle);
    curl_close($handle);
    if (!is_string($body)) throw new RuntimeException('Local HTTP request failed: ' . $error);
    $json = json_decode($body, true);
    if (!is_array($json)) throw new RuntimeException('Endpoint returned non-JSON data (HTTP ' . $status . ').');
    return ['status' => $status, 'json' => $json];
}

function history_login(string $email, string $password): array
{
    $client = ['cookie' => ''];
    $session = history_request($client, '/backend/customer/session.php');
    history_assert($session['status'] === 200 && isset($session['json']['csrf_token']), 'Session bootstrap should provide a CSRF token.');
    $login = history_request($client, '/backend/customer/login.php', [
        'csrf_token' => $session['json']['csrf_token'], 'email' => $email, 'password' => $password,
    ]);
    history_assert($login['status'] === 200 && ($login['json']['ok'] ?? false), 'Temporary customer login should succeed.');
    return $client;
}

function history_account(PDO $pdo, string $runId, string $password, int $number): array
{
    $email = 'order-history-' . $runId . '-' . $number . '@example.test';
    $insert = $pdo->prepare("INSERT INTO customers (first_name,last_name,email,phone,source) VALUES ('Temporary','History',:email,:phone,'order-history-test')");
    $insert->execute(['email' => $email, 'phone' => '0800000' . str_pad((string) $number, 4, '0', STR_PAD_LEFT)]);
    $customerId = (int) $pdo->lastInsertId();
    $account = $pdo->prepare('INSERT INTO customer_accounts (customer_id,email,password_hash,is_active) VALUES (:customer_id,:email,:password_hash,1)');
    $account->execute(['customer_id' => $customerId, 'email' => $email, 'password_hash' => password_hash($password, PASSWORD_DEFAULT)]);
    return ['id' => $customerId, 'email' => $email];
}

function history_order(PDO $pdo, int $customerId, string $suffix, string $status, ?string $deliveryFee, ?string $total, ?string $acceptedAt = null): array
{
    $number = 'FF-HISTORY-' . strtoupper($suffix);
    $order = $pdo->prepare("INSERT INTO orders (order_number,customer_id,contact_name,contact_phone,shipping_address_line1,shipping_city,shipping_state_region,subtotal,currency,delivery_fee,total_amount,order_status) VALUES (:number,:customer_id,'Snapshot Customer','08011112222','10 Test Road','Lagos','Lagos',5000.00,'NGN',:delivery,:total,:status)");
    $order->execute(['number' => $number, 'customer_id' => $customerId, 'delivery' => $deliveryFee, 'total' => $total, 'status' => $status]);
    $id = (int) $pdo->lastInsertId();
    if ($acceptedAt !== null) $pdo->prepare('UPDATE orders SET quote_accepted_at_utc=:accepted_at WHERE id=:id')->execute(['accepted_at' => $acceptedAt, 'id' => $id]);
    return ['id' => $id, 'number' => $number];
}

try {
    $customers[] = history_account($pdo, $runId, $password, 1);
    $customers[] = history_account($pdo, $runId, $password, 2);
    $customers[] = history_account($pdo, $runId, $password, 3);
    $ownOrder = history_order($pdo, $customers[0]['id'], $runId . 'A', 'processing', null, null);
    $orders[] = $ownOrder['id'];
    $olderOrder = history_order($pdo, $customers[0]['id'], $runId . 'C', 'delivered', '1200.00', '6200.00');
    $orders[] = $olderOrder['id'];
    $pdo->prepare('UPDATE orders SET created_at=UTC_TIMESTAMP() - INTERVAL 1 DAY WHERE id=:id')->execute(['id' => $olderOrder['id']]);
    $eligibleOrder = history_order($pdo, $customers[0]['id'], $runId . 'D', 'processing', null, null, gmdate('Y-m-d H:i:s'));
    $orders[] = $eligibleOrder['id'];
    $pdo->prepare('UPDATE orders SET discount_amount=1000.00 WHERE id=:id')->execute(['id' => $eligibleOrder['id']]);
    // A confirmed delivery charge must not prevent paying the discounted product subtotal separately.
    $pdo->prepare('UPDATE orders SET delivery_fee=3000.00,total_amount=8000.00 WHERE id=:id')->execute(['id' => $eligibleOrder['id']]);
    $expiredOrder = history_order($pdo, $customers[0]['id'], $runId . 'E', 'quote_requested', null, null, gmdate('Y-m-d H:i:s', time() - 50 * 3600));
    $orders[] = $expiredOrder['id'];
    $statusOnlyOrder = history_order($pdo, $customers[0]['id'], $runId . 'F', 'pending_payment', null, null, gmdate('Y-m-d H:i:s'));
    $orders[] = $statusOnlyOrder['id'];
    $paidOrder = history_order($pdo, $customers[0]['id'], $runId . 'G', 'confirmed', null, null, gmdate('Y-m-d H:i:s'));
    $orders[] = $paidOrder['id'];
    $pdo->prepare("UPDATE orders SET payment_status='paid',product_payment_status='paid' WHERE id=:id")->execute(['id' => $paidOrder['id']]);
    $otherOrder = history_order($pdo, $customers[1]['id'], $runId . 'B', 'confirmed', '1200.00', '6200.00');
    $orders[] = $otherOrder['id'];

    $maliciousName = '<img src=x onerror=alert(1)>';
    $item = $pdo->prepare('INSERT INTO order_items (order_id,product_name_snapshot,product_slug_snapshot,category_slug_snapshot,size_snapshot,unit_price,quantity,line_total) VALUES (:order_id,:name,\'test-snapshot\',\'fine-perfumes\',\'50ml\',2500.00,2,5000.00)');
    $item->execute(['order_id' => $ownOrder['id'], 'name' => $maliciousName]);
    $items[] = (int) $pdo->lastInsertId();
    $eligibleItem = $pdo->prepare("INSERT INTO order_items (order_id,product_name_snapshot,product_slug_snapshot,category_slug_snapshot,size_snapshot,unit_price,quantity,line_total) VALUES (:order_id,'Eligible Test Product','eligible-test','fine-perfumes','50ml',6000.00,1,6000.00)");
    $eligibleItem->execute(['order_id' => $eligibleOrder['id']]);
    $items[] = (int) $pdo->lastInsertId();
    history_assert(order_product_amount_kobo($pdo, $eligibleOrder['id'], $customers[0]['id']) === 500000, 'The payable amount comes from the saved discounted product subtotal in kobo.');

    $owner = history_login($customers[0]['email'], $password);
    $other = history_login($customers[1]['email'], $password);
    $emptyCustomer = history_login($customers[2]['email'], $password);
    $clients = [$owner, $other, $emptyCustomer];
    $guest = ['cookie' => ''];

    $list = history_request($owner, '/backend/customer/orders.php');
    history_assert($list['status'] === 200 && count($list['json']['orders'] ?? []) === 6, 'An authenticated customer should see only their own orders.');
    $listed = array_values(array_filter($list['json']['orders'], static fn(array $order): bool => $order['order_number'] === $ownOrder['number']))[0];
    $newestFirst = true;
    for ($index = 1; $index < count($list['json']['orders']); $index++) {
        if (strcmp((string) $list['json']['orders'][$index - 1]['created_at'], (string) $list['json']['orders'][$index]['created_at']) < 0) $newestFirst = false;
    }
    history_assert($listed['order_status'] === 'processing' && $newestFirst, 'History should expose current statuses and sort newest first.');
    history_assert($listed['delivery_fee'] === null && $listed['total_amount'] === null, 'Unknown delivery fee and total must remain JSON null.');
    history_assert(!array_key_exists('customer_id', $listed), 'History must not expose the customer ID.');
    $eligible = array_values(array_filter($list['json']['orders'], static fn(array $order): bool => $order['order_number'] === $eligibleOrder['number']))[0];
    $expired = array_values(array_filter($list['json']['orders'], static fn(array $order): bool => $order['order_number'] === $expiredOrder['number']))[0];
    $statusOnly = array_values(array_filter($list['json']['orders'], static fn(array $order): bool => $order['order_number'] === $statusOnlyOrder['number']))[0];
    $paid = array_values(array_filter($list['json']['orders'], static fn(array $order): bool => $order['order_number'] === $paidOrder['number']))[0];
    history_assert($expired['can_pay'] === false && $expired['quotation_expired'] === true, 'An expired quotation never shows payment eligibility.');
    history_assert($eligible['payment_eligible'] === true && $eligible['delivery_fee'] === '3000.00' && $eligible['total_amount'] === '8000.00', 'A current unpaid product quote remains eligible after delivery is separately priced.');
    history_assert($statusOnly['can_pay'] === false && $statusOnly['product_payment_complete'] === false, 'Pending Payment status alone does not make a product payable or paid.');
    history_assert($paid['product_payment_complete'] === true && $paid['can_pay'] === false, 'An already-paid legacy order cannot be paid again.');
    if ($list['json']['online_payment_available'] ?? false) {
        history_assert($eligible['payment_eligible'] === true && $eligible['can_pay'] === true, 'An unpaid, valid, item-backed order is payable when test payment configuration is available.');
    } else {
        history_assert($eligible['payment_eligible'] === true && $eligible['can_pay'] === false && str_contains($eligible['payment_message'], 'not currently available'), 'Missing Paystack test configuration preserves a disabled Pay Now state and explains why it cannot be used.');
        $session = history_request($owner, '/backend/customer/session.php');
        $unavailable = history_request($owner, '/backend/customer/start_product_payment.php', ['csrf_token' => $session['json']['csrf_token'], 'order_id' => $eligibleOrder['id']]);
        history_assert($unavailable['status'] === 503 && ($unavailable['json']['code'] ?? '') === 'payment_unavailable', 'Missing test credentials prevent initialization without a provider request.');
    }
    $session = history_request($owner, '/backend/customer/session.php');
    $crossPayment = history_request($owner, '/backend/customer/start_product_payment.php', ['csrf_token' => $session['json']['csrf_token'], 'order_id' => $otherOrder['id']]);
    history_assert($crossPayment['status'] === 404, 'A customer cannot initialize payment for another customer\'s order.');

    $capturePath = tempnam(sys_get_temp_dir(), 'ff-paynow-');
    if ($capturePath === false) throw new RuntimeException('Could not allocate a temporary payment-stub capture file.');
    try {
        $workerCommand = '"' . PHP_BINARY . '" "' . __DIR__ . '/customer_pay_now_stub_worker.php"';
        $worker = proc_open($workerCommand, [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes, dirname(__DIR__, 2));
        if (!is_resource($worker)) throw new RuntimeException('Could not run the local Paystack transport-stub worker.');
        fwrite($pipes[0], json_encode(['customer_id' => $customers[0]['id'], 'email' => $customers[0]['email'], 'order_id' => $eligibleOrder['id'], 'capture_path' => $capturePath], JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $workerBody = (string) stream_get_contents($pipes[1]);
        $workerError = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        $workerExit = proc_close($worker);
        $initialized = json_decode($workerBody, true);
        $captured = json_decode((string) file_get_contents($capturePath), true);
        history_assert($workerExit === 0 && is_array($initialized) && ($initialized['ok'] ?? false) && ($captured['method'] ?? '') === 'POST' && ($captured['path'] ?? '') === 'transaction/initialize', 'Pay Now should call the existing initializer through the local transport stub. ' . $workerError);
        history_assert(($captured['payload']['amount'] ?? null) === 500000 && ($captured['payload']['currency'] ?? '') === 'NGN', 'The Paystack payload uses the saved product subtotal less the saved discount, in kobo.');
        history_assert(($captured['payload']['metadata']['order_id'] ?? null) === $eligibleOrder['id'] && ($captured['payload']['metadata']['customer_id'] ?? null) === $customers[0]['id'] && ($captured['payload']['metadata']['payment_type'] ?? '') === 'product', 'The stubbed Paystack request belongs to the correct customer order and product payment.');
        $reference = (string) ($initialized['reference'] ?? '');
        $transactionQuery = $pdo->prepare('SELECT id,amount_kobo,status FROM payment_transactions WHERE order_id=:order_id AND customer_id=:customer_id AND reference=:reference');
        $transactionQuery->execute(['order_id' => $eligibleOrder['id'], 'customer_id' => $customers[0]['id'], 'reference' => $reference]);
        $paymentTransaction = $transactionQuery->fetch();
        history_assert($paymentTransaction && (int) $paymentTransaction['amount_kobo'] === 500000 && $paymentTransaction['status'] === 'pending', 'Initialization stores only one pending product payment for the calculated amount.');
        $orderPaymentState = $pdo->prepare('SELECT order_status,product_payment_status,payment_status,delivery_payment_status,delivery_fee,total_amount FROM orders WHERE id=:id');
        $orderPaymentState->execute(['id' => $eligibleOrder['id']]);
        $afterStart = $orderPaymentState->fetch();
    history_assert($afterStart['order_status'] === 'processing' && $afterStart['product_payment_status'] === 'pending' && $afterStart['payment_status'] === 'pending' && $afterStart['delivery_payment_status'] === 'not_confirmed' && $afterStart['delivery_fee'] === '3000.00' && $afterStart['total_amount'] === '8000.00', 'Starting product payment preserves the independent CRM order status and already-confirmed unpaid delivery quote.');
        file_put_contents($capturePath, '');
        $retryWorker = proc_open($workerCommand, [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $retryPipes, dirname(__DIR__, 2));
        if (!is_resource($retryWorker)) throw new RuntimeException('Could not run the local Paystack retry-stub worker.');
        fwrite($retryPipes[0], json_encode(['customer_id' => $customers[0]['id'], 'email' => $customers[0]['email'], 'order_id' => $eligibleOrder['id'], 'capture_path' => $capturePath], JSON_THROW_ON_ERROR));
        fclose($retryPipes[0]);
        $retryBody = (string) stream_get_contents($retryPipes[1]);
        $retryError = (string) stream_get_contents($retryPipes[2]);
        fclose($retryPipes[1]); fclose($retryPipes[2]);
        $retryExit = proc_close($retryWorker);
        $retry = json_decode($retryBody, true);
        $transactionQuery->execute(['order_id' => $eligibleOrder['id'], 'customer_id' => $customers[0]['id'], 'reference' => $reference]);
        $retryLookup = $transactionQuery->fetch();
        history_assert($retryExit === 0 && is_array($retry) && ($retry['reference'] ?? '') === $reference && file_get_contents($capturePath) === '' && $retryLookup && (int) $retryLookup['id'] === (int) $paymentTransaction['id'], 'Retry reuses the pending checkout and does not send another initialize request. ' . $retryError);
        fwrite(STDOUT, "PASS: Pay Now initializes the correct order and discounted product-only amount via a no-network stub.\n");
    } finally {
        @unlink($capturePath);
    }
    fwrite(STDOUT, "PASS: own order, saved current status, and nullable totals\n");

    $detail = history_request($owner, '/backend/customer/order_detail.php?order_number=' . rawurlencode($ownOrder['number']));
    $savedItem = $detail['json']['order']['items'][0] ?? [];
    history_assert($detail['status'] === 200 && $savedItem['product_name'] === $maliciousName, 'Order detail should return saved item snapshots.');
    history_assert((int) $savedItem['quantity'] === 2 && (float) $savedItem['unit_price'] === 2500.0 && (float) $savedItem['line_total'] === 5000.0, 'Item quantities and saved prices should be returned accurately.');
    $detailById = history_request($owner, '/backend/customer/order_detail.php?order_id=' . $ownOrder['id']);
    history_assert($detailById['status'] === 200 && ($detailById['json']['order']['order_number'] ?? '') === $ownOrder['number'], 'The owner should also be able to retrieve their order by ID.');
    fwrite(STDOUT, "PASS: saved item names, quantities, unit prices, and line totals\n");

    $pdo->prepare("UPDATE orders SET order_status='shipped' WHERE id=:id")->execute(['id' => $ownOrder['id']]);
    $updated = history_request($owner, '/backend/customer/orders.php');
    $updatedOwnOrder = array_values(array_filter($updated['json']['orders'], static fn(array $order): bool => $order['order_number'] === $ownOrder['number']))[0];
    history_assert(($updatedOwnOrder['order_status'] ?? '') === 'shipped', 'A CRM status update should appear from the saved order status.');
    fwrite(STDOUT, "PASS: latest persisted CRM status is returned\n");

    $empty = history_request($emptyCustomer, '/backend/customer/orders.php');
    history_assert($empty['status'] === 200 && ($empty['json']['orders'] ?? null) === [], 'A customer with no orders should receive an empty list.');
    $forbiddenByNumber = history_request($other, '/backend/customer/order_detail.php?order_number=' . rawurlencode($ownOrder['number']));
    $forbiddenById = history_request($other, '/backend/customer/order_detail.php?order_id=' . $ownOrder['id']);
    history_assert($forbiddenByNumber['status'] === 404 && $forbiddenById['status'] === 404, 'Another customer must receive not-found for both identifier types.');
    fwrite(STDOUT, "PASS: empty history and cross-customer detail denial\n");

    $unauthenticated = history_request($guest, '/backend/customer/orders.php');
    $unauthenticatedDetail = history_request($guest, '/backend/customer/order_detail.php?order_number=' . rawurlencode($ownOrder['number']));
    history_assert($unauthenticated['status'] === 401 && $unauthenticatedDetail['status'] === 401, 'Guest order history and details must require authentication.');
    fwrite(STDOUT, "PASS: unauthenticated requests are denied\n");

    $profileJs = file_get_contents(__DIR__ . '/../../js/profile.js');
    $paymentReturnJs = file_get_contents(__DIR__ . '/../../js/payment-return.js');
    history_assert(is_string($profileJs) && str_contains($profileJs, "replace(/[&<>\"']/g") && str_contains($profileJs, '${escape(item.product_name)}') && str_contains($profileJs, "amount === null || amount === undefined") && str_contains($profileJs, 'Pending confirmation') && str_contains($profileJs, 'data-pay-order="${Number(order.id)}"') && str_contains($profileJs, 'order.payment_eligible') && str_contains($profileJs, 'Our team will confirm your delivery fee separately.') && str_contains($profileJs, "body.set('order_id', String(orderId))") && !str_contains($profileJs, "body.set('amount'") && is_string($paymentReturnJs) && str_contains($paymentReturnJs, 'Product Payment Completed') && str_contains($paymentReturnJs, "link('View order history', 'profile.html')"), 'The UI escapes returned data, shows the separate-delivery notice, sends only the order ID, and returns verified customers to updated history.');
    fwrite(STDOUT, "PASS: rendered dynamic order content uses HTML escaping\n");
    fwrite(STDOUT, "All customer order-history integration checks passed.\n");
} finally {
    foreach ($clients as $client) {
        try {
            $session = history_request($client, '/backend/customer/session.php');
            if ($session['status'] === 200 && isset($session['json']['csrf_token'])) {
                history_request($client, '/backend/customer/logout.php', ['csrf_token' => $session['json']['csrf_token']]);
            }
        } catch (Throwable) {}
    }
    if ($orders) $pdo->exec('DELETE FROM payment_transactions WHERE order_id IN (' . implode(',', array_map('intval', $orders)) . ')');
    if ($items) $pdo->exec('DELETE FROM order_items WHERE id IN (' . implode(',', array_map('intval', $items)) . ')');
    if ($orders) $pdo->exec('DELETE FROM orders WHERE id IN (' . implode(',', array_map('intval', $orders)) . ')');
    $ids = array_map(static fn(array $customer): int => (int) $customer['id'], $customers);
    if ($ids) {
        $in = implode(',', $ids);
        $pdo->exec("DELETE FROM customer_accounts WHERE customer_id IN ({$in})");
        $pdo->exec("DELETE FROM customers WHERE id IN ({$in})");
    }
}
