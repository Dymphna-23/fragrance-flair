<?php
declare(strict_types=1);

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) throw new RuntimeException('FAIL: ' . $message);
};

$root = __DIR__ . '/../';
$migration = file_get_contents($root . 'schema/009_delivery_payment_confirmation.sql');
$runner = file_get_contents($root . 'scripts/migrate_delivery_payment_confirmation.php');
$helper = file_get_contents($root . 'includes/order_delivery.php');
$ordersPage = file_get_contents(__DIR__ . '/../../admin/orders.php');
$customerEndpoint = file_get_contents(__DIR__ . '/../customer/orders.php');
$profileScript = file_get_contents(__DIR__ . '/../../js/profile.js');

$assert(is_string($migration) && str_contains($migration, "'awaiting_transfer'") && str_contains($migration, 'CREATE TABLE IF NOT EXISTS'), 'Migration adds awaiting_transfer and creates its audit table safely on rerun.');
$assert(is_string($migration) && str_contains($migration, 'UNIQUE KEY uq_order_delivery_payment_confirmation_order (order_id)'), 'The database prevents duplicate confirmations for one order.');
$assert(is_string($migration) && str_contains($migration, "delivery_payment_status IN ('not_confirmed','pending')") && !str_contains(strtoupper($migration), 'DELETE FROM') && !str_contains($migration, "delivery_payment_status='paid'"), 'Legacy mapping does not delete records or infer a paid transfer.');
$assert(is_string($runner) && str_contains($runner, "PHP_SAPI !== 'cli'") && str_contains($runner, 'information_schema') && str_contains($runner, 'connectedDatabase !== $configuredDatabase'), 'The migration is CLI-only, verifies the configured database, and inspects its schema.');
$assert(is_string($helper) && str_contains($helper, "delivery_payment_status='awaiting_transfer'") && str_contains($helper, "delivery_payment_status='paid'") && str_contains($helper, 'FOR UPDATE'), 'Fee saving and receipt confirmation use separate delivery states under a row lock.');
$assert(is_string($helper) && str_contains($helper, "'confirmed_by' => (int) \$user['id']") && str_contains($helper, 'confirmed_at_utc') && str_contains($helper, 'savedAmount'), 'Confirmation stores the verified saved amount, timestamp, and staff identity.');
$assert(is_string($ordersPage) && str_contains($ordersPage, "'confirm_delivery_payment'") && str_contains($ordersPage, 'require_valid_csrf') && !str_contains($ordersPage, "UPDATE orders SET product_payment_status='paid'"), 'CRM confirmation uses its CSRF-protected action without changing product-payment state.');
$assert(is_string($customerEndpoint) && str_contains($customerEndpoint, 'delivery_payment_status') && str_contains($customerEndpoint, 'delivery_payment_confirmed_at'), 'Customer history returns delivery status and confirmation date.');
$assert(is_string($profileScript) && str_contains($profileScript, 'Awaiting transfer') && str_contains($profileScript, 'Confirmed ${utcDateLabel'), 'The customer profile labels pending transfer and displays the UTC confirmation date.');

fwrite(STDOUT, "PASS: $checks delivery-payment schema and wiring checks.\n");
