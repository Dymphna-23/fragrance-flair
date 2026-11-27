<?php
/** Staff decisions for late successful product payments; this never calls a payment provider. */
declare(strict_types=1);

final class PaymentReviewConflict extends RuntimeException {}

/** A review hold is independent of order status, but blocks moving into fulfilment states. */
function payment_review_blocks_fulfilment(string $reviewStatus, string $refundStatus): bool
{
    return in_array($reviewStatus, ['pending', 'refund_required', 'refund_completed'], true)
        || in_array($refundStatus, ['required', 'completed_verified'], true);
}

/** Customer-safe copy only; internal review notes and provider details are never projected. */
function customer_payment_review_message(string $reviewStatus, bool $productPaymentComplete): string
{
    if ($productPaymentComplete) {
        return match ($reviewStatus) {
            'pending' => 'Product payment received. The order is awaiting manual review.',
            'approved' => 'Product Payment Completed. The late-payment review was approved.',
            'refund_required' => 'Product payment was received, but a refund is required. The order is on hold while our team handles the next steps.',
            'refund_completed' => 'A refund completion has been recorded as verified by our team. This order will not proceed to fulfilment.',
            default => 'Product Payment Completed',
        };
    }

    return match ($reviewStatus) {
        'refund_required' => 'A refund is required for this product payment. The order is on hold while our team handles the next steps.',
        'refund_completed' => 'A refund completion has been recorded as verified by our team. This order will not proceed to fulfilment.',
        'pending', 'approved' => 'Product payment is unavailable while this order is under review.',
        default => '',
    };
}

function payment_review_note(mixed $value, string $label = 'decision reason'): string
{
    if (!is_string($value)) throw new InvalidArgumentException('Enter a ' . $label . '.');
    $note = trim($value);
    $length = mb_strlen($note);
    if ($length < 10 || $length > 2000) throw new InvalidArgumentException('The ' . $label . ' must be 10–2000 characters.');
    return $note;
}

/**
 * Resolve an automatically opened review against the exact verified product-payment ledger entry.
 * MySQL uses FOR UPDATE to serialize decisions; SQLite is supported for isolated unit tests.
 *
 * @return array{order_number:string,review_status:string,refund_status:string}
 */
