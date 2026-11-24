<?php
/** Return public catalogue prices for a cart; no customer or address data is included. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/customer_auth.php';
require_once __DIR__ . '/../includes/storefront_catalog.php';
require_once __DIR__ . '/../includes/order_quote.php';

require_customer_post();
$cart = json_decode((string) ($_POST['cart'] ?? ''), true);
try {
    $quote = build_order_quote($cart, storefront_products());
    $quote['quote_token'] = order_quote_signature($quote, csrf_token());
    customer_json(['ok' => true, 'quote' => $quote]);
} catch (InvalidArgumentException $exception) {
    customer_json(['ok' => false, 'message' => $exception->getMessage()], 422);
} catch (Throwable $exception) {
    error_log('Fragrance Flair price quote failed: ' . $exception->getMessage());
    customer_json(['ok' => false, 'message' => 'We could not verify current product prices. Please try again.'], 503);
}
