<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/inquiry_messaging.php';

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) throw new RuntimeException('FAIL: ' . $message);
};
$key = '82db79cb-ec46-41af-a747-e3d81465f044';
$settings = ['enabled' => true, 'api_key' => 'mock-secret-never-sent', 'sender_email' => 'support@example.test', 'sender_name' => 'Fragrance Flair'];
$captured = null;
$mock = static function (string $url, string $apiKey, array $payload, int $timeout) use (&$captured): array {
    $captured = compact('url', 'apiKey', 'payload', 'timeout');
    return ['status' => 201, 'body' => '{"messageId":"<mock-transactional-id>"}', 'error' => ''];
};

$assert(inquiry_message_valid_uuid($key), 'A valid UUID request key is accepted.');
$assert(!inquiry_message_valid_uuid('not-a-uuid'), 'An invalid request key is rejected.');
$assert(inquiry_user_can_access(['assigned_to' => 3], ['id' => 3, 'role' => 'staff']), 'Assigned staff can access their enquiry.');
$assert(!inquiry_user_can_access(['assigned_to' => 4], ['id' => 3, 'role' => 'staff']), 'Unassigned staff cannot access another staff member’s enquiry.');
$assert(inquiry_user_can_access(['assigned_to' => 4], ['id' => 2, 'role' => 'manager']), 'Managers can access enquiries outside their assignment.');
$assert(inquiry_user_can_access(['assigned_to' => 4], ['id' => 1, 'role' => 'admin']), 'Administrators can access enquiries outside their assignment.');
$assert(inquiry_email_attempt_blocks_resend('pending') && inquiry_email_attempt_blocks_resend('unknown'), 'Ambiguous email outcomes block a new send until reconciled.');
$assert(!inquiry_email_attempt_blocks_resend('failed') && !inquiry_email_attempt_blocks_resend('accepted'), 'Known outcomes permit a deliberate later message attempt.');
$accepted = brevo_send_inquiry_email($settings, 'saved@example.test', 'Customer <Name>', 'Fragrance Flair — Re: Question', "Hello <customer>\nThank you.", $key, $mock);
$assert($accepted['state'] === 'accepted' && $accepted['provider_reference'] === '<mock-transactional-id>', 'A mock provider 201 response with a message ID is accepted.');
$assert($captured['url'] === 'https://api.brevo.com/v3/smtp/email' && $captured['timeout'] === 15, 'The provider adapter targets the transactional email endpoint with a finite timeout.');
$assert($captured['payload']['to'][0]['email'] === 'saved@example.test', 'The adapter uses the saved enquiry recipient supplied by the server.');
$assert(!isset($captured['payload']['headers']), 'The internal idempotency key is kept in the CRM ledger, not exposed in the customer email.');
$assert(str_contains($captured['payload']['htmlContent'], '&lt;customer&gt;') && !str_contains($captured['payload']['htmlContent'], '<customer>'), 'Customer-authored HTML is escaped before formatting email content.');
$assert(!str_contains(json_encode($accepted), 'mock-secret'), 'Provider credentials are not returned in the result.');

