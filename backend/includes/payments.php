<?php
/** Shared helpers for verified, server-created Paystack test transactions. */
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';

function paystack_test_settings(): array
{
    $config = ff_config();
    if ($config['app']['environment'] === 'production' || $config['paystack']['mode'] !== 'test' || !$config['paystack']['enabled']) {
        throw new RuntimeException('Paystack test payments are not enabled for this environment.');
    }
    $secret = $config['paystack']['test_secret_key'];
    if (!is_string($secret) || $secret === '' || !str_starts_with($secret, 'sk_test_')) {
        throw new RuntimeException('Paystack test credentials are not configured.');
    }
    return [
        'secret_key' => $secret,
        'webhook_secret' => $config['paystack']['test_webhook_secret'],
        'base_url' => $config['app']['base_url'],
    ];
}

/** Convert a database decimal amount to integer kobo without floating point rounding. */
function payment_amount_to_kobo(mixed $amount): int
{
    $value = trim((string) $amount);
    if (!preg_match('/^(0|[1-9][0-9]{0,9})(?:\.([0-9]{1,2}))?$/', $value, $matches)) {
        throw new InvalidArgumentException('The product amount is not a valid NGN amount.');
    }
    $naira = (int) $matches[1];
    $fraction = str_pad($matches[2] ?? '', 2, '0');
    if ($naira > intdiv(PHP_INT_MAX - (int) $fraction, 100)) {
        throw new InvalidArgumentException('The product amount is outside the supported range.');
    }
    return $naira * 100 + (int) $fraction;
}

/** Order workflow state never proves payment; only active pre-shipment states may start product payment. */
function order_status_allows_product_payment(mixed $status): bool
{
    return in_array($status, ['quote_requested', 'pending_payment', 'confirmed', 'processing'], true);
}

/** An absent timestamp is legacy/unknown and therefore expired for new payment initialization. */
function quotation_expired(?string $acceptedAtUtc, ?DateTimeImmutable $nowUtc = null): bool
{
    if ($acceptedAtUtc === null || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $acceptedAtUtc)) return true;
    try {
        $accepted = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $acceptedAtUtc, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if (!$accepted || (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) return true;
        $now = ($nowUtc ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
        return $now >= $accepted->modify('+48 hours');
    } catch (Throwable) {
        return true;
    }
}

/** Use the provider's successful payment timestamp to identify a payment completed after quote expiry. */
function payment_completed_after_quote_expiry(?string $acceptedAtUtc, ?string $providerPaidAt = null): bool
{
    if (quotation_expired_timestamp_invalid($acceptedAtUtc)) return true;
    $accepted = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string) $acceptedAtUtc, new DateTimeZone('UTC'));
    if (!$accepted) return true;
    $expiresAt = $accepted->modify('+48 hours');
    if (is_string($providerPaidAt) && trim($providerPaidAt) !== '') {
        try {
            return new DateTimeImmutable($providerPaidAt, new DateTimeZone('UTC')) >= $expiresAt;
        } catch (Throwable) {
            // An unreadable provider timestamp falls back to verification time, which fails safely.
        }
    }
    return new DateTimeImmutable('now', new DateTimeZone('UTC')) >= $expiresAt;
}

/** Paystack exposes the successful payment time in paid_at; transaction_date is a fallback. */
function paystack_success_timestamp(array $data): ?string
{
    foreach (['paid_at', 'transaction_date'] as $key) {
        if (isset($data[$key]) && is_string($data[$key]) && trim($data[$key]) !== '') return $data[$key];
    }
    return null;
}

function quotation_expires_at_utc(?string $acceptedAtUtc): ?string
{
    if (quotation_expired_timestamp_invalid($acceptedAtUtc)) return null;
    $accepted = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string) $acceptedAtUtc, new DateTimeZone('UTC'));
    return $accepted ? $accepted->modify('+48 hours')->format('Y-m-d H:i:s') : null;
}

function quotation_expired_timestamp_invalid(?string $acceptedAtUtc): bool
{
    if ($acceptedAtUtc === null || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $acceptedAtUtc)) return true;
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $acceptedAtUtc, new DateTimeZone('UTC'));
    $errors = DateTimeImmutable::getLastErrors();
    return !$parsed || (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0));
}

