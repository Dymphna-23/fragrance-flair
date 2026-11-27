<?php
/** Exercise the real Paystack initializer through its injected local transport stub. */
declare(strict_types=1);

$input = json_decode((string) stream_get_contents(STDIN), true);
if (!is_array($input) || !isset($input['customer_id'], $input['email'], $input['order_id'], $input['capture_path'])) {
    fwrite(STDERR, "Invalid worker input.\n");
    exit(2);
}

putenv('FF_ENV=local');
putenv('FF_PAYSTACK_ENABLED=true');
putenv('FF_PAYMENT_MODE=test');
putenv('FF_PAYSTACK_TEST_PUBLIC_KEY=pk_test_stub_only');
putenv('FF_PAYSTACK_TEST_SECRET_KEY=sk_test_stub_only');
putenv('FF_BASE_URL=http://127.0.0.1:8012');

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/customer_auth.php';
require_once __DIR__ . '/../includes/payments.php';

$_SESSION['customer_id'] = (int) $input['customer_id'];
$_SESSION['customer_name'] = 'Temporary Payment Customer';
$_SESSION['customer_email'] = (string) $input['email'];
$csrfToken = csrf_token();
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['csrf_token' => $csrfToken, 'order_id' => (string) $input['order_id']];

$GLOBALS['FF_PAYSTACK_TEST_TRANSPORT'] = static function (string $method, string $path, array $payload, string $secretKey) use ($input): array {
    file_put_contents((string) $input['capture_path'], json_encode([
        'method' => $method,
        'path' => $path,
        'payload' => $payload,
    ], JSON_THROW_ON_ERROR));
    return [
        'http_status' => 200,
        'body' => ['status' => true, 'data' => [
            'authorization_url' => 'https://checkout.paystack.com/local-stub-session',
            'reference' => $payload['reference'],
            'id' => 'local-stub-transaction',
        ]],
    ];
};

require __DIR__ . '/../customer/start_product_payment.php';
