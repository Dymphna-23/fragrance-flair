<?php
/** Isolated Brevo sandbox diagnostic. This helper never touches CRM data or the database. */
declare(strict_types=1);

const FF_BREVO_SANDBOX_DIAGNOSTIC_RECIPIENT = 'fragrance-flair-sandbox-diagnostic@example.invalid';

function brevo_sandbox_is_cli(string $sapi): bool
{
    return $sapi === 'cli';
}

/** Submit one sandbox-only request. An injectable transport keeps tests offline. */
function brevo_sandbox_diagnostic(array $settings, ?callable $transport = null): array
{
    if (($settings['enabled'] ?? false) !== true) {
        return ['state' => 'configuration_error', 'reason' => 'Brevo is disabled. No request was made.'];
    }
    if (!is_string($settings['api_key'] ?? null) || trim($settings['api_key']) === '') {
        return ['state' => 'configuration_error', 'reason' => 'The Brevo API key is missing. No request was made.'];
    }
    if (!is_string($settings['sender_email'] ?? null) || filter_var($settings['sender_email'], FILTER_VALIDATE_EMAIL) === false) {
        return ['state' => 'configuration_error', 'reason' => 'The configured Brevo sender email is missing or invalid. No request was made.'];
    }
    if (!is_string($settings['sender_name'] ?? null) || trim($settings['sender_name']) === '') {
        return ['state' => 'configuration_error', 'reason' => 'The configured Brevo sender name is missing. No request was made.'];
    }

    $url = 'https://api.brevo.com/v3/smtp/email';
    $payload = [
        'sender' => ['name' => trim($settings['sender_name']), 'email' => trim($settings['sender_email'])],
        // A reserved .invalid address is required by Brevo's `to` schema and cannot receive mail.
        'to' => [['name' => 'Sandbox diagnostic only', 'email' => FF_BREVO_SANDBOX_DIAGNOSTIC_RECIPIENT]],
        'subject' => 'Fragrance Flair Brevo sandbox diagnostic',
        'textContent' => 'Sandbox-only API validation. This diagnostic must not be delivered as email.',
        // Brevo's API consumes this special header through the request's `headers` field.
        'headers' => ['X-Sib-Sandbox' => 'drop'],
    ];
    $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $httpHeaders = [
        'accept: application/json',
        'api-key: ' . trim($settings['api_key']),
        'content-type: application/json',
        'X-Sib-Sandbox: drop',
    ];

    if ($transport !== null) {
        $response = $transport($url, $httpHeaders, $json, 15);
    } else {
        if (!function_exists('curl_init')) {
            return ['state' => 'connection_error', 'reason' => 'PHP cURL is not available. No request was made.'];
        }
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => $httpHeaders,
            CURLOPT_POSTFIELDS => $json,
        ]);
        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $curlNumber = curl_errno($handle);
        $timedOut = defined('CURLE_OPERATION_TIMEDOUT') && $curlNumber === CURLE_OPERATION_TIMEDOUT;
        curl_close($handle);
        $response = [
            'status' => $status,
            'body' => is_string($body) ? $body : '',
            'error' => $curlNumber !== 0 ? ($timedOut ? 'timeout' : 'connection') : '',
        ];
    }

    $transportError = (string) ($response['error'] ?? '');
    if ($transportError !== '') {
        return [
            'state' => $transportError === 'timeout' ? 'timeout' : 'connection_error',
            'reason' => $transportError === 'timeout' ? 'The connection to Brevo timed out.' : 'Could not connect to Brevo.',
        ];
    }

    $status = (int) ($response['status'] ?? 0);
    if ($status === 401 || $status === 403) {
        return ['state' => 'authentication_failure', 'reason' => 'Brevo rejected the API credentials or permissions.'];
    }
    if ($status < 200 || $status >= 300) {
        return ['state' => 'provider_rejected', 'reason' => 'Brevo rejected the sandbox request (HTTP ' . $status . ').'];
    }

    $decoded = json_decode((string) ($response['body'] ?? ''), true);
    if ($status !== 201 || !is_array($decoded) || !is_string($decoded['messageId'] ?? null) || $decoded['messageId'] === '') {
        return ['state' => 'invalid_response', 'reason' => 'Brevo returned an unexpected sandbox response.'];
    }
    return ['state' => 'sandbox_accepted', 'reason' => 'Brevo accepted the sandbox request. No email was sent or delivered.'];
}