/** Confirm only a legacy-paid order with no payment ledger, or a ledger-backed verified success. */
function order_product_payment_is_verified(PDO $pdo, array $order): bool
{
    if (($order['payment_status'] ?? '') !== 'paid' || ($order['product_payment_status'] ?? '') !== 'paid') return false;
    $attempts = $pdo->prepare("SELECT COUNT(*) FROM payment_transactions WHERE order_id=:order_id AND payment_type='product'");
    $attempts->execute(['order_id' => $order['id']]);
    if ((int) $attempts->fetchColumn() === 0) return true; // Preserve pre-ledger legacy paid orders.

    $amount = payment_amount_to_kobo($order['subtotal'] ?? '0');
    $verified = $pdo->prepare("SELECT 1 FROM payment_transactions WHERE order_id=:order_id AND customer_id=:customer_id AND payment_type='product' AND provider='paystack' AND mode IN ('test','live') AND status='success' AND verified_at IS NOT NULL AND reference=:reference AND amount_kobo=:amount AND currency=:currency LIMIT 1");
    $verified->execute([
        'order_id' => $order['id'], 'customer_id' => $order['customer_id'],
        'reference' => $order['payment_reference'] ?? '', 'amount' => $amount,
        'currency' => $order['currency'] ?? 'NGN',
    ]);
    return (bool) $verified->fetchColumn();
}

/** Calculate only the payable product subtotal; delivery pricing is collected separately. */
function order_product_amount_kobo(PDO $pdo, int $orderId, int $customerId): int
{
    $orderQuery = $pdo->prepare('SELECT id,customer_id,subtotal,discount_amount,currency,order_status FROM orders WHERE id=:id AND customer_id=:customer_id LIMIT 1');
    $orderQuery->execute(['id' => $orderId, 'customer_id' => $customerId]);
    $order = $orderQuery->fetch();
    if (!$order) throw new OutOfBoundsException('The order was not found for this customer.');
    if ($order['currency'] !== 'NGN') throw new InvalidArgumentException('Only NGN product payments are supported.');
    if (!order_status_allows_product_payment($order['order_status'])) {
        throw new InvalidArgumentException('This order is not open for product payment.');
    }

    $itemQuery = $pdo->prepare('SELECT unit_price,quantity,line_total FROM order_items WHERE order_id=:order_id ORDER BY id');
    $itemQuery->execute(['order_id' => $orderId]);
    $lineSum = 0;
    $itemCount = 0;
    foreach ($itemQuery->fetchAll() as $item) {
        $unit = payment_amount_to_kobo($item['unit_price']);
        $line = payment_amount_to_kobo($item['line_total']);
        $quantity = filter_var($item['quantity'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 99]]);
        if ($quantity === false || $unit > intdiv(PHP_INT_MAX, $quantity) || $unit * $quantity !== $line) {
            throw new InvalidArgumentException('The saved order items do not match their accepted prices.');
        }
        $lineSum += $line;
        $itemCount++;
    }
    if ($itemCount === 0) throw new InvalidArgumentException('This order does not contain payable products.');
    $discount = payment_amount_to_kobo($order['discount_amount']);
    $subtotal = payment_amount_to_kobo($order['subtotal']);
    if ($discount > $lineSum || $lineSum - $discount !== $subtotal || $subtotal < 1) {
        throw new InvalidArgumentException('The saved product subtotal does not match its order items.');
    }
    return $subtotal;
}

/** Return an absolute, same-site payment callback URL. Remote hosts require a private FF_BASE_URL. */
function payment_callback_url(string $baseUrl): string
{
    if ($baseUrl !== '') return rtrim($baseUrl, '/') . '/payment-return.html';
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if (!preg_match('/^(localhost|127\.0\.0\.1)(:\d{1,5})?$/', $host)) {
        throw new RuntimeException('Set FF_BASE_URL to the public storefront URL before enabling Paystack test payments.');
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    $scheme = $https ? 'https' : 'http';
    $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
    // This helper is called from /backend/customer/*.php; return to the web root.
    $projectPath = dirname(dirname(dirname($script)));
    if ($projectPath === '.' || $projectPath === '\\') $projectPath = '';
    return $scheme . '://' . $host . rtrim(str_replace('\\', '/', $projectPath), '/') . '/payment-return.html';
}

/** Make the only Paystack API requests from the PHP server. A transport override is for isolated tests. */
function paystack_api_request(string $method, string $path, array $payload, string $secretKey): array
{
    if (isset($GLOBALS['FF_PAYSTACK_TEST_TRANSPORT']) && is_callable($GLOBALS['FF_PAYSTACK_TEST_TRANSPORT'])) {
        return ($GLOBALS['FF_PAYSTACK_TEST_TRANSPORT'])($method, $path, $payload, $secretKey);
    }
    if (!function_exists('curl_init')) throw new RuntimeException('The PHP cURL extension is required for Paystack test payments.');
    $url = 'https://api.paystack.co/' . ltrim($path, '/');
    $curl = curl_init($url);
    if ($curl === false) throw new RuntimeException('Could not initialize a secure Paystack request.');
    $headers = ['Authorization: Bearer ' . $secretKey, 'Accept: application/json', 'Cache-Control: no-cache'];
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 22,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
    ]);
    if (strtoupper($method) !== 'GET') {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
    $raw = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $errorNumber = curl_errno($curl);
    curl_close($curl);
    if (!is_string($raw) || $errorNumber !== 0) {
        throw new RuntimeException('Paystack could not be reached securely.');
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) throw new RuntimeException('Paystack returned an invalid response.');
    return ['http_status' => $status, 'body' => $decoded];
}

