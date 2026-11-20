<?php
/** Save a signed-in customer's delivery details and create a price-verified pending order. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/customer_auth.php';
require_once __DIR__ . '/../includes/storefront_catalog.php';
require_customer_post();
$customer = require_customer();

$rawCart = (string) ($_POST['cart'] ?? '');
$cart = json_decode($rawCart, true);
$recipient = trim((string) ($_POST['recipient_name'] ?? ''));
$phone = trim((string) ($_POST['phone'] ?? ''));
$line1 = trim((string) ($_POST['address_line1'] ?? ''));
$line2 = trim((string) ($_POST['address_line2'] ?? ''));
$city = trim((string) ($_POST['city'] ?? ''));
$state = trim((string) ($_POST['state_region'] ?? ''));
$instructions = trim((string) ($_POST['delivery_instructions'] ?? ''));

if (!is_array($cart) || count($cart) < 1 || count($cart) > 50) {
    customer_json(['ok' => false, 'message' => 'Your bag is empty or too large. Please review it and try again.'], 422);
}
if (mb_strlen($recipient) < 2 || mb_strlen($recipient) > 190 || strlen($phone) < 7 || strlen($phone) > 32
    || $line1 === '' || mb_strlen($line1) > 255 || $city === '' || mb_strlen($city) > 100
    || $state === '' || mb_strlen($state) > 100 || mb_strlen($line2) > 255 || mb_strlen($instructions) > 500) {
    customer_json(['ok' => false, 'message' => 'Complete the required delivery fields with valid details.'], 422);
}

// Accept only product slugs and quantities; prices, names and discounts come from server-owned price lists.
$catalog = storefront_products();
$verified = [];
foreach ($cart as $line) {
    $slug = is_array($line) ? (string) ($line['slug'] ?? '') : '';
    $quantity = is_array($line) ? filter_var($line['quantity'] ?? null, FILTER_VALIDATE_INT) : false;
    if ($slug === '' || !isset($catalog[$slug]) || $quantity === false || $quantity < 1 || $quantity > 99) {
        customer_json(['ok' => false, 'message' => 'One of the items in your bag is unavailable. Please refresh your bag and try again.'], 422);
    }
    if (isset($verified[$slug])) {
        $verified[$slug]['quantity'] += $quantity;
    } else {
        $verified[$slug] = ['product' => $catalog[$slug], 'quantity' => $quantity];
    }
    if ($verified[$slug]['quantity'] > 99) {
        customer_json(['ok' => false, 'message' => 'An item quantity is above the allowed limit.'], 422);
    }
}

$itemsTotal = 0;
$bakhoorCount = 0;
foreach ($verified as $line) {
    $lineTotal = $line['product']['price'] * $line['quantity'];
    $itemsTotal += $lineTotal;
    if ($line['product']['category'] === 'bakhoor') $bakhoorCount += $line['quantity'];
}
$discount = intdiv($bakhoorCount, 2) * 1500;
$subtotal = max(0, $itemsTotal - $discount);
$deliveryFee = 0; // Delivery price is quoted after the address is checked; never imply free delivery here.

try {
    $pdo = db();
    $pdo->beginTransaction();
    $addressQuery = $pdo->prepare('SELECT id FROM customer_addresses WHERE customer_id = :customer_id AND recipient_name = :recipient AND phone = :phone AND address_line1 = :line1 AND COALESCE(address_line2, \'\') = :line2 AND city = :city AND state_region = :state LIMIT 1');
    $addressQuery->execute(['customer_id' => $customer['id'], 'recipient' => $recipient, 'phone' => $phone, 'line1' => $line1, 'line2' => $line2, 'city' => $city, 'state' => $state]);
    $addressId = $addressQuery->fetchColumn();
    if (!$addressId) {
        $addressCount = $pdo->prepare('SELECT COUNT(*) FROM customer_addresses WHERE customer_id = :customer_id');
        $addressCount->execute(['customer_id' => $customer['id']]);
        $isDefault = (int) $addressCount->fetchColumn() === 0 ? 1 : 0;
        $saveAddress = $pdo->prepare('INSERT INTO customer_addresses (customer_id, label, recipient_name, phone, address_line1, address_line2, city, state_region, delivery_instructions, is_default) VALUES (:customer_id, :label, :recipient, :phone, :line1, :line2, :city, :state, :instructions, :is_default)');
        $saveAddress->execute(['customer_id' => $customer['id'], 'label' => 'Delivery', 'recipient' => $recipient, 'phone' => $phone, 'line1' => $line1, 'line2' => $line2 !== '' ? $line2 : null, 'city' => $city, 'state' => $state, 'instructions' => $instructions !== '' ? $instructions : null, 'is_default' => $isDefault]);
        $addressId = (int) $pdo->lastInsertId();
    } else {
        $addressId = (int) $addressId;
    }

    $orderNumber = 'FF-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
    $createOrder = $pdo->prepare("INSERT INTO orders (order_number, customer_id, shipping_address_id, contact_name, contact_email, contact_phone, shipping_address_line1, shipping_address_line2, shipping_city, shipping_state_region, delivery_instructions, subtotal, discount_amount, delivery_fee, total_amount, currency, order_status, payment_status) VALUES (:order_number, :customer_id, :address_id, :name, :email, :phone, :line1, :line2, :city, :state, :instructions, :subtotal, :discount, :delivery_fee, :total_amount, 'NGN', 'pending_payment', 'unpaid')");
    $createOrder->execute(['order_number' => $orderNumber, 'customer_id' => $customer['id'], 'address_id' => $addressId, 'name' => $recipient, 'email' => $customer['email'], 'phone' => $phone, 'line1' => $line1, 'line2' => $line2 !== '' ? $line2 : null, 'city' => $city, 'state' => $state, 'instructions' => $instructions !== '' ? $instructions : null, 'subtotal' => $subtotal, 'discount' => $discount, 'delivery_fee' => $deliveryFee, 'total_amount' => $subtotal + $deliveryFee]);
    $orderId = (int) $pdo->lastInsertId();
    $insertItem = $pdo->prepare('INSERT INTO order_items (order_id, product_name_snapshot, product_slug_snapshot, category_slug_snapshot, size_snapshot, unit_price, quantity, line_total) VALUES (:order_id, :name, :slug, :category, :size, :unit_price, :quantity, :line_total)');
    foreach ($verified as $line) {
        $product = $line['product'];
        $insertItem->execute(['order_id' => $orderId, 'name' => $product['name'], 'slug' => $product['slug'], 'category' => $product['category'], 'size' => $product['size'], 'unit_price' => $product['price'], 'quantity' => $line['quantity'], 'line_total' => $product['price'] * $line['quantity']]);
    }
    $pdo->commit();
    customer_json(['ok' => true, 'message' => 'Your order details have been saved. Payment is not available yet; we will show payment instructions here once online payment is configured.', 'order_number' => $orderNumber, 'order_total' => $subtotal + $deliveryFee]);
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('Fragrance Flair order creation failed: ' . $exception->getMessage());
    customer_json(['ok' => false, 'message' => 'We could not save this order. Please try again later.'], 503);
}
