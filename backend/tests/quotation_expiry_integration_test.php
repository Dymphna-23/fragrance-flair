<?php
/** Disposable local checkout coverage for the 48-hour quotation expiry/renewal path. */
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/payments.php';
$baseUrl = rtrim((string) (getenv('FF_ORDER_TEST_URL') ?: 'http://localhost/fragrance-flair'), '/');
$pdo = db();
if ((string) $pdo->query('SELECT DATABASE()')->fetchColumn() !== 'fragrance_flair_crm') throw new RuntimeException('Refusing integration tests outside fragrance_flair_crm.');
$run = bin2hex(random_bytes(5));
$customerId = 0;
$orderIds = [];
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };

function expiry_api(array &$client, string $path, ?array $fields = null): array
{
    $curl = curl_init($GLOBALS['baseUrl'] . $path);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIE => (string) ($client['cookie'] ?? ''),
        CURLOPT_HEADERFUNCTION => static function ($curl, string $header) use (&$client): int {
            if (preg_match('/^Set-Cookie:\s*([^;]+)/i', $header, $m)) $client['cookie'] = $m[1];
            return strlen($header);
        },
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ]);
    if ($fields !== null) { curl_setopt($curl, CURLOPT_POST, true); curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($fields)); }
    $raw = curl_exec($curl); $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE); $error = curl_error($curl); curl_close($curl);
    if (!is_string($raw)) throw new RuntimeException('Local HTTP request failed: ' . $error);
    $json = json_decode($raw, true);
    if (!is_array($json)) throw new RuntimeException('Non-JSON API response at ' . $path . ' (HTTP ' . $status . ').');
    return ['status' => $status, 'json' => $json];
}

function expiry_uuid(): string
{
    $hex = bin2hex(random_bytes(16));
    return substr($hex,0,8).'-'.substr($hex,8,4).'-4'.substr($hex,13,3).'-a'.substr($hex,17,3).'-'.substr($hex,20,12);
}

