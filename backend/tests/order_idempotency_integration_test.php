<?php
/** Disposable local HTTP/database coverage for customer-scoped order idempotency. */
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
if (!extension_loaded('curl')) throw new RuntimeException('The PHP cURL extension is required.');
$baseUrl = rtrim((string) (getenv('FF_ORDER_TEST_URL') ?: 'http://127.0.0.1:8012'), '/');
$pdo = db();
$database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
if ($database !== 'fragrance_flair_crm') throw new RuntimeException('Refusing integration tests outside the local fragrance_flair_crm database.');

$runId = bin2hex(random_bytes(5));
$password = 'Tmp-Order-Test-' . bin2hex(random_bytes(8));
$customers = [];
$cookieFiles = [];
$triggerName = 'trg_order_test_fail_' . $runId;
$temporaryProductPrice = null;
$temporaryProductSlug = 'philos-messenger';
$testErrors = [];

function assert_test(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function api_request(array &$client, string $path, ?array $fields = null): array
{
    $handle = curl_init($GLOBALS['baseUrl'] . $path);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIE => (string) ($client['cookie_header'] ?? ''),
        CURLOPT_HEADERFUNCTION => static function ($curl, string $header) use (&$client): int {
            if (preg_match('/^Set-Cookie:\s*([^;]+)/i', $header, $match)) $client['cookie_header'] = $match[1];
            return strlen($header);
        },
        CURLOPT_TIMEOUT => 20,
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
    if (!is_array($json)) throw new RuntimeException('Local endpoint returned non-JSON data (HTTP ' . $status . ').');
    return ['status' => $status, 'json' => $json];
}

function login_client(array $account, array &$cookieFiles): array
{
    $client = ['cookie' => '', 'cookie_header' => '', 'email' => $account['email'], 'password' => $account['password'], 'csrf' => ''];
    $initial = api_request($client, '/backend/customer/session.php');
    assert_test($initial['status'] === 200, 'Customer session bootstrap should return HTTP 200.');
    $login = api_request($client, '/backend/customer/login.php', ['csrf_token' => $initial['json']['csrf_token'], 'email' => $client['email'], 'password' => $client['password']]);
    assert_test($login['status'] === 200 && ($login['json']['ok'] ?? false), 'Temporary customer sign-in should succeed (HTTP ' . $login['status'] . ': ' . (string) ($login['json']['message'] ?? 'no message') . ').');
    $session = api_request($client, '/backend/customer/session.php');
    assert_test($session['status'] === 200 && ($session['json']['authenticated'] ?? false), 'The endpoint should recognize the temporary customer session.');
    $client['csrf'] = $session['json']['csrf_token'];
    return $client;
}

function get_quote(array &$client, array $cart): array
{
    $response = api_request($client, '/backend/customer/quote.php', ['csrf_token' => $client['csrf'], 'cart' => json_encode($cart, JSON_THROW_ON_ERROR)]);
    assert_test($response['status'] === 200 && ($response['json']['ok'] ?? false), 'The server should return a current catalogue quote.');
    return $response['json']['quote'];
}

function delivery_snapshot(string $city = 'Lagos'): array
{
    return ['recipient_name' => 'Temporary Test Recipient', 'phone' => '08000000000', 'address_line1' => '1 Test Street', 'address_line2' => '', 'city' => $city, 'state_region' => 'Lagos', 'delivery_instructions' => ''];
}

function request_key(): string
{
    $hex = bin2hex(random_bytes(16));
    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-4' . substr($hex, 13, 3) . '-a' . substr($hex, 17, 3) . '-' . substr($hex, 20, 12);
}

function order_payload(array $client, string $key, array $cart, array $quote, array $address, ?int $addressId = null): array
{
    return [
        'csrf_token' => $client['csrf'],
        'cart' => json_encode($cart, JSON_THROW_ON_ERROR),
        'quote_token' => $quote['quote_token'],
        'request_key' => $key,
        'address_id' => $addressId === null ? '' : (string) $addressId,
    ] + $address;
}

function insert_account(PDO $pdo, string $runId, int $number, string $password): array
{
    $email = 'order-idempotency-' . $runId . '-' . $number . '@example.test';
    $insert = $pdo->prepare('INSERT INTO customers (first_name,last_name,email,phone,source) VALUES (:first,:last,:email,:phone,\'idempotency-test\')');
    $insert->execute(['first' => 'Temporary', 'last' => 'Customer' . $number, 'email' => $email, 'phone' => '08000000' . str_pad((string) $number, 3, '0', STR_PAD_LEFT)]);
    $customerId = (int) $pdo->lastInsertId();
    $account = $pdo->prepare('INSERT INTO customer_accounts (customer_id,email,password_hash,is_active) VALUES (:customer_id,:email,:password_hash,1)');
    $account->execute(['customer_id' => $customerId, 'email' => $email, 'password_hash' => password_hash($password, PASSWORD_DEFAULT)]);
    return ['id' => $customerId, 'email' => $email, 'password' => $password];
}

function multi_submit(array $requests): array
{
    $multi = curl_multi_init();
    $handles = [];
    foreach ($requests as $index => $request) {
        $handle = curl_init($GLOBALS['baseUrl'] . '/backend/customer/create_order.php');
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($request['payload']),
            CURLOPT_COOKIE => (string) ($request['client']['cookie_header'] ?? ''),
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_TIMEOUT => 25,
        ]);
        curl_multi_add_handle($multi, $handle);
        $handles[$index] = $handle;
    }
    do { $status = curl_multi_exec($multi, $active); if ($active) curl_multi_select($multi, 0.1); } while ($active && $status === CURLM_OK);
    $responses = [];
    foreach ($handles as $index => $handle) {
        $body = curl_multi_getcontent($handle);
        $responses[$index] = ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'json' => json_decode((string) $body, true)];
        curl_multi_remove_handle($multi, $handle);
        curl_close($handle);
    }
    curl_multi_close($multi);
    return $responses;
}

