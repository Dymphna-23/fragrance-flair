<?php
/** Return an owner's expired unpaid order snapshot for a fresh checkout quotation. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/customer_auth.php';
require_once __DIR__ . '/../includes/payments.php';

require_customer_post();
$customer = require_customer();
$orderId = filter_var($_POST['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($orderId === false) customer_json(['ok' => false, 'message' => 'Choose a valid quotation to renew.'], 422);

$pdo = db();
$orderQuery = $pdo->prepare('SELECT id,order_number,customer_id,order_status,payment_status,product_payment_status,quote_accepted_at_utc,contact_name,contact_phone,shipping_address_line1,shipping_address_line2,shipping_city,shipping_state_region,delivery_instructions FROM orders WHERE id=:id AND customer_id=:customer_id LIMIT 1');
$orderQuery->execute(['id' => $orderId, 'customer_id' => $customer['id']]);
$order = $orderQuery->fetch();
if (!$order) customer_json(['ok' => false, 'message' => 'The quotation was not found for your account.'], 404);

$paidAttempt = $pdo->prepare("SELECT 1 FROM payment_transactions WHERE order_id=:id AND customer_id=:customer_id AND payment_type='product' AND status='success' AND verified_at IS NOT NULL LIMIT 1");
$paidAttempt->execute(['id' => $orderId, 'customer_id' => $customer['id']]);
if ($order['payment_status'] === 'paid' || $order['product_payment_status'] === 'paid' || $paidAttempt->fetchColumn()) {
    customer_json(['ok' => false, 'code' => 'quotation_already_paid', 'message' => 'This order already has a paid product balance and cannot be renewed.'], 409);
}
if (!in_array($order['order_status'], ['quote_requested','pending_payment'], true)) {
    customer_json(['ok' => false, 'code' => 'quotation_not_renewable', 'message' => 'This order is no longer eligible for quotation renewal.'], 409);
}
if (!quotation_expired($order['quote_accepted_at_utc'])) {
    customer_json(['ok' => false, 'code' => 'quotation_not_expired', 'quote_expires_at_utc' => quotation_expires_at_utc($order['quote_accepted_at_utc']), 'message' => 'This quotation is still valid. Continue with its existing order.'], 409);
}

$itemsQuery = $pdo->prepare('SELECT product_slug_snapshot AS slug,product_name_snapshot AS name,unit_price AS price,quantity FROM order_items WHERE order_id=:id ORDER BY id');
$itemsQuery->execute(['id' => $orderId]);
$items = $itemsQuery->fetchAll();
if (!$items) customer_json(['ok' => false, 'code' => 'quotation_items_unavailable', 'message' => 'This order has no item snapshot to renew. Contact Fragrance Flair for help.'], 409);

customer_json([
    'ok' => true,
    'order_id' => (int) $order['id'],
    'order_number' => (string) $order['order_number'],
    'quote_expires_at_utc' => quotation_expires_at_utc($order['quote_accepted_at_utc']),
    'items' => $items,
    'address' => [
        'recipient_name' => (string) $order['contact_name'],
        'phone' => (string) $order['contact_phone'],
        'address_line1' => (string) $order['shipping_address_line1'],
        'address_line2' => (string) ($order['shipping_address_line2'] ?? ''),
        'city' => (string) $order['shipping_city'],
        'state_region' => (string) $order['shipping_state_region'],
        'delivery_instructions' => (string) ($order['delivery_instructions'] ?? ''),
    ],
]);