function decide_product_payment_review(PDO $pdo, int $orderId, array $actor, string $decision, mixed $reason, mixed $refundReference = null): array
{
    if ($orderId < 1) throw new InvalidArgumentException('Choose a valid order.');
    if (!in_array((string) ($actor['role'] ?? ''), ['admin', 'manager'], true) || (int) ($actor['id'] ?? 0) < 1) {
        throw new DomainException('Only administrators and managers can resolve product payment reviews.');
    }
    if (!in_array($decision, ['approve', 'require_refund', 'verify_refund'], true)) {
        throw new InvalidArgumentException('Choose a valid payment-review decision.');
    }
    $note = payment_review_note($reason);
    $reference = null;
    if ($decision === 'verify_refund') {
        if (!is_string($refundReference)) throw new InvalidArgumentException('Enter the verified refund reference.');
        $reference = trim($refundReference);
        if ($reference === '' || mb_strlen($reference) > 100 || preg_match('/[\x00-\x1F\x7F]/', $reference)) {
            throw new InvalidArgumentException('Enter a valid refund reference of at most 100 characters.');
        }
    }

    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $forUpdate = $driver === 'mysql' ? ' FOR UPDATE' : '';
    $timestamp = $driver === 'sqlite' ? "strftime('%Y-%m-%d %H:%M:%S','now')" : 'UTC_TIMESTAMP()';
    $pdo->beginTransaction();
    try {
        $orderQuery = $pdo->prepare('SELECT id,order_number,customer_id,subtotal,currency,payment_status,product_payment_status,payment_reference,payment_review_status,refund_status FROM orders WHERE id=:id LIMIT 1' . $forUpdate);
        $orderQuery->execute(['id' => $orderId]);
        $order = $orderQuery->fetch(PDO::FETCH_ASSOC);
        if (!$order) throw new OutOfBoundsException('The order was not found.');

        $verified = $pdo->prepare("SELECT 1 FROM payment_transactions WHERE order_id=:order_id AND customer_id=:customer_id AND payment_type='product' AND provider='paystack' AND mode IN ('test','live') AND status='success' AND verified_at IS NOT NULL AND reference=:reference AND amount_kobo=:amount AND currency=:currency LIMIT 1");
        $amount = (int) round(((float) $order['subtotal']) * 100);
        $verified->execute([
            'order_id' => $orderId,
            'customer_id' => (int) $order['customer_id'],
            'reference' => (string) $order['payment_reference'],
            'amount' => $amount,
            'currency' => (string) $order['currency'],
        ]);
        if ($order['payment_status'] !== 'paid' || $order['product_payment_status'] !== 'paid' || !$verified->fetchColumn()) {
            throw new DomainException('This review requires a verified, ledger-backed product payment.');
        }

        $previous = (string) $order['payment_review_status'];
        if ($previous === 'pending' && $order['refund_status'] !== 'not_required') {
            throw new DomainException('The saved review and refund states conflict. An administrator must inspect this order before deciding.');
        }
        if ($decision === 'approve' || $decision === 'require_refund') {
            if ($previous !== 'pending') throw new PaymentReviewConflict('This review has already been decided or is no longer pending.');
            $new = $decision === 'approve' ? 'approved' : 'refund_required';
            $refund = $decision === 'approve' ? (string) $order['refund_status'] : 'required';
            $action = $decision === 'approve' ? 'approved' : 'refund_required';
            $update = $pdo->prepare("UPDATE orders SET payment_review_status=:new_status,refund_status=:refund_status,payment_review_decided_by=:actor,payment_review_decided_at=$timestamp,payment_review_notes=:notes WHERE id=:id AND payment_review_status='pending'");
            $update->execute(['new_status' => $new, 'refund_status' => $refund, 'actor' => (int) $actor['id'], 'notes' => $note, 'id' => $orderId]);
        } else {
            if ($previous !== 'refund_required' || $order['refund_status'] !== 'required') {
                throw new PaymentReviewConflict('A refund must be required before its completion can be verified.');
            }
            $new = 'refund_completed';
            $refund = 'completed_verified';
            $action = 'refund_verified';
            $update = $pdo->prepare("UPDATE orders SET payment_review_status=:new_status,refund_status=:refund_status,payment_review_decided_by=:decider,payment_review_decided_at=$timestamp,payment_review_notes=:review_notes,refund_reference=:reference,refund_verified_by=:verifier,refund_verified_at=$timestamp,refund_verification_notes=:refund_notes WHERE id=:id AND payment_review_status='refund_required' AND refund_status='required'");
            $update->execute(['new_status' => $new, 'refund_status' => $refund, 'decider' => (int) $actor['id'], 'review_notes' => $note, 'reference' => $reference, 'verifier' => (int) $actor['id'], 'refund_notes' => $note, 'id' => $orderId]);
        }
        if ($update->rowCount() !== 1) throw new PaymentReviewConflict('The review changed before this decision could be saved. Reload the order.');

        $audit = $pdo->prepare('INSERT INTO order_payment_review_audit (order_id,staff_user_id,action,previous_status,new_status,notes,refund_reference,created_at) VALUES (:order_id,:actor,:action,:previous,:new_status,:notes,:refund_reference,' . $timestamp . ')');
        $audit->execute(['order_id' => $orderId, 'actor' => (int) $actor['id'], 'action' => $action, 'previous' => $previous, 'new_status' => $new, 'notes' => $note, 'refund_reference' => $reference]);
        $pdo->commit();

        return ['order_number' => (string) $order['order_number'], 'review_status' => $new, 'refund_status' => $refund];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}
