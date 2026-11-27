<?php
/** Server-side Brevo email transport and safe message projections for enquiry conversations. */
declare(strict_types=1);
require_once __DIR__ . '/../config/app.php';

function inquiry_message_valid_uuid(mixed $value): bool
{
    return is_string($value) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value) === 1;
}

/** Managers/admins may access all enquiries; staff may access only their assigned enquiry. */
function inquiry_user_can_access(array $inquiry, array $user): bool
{
    return in_array((string) ($user['role'] ?? ''), ['admin', 'manager'], true)
        || ((int) ($inquiry['assigned_to'] ?? 0) > 0 && (int) $inquiry['assigned_to'] === (int) ($user['id'] ?? 0));
}

/** Pending/unknown sends require reconciliation before a different request can send to the same enquiry. */
function inquiry_email_attempt_blocks_resend(string $deliveryStatus): bool
{
    return in_array($deliveryStatus, ['pending', 'unknown'], true);
}

/** Call Brevo's transactional email endpoint. A transport may be injected by isolated tests. */
function brevo_send_inquiry_email(array $settings, string $recipientEmail, string $recipientName, string $subject, string $message, string $idempotencyKey, ?callable $transport = null): array
{
    if (empty($settings['enabled']) || empty($settings['api_key']) || !filter_var($settings['sender_email'] ?? '', FILTER_VALIDATE_EMAIL) || trim((string) ($settings['sender_name'] ?? '')) === '') {
        return ['state' => 'unavailable', 'provider_reference' => null, 'failure_code' => 'provider_unavailable'];
    }
    if (!filter_var($recipientEmail, FILTER_VALIDATE_EMAIL) || !inquiry_message_valid_uuid($idempotencyKey)) {
        return ['state' => 'failed', 'provider_reference' => null, 'failure_code' => 'invalid_request'];
    }

    $safeMessage = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $html = '<!doctype html><html><body style="font-family:Arial,sans-serif;color:#17101d;line-height:1.6"><p>'
        . nl2br($safeMessage, false) . '</p><p>Fragrance Flair Customer Support</p></body></html>';
    $payload = [
        'sender' => ['email' => $settings['sender_email'], 'name' => $settings['sender_name']],
        'to' => [['email' => $recipientEmail, 'name' => $recipientName]],
        'subject' => $subject,
        'textContent' => $message . "\n\nFragrance Flair Customer Support",
        'htmlContent' => $html,
    ];

    if ($transport !== null) {
        $response = $transport('https://api.brevo.com/v3/smtp/email', $settings['api_key'], $payload, 15);
    } else {
        if (!function_exists('curl_init')) return ['state' => 'unavailable', 'provider_reference' => null, 'failure_code' => 'transport_unavailable'];
        $handle = curl_init('https://api.brevo.com/v3/smtp/email');
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => ['accept: application/json', 'api-key: ' . $settings['api_key'], 'content-type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $curlError = curl_errno($handle) ? 'transport_error' : '';
        curl_close($handle);
        $response = ['status' => $status, 'body' => is_string($body) ? $body : '', 'error' => $curlError];
    }

    $status = (int) ($response['status'] ?? 0);
    $error = (string) ($response['error'] ?? '');
    if ($error !== '' || $status === 0 || $status >= 500) {
        return ['state' => 'unknown', 'provider_reference' => null, 'failure_code' => 'provider_outcome_unknown'];
    }
    if ($status < 200 || $status >= 300) {
        return ['state' => 'failed', 'provider_reference' => null, 'failure_code' => 'provider_rejected'];
    }
    $decoded = json_decode((string) ($response['body'] ?? ''), true);
    if (!is_array($decoded) || !is_string($decoded['messageId'] ?? null) || $decoded['messageId'] === '') {
        return ['state' => 'unknown', 'provider_reference' => null, 'failure_code' => 'provider_response_unconfirmed'];
    }
    return ['state' => 'accepted', 'provider_reference' => $decoded['messageId'], 'failure_code' => null];
}

/** Expose only accepted/delivered email messages; never expose notes or provider diagnostics to customers. */
function inquiry_customer_message_projection(array $row): array
{
    return [
        'sender' => 'Fragrance Flair',
        'sender_type' => 'staff',
        'channel' => 'Email',
        'message' => (string) $row['message_body'],
        'sent_at' => (string) ($row['accepted_at'] ?? $row['created_at']),
        'delivery_status' => (string) $row['delivery_status'] === 'delivered' ? 'Delivered' : 'Accepted by email provider',
    ];
}
