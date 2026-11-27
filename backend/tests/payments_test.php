<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/payments.php';

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) throw new RuntimeException('FAIL: ' . $message);
};
$rejects = static function (callable $operation, string $message) use ($assert): void {
    try { $operation(); } catch (InvalidArgumentException) { $assert(true, $message); return; }
    $assert(false, $message);
};

$assert(payment_amount_to_kobo('33000.00') === 3300000, 'Naira values convert to integer kobo.');
$assert(payment_amount_to_kobo('1.5') === 150, 'Single decimal places are normalized.');
$assert(payment_amount_to_kobo('0.01') === 1, 'One kobo converts precisely.');
$rejects(static fn() => payment_amount_to_kobo('-1.00'), 'Negative amounts are rejected.');
$rejects(static fn() => payment_amount_to_kobo('1.001'), 'Amounts beyond two decimal places are rejected.');
$rejects(static fn() => payment_amount_to_kobo('1e4'), 'Scientific notation is rejected.');

$utc = new DateTimeZone('UTC');
$acceptedAt = '2026-11-22 10:00:00';
$assert(!quotation_expired($acceptedAt, new DateTimeImmutable('2026-11-22 10:00:00', $utc)), 'A quotation is valid immediately after it is accepted.');
$assert(!quotation_expired($acceptedAt, new DateTimeImmutable('2026-11-24 09:59:59', $utc)), 'A quotation remains valid immediately before 48 hours.');
$assert(quotation_expired($acceptedAt, new DateTimeImmutable('2026-11-24 10:00:00', $utc)), 'A quotation expires exactly at 48 hours.');
$assert(quotation_expired($acceptedAt, new DateTimeImmutable('2026-11-24 10:00:01', $utc)), 'A quotation remains expired after 48 hours.');
$assert(quotation_expired(null, new DateTimeImmutable('2026-11-22 10:00:00', $utc)), 'Legacy orders without a reliable acceptance time fail safely as expired.');
$assert(quotation_expires_at_utc($acceptedAt) === '2026-11-24 10:00:00', 'The expiry instant is calculated from the stored UTC acceptance time.');
$assert(!payment_completed_after_quote_expiry($acceptedAt, '2026-11-24T09:59:59+00:00'), 'A payment completed just before quotation expiry is not late.');
$assert(payment_completed_after_quote_expiry($acceptedAt, '2026-11-24T10:00:00+00:00'), 'A payment completed at quotation expiry requires review.');
$assert(payment_completed_after_quote_expiry(null, '2026-11-22T10:00:00+00:00'), 'A payment without a verifiable accepted-quote timestamp requires review.');

$assert(payment_status_from_provider('success') === 'success', 'Only success maps to a successful provider state.');
$assert(payment_status_from_provider('failed') === 'failed', 'Failed provider state remains failed.');
$assert(payment_status_from_provider('abandoned') === 'failed', 'Abandoned provider state does not become paid.');
$assert(payment_status_from_provider('pending') === 'pending', 'Pending provider state remains pending.');
$assert(payment_status_from_provider('ongoing') === 'pending', 'Ongoing provider state remains pending.');

$raw = '{"event":"charge.success","data":{"reference":"FFP-1-ABC"}}';
$secret = 'whsec_synthetic-signing-secret';
$timestamp = '1764000000';
$signature = hash_hmac('sha512', $timestamp . '.' . $raw, $secret);
$assert(valid_paystack_webhook_signature("t={$timestamp},v1=whk_synthetic:{$signature}", $raw, $secret, (int) $timestamp), 'Timestamped Paystack webhook signature verifies over the exact raw body.');
$assert(!valid_paystack_webhook_signature("t={$timestamp},v1=whk_synthetic:{$signature}", $raw . ' ', $secret, (int) $timestamp), 'Webhook signature rejects a changed raw body.');
$assert(!valid_paystack_webhook_signature("t=" . ((int) $timestamp - 301) . ",v1=whk_synthetic:{$signature}", $raw, $secret, (int) $timestamp), 'Webhook signature rejects a stale timestamp.');
$wrong = str_repeat('0', 128);
$assert(valid_paystack_webhook_signature("t={$timestamp},v1=whk_old:{$wrong},v1=whk_new:{$signature}", $raw, $secret, (int) $timestamp), 'Webhook signature accepts any current matching v1 signature.');
$legacy = hash_hmac('sha512', $raw, 'sk_test_synthetic-key');
$assert(valid_legacy_paystack_signature($legacy, $raw, 'sk_test_synthetic-key'), 'Legacy Paystack raw-body signature verifies while migrating webhook setup.');