function payment_status_from_provider(mixed $status): string
{
    $status = strtolower(trim((string) $status));
    return match ($status) {
        'success' => 'success',
        'failed', 'abandoned', 'reversed', 'timeout' => 'failed',
        'pending', 'ongoing', 'processing', 'queued' => 'pending',
        default => 'pending',
    };
}

/** Validate all values that tie a verified provider transaction to this saved order. */
function paystack_data_matches_transaction(array $data, array $transaction, string $expectedEmail): bool
{
    $reference = (string) ($data['reference'] ?? '');
    $status = strtolower((string) ($data['status'] ?? ''));
    $currency = strtoupper((string) ($data['currency'] ?? ''));
    $amount = $data['amount'] ?? null;
    $email = strtolower(trim((string) ($data['customer']['email'] ?? '')));
    return $status === 'success'
        && $reference !== '' && hash_equals((string) $transaction['reference'], $reference)
        && $currency === (string) $transaction['currency']
        && filter_var($amount, FILTER_VALIDATE_INT) !== false && (int) $amount === (int) $transaction['amount_kobo']
        && $email !== '' && hash_equals(strtolower(trim($expectedEmail)), $email);
}

function paystack_metadata_matches_transaction(array $data, array $transaction): bool
{
    $metadata = $data['metadata'] ?? null;
    if (is_string($metadata)) $metadata = json_decode($metadata, true);
    if (!is_array($metadata)) return false;
    return (int) ($metadata['order_id'] ?? 0) === (int) $transaction['order_id']
        && (int) ($metadata['customer_id'] ?? 0) === (int) $transaction['customer_id']
        && (string) ($metadata['payment_type'] ?? '') === 'product'
        && (string) ($metadata['mode'] ?? '') === 'test';
}

function paystack_transaction_identity_matches(array $data, array $transaction, string $expectedEmail): bool
{
    $identityData = $data;
    $identityData['status'] = 'success';
    return paystack_data_matches_transaction($identityData, $transaction, $expectedEmail)
        && paystack_metadata_matches_transaction($data, $transaction);
}

function paystack_transaction_matches(array $data, array $transaction, string $expectedEmail): bool
{
    return strtolower((string) ($data['status'] ?? '')) === 'success'
        && paystack_transaction_identity_matches($data, $transaction, $expectedEmail);
}

/** Verify the current Paystack webhook signing-secret signature over exact request bytes. */
function valid_paystack_webhook_signature(string $header, string $rawBody, string $signingSecret, ?int $now = null): bool
{
    if ($header === '' || $signingSecret === '') return false;
    $parts = [];
    foreach (explode(',', $header) as $part) {
        $pair = explode('=', trim($part), 2);
        if (count($pair) === 2) $parts[$pair[0]][] = $pair[1];
    }
    $timestamps = $parts['t'] ?? [];
    if (count($timestamps) !== 1 || !ctype_digit($timestamps[0])) return false;
    $timestamp = (int) $timestamps[0];
    if (abs(($now ?? time()) - $timestamp) > 300) return false;
    $expected = hash_hmac('sha512', $timestamps[0] . '.' . $rawBody, $signingSecret);
    foreach ($parts['v1'] ?? [] as $versionedSignature) {
        $signaturePair = explode(':', $versionedSignature, 2);
        $signature = count($signaturePair) === 2 ? $signaturePair[1] : $signaturePair[0];
        if (preg_match('/^[a-f0-9]{128}$/i', $signature) === 1 && hash_equals($expected, strtolower($signature))) return true;
    }
    return false;
}

/** Legacy Paystack signature validation while projects migrate to the dashboard webhook signing secret. */
function valid_legacy_paystack_signature(string $signature, string $rawBody, string $testSecretKey): bool
{
    if ($signature === '' || $testSecretKey === '' || preg_match('/^[a-f0-9]{128}$/i', $signature) !== 1) return false;
    return hash_equals(hash_hmac('sha512', $rawBody, $testSecretKey), strtolower($signature));
}

