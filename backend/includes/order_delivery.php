<?php
/** Save a staff-confirmed delivery fee without changing order or payment state. */
declare(strict_types=1);

/** Normalize a monetary input for DECIMAL(12,2), rejecting signs and extra precision. */
function normalize_delivery_fee(mixed $value): string
{
    if (!is_string($value) && !is_int($value) && !is_float($value)) {
        throw new InvalidArgumentException('Enter a valid delivery fee.');
    }

    $value = trim((string) $value);
    if (!preg_match('/^\d{1,10}(?:\.\d{1,2})?$/D', $value)) {
        throw new InvalidArgumentException('Enter a non-negative delivery fee with no more than two decimal places.');
    }

    [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
    $whole = ltrim($whole, '0');
    $whole = $whole === '' ? '0' : $whole;

    return $whole . '.' . str_pad($fraction, 2, '0');
}

/**
 * Save a delivery fee for an order visible to the current CRM user.
 * Admins/managers may update any order; staff are restricted to assigned orders.
 * `subtotal` already includes applicable discounts, so the final amount is subtotal + fee.
 *
 * @return array{currency:string,total_amount:string}
 */
function save_order_delivery_fee(PDO $pdo, int $orderId, array $user, mixed $submittedFee): array
{
    if ($orderId < 1) {
        throw new InvalidArgumentException('Choose a valid order.');
    }

    $fee = normalize_delivery_fee($submittedFee);
    $role = (string) ($user['role'] ?? '');
    $isAdmin = in_array($role, ['admin', 'manager'], true);
    if (!$isAdmin && $role !== 'staff') {
        throw new InvalidArgumentException('This action is not available for your role.');
    }

    $pdo->beginTransaction();
    try {
        $sql = 'SELECT id, assigned_to, subtotal, currency, order_status, delivery_payment_status FROM orders WHERE id = :id';
        if (!$isAdmin) {
            $sql .= ' AND assigned_to = :staff_id';
        }
        $sql .= ' LIMIT 1 FOR UPDATE';
        $select = $pdo->prepare($sql);
        $params = ['id' => $orderId];
        if (!$isAdmin) {
            $params['staff_id'] = (int) ($user['id'] ?? 0);
        }
        $select->execute($params);
        $order = $select->fetch();
        if (!$order) {
            throw new InvalidArgumentException('Order not found in your queue.');
        }
        if (in_array($order['order_status'], ['delivered', 'cancelled'], true)) {
            throw new InvalidArgumentException('A delivery fee cannot be changed for a completed or cancelled order.');
        }
        if (!in_array($order['delivery_payment_status'], ['not_confirmed', 'awaiting_transfer'], true)) {
            throw new InvalidArgumentException('A delivery fee cannot be changed after delivery payment processing has started.');
        }

        // The saved subtotal is already net of the saved discount; do not subtract again.
        $update = $pdo->prepare("UPDATE orders SET delivery_fee = CAST(:fee AS DECIMAL(12,2)), total_amount = ROUND(subtotal + CAST(:fee_for_total AS DECIMAL(12,2)), 2), delivery_payment_status='awaiting_transfer' WHERE id = :id");
        $update->execute(['fee' => $fee, 'fee_for_total' => $fee, 'id' => $orderId]);

        $totalQuery = $pdo->prepare('SELECT total_amount FROM orders WHERE id = :id');
        $totalQuery->execute(['id' => $orderId]);
        $total = $totalQuery->fetchColumn();
        if ($total === false || $total === null) {
            throw new RuntimeException('The saved order total could not be read.');
        }

        $pdo->commit();
        return ['currency' => (string) $order['currency'], 'total_amount' => (string) $total];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

/** Confirm the one bank-transfer delivery payment after checking the locked order snapshot. */
function confirm_order_delivery_payment(PDO $pdo, int $orderId, array $user, mixed $submittedAmount): array
{
    if ($orderId < 1) throw new InvalidArgumentException('Choose a valid order.');
    $role = (string) ($user['role'] ?? '');
    $isManager = in_array($role, ['admin', 'manager'], true);
    if (!$isManager && $role !== 'staff') throw new InvalidArgumentException('This action is not available for your role.');
    $amount = normalize_delivery_fee($submittedAmount);

    $pdo->beginTransaction();
    try {
        $sql = 'SELECT id,assigned_to,delivery_fee,currency,delivery_payment_status FROM orders WHERE id=:id';
        if (!$isManager) $sql .= ' AND assigned_to=:staff_id';
        $sql .= ' LIMIT 1 FOR UPDATE';
        $query = $pdo->prepare($sql);
        $params = ['id' => $orderId];
        if (!$isManager) $params['staff_id'] = (int) ($user['id'] ?? 0);
        $query->execute($params);
        $order = $query->fetch();
        if (!$order) throw new InvalidArgumentException('Order not found in your queue.');
        if ($order['delivery_fee'] === null) throw new InvalidArgumentException('Save the delivery fee before confirming its payment.');
        if ($order['delivery_payment_status'] !== 'awaiting_transfer') {
            throw new InvalidArgumentException('This delivery payment is not awaiting transfer or has already been confirmed.');
        }
        $savedAmount = normalize_delivery_fee((string) $order['delivery_fee']);
        if ($amount !== $savedAmount) throw new InvalidArgumentException('The confirmation amount must match the saved delivery fee.');

        $history = $pdo->prepare('INSERT INTO order_delivery_payment_confirmations (order_id,amount,currency,confirmed_by,confirmed_at_utc) VALUES (:order_id,:amount,:currency,:confirmed_by,UTC_TIMESTAMP())');
        $history->execute(['order_id' => $orderId, 'amount' => $savedAmount, 'currency' => $order['currency'], 'confirmed_by' => (int) $user['id']]);
        $update = $pdo->prepare("UPDATE orders SET delivery_payment_status='paid' WHERE id=:id AND delivery_payment_status='awaiting_transfer' AND delivery_fee=:amount");
        $update->execute(['id' => $orderId, 'amount' => $savedAmount]);
        if ($update->rowCount() !== 1) throw new RuntimeException('The delivery payment state changed before confirmation completed.');
        if (!$pdo->commit()) throw new RuntimeException('The delivery confirmation could not be committed.');

        return ['amount' => $savedAmount, 'currency' => (string) $order['currency']];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}