$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SCRIPT_NAME'] = '/fragrance-flair/backend/customer/start_product_payment.php';
$assert(payment_callback_url('') === 'http://localhost/fragrance-flair/payment-return.html', 'Local payment callback resolves to the storefront root.');
$_SERVER['HTTP_HOST'] = 'store.example.invalid';
$remoteCallbackRejected = false;
try { payment_callback_url(''); } catch (RuntimeException) { $remoteCallbackRejected = true; }
$assert($remoteCallbackRejected, 'Remote payment callback requires an explicit private base URL.');
$assert(payment_callback_url('https://store.example.invalid/shop/') === 'https://store.example.invalid/shop/payment-return.html', 'Configured callback uses the configured storefront path.');

$transaction = [
    'reference' => 'FFP-42-ABCDEF', 'amount_kobo' => 3300000, 'currency' => 'NGN',
    'order_id' => 42, 'customer_id' => 7,
];
$providerData = [
    'reference' => 'FFP-42-ABCDEF', 'status' => 'success', 'amount' => 3300000, 'currency' => 'NGN',
    'customer' => ['email' => 'customer@example.invalid'],
    'metadata' => ['order_id' => 42, 'customer_id' => 7, 'payment_type' => 'product', 'mode' => 'test'],
];
$assert(paystack_transaction_matches($providerData, $transaction, 'customer@example.invalid'), 'A matching success includes the saved order, customer, email, amount, currency and payment type.');
$tampered = $providerData; $tampered['amount'] = 1;
$assert(!paystack_transaction_matches($tampered, $transaction, 'customer@example.invalid'), 'Mismatched provider amount is rejected.');
$tampered = $providerData; $tampered['currency'] = 'USD';
$assert(!paystack_transaction_matches($tampered, $transaction, 'customer@example.invalid'), 'Mismatched provider currency is rejected.');
$tampered = $providerData; $tampered['metadata']['customer_id'] = 8;
$assert(!paystack_transaction_matches($tampered, $transaction, 'customer@example.invalid'), "Another customer's transaction metadata is rejected.");
$tampered = $providerData; $tampered['metadata']['payment_type'] = 'delivery';
$assert(!paystack_transaction_matches($tampered, $transaction, 'customer@example.invalid'), 'A delivery transaction cannot satisfy a product payment.');
$tampered = $providerData; $tampered['reference'] = 'OTHER-REFERENCE';
$assert(!paystack_transaction_matches($tampered, $transaction, 'customer@example.invalid'), 'A reused or mismatched transaction reference is rejected.');
$tampered = $providerData; $tampered['status'] = 'pending';
$assert(!paystack_transaction_matches($tampered, $transaction, 'customer@example.invalid'), 'A pending provider transaction is never accepted as paid.');
$assert(!paystack_transaction_matches($providerData, $transaction, 'other@example.invalid'), 'A different registered customer email is rejected.');

$GLOBALS['FF_PAYSTACK_TEST_TRANSPORT'] = static fn(string $method, string $path, array $payload, string $key): array => ['http_status' => 200, 'body' => ['status' => true, 'data' => ['reference' => $payload['reference'] ?? 'stub']]];
$stubResponse = paystack_api_request('POST', 'transaction/initialize', ['reference' => 'stub-ref'], 'sk_test_not-used');
$assert(($stubResponse['body']['data']['reference'] ?? '') === 'stub-ref', 'Paystack requests can be isolated behind a test transport without network access.');
unset($GLOBALS['FF_PAYSTACK_TEST_TRANSPORT']);

fwrite(STDOUT, "Paystack helper checks passed: {$checks}. No provider API request was made.\n");
