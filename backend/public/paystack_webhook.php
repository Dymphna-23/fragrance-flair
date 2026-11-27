<?php
/** Paystack test webhook: validate the raw-body signature and independently verify successful charges. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/payments.php';

function webhook_response(int $status, array $body): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') webhook_response(405, ['ok' => false, 'message' => 'POST required.']);
try {
    $settings = paystack_test_settings();
} catch (Throwable $error) {
    webhook_response(503, ['ok' => false, 'message' => 'Test webhook processing is unavailable.']);
}
$rawBody = file_get_contents('php://input');
if (!is_string($rawBody) || $rawBody === '' || strlen($rawBody) > 1048576) webhook_response(400, ['ok' => false, 'message' => 'Invalid webhook request.']);

$signature = (string) ($_SERVER['HTTP_PAYSTACK_SIGNATURE'] ?? '');
$legacySignature = (string) ($_SERVER['HTTP_X_PAYSTACK_SIGNATURE'] ?? '');
$signatureValid = $settings['webhook_secret'] !== ''
    ? valid_paystack_webhook_signature($signature, $rawBody, $settings['webhook_secret'])
    : valid_legacy_paystack_signature($legacySignature, $rawBody, $settings['secret_key']);
if (!$signatureValid) webhook_response(401, ['ok' => false, 'message' => 'Invalid Paystack signature.']);

$event = json_decode($rawBody, true);
if (!is_array($event) || !is_string($event['event'] ?? null) || !is_array($event['data'] ?? null)) webhook_response(400, ['ok' => false, 'message' => 'Invalid webhook body.']);
if ($event['event'] !== 'charge.success') webhook_response(200, ['ok' => true, 'ignored' => true]);
$reference = trim((string) ($event['data']['reference'] ?? ''));
if (!preg_match('/^[A-Za-z0-9.=-]{1,100}$/', $reference)) webhook_response(400, ['ok' => false, 'message' => 'Invalid transaction reference.']);

$pdo = db();
$find = $pdo->prepare("SELECT t.*,o.order_number,ca.email FROM payment_transactions t INNER JOIN orders o ON o.id=t.order_id AND o.customer_id=t.customer_id INNER JOIN customer_accounts ca ON ca.customer_id=t.customer_id WHERE t.reference=:reference AND t.payment_type='product' AND t.provider='paystack' AND t.mode='test' LIMIT 1");
$find->execute(['reference' => $reference]);
$transaction = $find->fetch();
if (!$transaction) webhook_response(200, ['ok' => true, 'ignored' => true]);
if ($transaction['status'] === 'success') webhook_response(200, ['ok' => true, 'duplicate' => true]);

try {
    $result = paystack_api_request('GET', 'transaction/verify/' . rawurlencode($reference), [], $settings['secret_key']);
} catch (Throwable $error) {
    error_log('Fragrance Flair Paystack webhook verification request failed.');
    webhook_response(503, ['ok' => false, 'message' => 'Payment verification is temporarily unavailable.']);
}
$body = $result['body'] ?? [];
$data = $body['data'] ?? [];
if (($body['status'] ?? false) !== true || !is_array($data)) webhook_response(503, ['ok' => false, 'message' => 'Payment verification is still pending.']);

$matches = paystack_transaction_matches($data, $transaction, (string) $transaction['email']);
$providerStatus = strtolower((string) ($data['status'] ?? ''));
if ($providerStatus === 'success' && !$matches) {
    record_product_payment($pdo, $transaction, 'failed', isset($data['id']) ? (string) $data['id'] : null, 'Verified transaction did not match the expected order, customer, amount, or currency.', true);
    error_log('Fragrance Flair Paystack webhook transaction mismatch for a local reference.');
    webhook_response(200, ['ok' => true, 'recorded' => false]);
}
$status = $matches ? 'success' : payment_status_from_provider($providerStatus);
$reason = $status === 'failed' ? 'Paystack reported a failed or abandoned test transaction.' : null;
record_product_payment($pdo, $transaction, $status, isset($data['id']) ? (string) $data['id'] : null, $reason, $status !== 'pending', $status === 'success' ? paystack_success_timestamp($data) : null);
webhook_response(200, ['ok' => true, 'recorded' => $status === 'success', 'status' => $status]);
