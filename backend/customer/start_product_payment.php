<?php
/** Initialize a Paystack hosted test payment from a customer's verified order snapshot. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/customer_auth.php';
require_once __DIR__ . '/../includes/payments.php';

require_customer_post();
$customer = require_customer();
$orderId = filter_var($_POST['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($orderId === false) customer_json(['ok' => false, 'message' => 'Choose a valid order to pay for.'], 422);

$pdo = db();
try {
    $pdo->beginTransaction();
    $orderQuery = $pdo->prepare('SELECT o.id,o.order_number,o.customer_id,o.subtotal,o.discount_amount,o.delivery_fee,o.total_amount,o.currency,o.order_status,o.product_payment_status,o.payment_status,o.payment_review_status,o.quote_accepted_at_utc,ca.email FROM orders o INNER JOIN customer_accounts ca ON ca.customer_id=o.customer_id WHERE o.id=:order_id AND o.customer_id=:customer_id AND ca.is_active=1 LIMIT 1 FOR UPDATE');
    $orderQuery->execute(['order_id' => $orderId, 'customer_id' => $customer['id']]);
    $order = $orderQuery->fetch();
    if (!$order) {
        $pdo->rollBack();
        customer_json(['ok' => false, 'message' => 'The order was not found for your account.'], 404);
    }
    $verifiedPaymentQuery = $pdo->prepare("SELECT 1 FROM payment_transactions WHERE order_id=:order_id AND customer_id=:customer_id AND payment_type='product' AND provider='paystack' AND status='success' AND verified_at IS NOT NULL LIMIT 1");
    $verifiedPaymentQuery->execute(['order_id' => $order['id'], 'customer_id' => $customer['id']]);
    if ($verifiedPaymentQuery->fetchColumn() || $order['product_payment_status'] === 'paid' || $order['payment_status'] === 'paid') {
        $pdo->commit();
        customer_json(['ok' => true, 'already_paid' => true, 'order_number' => $order['order_number'], 'message' => 'Product payment has already been verified for this order.']);
    }
    if ($order['payment_review_status'] !== 'not_required') {
        $pdo->commit();
        customer_json(['ok' => false, 'code' => 'payment_review_required', 'message' => 'This order is under manual payment review and cannot start another product payment.'], 409);
    }

    if (quotation_expired($order['quote_accepted_at_utc'])) {
        $expiresAt = quotation_expires_at_utc($order['quote_accepted_at_utc']);
        $pdo->commit();
        customer_json(['ok' => false, 'code' => 'quote_expired', 'order_id' => (int) $order['id'], 'order_number' => $order['order_number'], 'quote_expires_at_utc' => $expiresAt, 'message' => 'This 48-hour quotation has expired. Request and accept an updated quotation before making a product payment.'], 409);
    }

    try {
        $settings = paystack_test_settings();
        $callbackUrl = payment_callback_url($settings['base_url']);
    } catch (Throwable $error) {
        $pdo->commit();
        error_log('Fragrance Flair Paystack setup unavailable: ' . $error->getMessage());
        customer_json(['ok' => false, 'code' => 'payment_unavailable', 'message' => 'Test payments are not configured yet. Your order request has been saved; please try again later.'], 503);
    }

    $amountKobo = order_product_amount_kobo($pdo, (int) $order['id'], (int) $customer['id']);
    $pendingQuery = $pdo->prepare("SELECT * FROM payment_transactions WHERE order_id=:order_id AND customer_id=:customer_id AND payment_type='product' AND provider='paystack' AND status='pending' AND amount_kobo=:amount AND currency='NGN' ORDER BY id DESC LIMIT 1 FOR UPDATE");
    $pendingQuery->execute(['order_id' => $order['id'], 'customer_id' => $customer['id'], 'amount' => $amountKobo]);
    $transaction = $pendingQuery->fetch();
    if ($transaction && $transaction['authorization_url'] !== null && str_starts_with((string) $transaction['authorization_url'], 'https://checkout.paystack.com/')) {
        $pdo->commit();
        customer_json(['ok' => true, 'authorization_url' => $transaction['authorization_url'], 'reference' => $transaction['reference'], 'order_number' => $order['order_number'], 'message' => 'Continue to Paystack test checkout.']);
    }

    // A prior initialization may have succeeded even if the browser lost its response. Check that
    // reference with Paystack before retrying initialization or generating another charge attempt.
    if ($transaction) {
        try {
            $priorCheck = paystack_api_request('GET', 'transaction/verify/' . rawurlencode((string) $transaction['reference']), [], $settings['secret_key']);
        } catch (Throwable $error) {
            $pdo->commit();
            customer_json(['ok' => false, 'code' => 'payment_initialization_pending', 'message' => 'Paystack has not confirmed the earlier attempt. Your order and payment reference are retained; retry the status check shortly.'], 503);
        }
        $priorBody = $priorCheck['body'] ?? [];
        $priorData = $priorBody['data'] ?? [];
        if (($priorBody['status'] ?? false) === true && is_array($priorData)) {
            if (!paystack_transaction_identity_matches($priorData, $transaction, (string) $order['email'])) {
                $pdo->prepare("UPDATE payment_transactions SET status='failed',failure_reason='Verified transaction did not match the expected order, customer, amount, or currency.',verified_at=NOW(),updated_at=NOW() WHERE id=:id")->execute(['id' => $transaction['id']]);
                $pdo->prepare("UPDATE orders SET product_payment_status=CASE WHEN product_payment_status='paid' THEN 'paid' ELSE 'failed' END,payment_status=CASE WHEN payment_status='paid' THEN 'paid' ELSE 'failed' END WHERE id=:id AND customer_id=:customer_id")->execute(['id' => $order['id'], 'customer_id' => $customer['id']]);
                $pdo->commit();
                customer_json(['ok' => false, 'code' => 'payment_mismatch', 'message' => 'The previous test transaction did not match this order. No payment confirmation was recorded. Contact Fragrance Flair.'], 409);
            }
            if (strtolower((string) ($priorData['status'] ?? '')) === 'success') {
                $pdo->commit();
                record_product_payment($pdo, $transaction, 'success', isset($priorData['id']) ? (string) $priorData['id'] : null, null, true, paystack_success_timestamp($priorData));
                customer_json(['ok' => true, 'already_paid' => true, 'order_number' => $order['order_number'], 'message' => 'Your product payment was verified with Paystack.']);
            }
            $priorStatus = payment_status_from_provider($priorData['status'] ?? 'pending');
            if ($priorStatus === 'failed') {
                $pdo->prepare("UPDATE payment_transactions SET status='failed',failure_reason='Paystack reported a failed or abandoned test transaction.',verified_at=NOW(),updated_at=NOW() WHERE id=:id")->execute(['id' => $transaction['id']]);
                $pdo->prepare("UPDATE orders SET product_payment_status=CASE WHEN product_payment_status='paid' THEN 'paid' ELSE 'failed' END,payment_status=CASE WHEN payment_status='paid' THEN 'paid' ELSE 'failed' END WHERE id=:id AND customer_id=:customer_id")->execute(['id' => $order['id'], 'customer_id' => $customer['id']]);
                $transaction = null;
            } else {
                $priorUrl = (string) ($priorData['authorization_url'] ?? '');
                if (str_starts_with($priorUrl, 'https://checkout.paystack.com/') && strtolower((string) parse_url($priorUrl, PHP_URL_HOST)) === 'checkout.paystack.com') {
                    $pdo->prepare('UPDATE payment_transactions SET authorization_url=:url,provider_transaction_id=COALESCE(:provider_id,provider_transaction_id),updated_at=NOW() WHERE id=:id')->execute(['url' => $priorUrl, 'provider_id' => isset($priorData['id']) ? (string) $priorData['id'] : null, 'id' => $transaction['id']]);
                    $pdo->commit();
                    customer_json(['ok' => true, 'authorization_url' => $priorUrl, 'reference' => $transaction['reference'], 'order_number' => $order['order_number'], 'message' => 'Continue to Paystack test checkout.']);
                }
            }
        } elseif ((int) ($priorCheck['http_status'] ?? 0) !== 404) {
            $pdo->commit();
            customer_json(['ok' => false, 'code' => 'payment_initialization_pending', 'message' => 'Paystack has not confirmed the earlier attempt. Your order and payment reference are retained; retry shortly.'], 503);
        }
    }

    if (!$transaction) {
        $reference = 'FFP-' . (int) $order['id'] . '-' . strtoupper(bin2hex(random_bytes(10)));
        $insert = $pdo->prepare("INSERT INTO payment_transactions (order_id,customer_id,payment_type,provider,mode,reference,amount_kobo,currency,status) VALUES (:order_id,:customer_id,'product','paystack','test',:reference,:amount,'NGN','pending')");
        $insert->execute(['order_id' => $order['id'], 'customer_id' => $customer['id'], 'reference' => $reference, 'amount' => $amountKobo]);
        $transaction = [
            'id' => (int) $pdo->lastInsertId(), 'order_id' => (int) $order['id'], 'customer_id' => (int) $customer['id'],
            'payment_type' => 'product', 'provider' => 'paystack', 'mode' => 'test', 'reference' => $reference,
            'amount_kobo' => $amountKobo, 'currency' => 'NGN', 'status' => 'pending', 'provider_transaction_id' => null,
        ];
    }

    $payload = [
        'email' => (string) $order['email'],
        'amount' => $amountKobo,
        'currency' => 'NGN',
        'reference' => (string) $transaction['reference'],
        'callback_url' => $callbackUrl,
        'metadata' => [
            'order_id' => (int) $order['id'],
            'order_number' => (string) $order['order_number'],
            'customer_id' => (int) $customer['id'],
            'payment_type' => 'product',
            'mode' => 'test',
        ],
    ];

    // Keep the order lock while initializing so concurrent clicks reuse this one reference.
    try {
        $response = paystack_api_request('POST', 'transaction/initialize', $payload, $settings['secret_key']);
    } catch (Throwable $error) {
        // Keep the reference after an ambiguous network failure. A retry verifies this same
        // reference first, so it cannot accidentally initialize a second charge attempt.
        error_log('Fragrance Flair Paystack initialization transport failed.');
        $pdo->commit();
        customer_json(['ok' => false, 'code' => 'payment_initialization_pending', 'message' => 'Paystack did not confirm whether checkout was created. Your order and payment reference are retained; retry shortly to check the same attempt.'], 503);
    }
    $body = $response['body'] ?? [];
    $data = $body['data'] ?? [];
    $authorizationUrl = is_array($data) ? (string) ($data['authorization_url'] ?? '') : '';
    $referenceMatches = is_array($data) && isset($data['reference']) && hash_equals((string) $transaction['reference'], (string) $data['reference']);
    $host = strtolower((string) parse_url($authorizationUrl, PHP_URL_HOST));
    if (($body['status'] ?? false) !== true || !$referenceMatches || !str_starts_with($authorizationUrl, 'https://') || $host !== 'checkout.paystack.com') {
        $statusCode = (int) ($response['http_status'] ?? 0);
        if ($statusCode >= 400 && $statusCode < 500) {
            $failed = $pdo->prepare("UPDATE payment_transactions SET status='failed',failure_reason='Paystack rejected test payment initialization.',updated_at=NOW() WHERE id=:id AND status='pending'");
            $failed->execute(['id' => $transaction['id']]);
            $pdo->prepare("UPDATE orders SET product_payment_status=CASE WHEN product_payment_status='paid' THEN 'paid' ELSE 'failed' END,payment_status=CASE WHEN payment_status='paid' THEN 'paid' ELSE 'failed' END WHERE id=:id AND customer_id=:customer_id")->execute(['id' => $order['id'], 'customer_id' => $customer['id']]);
            $pdo->commit();
            customer_json(['ok' => false, 'code' => 'payment_initialization_failed', 'message' => 'Paystack could not start this test payment. Your order is saved and you can safely retry.'], 502);
        }
        $pdo->commit();
        customer_json(['ok' => false, 'code' => 'payment_initialization_pending', 'message' => 'Paystack did not confirm whether checkout was created. Your order is safe; retry shortly to check the same payment reference.'], 503);
    }

    $save = $pdo->prepare('UPDATE payment_transactions SET authorization_url=:url,provider_transaction_id=:provider_id,updated_at=NOW() WHERE id=:id AND status=\'pending\'');
    $save->execute(['url' => $authorizationUrl, 'provider_id' => isset($data['id']) ? (string) $data['id'] : null, 'id' => $transaction['id']]);
    $pdo->prepare("UPDATE orders SET product_payment_status=CASE WHEN product_payment_status='paid' THEN 'paid' ELSE 'pending' END,payment_status=CASE WHEN payment_status='paid' THEN 'paid' ELSE 'pending' END,payment_provider='paystack',payment_reference=:reference WHERE id=:id AND customer_id=:customer_id")->execute(['reference' => $transaction['reference'], 'id' => $order['id'], 'customer_id' => $customer['id']]);
    $pdo->commit();
    customer_json(['ok' => true, 'authorization_url' => $authorizationUrl, 'reference' => (string) $transaction['reference'], 'order_number' => (string) $order['order_number'], 'message' => 'Continue to Paystack test checkout.']);
} catch (Throwable $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('Fragrance Flair Paystack initialization failed: ' . $error->getMessage());
    customer_json(['ok' => false, 'code' => 'payment_initialization_failed', 'message' => 'The payment service is unavailable. Your order remains saved and can be retried safely.'], 503);
}
