<?php
/** Return only the signed-in customer's saved orders. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/customer_auth.php';
require_once __DIR__ . '/../includes/payments.php';

$customer = require_customer();
try {
    $pdo = db();
    $paymentConfigurationAvailable = true;
    try {
        paystack_test_settings();
    } catch (Throwable) {
        $paymentConfigurationAvailable = false;
    }
    $statement = $pdo->prepare("SELECT o.id,o.order_number,o.created_at,o.order_status,o.subtotal,o.discount_amount,o.currency,o.delivery_fee,o.total_amount,o.product_payment_status,o.payment_status,o.payment_review_status,o.quote_accepted_at_utc,o.delivery_payment_status,
        (SELECT dc.amount FROM order_delivery_payment_confirmations dc WHERE dc.order_id=o.id LIMIT 1) AS delivery_payment_confirmed_amount,
        (SELECT dc.confirmed_at_utc FROM order_delivery_payment_confirmations dc WHERE dc.order_id=o.id LIMIT 1) AS delivery_payment_confirmed_at,
        (SELECT t.status FROM payment_transactions t WHERE t.order_id=o.id AND t.customer_id=o.customer_id AND t.payment_type='product' ORDER BY t.id DESC LIMIT 1) AS latest_product_payment_status,
        (SELECT COUNT(*) FROM payment_transactions t WHERE t.order_id=o.id AND t.customer_id=o.customer_id AND t.payment_type='product') AS product_payment_attempt_count,
        EXISTS(SELECT 1 FROM payment_transactions t WHERE t.order_id=o.id AND t.customer_id=o.customer_id AND t.payment_type='product' AND t.provider='paystack' AND t.status='success' AND t.verified_at IS NOT NULL) AS has_verified_product_payment
        FROM orders o WHERE o.customer_id=:customer_id ORDER BY o.created_at DESC,o.id DESC");
    $statement->execute(['customer_id' => $customer['id']]);
    $orders = $statement->fetchAll();
    foreach ($orders as &$order) {
        $order['id'] = (int) $order['id'];
        $order['payment_attempt_count'] = (int) $order['product_payment_attempt_count'];
        $verified = (bool) $order['has_verified_product_payment'];
        $legacyPaid = $order['payment_status'] === 'paid' && $order['product_payment_status'] === 'paid' && $order['payment_attempt_count'] === 0;
        $order['product_payment_complete'] = $verified || $legacyPaid;
        $order['quotation_expired'] = quotation_expired($order['quote_accepted_at_utc']);
        $order['payment_eligible'] = false;
        $order['can_pay'] = false;
        $order['payment_message'] = '';

        if ($order['product_payment_complete']) {
            $order['payment_message'] = match ($order['payment_review_status']) {
                'pending' => 'Product payment received. The order is awaiting manual review.',
                'approved' => 'Product Payment Completed. The late-payment review was approved.',
                'refund_required' => 'Product payment was received, but a refund is required. The order is on hold while our team handles the next steps.',
                'refund_completed' => 'A refund completion has been recorded as verified by our team. This order will not proceed to fulfilment.',
                default => 'Product Payment Completed',
            };
        } elseif ($order['payment_review_status'] !== 'not_required') {
            $order['payment_message'] = match ($order['payment_review_status']) {
                'refund_required' => 'A refund is required for this product payment. The order is on hold while our team handles the next steps.',
                'refund_completed' => 'A refund completion has been recorded as verified by our team. This order will not proceed to fulfilment.',
                default => 'Product payment is unavailable while this order is under review.',
            };
        } elseif ($order['quotation_expired']) {
            $order['payment_message'] = 'This quotation has expired. Accept an updated quotation before paying.';
        } elseif ($order['latest_product_payment_status'] === 'success') {
            $order['payment_message'] = 'A product payment is awaiting verification. Do not start another payment yet.';
        } elseif (!order_status_allows_product_payment($order['order_status'])
            || !in_array($order['product_payment_status'], ['unpaid', 'pending', 'failed'], true)
            || in_array($order['payment_status'], ['paid', 'refunded'], true)) {
            $order['payment_message'] = 'Product payment is not available for this order status.';
        } elseif ($order['currency'] !== 'NGN') {
            $order['payment_message'] = 'Product-only payment is unavailable for this order. Please contact Fragrance Flair.';
        } else {
            try {
                order_product_amount_kobo($pdo, $order['id'], (int) $customer['id']);
                $order['payment_eligible'] = true;
                // The payment initializer independently rechecks every condition under a row lock.
                $order['can_pay'] = $paymentConfigurationAvailable && !$verified && $order['latest_product_payment_status'] !== 'success';
                if (!$paymentConfigurationAvailable) {
                    $order['payment_message'] = 'Online payment is not currently available. Please try again later.';
                } elseif ($order['latest_product_payment_status'] === 'pending') {
                    $order['payment_message'] = 'A product payment attempt is pending. You can safely resume the same attempt.';
                } elseif ($order['latest_product_payment_status'] === 'failed') {
                    $order['payment_message'] = 'The previous product payment did not complete. No payment was confirmed; you may retry.';
                }
            } catch (Throwable) {
                $order['payment_message'] = 'Product payment is not available for this order.';
            }
        }
        unset($order['product_payment_attempt_count'], $order['has_verified_product_payment'], $order['quote_accepted_at_utc']);
    }
    unset($order);
    customer_json(['ok' => true, 'online_payment_available' => $paymentConfigurationAvailable, 'orders' => $orders]);
} catch (Throwable $exception) {
    error_log('Fragrance Flair customer order history failed: ' . $exception->getMessage());
    customer_json(['ok' => false, 'message' => 'Your order history is temporarily unavailable. Please try again.'], 503);
}
