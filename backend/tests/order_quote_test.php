<?php
/** Small database-free regression checks for trusted quote calculations. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/order_quote.php';

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$catalogue = [
    'sandal-oud' => ['slug' => 'sandal-oud', 'name' => 'Sandal Oud', 'price' => 3000, 'category' => 'bakhoor', 'size' => '50ml'],
    'red-tobacco' => ['slug' => 'red-tobacco', 'name' => 'Red Tobacco', 'price' => 2500, 'category' => 'perfume-oils', 'size' => '10ml'],
];
$quote = build_order_quote([
    ['slug' => 'sandal-oud', 'quantity' => 2],
    ['slug' => 'red-tobacco', 'quantity' => 1],
], $catalogue);
check($quote['items_total'] === 8500.0, 'Server catalogue prices should determine item total.');
check($quote['discount'] === 1500.0 && $quote['subtotal'] === 7000.0, 'Bakhoor pair discount should be calculated server-side.');
check($quote['delivery_fee'] === null && $quote['total_amount'] === null, 'Unknown delivery and final amount must remain NULL.');

$signature = order_quote_signature($quote, 'session-csrf-secret');
$changed = $catalogue;
$changed['sandal-oud']['price'] = 3500;
$changedQuote = build_order_quote([['slug' => 'sandal-oud', 'quantity' => 2]], $changed);
check(!hash_equals($signature, order_quote_signature($changedQuote, 'session-csrf-secret')), 'A changed catalogue price must invalidate quote acceptance.');
check(!hash_equals($signature, order_quote_signature($quote, 'another-session')), 'Quote acceptance must be session-bound.');

$address = ['recipient_name' => 'Test Customer', 'phone' => '08000000000', 'address_line1' => '1 Test Street', 'address_line2' => '', 'city' => 'Lagos', 'state_region' => 'Lagos', 'delivery_instructions' => ''];
$fingerprint = order_request_fingerprint(101, $quote, null, $address);
check(hash_equals($fingerprint, order_request_fingerprint(101, $quote, null, $address)), 'Equivalent normalized requests must have stable fingerprints.');
check(!hash_equals($fingerprint, order_request_fingerprint(102, $quote, null, $address)), 'Customer identity must be included in the request fingerprint.');
check(!hash_equals($fingerprint, order_request_fingerprint(101, $quote, 3, $address)), 'The selected address ID must be included in the request fingerprint.');
$changedAddress = $address;
$changedAddress['city'] = 'Abuja';
check(!hash_equals($fingerprint, order_request_fingerprint(101, $quote, null, $changedAddress)), 'Address changes must produce a different request fingerprint.');
$reorderedQuote = build_order_quote([
    ['slug' => 'red-tobacco', 'quantity' => 1],
    ['slug' => 'sandal-oud', 'quantity' => 2],
], $catalogue);
check(hash_equals($fingerprint, order_request_fingerprint(101, $reorderedQuote, null, $address)), 'Cart line ordering must not change the canonical fingerprint.');
$changedQuantityQuote = build_order_quote([['slug' => 'sandal-oud', 'quantity' => 3]], $catalogue);
check(!hash_equals($fingerprint, order_request_fingerprint(101, $changedQuantityQuote, null, $address)), 'Quantity changes must produce a different request fingerprint.');
$changedProductQuote = build_order_quote([['slug' => 'red-tobacco', 'quantity' => 1]], $catalogue);
check(!hash_equals($fingerprint, order_request_fingerprint(101, $changedProductQuote, null, $address)), 'Product changes must produce a different request fingerprint.');
$changedPriceCatalogue = $catalogue;
$changedPriceCatalogue['sandal-oud']['price'] += 1;
$changedPriceQuote = build_order_quote([['slug' => 'sandal-oud', 'quantity' => 2], ['slug' => 'red-tobacco', 'quantity' => 1]], $changedPriceCatalogue);
check(!hash_equals($fingerprint, order_request_fingerprint(101, $changedPriceQuote, null, $address)), 'A newly accepted quote with changed server pricing must produce a different request fingerprint.');

foreach ([
    [['slug' => 'missing', 'quantity' => 1]],
    [['slug' => 'sandal-oud', 'quantity' => 0]],
    [['slug' => '../sandal-oud', 'quantity' => 1]],
] as $invalidCart) {
    try { build_order_quote($invalidCart, $catalogue); } catch (InvalidArgumentException) { continue; }
    throw new RuntimeException('An unavailable or invalid cart must be rejected.');
}

fwrite(STDOUT, "Order quote calculations passed.\n");
