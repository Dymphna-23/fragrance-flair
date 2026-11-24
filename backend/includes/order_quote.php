<?php
/** Normalize and price a cart using only the active server-side catalogue. */
declare(strict_types=1);

function build_order_quote(mixed $cart, array $catalogue): array
{
    if (!is_array($cart) || count($cart) < 1 || count($cart) > 50) {
        throw new InvalidArgumentException('Your bag is empty or too large. Please review it and try again.');
    }

    $quantities = [];
    foreach ($cart as $line) {
        if (!is_array($line)) throw new InvalidArgumentException('Your bag contains an invalid item. Refresh it and try again.');
        $slug = (string) ($line['slug'] ?? '');
        $quantity = filter_var($line['quantity'] ?? null, FILTER_VALIDATE_INT);
        if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) || !isset($catalogue[$slug]) || $quantity === false || $quantity < 1 || $quantity > 99) {
            throw new InvalidArgumentException('One of the items in your bag is unavailable or has an invalid quantity. Refresh your bag and try again.');
        }
        $quantities[$slug] = ($quantities[$slug] ?? 0) + $quantity;
        if ($quantities[$slug] > 99) throw new InvalidArgumentException('An item quantity is above the allowed limit.');
    }
    ksort($quantities, SORT_STRING);

    $items = [];
    $itemsTotal = 0.0;
    $bakhoorCount = 0;
    foreach ($quantities as $slug => $quantity) {
        $product = $catalogue[$slug];
        $unitPrice = round((float) $product['price'], 2);
        $lineTotal = round($unitPrice * $quantity, 2);
        $itemsTotal += $lineTotal;
        if ($product['category'] === 'bakhoor') $bakhoorCount += $quantity;
        $items[] = [
            'slug' => $slug,
            'name' => (string) $product['name'],
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'line_total' => $lineTotal,
            'category' => (string) $product['category'],
            'size' => $product['size'] !== null ? (string) $product['size'] : null,
        ];
    }

    $discount = (float) (intdiv($bakhoorCount, 2) * 1500);
    return [
        'currency' => 'NGN',
        'items' => $items,
        'items_total' => round($itemsTotal, 2),
        'discount' => $discount,
        'subtotal' => round(max(0, $itemsTotal - $discount), 2),
        'delivery_fee' => null,
        'total_amount' => null,
    ];
}

/** A session-bound signature proves which exact catalogue quote the customer reviewed. */
function order_quote_signature(array $quote, string $sessionCsrfToken): string
{
    $canonical = [
        'currency' => $quote['currency'],
        'items' => array_map(static fn(array $item): array => [
            'slug' => $item['slug'],
            'name' => $item['name'],
            'category' => $item['category'],
            'size' => $item['size'],
            'quantity' => (int) $item['quantity'],
            'unit_price' => number_format((float) $item['unit_price'], 2, '.', ''),
            'line_total' => number_format((float) $item['line_total'], 2, '.', ''),
        ], $quote['items']),
        'items_total' => number_format((float) $quote['items_total'], 2, '.', ''),
        'discount' => number_format((float) $quote['discount'], 2, '.', ''),
        'subtotal' => number_format((float) $quote['subtotal'], 2, '.', ''),
    ];
    return hash_hmac('sha256', json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $sessionCsrfToken);
}

/** Bind an order retry key to the authenticated customer, accepted server quote, and delivery snapshot. */
function order_request_fingerprint(int $customerId, array $quote, ?int $selectedAddressId, array $address): string
{
    $canonicalItems = array_map(static fn(array $item): array => [
        'slug' => (string) $item['slug'],
        'name' => (string) $item['name'],
        'category' => (string) $item['category'],
        'size' => $item['size'] !== null ? (string) $item['size'] : null,
        'quantity' => (int) $item['quantity'],
        'unit_price' => number_format((float) $item['unit_price'], 2, '.', ''),
        'line_total' => number_format((float) $item['line_total'], 2, '.', ''),
    ], $quote['items']);
    usort($canonicalItems, static fn(array $left, array $right): int => strcmp($left['slug'], $right['slug']));

    $canonical = [
        'customer_id' => $customerId,
        'items' => $canonicalItems,
        'currency' => (string) $quote['currency'],
        'items_total' => number_format((float) $quote['items_total'], 2, '.', ''),
        'discount' => number_format((float) $quote['discount'], 2, '.', ''),
        'subtotal' => number_format((float) $quote['subtotal'], 2, '.', ''),
        // The caller verifies the session-bound acceptance token first; fingerprint the accepted server quote values.
        'selected_address_id' => $selectedAddressId,
        'address' => [
            'recipient_name' => trim((string) ($address['recipient_name'] ?? '')),
            'phone' => trim((string) ($address['phone'] ?? '')),
            'address_line1' => trim((string) ($address['address_line1'] ?? '')),
            'address_line2' => trim((string) ($address['address_line2'] ?? '')),
            'city' => trim((string) ($address['city'] ?? '')),
            'state_region' => trim((string) ($address['state_region'] ?? '')),
            'delivery_instructions' => trim((string) ($address['delivery_instructions'] ?? '')),
        ],
    ];

    return hash('sha256', json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}
