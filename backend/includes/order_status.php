<?php
/** Server-side order status graph, guards, and append-only transition history. */
declare(strict_types=1);

require_once __DIR__ . '/payments.php';
require_once __DIR__ . '/payment_review.php';

final class OrderStatusConflict extends RuntimeException {}

/** Only the next business stage is available; cancellation is an explicit terminal branch. */
function order_status_transition_graph(): array
{
    return [
        'quote_requested' => ['pending_payment', 'cancelled'],
        'pending_payment' => ['confirmed', 'cancelled'],
        'confirmed' => ['processing', 'cancelled'],
        'processing' => ['shipped', 'cancelled'],
        'shipped' => ['delivered'],
        'delivered' => [],
        'cancelled' => [],
    ];
}

function order_status_values(): array
{
    return array_keys(order_status_transition_graph());
}

/** Return choices suitable for the CRM UI; the endpoint repeats every check. */
function order_status_next_steps(array $order): array
{
    $current = (string) ($order['order_status'] ?? '');
    $next = order_status_transition_graph()[$current] ?? [];
    $verified = !empty($order['product_payment_verified']);

    foreach ($next as $index => $target) {
        if ($target === 'cancelled' && (
            $verified
            || (string) ($order['payment_status'] ?? '') === 'paid'
            || (string) ($order['product_payment_status'] ?? '') === 'paid'
        )) {
            unset($next[$index]);
            continue;
        }
        if (in_array($target, ['confirmed', 'processing', 'shipped', 'delivered'], true)) {
            if (!$verified || payment_review_blocks_fulfilment(
                (string) ($order['payment_review_status'] ?? 'not_required'),
                (string) ($order['refund_status'] ?? 'not_required')
            )) {
                unset($next[$index]);
            }
        }
    }
    return array_values($next);
}

function order_status_label(string $status): string
{
    return ucwords(str_replace('_', ' ', $status));
}

function order_status_change_reason(mixed $value, bool $required): ?string
{
    if (!is_string($value)) {
        if ($required) throw new InvalidArgumentException('Enter a cancellation reason.');
        return null;
    }
    $reason = trim($value);
    if ($reason === '') {
        if ($required) throw new InvalidArgumentException('Enter a cancellation reason.');
        return null;
    }
    if (mb_strlen($reason) < 10 || mb_strlen($reason) > 500) {
        throw new InvalidArgumentException('The status note must be 10–500 characters.');
    }
    return $reason;
}

/**
 * Change one order stage, guarded by a row lock and the status submitted with the form.
 * Historical rows are never rewritten; status and audit entry commit together.
 *
 * @return array{changed:bool,previous_status:string,new_status:string}
 */
function change_order_status(PDO $pdo, int $orderId, string $targetStatus, array $actor, string $expectedStatus, mixed $reason = null): array
{
    if ($orderId < 1) throw new InvalidArgumentException('Choose a valid order.');
    $actorId = (int) ($actor['id'] ?? 0);
    $role = (string) ($actor['role'] ?? '');
    if ($actorId < 1 || !in_array($role, ['admin', 'manager', 'staff'], true)) {
        throw new DomainException('You are not authorised to update order status.');
    }
    $graph = order_status_transition_graph();
    if (!isset($graph[$targetStatus])) throw new InvalidArgumentException('Choose a valid order status.');
    if (!isset($graph[$expectedStatus])) throw new InvalidArgumentException('Reload this order and choose a permitted next status.');

    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if (!in_array($driver, ['mysql', 'sqlite'], true)) {
        throw new RuntimeException('Order status updates are not supported by this database driver.');
    }
    $timestamp = $driver === 'sqlite' ? "strftime('%Y-%m-%d %H:%M:%S','now')" : 'UTC_TIMESTAMP()';
    $lock = $driver === 'mysql' ? ' FOR UPDATE' : '';
    $isManager = in_array($role, ['admin', 'manager'], true);

    $pdo->beginTransaction();
    try {
        $sql = 'SELECT id,order_number,customer_id,assigned_to,order_status,subtotal,currency,payment_status,product_payment_status,payment_reference,payment_review_status,refund_status FROM orders WHERE id=:id'
            . (!$isManager ? ' AND assigned_to=:actor_id' : '')
            . ' LIMIT 1' . $lock;
        $query = $pdo->prepare($sql);
        $params = ['id' => $orderId];
        if (!$isManager) $params['actor_id'] = $actorId;
        $query->execute($params);
        $order = $query->fetch(PDO::FETCH_ASSOC);
        if (!$order) throw new DomainException('Order not found in your assigned queue.');

        $current = (string) $order['order_status'];
        if ($current !== $expectedStatus) {
            throw new OrderStatusConflict('This order was updated by another user. Reload the queue and review its current status.');
        }
        if ($current === $targetStatus) {
            $pdo->commit();
            return ['changed' => false, 'previous_status' => $current, 'new_status' => $current];
        }
        if (!in_array($targetStatus, $graph[$current] ?? [], true)) {
            if ($current === 'cancelled') {
                throw new DomainException('Cancelled orders cannot be reopened through this status control.');
            }
            if ($current === 'delivered') {
                throw new DomainException('A delivered order cannot move to an earlier status.');
            }
            $allowed = $graph[$current] ?? [];
            $labels = $allowed ? implode(', ', array_map('order_status_label', $allowed)) : 'no further status';
            throw new DomainException('Cannot move this order from ' . order_status_label($current) . ' to ' . order_status_label($targetStatus) . '. Permitted next step(s): ' . $labels . '.');
        }

        $isVerified = order_product_payment_is_verified($pdo, $order);
        if (in_array($targetStatus, ['confirmed', 'processing', 'shipped', 'delivered'], true)) {
            if (!$isVerified) {
                $message = $targetStatus === 'confirmed'
                    ? 'Product payment must be verified before this order can be confirmed.'
                    : 'Verified product payment is required before this order can proceed through fulfilment.';
                throw new DomainException($message);
            }
            if (payment_review_blocks_fulfilment((string) $order['payment_review_status'], (string) $order['refund_status'])) {
                throw new DomainException('Resolve the product payment review before this order can proceed to fulfilment.');
            }
        }

        $cancelled = $targetStatus === 'cancelled';
        if ($cancelled && (
            $isVerified
            || (string) $order['payment_status'] === 'paid'
            || (string) $order['product_payment_status'] === 'paid'
        )) {
            throw new DomainException('This order has a recorded product payment. Resolve its payment or refund workflow before cancelling it.');
        }
        $note = order_status_change_reason($reason, $cancelled);

        $update = $pdo->prepare('UPDATE orders SET order_status=:new_status WHERE id=:id AND order_status=:previous_status');
        $update->execute(['new_status' => $targetStatus, 'id' => $orderId, 'previous_status' => $current]);
        if ($update->rowCount() !== 1) {
            throw new OrderStatusConflict('This order was updated by another user. Reload the queue and review its current status.');
        }

        $audit = $pdo->prepare(
            'INSERT INTO order_status_history (order_id,actor_user_id,previous_status,new_status,reason,created_at_utc) '
            . 'VALUES (:order_id,:actor_id,:previous_status,:new_status,:reason,' . $timestamp . ')'
        );
        $audit->execute([
            'order_id' => $orderId,
            'actor_id' => $actorId,
            'previous_status' => $current,
            'new_status' => $targetStatus,
            'reason' => $note,
        ]);
        $pdo->commit();

        return ['changed' => true, 'previous_status' => $current, 'new_status' => $targetStatus];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}
