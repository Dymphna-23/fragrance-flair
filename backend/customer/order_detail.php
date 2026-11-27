<?php
/** Return a saved order and its item snapshots only to the owning signed-in customer. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/customer_auth.php';

$customer = require_customer();
$rawOrderId = $_GET['order_id'] ?? null;
$hasOrderId = is_string($rawOrderId) && $rawOrderId !== '';
$orderId = $hasOrderId ? filter_var($rawOrderId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : null;
$rawOrderNumber = $_GET['order_number'] ?? '';
$orderNumber = is_string($rawOrderNumber) ? trim($rawOrderNumber) : '';
if (($rawOrderId !== null && !$hasOrderId) || ($hasOrderId && $orderId === false) || (!$hasOrderId && ($orderNumber === '' || strlen($orderNumber) > 32))) {
    customer_json(['ok' => false, 'message' => 'Choose a valid order.'], 422);
}

try {
    $pdo = db();
    if ($orderId !== null && $orderId !== false) {
        $orderQuery = $pdo->prepare('SELECT id,order_number,created_at,order_status,subtotal,discount_amount,currency,delivery_fee,total_amount,contact_name,contact_phone,shipping_address_line1,shipping_address_line2,shipping_city,shipping_state_region,shipping_postal_code,shipping_landmark,delivery_instructions FROM orders WHERE id=:order_id AND customer_id=:customer_id LIMIT 1');
        $orderQuery->execute(['order_id' => $orderId, 'customer_id' => $customer['id']]);
    } else {
        $orderQuery = $pdo->prepare('SELECT id,order_number,created_at,order_status,subtotal,discount_amount,currency,delivery_fee,total_amount,contact_name,contact_phone,shipping_address_line1,shipping_address_line2,shipping_city,shipping_state_region,shipping_postal_code,shipping_landmark,delivery_instructions FROM orders WHERE order_number=:order_number AND customer_id=:customer_id LIMIT 1');
        $orderQuery->execute(['order_number' => $orderNumber, 'customer_id' => $customer['id']]);
    }
    $order = $orderQuery->fetch();
    if (!$order) customer_json(['ok' => false, 'message' => 'That order was not found in your account.'], 404);

    $itemsQuery = $pdo->prepare('SELECT product_name_snapshot AS product_name,product_slug_snapshot AS product_slug,category_slug_snapshot AS category_slug,size_snapshot AS size,unit_price,quantity,line_total FROM order_items WHERE order_id=:order_id ORDER BY id');
    $itemsQuery->execute(['order_id' => $order['id']]);
    $order['items'] = $itemsQuery->fetchAll();
    unset($order['id']); // Internal row IDs are not needed by the customer interface.
    customer_json(['ok' => true, 'order' => $order]);
} catch (Throwable $exception) {
    error_log('Fragrance Flair customer order detail failed: ' . $exception->getMessage());
    customer_json(['ok' => false, 'message' => 'Order details are temporarily unavailable. Please try again.'], 503);
}