$rejected = brevo_send_inquiry_email($settings, 'saved@example.test', 'Customer', 'Subject', 'Reply', $key, static fn() => ['status' => 401, 'body' => '{"message":"private details"}', 'error' => '']);
$assert($rejected['state'] === 'failed' && $rejected['provider_reference'] === null, 'A provider rejection is recorded as failed, not accepted.');
$unknown = brevo_send_inquiry_email($settings, 'saved@example.test', 'Customer', 'Subject', 'Reply', $key, static fn() => ['status' => 0, 'body' => '', 'error' => 'timeout']);
$assert($unknown['state'] === 'unknown', 'A network timeout is treated as an unknown outcome, not a safe-to-retry failure.');
$serverError = brevo_send_inquiry_email($settings, 'saved@example.test', 'Customer', 'Subject', 'Reply', $key, static fn() => ['status' => 503, 'body' => '', 'error' => '']);
$assert($serverError['state'] === 'unknown', 'A provider 5xx response is treated as an unknown outcome.');
$badResponse = brevo_send_inquiry_email($settings, 'saved@example.test', 'Customer', 'Subject', 'Reply', $key, static fn() => ['status' => 201, 'body' => '{"message":"accepted?"}', 'error' => '']);
$assert($badResponse['state'] === 'unknown', 'A success response without a message reference is not asserted as accepted.');
$called = false;
$unavailable = brevo_send_inquiry_email(['enabled' => false], 'saved@example.test', 'Customer', 'Subject', 'Reply', $key, static function () use (&$called): array { $called = true; return []; });
$assert($unavailable['state'] === 'unavailable' && !$called, 'Missing provider configuration never invokes the transport.');
$projection = inquiry_customer_message_projection(['message_body' => '<b>Reply</b>', 'delivery_status' => 'accepted', 'accepted_at' => '2026-11-26 12:00:00', 'created_at' => '2026-11-26 11:59:00']);
$assert($projection['delivery_status'] === 'Accepted by email provider' && !array_key_exists('provider_reference', $projection), 'Customer projection uses accurate acceptance wording and omits provider diagnostics.');
$listEndpoint = file_get_contents(__DIR__ . '/../customer/inquiries.php');
$detailEndpoint = file_get_contents(__DIR__ . '/../customer/inquiry_detail.php');
$adminEndpoint = file_get_contents(__DIR__ . '/../admin/inquiry_message.php');
$migration = file_get_contents(__DIR__ . '/../schema/008_inquiry_conversations.sql');
$adminPage = file_get_contents(__DIR__ . '/../../admin/inquiries.php');
$publicSubmission = file_get_contents(__DIR__ . '/../public/submit_inquiry.php');
$publicInquiryHelper = file_get_contents(__DIR__ . '/../includes/public_inquiry.php');
$assert(is_string($listEndpoint) && str_contains($listEndpoint, '$customer = require_customer()') && str_contains($listEndpoint, 'WHERE customer_id=:customer_id'), 'The customer list endpoint requires an active session and scopes enquiries to its session customer ID.');
$assert(is_string($detailEndpoint) && str_contains($detailEndpoint, '$customer = require_customer()') && str_contains($detailEndpoint, 'WHERE id=:id AND customer_id=:customer_id'), 'The enquiry detail endpoint checks ownership with the authenticated customer ID.');
$assert(is_string($listEndpoint) && str_contains($listEndpoint, "delivery_status IN ('accepted','delivered')") && !str_contains($listEndpoint, 'inquiry_responses'), 'Customer history includes only accepted/delivered email messages and excludes CRM notes.');
$assert(is_string($adminEndpoint) && str_contains($adminEndpoint, 'require_valid_csrf') === false && str_contains($adminEndpoint, 'hash_equals(csrf_token()') && str_contains($adminEndpoint, 'inquiry_user_can_access'), 'CRM sending checks CSRF and role/assignment access server-side.');
$assert(is_string($adminEndpoint) && str_contains($adminEndpoint, 'request_fingerprint') && str_contains($adminEndpoint, 'reconciliation_required') && str_contains($migration, 'UNIQUE KEY uq_inquiry_messages_idempotency'), 'Email attempts are idempotency-keyed and unresolved sends cannot be resent.');
$assert(is_string($migration) && str_contains($migration, 'CREATE TABLE IF NOT EXISTS inquiry_message_audit') && str_contains($adminEndpoint, 'INSERT INTO inquiry_message_audit'), 'Manual outcomes for uncertain sends are recorded in an audit trail.');
$assert(is_string($publicSubmission) && str_contains($publicSubmission, 'current_customer()') && str_contains($publicSubmission, 'public_inquiry_create($pdo') && is_string($publicInquiryHelper) && str_contains($publicInquiryHelper, "'customer_id' => \$customerId"), 'Contact submissions pass only the signed-in session customer ID to the persistence helper.');
$assert(is_string($adminPage) && str_contains($adminPage, 'Brevo accepted the email') && str_contains($adminPage, 'Manual note — internal only') && str_contains($adminPage, 'disabled>WhatsApp — not configured'), 'CRM UI distinguishes email, internal notes and unavailable WhatsApp.');

fwrite(STDOUT, "PASS: $checks enquiry messaging checks; all provider calls were mocked.\n");
