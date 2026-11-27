<?php
/** Verify the signed-in customer's Paystack transaction directly with Paystack. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/customer_auth.php';
require_once __DIR__ . '/../includes/payments.php';

require_customer_post();
$customer = require_customer();
$reference = trim((string) ($_POST['reference'] ?? ''));
if (!preg_match('/^[A-Za-z0-9.=-]{1,100}$/', $reference)) customer_json(['ok' => false, 'message' => 'A valid payment reference is required.'], 422);
try {
    $settings = paystack_test_settings();
} catch (Throwable $error) {
    customer_json(['ok' => false, 'message' => 'Test payment verification is unavailable. Please retry later.'], 503);
}

$pdo = db();
$find = $pdo->prepare("SELECT t.*,o.order_number,ca.email FROM payment_transactions t INNER JOIN orders o ON o.id=t.order_id AND o.customer_id=t.customer_id INNER JOIN customer_accounts ca ON ca.customer_id=t.customer_id WHERE t.reference=:reference AND t.customer_id=:customer_id AND t.payment_type='product' AND t.provider='paystack' AND t.mode='test' LIMIT 1");
$find->execute(['reference' => $reference, 'customer_id' => $customer['id']]);
$transaction = $find->fetch();
if (!$transaction) customer_json(['ok' => false, 'message' => 'The payment was not found for your account.'], 404);
if ($transaction['status'] === 'success') {
    customer_json(['ok' => true, 'status' => 'success', 'verified' => true, 'order_id' => (int) $transaction['order_id'], 'order_number' => $transaction['order_number'], 'message' => 'Your product payment has been verified.']);
}

try {
    $result = paystack_api_request('GET', 'transaction/verify/' . rawurlencode($reference), [], $settings['secret_key']);
} catch (Throwable $error) {
    error_log('Fragrance Flair Paystack verification request failed.');
    customer_json(['ok' => false, 'status' => 'pending', 'message' => 'Payment verification is still pending. This page will not treat the redirect as proof of payment. Please retry shortly.'], 503);
}
$body = $result['body'] ?? [];
$data = $body['data'] ?? [];
if (($body['status'] ?? false) !== true || !is_array($data)) {
    customer_json(['ok' => false, 'status' => 'pending', 'message' => 'Paystack has not returned a final payment result yet. Please retry shortly.'], 202);
}

$matches = paystack_transaction_matches($data, $transaction, (string) $transaction['email']);
$providerStatus = strtolower((string) ($data['status'] ?? ''));
if ($providerStatus === 'success' && !$matches) {
    record_product_payment($pdo, $transaction, 'failed', isset($data['id']) ? (string) $data['id'] : null, 'Verified transaction did not match the expected order, customer, amount, or currency.', true);
    customer_json(['ok' => false, 'status' => 'failed', 'order_id' => (int) $transaction['order_id'], 'order_number' => $transaction['order_number'], 'message' => 'Payment could not be matched to this order. No paid confirmation was recorded. Contact Fragrance Flair for assistance.'], 409);
}

$status = $matches ? 'success' : payment_status_from_provider($providerStatus);
$reason = $status === 'failed' ? 'Paystack reported a failed or abandoned test transaction.' : null;
record_product_payment($pdo, $transaction, $status, isset($data['id']) ? (string) $data['id'] : null, $reason, $status !== 'pending', $status === 'success' ? paystack_success_timestamp($data) : null);
customer_json([
    'ok' => true,
    'status' => $status,
    'verified' => $status === 'success',
    'order_id' => (int) $transaction['order_id'],
    'order_number' => $transaction['order_number'],
    'message' => match ($status) {
        'success' => 'Your product payment has been verified.',
        'failed' => 'This test payment did not complete. Your order remains saved and you may retry.',
        default => 'Paystack is still processing this test payment. We will confirm it when verification completes.',
    },
], $status === 'pending' ? 202 : 200);
