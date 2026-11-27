<?php
/** Save a verified quotation request. This endpoint never charges or marks an order paid. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/customer_auth.php';
require_once __DIR__ . '/../includes/storefront_catalog.php';
require_once __DIR__ . '/../includes/order_quote.php';
require_once __DIR__ . '/../includes/team_assignments.php';
require_once __DIR__ . '/../includes/payments.php';

require_customer_post();
$customer = require_customer();
$cart = json_decode((string) ($_POST['cart'] ?? ''), true);
$acceptedQuote = trim((string) ($_POST['quote_token'] ?? ''));
$requestKey = strtolower(trim((string) ($_POST['request_key'] ?? '')));
$recipient = trim((string) ($_POST['recipient_name'] ?? ''));
$phone = trim((string) ($_POST['phone'] ?? ''));
$line1 = trim((string) ($_POST['address_line1'] ?? ''));
$line2 = trim((string) ($_POST['address_line2'] ?? ''));
$city = trim((string) ($_POST['city'] ?? ''));
$state = trim((string) ($_POST['state_region'] ?? ''));
$instructions = trim((string) ($_POST['delivery_instructions'] ?? ''));
$selectedAddressId = null;
$selectedAddressMatchesSnapshot = true;
$addressIdInput = trim((string) ($_POST['address_id'] ?? ''));
$renewOrderIdInput = trim((string) ($_POST['renew_order_id'] ?? ''));
$renewOrderId = null;
if ($renewOrderIdInput !== '') {
    $validatedRenewOrderId = filter_var($renewOrderIdInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($validatedRenewOrderId === false) customer_json(['ok' => false, 'message' => 'Choose a valid expired quotation to renew.'], 422);
    $renewOrderId = (int) $validatedRenewOrderId;
    if (($_POST['accept_updated_quote'] ?? '') !== '1') customer_json(['ok' => false, 'code' => 'renewal_acceptance_required', 'message' => 'Review and explicitly accept the updated quotation before saving it.'], 422);
}

if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $requestKey)) {
    customer_json(['ok' => false, 'message' => 'This checkout request has expired. Reload checkout and review your bag again.'], 422);
}
if ($addressIdInput !== '') {
    $validatedAddressId = filter_var($addressIdInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($validatedAddressId === false) customer_json(['ok' => false, 'message' => 'Choose a valid saved delivery address or enter a new one.'], 422);
    $selectedAddressId = (int) $validatedAddressId;
}
if (mb_strlen($recipient) < 2 || mb_strlen($recipient) > 190 || strlen($phone) < 7 || strlen($phone) > 32
    || $line1 === '' || mb_strlen($line1) > 255 || $city === '' || mb_strlen($city) > 100
    || $state === '' || mb_strlen($state) > 100 || mb_strlen($line2) > 255 || mb_strlen($instructions) > 500) {
    customer_json(['ok' => false, 'message' => 'Complete the required delivery fields with valid details.'], 422);
}

$pdo = db();
try {
    $pdo->beginTransaction();

    $renewedOrder = null;
    $renewedItems = [];
    if ($renewOrderId !== null) {
        $renewOrderQuery = $pdo->prepare('SELECT id,customer_id,order_status,payment_status,product_payment_status,quote_accepted_at_utc FROM orders WHERE id=:id AND customer_id=:customer_id LIMIT 1 FOR UPDATE');
        $renewOrderQuery->execute(['id' => $renewOrderId, 'customer_id' => $customer['id']]);
        $renewedOrder = $renewOrderQuery->fetch();
        if (!$renewedOrder) {
            $pdo->rollBack();
            customer_json(['ok' => false, 'message' => 'The quotation was not found for your account.'], 404);
        }
        $successAttempt = $pdo->prepare("SELECT 1 FROM payment_transactions WHERE order_id=:id AND customer_id=:customer_id AND payment_type='product' AND status='success' AND verified_at IS NOT NULL LIMIT 1");
        $successAttempt->execute(['id' => $renewOrderId, 'customer_id' => $customer['id']]);
        if ($renewedOrder['payment_status'] === 'paid' || $renewedOrder['product_payment_status'] === 'paid' || $successAttempt->fetchColumn()) {
            $pdo->rollBack();
            customer_json(['ok' => false, 'code' => 'quotation_already_paid', 'message' => 'This order already has a paid product balance and cannot be renewed.'], 409);
        }
        if (!in_array($renewedOrder['order_status'], ['quote_requested','pending_payment'], true)) {
            $pdo->rollBack();
            customer_json(['ok' => false, 'code' => 'quotation_not_renewable', 'message' => 'This order is no longer eligible for quotation renewal.'], 409);
        }
        if (!quotation_expired($renewedOrder['quote_accepted_at_utc'])) {
            $pdo->rollBack();
            customer_json(['ok' => false, 'code' => 'quotation_not_expired', 'message' => 'This quotation is still valid. Continue with its existing order.'], 409);
        }
        $renewedItemsQuery = $pdo->prepare('SELECT product_slug_snapshot,quantity FROM order_items WHERE order_id=:id ORDER BY product_slug_snapshot');
        $renewedItemsQuery->execute(['id' => $renewOrderId]);
        foreach ($renewedItemsQuery->fetchAll() as $item) $renewedItems[(string) $item['product_slug_snapshot']] = (int) $item['quantity'];
        ksort($renewedItems, SORT_STRING);
        if (!$renewedItems) {
            $pdo->rollBack();
            customer_json(['ok' => false, 'code' => 'quotation_items_unavailable', 'message' => 'This order has no item snapshot to renew. Contact Fragrance Flair for help.'], 409);
        }
    }

    // The saved address ID is accepted only when it belongs to this customer and still matches the submitted snapshot.
    if ($selectedAddressId !== null) {
        $savedAddress = $pdo->prepare('SELECT id,recipient_name,phone,address_line1,address_line2,city,state_region,delivery_instructions FROM customer_addresses WHERE id=:id AND customer_id=:customer_id LIMIT 1');
        $savedAddress->execute(['id' => $selectedAddressId, 'customer_id' => $customer['id']]);
        $saved = $savedAddress->fetch();
        if (!$saved) {
            $pdo->rollBack();
            customer_json(['ok' => false, 'message' => 'That saved address changed or is unavailable. Refresh your saved addresses and try again.'], 422);
        }
        $submittedSnapshot = [$recipient, $phone, $line1, $line2, $city, $state, $instructions];
        $storedSnapshot = [trim((string) $saved['recipient_name']), trim((string) $saved['phone']), trim((string) $saved['address_line1']), trim((string) ($saved['address_line2'] ?? '')), trim((string) $saved['city']), trim((string) $saved['state_region']), trim((string) ($saved['delivery_instructions'] ?? ''))];
        $selectedAddressMatchesSnapshot = $submittedSnapshot === $storedSnapshot;
    }

    // Lock catalogue rows until commit so a price cannot change between quote validation and save.
    $catalogue = storefront_products($pdo, true);
    try {
        $quote = build_order_quote($cart, $catalogue);
    } catch (InvalidArgumentException $exception) {
        $pdo->rollBack();
        customer_json(['ok' => false, 'message' => $exception->getMessage()], 422);
    }
    if ($renewedOrder !== null) {
        $currentItems = [];
        foreach ($quote['items'] as $item) $currentItems[(string) $item['slug']] = (int) $item['quantity'];
        ksort($currentItems, SORT_STRING);
        if ($currentItems !== $renewedItems) {
            $pdo->rollBack();
            customer_json(['ok' => false, 'code' => 'quotation_items_changed', 'message' => 'The products in this request do not match the expired order. Review the current catalogue and start a new order instead.'], 409);
        }
    }
    $currentQuoteToken = order_quote_signature($quote, csrf_token());
    if ($acceptedQuote === '' || !hash_equals($currentQuoteToken, $acceptedQuote)) {
        $pdo->rollBack();
        $quote['quote_token'] = $currentQuoteToken;
        customer_json(['ok' => false, 'code' => 'quote_changed', 'message' => 'Catalogue prices or your bag changed. Review and accept the current quote before submitting.', 'quote' => $quote], 409);
    }

    $addressSnapshot = [
        'recipient_name' => $recipient,
        'phone' => $phone,
        'address_line1' => $line1,
        'address_line2' => $line2,
        'city' => $city,
        'state_region' => $state,
        'delivery_instructions' => $instructions,
    ];
    $fingerprint = order_request_fingerprint((int) $customer['id'], $quote, $selectedAddressId, $addressSnapshot);

    // Existing keys are returned only when the saved fingerprint proves this exact request was already accepted.
    $existing = $pdo->prepare('SELECT id,order_number,subtotal,request_fingerprint FROM orders WHERE customer_id=:customer_id AND request_key=:request_key LIMIT 1 FOR UPDATE');
    $existing->execute(['customer_id' => $customer['id'], 'request_key' => $requestKey]);
    $existingOrder = $existing->fetch();
    if ($existingOrder) {
        $pdo->commit();
        if (is_string($existingOrder['request_fingerprint']) && hash_equals($existingOrder['request_fingerprint'], $fingerprint)) {
            customer_json(['ok' => true, 'already_submitted' => true, 'message' => 'This order request was already received. Continue to the secure test checkout to pay the product subtotal; delivery remains to be confirmed.', 'order_id' => (int) $existingOrder['id'], 'order_number' => $existingOrder['order_number'], 'product_subtotal' => $existingOrder['subtotal'], 'delivery_fee' => null, 'total_amount' => null]);
        }
        if ($existingOrder['request_fingerprint'] === null) {
            customer_json(['ok' => false, 'code' => 'request_key_unverifiable', 'message' => 'This request key is already associated with an earlier order request whose contents cannot be verified. Contact Fragrance Flair before submitting it again.'], 409);
        }
        customer_json(['ok' => false, 'code' => 'request_key_conflict', 'message' => 'This request key has already been used for a different order request. Refresh checkout and submit the updated request again.'], 409);
    }

    if (!$selectedAddressMatchesSnapshot) {
        $pdo->rollBack();
        customer_json(['ok' => false, 'message' => 'That saved address changed. Refresh your saved addresses and try again.'], 422);
    }

    // Assign the quote request to the least-loaded active staff member.
    $assignedStaffId = choose_staff_for_new_order($pdo);
    $addressId = $selectedAddressId;
    if ($addressId === null) {
        $addressQuery = $pdo->prepare('SELECT id FROM customer_addresses WHERE customer_id=:customer_id AND recipient_name=:recipient AND phone=:phone AND address_line1=:line1 AND COALESCE(address_line2, \'\')=:line2 AND city=:city AND state_region=:state AND COALESCE(delivery_instructions, \'\')=:instructions LIMIT 1');
        $addressQuery->execute(['customer_id' => $customer['id'], 'recipient' => $recipient, 'phone' => $phone, 'line1' => $line1, 'line2' => $line2, 'city' => $city, 'state' => $state, 'instructions' => $instructions]);
        $addressId = $addressQuery->fetchColumn();
    }
    if (!$addressId) {
        $addressCount = $pdo->prepare('SELECT COUNT(*) FROM customer_addresses WHERE customer_id=:customer_id');
        $addressCount->execute(['customer_id' => $customer['id']]);
        $isDefault = (int) $addressCount->fetchColumn() === 0 ? 1 : 0;
        $saveAddress = $pdo->prepare('INSERT INTO customer_addresses (customer_id,label,recipient_name,phone,address_line1,address_line2,city,state_region,delivery_instructions,is_default) VALUES (:customer_id,\'Delivery\',:recipient,:phone,:line1,:line2,:city,:state,:instructions,:is_default)');
        $saveAddress->execute(['customer_id' => $customer['id'], 'recipient' => $recipient, 'phone' => $phone, 'line1' => $line1, 'line2' => $line2 !== '' ? $line2 : null, 'city' => $city, 'state' => $state, 'instructions' => $instructions !== '' ? $instructions : null, 'is_default' => $isDefault]);
        $addressId = (int) $pdo->lastInsertId();
    } else {
        $addressId = (int) $addressId;
    }

    $orderNumber = 'FF-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
    // NULL delivery/total fields mean "not quoted"; they must not be read as free delivery.
    $createOrder = $pdo->prepare("INSERT INTO orders (order_number,request_key,request_fingerprint,quote_accepted_at_utc,customer_id,assigned_to,assigned_at,shipping_address_id,contact_name,contact_email,contact_phone,shipping_address_line1,shipping_address_line2,shipping_city,shipping_state_region,delivery_instructions,subtotal,discount_amount,delivery_fee,total_amount,currency,order_status,payment_status) VALUES (:order_number,:request_key,:fingerprint,UTC_TIMESTAMP(),:customer_id,:assigned_to,:assigned_at,:address_id,:name,:email,:phone,:line1,:line2,:city,:state,:instructions,:subtotal,:discount,NULL,NULL,'NGN','quote_requested','unpaid')");
    $createOrder->execute(['order_number' => $orderNumber, 'request_key' => $requestKey, 'fingerprint' => $fingerprint, 'customer_id' => $customer['id'], 'assigned_to' => $assignedStaffId, 'assigned_at' => $assignedStaffId ? date('Y-m-d H:i:s') : null, 'address_id' => $addressId, 'name' => $recipient, 'email' => $customer['email'], 'phone' => $phone, 'line1' => $line1, 'line2' => $line2 !== '' ? $line2 : null, 'city' => $city, 'state' => $state, 'instructions' => $instructions !== '' ? $instructions : null, 'subtotal' => $quote['subtotal'], 'discount' => $quote['discount']]);
    $orderId = (int) $pdo->lastInsertId();
    $insertItem = $pdo->prepare('INSERT INTO order_items (order_id,product_name_snapshot,product_slug_snapshot,category_slug_snapshot,size_snapshot,unit_price,quantity,line_total) VALUES (:order_id,:name,:slug,:category,:size,:unit_price,:quantity,:line_total)');
    foreach ($quote['items'] as $item) {
        $insertItem->execute(['order_id' => $orderId, 'name' => $item['name'], 'slug' => $item['slug'], 'category' => $item['category'], 'size' => $item['size'], 'unit_price' => $item['unit_price'], 'quantity' => $item['quantity'], 'line_total' => $item['line_total']]);
    }

    $acceptedAtQuery = $pdo->prepare('SELECT quote_accepted_at_utc FROM orders WHERE id=:id');
    $acceptedAtQuery->execute(['id' => $orderId]);
    $acceptedAtUtc = (string) $acceptedAtQuery->fetchColumn();

    $pdo->commit();
    customer_json(['ok' => true, 'message' => 'Your order has been saved. Continue to the secure test checkout to pay the product subtotal; delivery remains to be confirmed.', 'order_id' => $orderId, 'order_number' => $orderNumber, 'product_subtotal' => $quote['subtotal'], 'quote_accepted_at_utc' => $acceptedAtUtc, 'quote_expires_at_utc' => quotation_expires_at_utc($acceptedAtUtc), 'delivery_fee' => null, 'total_amount' => null]);
} catch (PDOException $exception) {
    if ($pdo->inTransaction()) $pdo->rollBack();

    $driverCode = (int) ($exception->errorInfo[1] ?? 0);
    if (isset($fingerprint) && in_array($driverCode, [1062, 1205, 1213], true)) {
        // Resolve duplicate-key/deadlock races after rollback, scoped to the authenticated customer.
        try {
            $existing = $pdo->prepare('SELECT id,order_number,subtotal,request_fingerprint FROM orders WHERE customer_id=:customer_id AND request_key=:request_key LIMIT 1');
            $existing->execute(['customer_id' => $customer['id'], 'request_key' => $requestKey]);
            $existingOrder = $existing->fetch();
            if ($existingOrder) {
                if (is_string($existingOrder['request_fingerprint']) && hash_equals($existingOrder['request_fingerprint'], $fingerprint)) {
                    customer_json(['ok' => true, 'already_submitted' => true, 'message' => 'This order request was already received. Continue to the secure test checkout to pay the product subtotal; delivery remains to be confirmed.', 'order_id' => (int) $existingOrder['id'], 'order_number' => $existingOrder['order_number'], 'product_subtotal' => $existingOrder['subtotal'], 'delivery_fee' => null, 'total_amount' => null]);
                }
                if ($existingOrder['request_fingerprint'] === null) {
                    customer_json(['ok' => false, 'code' => 'request_key_unverifiable', 'message' => 'This request key is already associated with an earlier order request whose contents cannot be verified. Contact Fragrance Flair before submitting it again.'], 409);
                }
                customer_json(['ok' => false, 'code' => 'request_key_conflict', 'message' => 'This request key has already been used for a different order request. Refresh checkout and submit the updated request again.'], 409);
            }
        } catch (PDOException $lookupException) {
            error_log('Fragrance Flair duplicate order lookup failed: ' . $lookupException->getMessage());
        }
    }

    error_log('Fragrance Flair order request failed: ' . $exception->getMessage());
    customer_json(['ok' => false, 'message' => 'We could not save this order request. Please try again later.'], 503);
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('Fragrance Flair order request failed: ' . $exception->getMessage());
    customer_json(['ok' => false, 'message' => 'We could not save this order request. Please try again later.'], 503);
}