try {
    $email = 'quotation-expiry-' . $run . '@example.test';
    $q = $pdo->prepare("INSERT INTO customers (first_name,last_name,email,phone,source) VALUES ('Temp','Expiry Test',:email,'08000000000','quotation-expiry-test')");
    $q->execute(['email' => $email]); $customerId = (int) $pdo->lastInsertId();
    $q = $pdo->prepare('INSERT INTO customer_accounts (customer_id,email,password_hash,is_active) VALUES (:id,:email,:hash,1)');
    $q->execute(['id' => $customerId, 'email' => $email, 'hash' => password_hash('Temp-Expiry-Password-123!', PASSWORD_DEFAULT)]);

    $client = ['cookie' => ''];
    $session = expiry_api($client, '/backend/customer/session.php');
    $login = expiry_api($client, '/backend/customer/login.php', ['csrf_token' => $session['json']['csrf_token'], 'email' => $email, 'password' => 'Temp-Expiry-Password-123!']);
    $assert($login['status'] === 200 && ($login['json']['ok'] ?? false), 'Temporary customer login succeeds.');
    $session = expiry_api($client, '/backend/customer/session.php'); $csrf = (string) $session['json']['csrf_token'];

    $product = $pdo->query("SELECT p.slug,p.name,p.price,c.slug AS category_slug FROM products p JOIN product_categories c ON c.id=p.category_id WHERE p.status='active' ORDER BY p.slug LIMIT 1")->fetch();
    if (!$product) throw new RuntimeException('An active product is required for expiry integration tests.');
    $orderNumber = 'FF-QE-' . strtoupper($run);
    $snapshot = ['recipient_name'=>'Temp Expiry Recipient','phone'=>'08000000000','address_line1'=>'1 Test Street','address_line2'=>'','city'=>'Lagos','state_region'=>'Lagos','delivery_instructions'=>''];
    $q = $pdo->prepare("INSERT INTO orders (order_number,customer_id,contact_name,contact_email,contact_phone,shipping_address_line1,shipping_city,shipping_state_region,subtotal,discount_amount,delivery_fee,total_amount,currency,order_status,payment_status,product_payment_status,delivery_payment_status,quote_accepted_at_utc) VALUES (:number,:customer,:name,:email,:phone,:line1,:city,:state,:subtotal,0,NULL,NULL,'NGN','quote_requested','unpaid','unpaid','not_confirmed',UTC_TIMESTAMP()-INTERVAL 48 HOUR)");
    $q->execute(['number'=>$orderNumber,'customer'=>$customerId,'name'=>$snapshot['recipient_name'],'email'=>$email,'phone'=>$snapshot['phone'],'line1'=>$snapshot['address_line1'],'city'=>$snapshot['city'],'state'=>$snapshot['state_region'],'subtotal'=>$product['price']]);
    $expiredOrderId = (int) $pdo->lastInsertId(); $orderIds[] = $expiredOrderId;
    $q = $pdo->prepare('INSERT INTO order_items (order_id,product_name_snapshot,product_slug_snapshot,category_slug_snapshot,unit_price,quantity,line_total) VALUES (:id,:name,:slug,:category,:price,1,:line_total)');
    $q->execute(['id'=>$expiredOrderId,'name'=>$product['name'],'slug'=>$product['slug'],'category'=>$product['category_slug'],'price'=>$product['price'],'line_total'=>$product['price']]);

    $init = expiry_api($client, '/backend/customer/start_product_payment.php', ['csrf_token'=>$csrf,'order_id'=>$expiredOrderId,'quote_accepted_at_utc'=>'2999-01-01 00:00:00']);
    $assert($init['status'] === 409 && ($init['json']['code'] ?? '') === 'quote_expired', 'A forged future browser timestamp cannot extend an expired quotation.');
    $q = $pdo->prepare('SELECT COUNT(*) FROM payment_transactions WHERE order_id=:id'); $q->execute(['id'=>$expiredOrderId]);
    $assert((int)$q->fetchColumn() === 0, 'Expired quotation creates no payable transaction.');
    fwrite(STDOUT, "PASS: expired order is blocked before provider initialization; browser time is ignored.\n");

    $context = expiry_api($client, '/backend/customer/quotation_renewal_context.php', ['csrf_token'=>$csrf,'order_id'=>$expiredOrderId]);
    $assert($context['status'] === 200 && ($context['json']['ok'] ?? false), 'Customer can load only their own expired order for renewal.');
    $cart = array_map(static fn(array $item): array => ['slug'=>$item['slug'],'quantity'=>(int)$item['quantity'],'price'=>(float)$item['price'],'name'=>$item['name']], $context['json']['items']);
    $quoteResponse = expiry_api($client, '/backend/customer/quote.php', ['csrf_token'=>$csrf,'cart'=>json_encode(array_map(static fn(array $item): array => ['slug'=>$item['slug'],'quantity'=>$item['quantity']],$cart),JSON_THROW_ON_ERROR)]);
    $assert($quoteResponse['status'] === 200 && ($quoteResponse['json']['ok'] ?? false), 'Renewed quotation uses current server catalogue prices.');
    $quote = $quoteResponse['json']['quote'];
    $payload = ['csrf_token'=>$csrf,'cart'=>json_encode(array_map(static fn(array $item): array => ['slug'=>$item['slug'],'quantity'=>$item['quantity']],$cart),JSON_THROW_ON_ERROR),'quote_token'=>$quote['quote_token'],'request_key'=>expiry_uuid(),'renew_order_id'=>$expiredOrderId]+$snapshot;
    $missingAcceptance = expiry_api($client, '/backend/customer/create_order.php', $payload);
    $assert($missingAcceptance['status'] === 422 && ($missingAcceptance['json']['code'] ?? '') === 'renewal_acceptance_required', 'Renewal cannot be saved without explicit updated-quote acceptance.');
    $payload['accept_updated_quote'] = '1';
    $fresh = expiry_api($client, '/backend/customer/create_order.php', $payload);
    $assert($fresh['status'] === 200 && ($fresh['json']['ok'] ?? false), 'Accepted current quote creates a separate renewed order.');
    $freshOrderId = (int)$fresh['json']['order_id']; $orderIds[] = $freshOrderId;
    $q = $pdo->prepare('SELECT quote_accepted_at_utc,subtotal,delivery_fee,total_amount,order_status FROM orders WHERE id=:id'); $q->execute(['id'=>$freshOrderId]); $savedFresh = $q->fetch();
    $q = $pdo->prepare('SELECT quote_accepted_at_utc,subtotal,order_status FROM orders WHERE id=:id'); $q->execute(['id'=>$expiredOrderId]); $savedOld = $q->fetch();
    $assert($savedFresh && $savedFresh['quote_accepted_at_utc'] !== null && !quotation_expired($savedFresh['quote_accepted_at_utc']), 'Fresh accepted order receives a new valid server timestamp.');
    $assert($savedFresh['delivery_fee'] === null && $savedFresh['total_amount'] === null, 'Renewed order still has unknown delivery fee and final total as NULL.');
    $assert($savedOld['order_status'] === 'quote_requested' && $savedOld['quote_accepted_at_utc'] !== $savedFresh['quote_accepted_at_utc'], 'Original expired order and its accepted snapshot remain unchanged.');
    $retry = expiry_api($client, '/backend/customer/create_order.php', $payload);
    $assert($retry['status'] === 200 && ($retry['json']['already_submitted'] ?? false) && (int)$retry['json']['order_id'] === $freshOrderId, 'Renewal retry uses the existing customer-scoped idempotency behavior.');
    fwrite(STDOUT, "PASS: renewal requires acceptance, records a new 48-hour order, preserves original history, and retries idempotently.\n");

    $legacyNumber = 'FF-QE-LEGACY-' . strtoupper($run);
    $q = $pdo->prepare("INSERT INTO orders (order_number,customer_id,contact_name,contact_phone,shipping_address_line1,shipping_city,shipping_state_region,subtotal,discount_amount,delivery_fee,total_amount,currency,order_status,payment_status,product_payment_status,delivery_payment_status,quote_accepted_at_utc) VALUES (:number,:customer,'Legacy Temp','08000000000','1 Old Street','Lagos','Lagos',33000,0,NULL,NULL,'NGN','quote_requested','unpaid','unpaid','not_confirmed',NULL)");
    $q->execute(['number'=>$legacyNumber,'customer'=>$customerId]); $legacyUnpaid = (int)$pdo->lastInsertId(); $orderIds[] = $legacyUnpaid;
    $legacyAttempt = expiry_api($client, '/backend/customer/start_product_payment.php', ['csrf_token'=>$csrf,'order_id'=>$legacyUnpaid]);
    $assert($legacyAttempt['status'] === 409 && ($legacyAttempt['json']['code'] ?? '') === 'quote_expired', 'Legacy unpaid orders without a timestamp require a fresh quotation.');

    $paidNumber = 'FF-QE-PAID-' . strtoupper($run);
    $q = $pdo->prepare("INSERT INTO orders (order_number,customer_id,contact_name,contact_phone,shipping_address_line1,shipping_city,shipping_state_region,subtotal,discount_amount,delivery_fee,total_amount,currency,order_status,payment_status,product_payment_status,delivery_payment_status,quote_accepted_at_utc) VALUES (:number,:customer,'Legacy Paid','08000000000','1 Old Street','Lagos','Lagos',33000,0,NULL,NULL,'NGN','confirmed','paid','paid','not_confirmed',NULL)");
    $q->execute(['number'=>$paidNumber,'customer'=>$customerId]); $legacyPaid = (int)$pdo->lastInsertId(); $orderIds[] = $legacyPaid;
    $paidInit = expiry_api($client, '/backend/customer/start_product_payment.php', ['csrf_token'=>$csrf,'order_id'=>$legacyPaid]);
    $assert($paidInit['status'] === 200 && ($paidInit['json']['already_paid'] ?? false), 'Historical paid orders remain unaffected by quote expiry.');
    fwrite(STDOUT, "PASS: legacy unpaid fails safely; legacy paid is preserved.\n");
} finally {
    if ($orderIds) {
        $ids = implode(',', array_map('intval', $orderIds));
        $pdo->exec("DELETE FROM payment_transactions WHERE order_id IN ({$ids})");
        $pdo->exec("DELETE FROM order_items WHERE order_id IN ({$ids})");
        $pdo->exec("DELETE FROM orders WHERE id IN ({$ids})");
    }
    if ($customerId) {
        $pdo->prepare('DELETE FROM customer_addresses WHERE customer_id=:id')->execute(['id'=>$customerId]);
        $pdo->prepare('DELETE FROM customer_accounts WHERE customer_id=:id')->execute(['id'=>$customerId]);
        $pdo->prepare('DELETE FROM customers WHERE id=:id')->execute(['id'=>$customerId]);
    }
}
fwrite(STDOUT, "All quotation expiry integration checks passed; temporary data was removed.\n");