function test_result(string $name, callable $test): void
{
    $test();
    fwrite(STDOUT, "PASS: {$name}\n");
}

try {
    $activeProduct = $pdo->query("SELECT p.slug FROM products p INNER JOIN product_categories c ON c.id=p.category_id WHERE p.status='active' AND c.is_active=1 ORDER BY p.slug LIMIT 1")->fetchColumn();
    $secondProduct = $pdo->query("SELECT p.slug FROM products p INNER JOIN product_categories c ON c.id=p.category_id WHERE p.status='active' AND c.is_active=1 AND p.slug<>" . $pdo->quote((string) $activeProduct) . " ORDER BY p.slug LIMIT 1")->fetchColumn();
    if (!$activeProduct || !$secondProduct) throw new RuntimeException('Two active catalogue products are required for integration tests.');

    $customers[] = insert_account($pdo, $runId, 1, $password);
    $customers[] = insert_account($pdo, $runId, 2, $password);
    $clientA = login_client($customers[0], $cookieFiles);
    $clientA2 = login_client($customers[0], $cookieFiles);
    $clientB = login_client($customers[1], $cookieFiles);

    $savedAddress = delivery_snapshot('Lagos');
    $saveAddress = $pdo->prepare("INSERT INTO customer_addresses (customer_id,label,recipient_name,phone,address_line1,address_line2,city,state_region,delivery_instructions,is_default) VALUES (:customer_id,'Test',:recipient,:phone,:line1,:line2,:city,:state,:instructions,1)");
    $saveAddress->execute(['customer_id' => $customers[0]['id'], 'recipient' => $savedAddress['recipient_name'], 'phone' => $savedAddress['phone'], 'line1' => $savedAddress['address_line1'], 'line2' => null, 'city' => $savedAddress['city'], 'state' => $savedAddress['state_region'], 'instructions' => null]);
    $savedAddressId = (int) $pdo->lastInsertId();

    // Supply a deliberately false browser price; quote and order persistence must still use catalogue pricing.
    $cartA = [['slug' => (string) $activeProduct, 'quantity' => 1, 'price' => 0.01]];
    $quoteA = get_quote($clientA, $cartA);
    $sameKey = request_key();
    $basePayload = order_payload($clientA, $sameKey, $cartA, $quoteA, $savedAddress, $savedAddressId);
    $first = api_request($clientA, '/backend/customer/create_order.php', $basePayload);
    test_result('1. First order request creates one order', fn() => assert_test($first['status'] === 200 && ($first['json']['ok'] ?? false), 'The first request should succeed.'));
    $firstOrder = $pdo->prepare('SELECT o.order_status,o.payment_status,o.delivery_fee,o.total_amount,i.unit_price FROM orders o INNER JOIN order_items i ON i.order_id=o.id WHERE o.order_number=:number');
    $firstOrder->execute(['number' => $first['json']['order_number']]);
    $firstSaved = $firstOrder->fetch();
    $cataloguePrice = $pdo->prepare('SELECT price FROM products WHERE slug=:slug');
    $cataloguePrice->execute(['slug' => $activeProduct]);
    $firstServerPrice = (float) $cataloguePrice->fetchColumn();
    test_result('1a. Stored order uses server price and preserves quote-request status', function () use ($firstSaved, $firstServerPrice): void {
        assert_test($firstSaved && (float) $firstSaved['unit_price'] === $firstServerPrice, 'A forged browser price must not change the saved price.');
        assert_test($firstSaved['order_status'] === 'quote_requested' && $firstSaved['payment_status'] === 'unpaid' && $firstSaved['delivery_fee'] === null && $firstSaved['total_amount'] === null, 'The order must stay unpaid, quote-requested, and unpriced for delivery.');
    });
    $retry = api_request($clientA, '/backend/customer/create_order.php', $basePayload);
    test_result('2. Same customer, key, and contents returns original order', function () use ($retry, $first): void {
        assert_test($retry['status'] === 200 && ($retry['json']['already_submitted'] ?? false), 'An identical retry should return success as an existing order.');
        assert_test($retry['json']['order_number'] === $first['json']['order_number'], 'An identical retry must return the original order number.');
    });

    $quantityKey = request_key();
    $qBase = get_quote($clientA, $cartA);
    $quantityBase = api_request($clientA, '/backend/customer/create_order.php', order_payload($clientA, $quantityKey, $cartA, $qBase, delivery_snapshot()));
    $cartQuantity = [['slug' => (string) $activeProduct, 'quantity' => 2]];
    $qChanged = get_quote($clientA, $cartQuantity);
    $quantityConflict = api_request($clientA, '/backend/customer/create_order.php', order_payload($clientA, $quantityKey, $cartQuantity, $qChanged, delivery_snapshot()));
    test_result('3. Changed quantity returns HTTP 409', fn() => assert_test($quantityBase['status'] === 200 && $quantityConflict['status'] === 409 && ($quantityConflict['json']['code'] ?? '') === 'request_key_conflict', 'A changed quantity must conflict.'));

    $addressKey = request_key();
    $addressQuote = get_quote($clientA, $cartA);
    $addressFirst = api_request($clientA, '/backend/customer/create_order.php', order_payload($clientA, $addressKey, $cartA, $addressQuote, $savedAddress, $savedAddressId));
    $addressChanged = delivery_snapshot('Abuja');
    $addressConflict = api_request($clientA, '/backend/customer/create_order.php', order_payload($clientA, $addressKey, $cartA, $addressQuote, $addressChanged, $savedAddressId));
    test_result('4. Changed selected address returns HTTP 409', fn() => assert_test($addressFirst['status'] === 200 && $addressConflict['status'] === 409 && ($addressConflict['json']['code'] ?? '') === 'request_key_conflict', 'A changed address snapshot must conflict.'));

    $productKey = request_key();
    $productQuote = get_quote($clientA, $cartA);
    $productFirst = api_request($clientA, '/backend/customer/create_order.php', order_payload($clientA, $productKey, $cartA, $productQuote, delivery_snapshot()));
    $cartProduct = [['slug' => (string) $secondProduct, 'quantity' => 1]];
    $otherProductQuote = get_quote($clientA, $cartProduct);
    $productConflict = api_request($clientA, '/backend/customer/create_order.php', order_payload($clientA, $productKey, $cartProduct, $otherProductQuote, delivery_snapshot()));
    test_result('5. Changed product returns HTTP 409', fn() => assert_test($productFirst['status'] === 200 && $productConflict['status'] === 409 && ($productConflict['json']['code'] ?? '') === 'request_key_conflict', 'A changed product must conflict.'));

    $quoteKey = request_key();
    $quoteFirst = get_quote($clientA, $cartA);
    $quoteOrder = api_request($clientA, '/backend/customer/create_order.php', order_payload($clientA, $quoteKey, $cartA, $quoteFirst, delivery_snapshot()));
    $priceRow = $pdo->prepare('SELECT price FROM products WHERE slug=:slug');
    $priceRow->execute(['slug' => $activeProduct]);
    $temporaryProductPrice = (string) $priceRow->fetchColumn();
    $pdo->prepare('UPDATE products SET price=:price WHERE slug=:slug')->execute(['price' => number_format((float) $temporaryProductPrice + 1, 2, '.', ''), 'slug' => $activeProduct]);
    $newAcceptedQuote = get_quote($clientA, $cartA);
    $quoteConflict = api_request($clientA, '/backend/customer/create_order.php', order_payload($clientA, $quoteKey, $cartA, $newAcceptedQuote, delivery_snapshot()));
    $pdo->prepare('UPDATE products SET price=:price WHERE slug=:slug')->execute(['price' => $temporaryProductPrice, 'slug' => $activeProduct]);
    $temporaryProductPrice = null;
    test_result('6. Changed accepted server quote returns HTTP 409', fn() => assert_test($quoteOrder['status'] === 200 && $quoteConflict['status'] === 409 && ($quoteConflict['json']['code'] ?? '') === 'request_key_conflict', 'A newly accepted price must conflict with the earlier request.'));

    $sharedKey = request_key();
    $sharedQuoteA = get_quote($clientA, $cartA);
    $sharedQuoteB = get_quote($clientB, $cartA);
    $crossA = api_request($clientA, '/backend/customer/create_order.php', order_payload($clientA, $sharedKey, $cartA, $sharedQuoteA, delivery_snapshot()));
    $crossB = api_request($clientB, '/backend/customer/create_order.php', order_payload($clientB, $sharedKey, $cartA, $sharedQuoteB, delivery_snapshot()));
    $orderOwners = $pdo->prepare('SELECT customer_id FROM orders WHERE order_number=:number');
    $orderOwners->execute(['number' => $crossA['json']['order_number'] ?? '']);
    $ownerA = (int) $orderOwners->fetchColumn();
    $orderOwners->execute(['number' => $crossB['json']['order_number'] ?? '']);
    $ownerB = (int) $orderOwners->fetchColumn();
    test_result('7. Same key for different customers stays independent and scoped', function () use ($crossA, $crossB, $ownerA, $ownerB, $customers): void {
        assert_test($crossA['status'] === 200 && $crossB['status'] === 200, 'Both authenticated customers should be allowed.');
        assert_test($crossA['json']['order_number'] !== $crossB['json']['order_number'], 'Each customer must receive their own order reference.');
        assert_test($ownerA === $customers[0]['id'] && $ownerB === $customers[1]['id'], 'Each order must belong only to its submitting customer.');
        assert_test(!in_array($crossA['json']['order_number'], $crossB['json'], true), 'The second customer response must not expose the first customer order reference.');
    });

    $concurrentKey = request_key();
    $concurrentQuoteA = get_quote($clientA, $cartA);
    $concurrentQuoteA2 = get_quote($clientA2, $cartA);
    $identicalResponses = multi_submit([
        ['client' => $clientA, 'payload' => order_payload($clientA, $concurrentKey, $cartA, $concurrentQuoteA, delivery_snapshot())],
        ['client' => $clientA2, 'payload' => order_payload($clientA2, $concurrentKey, $cartA, $concurrentQuoteA2, delivery_snapshot())],
    ]);
    test_result('8. Concurrent identical requests create one order', function () use ($identicalResponses): void {
        assert_test(count($identicalResponses) === 2 && $identicalResponses[0]['status'] === 200 && $identicalResponses[1]['status'] === 200, 'Both simultaneous retries should receive success.');
        assert_test($identicalResponses[0]['json']['order_number'] === $identicalResponses[1]['json']['order_number'], 'Both responses must point to the same order.');
    });

    $conflictKey = request_key();
    $differentQuoteA = get_quote($clientA, $cartA);
    $differentQuoteA2 = get_quote($clientA2, $cartProduct);
    $differentResponses = multi_submit([
        ['client' => $clientA, 'payload' => order_payload($clientA, $conflictKey, $cartA, $differentQuoteA, delivery_snapshot())],
        ['client' => $clientA2, 'payload' => order_payload($clientA2, $conflictKey, $cartProduct, $differentQuoteA2, delivery_snapshot())],
    ]);
    $accepted = count(array_filter($differentResponses, static fn(array $r): bool => $r['status'] === 200));
    $conflicted = count(array_filter($differentResponses, static fn(array $r): bool => $r['status'] === 409 && ($r['json']['code'] ?? '') === 'request_key_conflict'));
    test_result('9. Concurrent different requests accept one and conflict the other', fn() => assert_test($accepted === 1 && $conflicted === 1, 'Exactly one request should be accepted; the other should receive request-key conflict.'));

    // Hold one unique key uncommitted while a second PHP process attempts the same insert.
    $raceKey = request_key();
    $raceFingerprint = str_repeat('a', 64);
    $pdo->beginTransaction();
    $raceInsert = $pdo->prepare("INSERT INTO orders (order_number,request_key,request_fingerprint,customer_id,contact_name,contact_phone,shipping_address_line1,shipping_city,shipping_state_region) VALUES (:number,:key,:fingerprint,:customer_id,'Race Test','08000000000','1 Race Street','Lagos','Lagos')");
    $raceInsert->execute(['number' => 'FF-RACE-' . strtoupper(bin2hex(random_bytes(4))), 'key' => $raceKey, 'fingerprint' => $raceFingerprint, 'customer_id' => $customers[0]['id']]);
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $workerPath = __DIR__ . '/order_idempotency_race_worker.php';
    $workerCommand = '"' . PHP_BINARY . '" "' . $workerPath . '"';
    $worker = proc_open($workerCommand, $descriptors, $workerPipes, dirname(__DIR__, 2));
    if (!is_resource($worker)) { $pdo->rollBack(); throw new RuntimeException('Could not launch the second local database connection.'); }
    fwrite($workerPipes[0], json_encode(['customer_id' => $customers[0]['id'], 'key' => $raceKey, 'fingerprint' => $raceFingerprint], JSON_THROW_ON_ERROR));
    fclose($workerPipes[0]);
    $workerReady = trim((string) fgets($workerPipes[1]));
    usleep(300000);
    $pdo->commit();
    $workerOutput = trim((string) stream_get_contents($workerPipes[1]));
    $workerError = trim((string) stream_get_contents($workerPipes[2]));
    fclose($workerPipes[1]); fclose($workerPipes[2]);
    $workerExit = proc_close($worker);
    test_result('10. Database unique-key race blocks a duplicate concurrent insert', fn() => assert_test($workerReady === 'READY' && str_contains($workerOutput, 'CONFLICT:23000:1062') && $workerExit === 0, 'The second connection must receive a unique-key conflict after the first transaction commits. ' . $workerError));

    $legacyKey = request_key();
    $legacyNumber = 'FF-LEGACY-' . strtoupper(bin2hex(random_bytes(4)));
    $legacyInsert = $pdo->prepare("INSERT INTO orders (order_number,request_key,customer_id,contact_name,contact_phone,shipping_address_line1,shipping_city,shipping_state_region) VALUES (:number,:key,:customer_id,'Legacy Test','08000000000','1 Legacy Street','Lagos','Lagos')");
    $legacyInsert->execute(['number' => $legacyNumber, 'key' => $legacyKey, 'customer_id' => $customers[0]['id']]);
    $migrationCommand = '"' . PHP_BINARY . '" "' . __DIR__ . '/../scripts/migrate_order_request_idempotency.php' . '"';
    $migrationOutput = [];
    $migrationExit = 0;
    exec($migrationCommand, $migrationOutput, $migrationExit);
    exec($migrationCommand, $migrationOutput, $migrationExit);
    $legacyQuote = get_quote($clientA, $cartA);
    $legacyRetry = api_request($clientA, '/backend/customer/create_order.php', order_payload($clientA, $legacyKey, $cartA, $legacyQuote, delivery_snapshot()));
    $legacyCheck = $pdo->prepare('SELECT order_number,request_fingerprint FROM orders WHERE customer_id=:customer_id AND request_key=:key');
    $legacyCheck->execute(['customer_id' => $customers[0]['id'], 'key' => $legacyKey]);
    $preservedLegacy = $legacyCheck->fetch();
    test_result('11. Rerunnable migration preserves legacy rows and unverifiable keys fail closed', function () use ($migrationExit, $preservedLegacy, $legacyNumber, $legacyRetry): void {
        assert_test($migrationExit === 0 && $preservedLegacy && $preservedLegacy['order_number'] === $legacyNumber && $preservedLegacy['request_fingerprint'] === null, 'The migration must preserve old rows without inventing a fingerprint.');
        assert_test($legacyRetry['status'] === 409 && ($legacyRetry['json']['code'] ?? '') === 'request_key_unverifiable' && !isset($legacyRetry['json']['order_number']), 'An old fingerprint-less request must not return the historical order details.');
    });

    $invalidQuoteKey = request_key();
    $validQuote = get_quote($clientA, $cartA);
    $beforeInvalid = (int) $pdo->query('SELECT COUNT(*) FROM orders WHERE customer_id=' . (int) $customers[0]['id'])->fetchColumn();
    $invalidQuote = $validQuote;
    $invalidQuote['quote_token'] = str_repeat('0', 64);
    $invalidResponse = api_request($clientA, '/backend/customer/create_order.php', order_payload($clientA, $invalidQuoteKey, $cartA, $invalidQuote, delivery_snapshot()));
    $afterInvalid = (int) $pdo->query('SELECT COUNT(*) FROM orders WHERE customer_id=' . (int) $customers[0]['id'])->fetchColumn();
    test_result('12. Invalid accepted quote stays rejected without an order', fn() => assert_test($invalidResponse['status'] === 409 && ($invalidResponse['json']['code'] ?? '') === 'quote_changed' && $beforeInvalid === $afterInvalid, 'A stale or forged quote must not create an order.'));

    $trigger = '`' . $triggerName . '`';
    $pdo->exec("CREATE TRIGGER {$trigger} BEFORE INSERT ON order_items FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='temporary integration failure'");
    $beforeOrders = (int) $pdo->query('SELECT COUNT(*) FROM orders WHERE customer_id=' . (int) $customers[0]['id'])->fetchColumn();
    $beforeAddresses = (int) $pdo->query('SELECT COUNT(*) FROM customer_addresses WHERE customer_id=' . (int) $customers[0]['id'])->fetchColumn();
    $rollbackQuote = get_quote($clientA, $cartA);
    $rollbackResponse = api_request($clientA, '/backend/customer/create_order.php', order_payload($clientA, request_key(), $cartA, $rollbackQuote, delivery_snapshot('Rollback City')));
    $afterOrders = (int) $pdo->query('SELECT COUNT(*) FROM orders WHERE customer_id=' . (int) $customers[0]['id'])->fetchColumn();
    $afterAddresses = (int) $pdo->query('SELECT COUNT(*) FROM customer_addresses WHERE customer_id=' . (int) $customers[0]['id'])->fetchColumn();
    $pdo->exec("DROP TRIGGER IF EXISTS {$trigger}");
    test_result('13. Failed order-item insertion rolls back order and new address', fn() => assert_test($rollbackResponse['status'] === 503 && $beforeOrders === $afterOrders && $beforeAddresses === $afterAddresses, 'The failed transaction must leave no partial order or address.'));

    $guest = ['cookie' => '', 'cookie_header' => '', 'csrf' => ''];
    $guestSession = api_request($guest, '/backend/customer/session.php');
    $guest['csrf'] = $guestSession['json']['csrf_token'];
    $guestQuoteResponse = api_request($guest, '/backend/customer/quote.php', ['csrf_token' => $guest['csrf'], 'cart' => json_encode($cartA, JSON_THROW_ON_ERROR)]);
    $guestOrderResponse = api_request($guest, '/backend/customer/create_order.php', order_payload($guest, request_key(), $cartA, $guestQuoteResponse['json']['quote'], delivery_snapshot()));
    test_result('14. Guests may request a public quote but cannot create an order', fn() => assert_test($guestQuoteResponse['status'] === 200 && $guestOrderResponse['status'] === 401, 'Guest order submission must remain authentication-protected.'));

    fwrite(STDOUT, "All local order-idempotency integration checks passed.\n");
} finally {
    try { $pdo->exec('DROP TRIGGER IF EXISTS `' . $triggerName . '`'); } catch (Throwable) {}
    if ($temporaryProductPrice !== null) {
        try { $pdo->prepare('UPDATE products SET price=:price WHERE slug=:slug')->execute(['price' => $temporaryProductPrice, 'slug' => $temporaryProductSlug]); } catch (Throwable) {}
    }
    $ids = array_map(static fn(array $customer): int => (int) $customer['id'], $customers);
    if ($ids) {
        $in = implode(',', $ids);
        $pdo->exec("DELETE oi FROM order_items oi INNER JOIN orders o ON o.id=oi.order_id WHERE o.customer_id IN ({$in})");
        $pdo->exec("DELETE FROM orders WHERE customer_id IN ({$in})");
        $pdo->exec("DELETE FROM customer_addresses WHERE customer_id IN ({$in})");
        $pdo->exec("DELETE FROM customer_accounts WHERE customer_id IN ({$in})");
        $pdo->exec("DELETE FROM customers WHERE id IN ({$in})");
    }
    foreach ($cookieFiles as $cookie) if (is_file($cookie)) @unlink($cookie);
}