/** Apply a verified result atomically, without touching unknown delivery price fields. */
function record_product_payment(PDO $pdo, array $transaction, string $status, ?string $providerId, ?string $reason, bool $verified, ?string $providerPaidAt = null): void
{
    if (!in_array($status, ['pending','success','failed'], true)) throw new InvalidArgumentException('Invalid payment status.');
    if ($status === 'success' && !$verified) throw new InvalidArgumentException('A product payment must be independently verified before it can succeed.');
    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare('SELECT id,customer_id,product_payment_status,payment_status,quote_accepted_at_utc,payment_review_status FROM orders WHERE id=:order_id AND customer_id=:customer_id FOR UPDATE');
        $lock->execute(['order_id' => $transaction['order_id'], 'customer_id' => $transaction['customer_id']]);
        $order = $lock->fetch();
        if (!$order) throw new RuntimeException('The payment order is unavailable.');

        // All payment writers lock the order first, then the transaction. This serializes webhook
        // and browser verification updates and keeps both rows in one consistent state.
        $paymentLock = $pdo->prepare('SELECT id,order_id,customer_id,payment_type,provider,mode,reference,amount_kobo,currency,status,verified_at,provider_transaction_id FROM payment_transactions WHERE id=:id FOR UPDATE');
        $paymentLock->execute(['id' => $transaction['id']]);
        $stored = $paymentLock->fetch();
        if (!$stored || (int) $stored['order_id'] !== (int) $transaction['order_id'] || (int) $stored['customer_id'] !== (int) $transaction['customer_id']
            || $stored['payment_type'] !== 'product' || $stored['provider'] !== 'paystack' || !hash_equals((string) $stored['reference'], (string) $transaction['reference'])) {
            throw new RuntimeException('The payment transaction no longer matches its order.');
        }

        $alreadyVerified = $stored['status'] === 'success' && $stored['verified_at'] !== null;
        if ($alreadyVerified && $status !== 'success') {
            // A delayed pending/failed result must never downgrade a prior verified success.
            error_log('Fragrance Flair ignored a stale non-success result for a verified product payment.');
            $status = 'success';
            $providerId = $stored['provider_transaction_id'] ?? $providerId;
            $reason = null;
            $verified = true;
        }

        $updatePayment = $pdo->prepare('UPDATE payment_transactions SET status=:status,provider_transaction_id=COALESCE(:provider_id,provider_transaction_id),failure_reason=:reason,verified_at=CASE WHEN :verified=1 THEN NOW() ELSE verified_at END,updated_at=NOW() WHERE id=:id');
        $updatePayment->execute(['status' => $status, 'provider_id' => $providerId, 'reason' => $reason, 'verified' => $verified ? 1 : 0, 'id' => $transaction['id']]);

        if ($status === 'success') {
            $updateOrder = $pdo->prepare("UPDATE orders SET product_payment_status='paid',payment_status='paid',payment_provider='paystack',payment_reference=:reference,paid_at=COALESCE(paid_at,NOW()) WHERE id=:id AND customer_id=:customer_id");
            $updateOrder->execute(['reference' => $transaction['reference'], 'id' => $transaction['order_id'], 'customer_id' => $transaction['customer_id']]);
            if (payment_completed_after_quote_expiry($order['quote_accepted_at_utc'], $providerPaidAt) && $order['payment_review_status'] === 'not_required') {
                $reason = 'Product payment completed after the accepted quotation expired.';
                $reviewUpdate = $pdo->prepare("UPDATE orders SET payment_review_status='pending',payment_review_reason=:reason,payment_review_opened_at=UTC_TIMESTAMP() WHERE id=:id AND customer_id=:customer_id AND payment_review_status='not_required'");
                $reviewUpdate->execute(['reason' => $reason, 'id' => $transaction['order_id'], 'customer_id' => $transaction['customer_id']]);
                if ($reviewUpdate->rowCount() === 1) {
                    $audit = $pdo->prepare("INSERT INTO order_payment_review_audit (order_id,staff_user_id,action,previous_status,new_status,notes) VALUES (:order_id,NULL,'opened','not_required','pending',:notes)");
                    $audit->execute(['order_id' => $transaction['order_id'], 'notes' => $reason]);
                }
            }
        } elseif ($status === 'pending') {
            $updateOrder = $pdo->prepare("UPDATE orders SET product_payment_status=CASE WHEN product_payment_status='paid' THEN 'paid' ELSE 'pending' END,payment_status=CASE WHEN payment_status='paid' THEN 'paid' ELSE 'pending' END,payment_provider='paystack',payment_reference=:reference WHERE id=:id AND customer_id=:customer_id");
            $updateOrder->execute(['reference' => $transaction['reference'], 'id' => $transaction['order_id'], 'customer_id' => $transaction['customer_id']]);
        } else {
            $updateOrder = $pdo->prepare("UPDATE orders SET product_payment_status=CASE WHEN product_payment_status='paid' THEN 'paid' ELSE 'failed' END,payment_status=CASE WHEN payment_status='paid' THEN 'paid' ELSE 'failed' END,payment_provider='paystack',payment_reference=:reference WHERE id=:id AND customer_id=:customer_id");
            $updateOrder->execute(['reference' => $transaction['reference'], 'id' => $transaction['order_id'], 'customer_id' => $transaction['customer_id']]);
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}
