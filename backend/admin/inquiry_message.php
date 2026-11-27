<?php
/** CSRF-protected CRM actions for sending an enquiry email or changing its status. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/team_assignments.php';
require_once __DIR__ . '/../includes/inquiry_messaging.php';

function inquiry_admin_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

$user = require_admin();
$isManager = in_array($user['role'], ['admin', 'manager'], true);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') inquiry_admin_json(['ok' => false, 'message' => 'Use the enquiry form to submit this action.'], 405);
$submittedCsrf = $_POST['csrf_token'] ?? '';
if (!is_string($submittedCsrf) || !hash_equals(csrf_token(), $submittedCsrf)) inquiry_admin_json(['ok' => false, 'message' => 'The form expired. Reload the page and try again.'], 403);
$action = (string) ($_POST['action'] ?? '');
$inquiryId = filter_var($_POST['inquiry_id'] ?? 0, FILTER_VALIDATE_INT) ?: 0;
if ($inquiryId < 1) inquiry_admin_json(['ok' => false, 'message' => 'Choose a valid enquiry.'], 422);
$pdo = db();

try {
    if ($action === 'update_status') {
        $status = (string) ($_POST['status'] ?? '');
        if (!in_array($status, ['new', 'in_progress', 'converted', 'closed'], true)) inquiry_admin_json(['ok' => false, 'message' => 'Choose a valid enquiry status.'], 422);
        $pdo->beginTransaction();
        $statement = $pdo->prepare('SELECT id,assigned_to FROM inquiries WHERE id=:id FOR UPDATE');
        $statement->execute(['id' => $inquiryId]);
        $lockedInquiry = $statement->fetch();
        if (!$lockedInquiry || !inquiry_user_can_access($lockedInquiry, $user)) { $pdo->rollBack(); inquiry_admin_json(['ok' => false, 'message' => 'This enquiry was not found in your assigned queue.'], 404); }
        $update = $pdo->prepare('UPDATE inquiries SET status=:status,resolved_at=:resolved WHERE id=:id');
        $update->execute(['status' => $status, 'resolved' => $status === 'closed' ? date('Y-m-d H:i:s') : null, 'id' => $inquiryId]);
        $pdo->commit();
        inquiry_admin_json(['ok' => true, 'message' => 'Enquiry status updated.']);
    }

    if ($action === 'reconcile_email') {
        if (!$isManager) inquiry_admin_json(['ok' => false, 'message' => 'Only an administrator or manager can reconcile an uncertain provider attempt.'], 403);
        $messageId = filter_var($_POST['message_id'] ?? 0, FILTER_VALIDATE_INT) ?: 0;
        $decision = (string) ($_POST['decision'] ?? '');
        $verificationNote = trim((string) ($_POST['verification_note'] ?? ''));
        $providerReference = trim((string) ($_POST['provider_message_id'] ?? ''));
        if ($messageId < 1 || !in_array($decision, ['accepted', 'failed'], true) || mb_strlen($verificationNote) < 10 || mb_strlen($verificationNote) > 2000
            || ($decision === 'accepted' && ($providerReference === '' || mb_strlen($providerReference) > 190))) {
            inquiry_admin_json(['ok' => false, 'message' => 'Choose a verified outcome and provide the required reconciliation details.'], 422);
        }
        $pdo->beginTransaction();
        $statement = $pdo->prepare("SELECT m.id,m.inquiry_id,m.delivery_status FROM inquiry_messages m WHERE m.id=:id AND m.channel='email' FOR UPDATE");
        $statement->execute(['id' => $messageId]);
        $attempt = $statement->fetch();
        if (!$attempt || !inquiry_email_attempt_blocks_resend((string) $attempt['delivery_status'])) {
            $pdo->rollBack();
            inquiry_admin_json(['ok' => false, 'message' => 'This email attempt is not awaiting reconciliation.'], 409);
        }
        $newStatus = $decision;
        $update = $pdo->prepare('UPDATE inquiry_messages SET delivery_status=:status,provider_message_id=:reference,failure_code=:failure,accepted_at=:accepted WHERE id=:id');
        $update->execute(['status' => $newStatus, 'reference' => $decision === 'accepted' ? $providerReference : null, 'failure' => $decision === 'failed' ? 'admin_verified_not_accepted' : null, 'accepted' => $decision === 'accepted' ? date('Y-m-d H:i:s') : null, 'id' => $messageId]);
        $audit = $pdo->prepare('INSERT INTO inquiry_message_audit (inquiry_message_id,admin_user_id,action,previous_status,new_status,provider_message_id,verification_note) VALUES (:message,:admin,:action,:previous,:new_status,:reference,:note)');
        $audit->execute(['message' => $messageId, 'admin' => $user['id'], 'action' => $decision === 'accepted' ? 'confirmed_accepted' : 'confirmed_failed', 'previous' => $attempt['delivery_status'], 'new_status' => $newStatus, 'reference' => $decision === 'accepted' ? $providerReference : null, 'note' => $verificationNote]);
        if ($decision === 'accepted') {
            $responded = $pdo->prepare('UPDATE inquiries SET last_responded_at=NOW() WHERE id=:id');
            $responded->execute(['id' => $attempt['inquiry_id']]);
        }
        $pdo->commit();
        inquiry_admin_json(['ok' => true, 'delivery_status' => $newStatus, 'message' => $decision === 'accepted' ? 'Email outcome was reconciled as accepted; it is now visible to the customer.' : 'Email outcome was reconciled as not accepted; a deliberate new attempt can be made.']);
    }

    if ($action === 'send_email') {
        $message = trim((string) ($_POST['message'] ?? ''));
        $requestKey = strtolower(trim((string) ($_POST['idempotency_key'] ?? '')));
        if (mb_strlen($message) < 2 || mb_strlen($message) > 5000 || !inquiry_message_valid_uuid($requestKey)) {
            inquiry_admin_json(['ok' => false, 'message' => 'Enter a reply of 2–5000 characters and retry from the form.'], 422);
        }
        try { $provider = ff_config()['brevo']; } catch (Throwable) { $provider = ['enabled' => false]; }
        if (empty($provider['enabled']) || empty($provider['api_key']) || empty($provider['sender_email']) || empty($provider['sender_name'])) {
            inquiry_admin_json(['ok' => false, 'code' => 'email_unavailable', 'message' => 'Email replies are unavailable because the Brevo sender is not configured. Your reply was not sent.'], 503);
        }
        if (!function_exists('curl_init')) inquiry_admin_json(['ok' => false, 'code' => 'email_unavailable', 'message' => 'Email replies are unavailable on this server. Your reply was not sent.'], 503);

        $pdo->beginTransaction();
        $statement = $pdo->prepare('SELECT id,customer_id,name,email,topic,assigned_to FROM inquiries WHERE id=:id FOR UPDATE');
        $statement->execute(['id' => $inquiryId]);
        $inquiry = $statement->fetch();
        if (!$inquiry || !inquiry_user_can_access($inquiry, $user)) { $pdo->rollBack(); inquiry_admin_json(['ok' => false, 'message' => 'This enquiry was not found in your assigned queue.'], 404); }
        if (!filter_var((string) ($inquiry['email'] ?? ''), FILTER_VALIDATE_EMAIL)) { $pdo->rollBack(); inquiry_admin_json(['ok' => false, 'message' => 'This enquiry has no valid saved customer email address.'], 422); }

        $fingerprint = hash('sha256', json_encode([
            'inquiry_id' => (int) $inquiry['id'], 'sender_id' => (int) $user['id'],
            'recipient' => strtolower((string) $inquiry['email']), 'message' => $message, 'channel' => 'email',
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $existing = $pdo->prepare('SELECT id,inquiry_id,admin_user_id,request_fingerprint,delivery_status,provider_message_id FROM inquiry_messages WHERE idempotency_key=:key FOR UPDATE');
        $existing->execute(['key' => $requestKey]);
        $prior = $existing->fetch();
        if ($prior) {
            $pdo->commit();
            if ((int) $prior['inquiry_id'] !== $inquiryId || (int) $prior['admin_user_id'] !== (int) $user['id'] || !hash_equals((string) $prior['request_fingerprint'], $fingerprint)) {
                inquiry_admin_json(['ok' => false, 'message' => 'This request key was already used for a different reply.'], 409);
            }
            inquiry_admin_json(['ok' => $prior['delivery_status'] === 'accepted' || $prior['delivery_status'] === 'delivered', 'delivery_status' => $prior['delivery_status'], 'message' => $prior['delivery_status'] === 'accepted' ? 'The email was accepted by Brevo.' : ($prior['delivery_status'] === 'pending' || $prior['delivery_status'] === 'unknown' ? 'The provider outcome is not confirmed. Do not resend this reply; ask an administrator to reconcile it.' : 'The email was not accepted. You may compose a new attempt.'), 'provider_reference' => $prior['delivery_status'] === 'accepted' ? $prior['provider_message_id'] : null], $prior['delivery_status'] === 'accepted' ? 200 : ($prior['delivery_status'] === 'pending' || $prior['delivery_status'] === 'unknown' ? 202 : 422));
        }

        $unresolved = $pdo->prepare("SELECT id,delivery_status FROM inquiry_messages WHERE inquiry_id=:inquiry AND channel='email' AND delivery_status IN ('pending','unknown') ORDER BY id DESC LIMIT 1 FOR UPDATE");
        $unresolved->execute(['inquiry' => $inquiryId]);
        $unresolvedAttempt = $unresolved->fetch();
        if ($unresolvedAttempt && inquiry_email_attempt_blocks_resend((string) $unresolvedAttempt['delivery_status'])) {
            $pdo->rollBack();
            inquiry_admin_json(['ok' => false, 'code' => 'reconciliation_required', 'message' => 'An earlier email attempt has an unconfirmed outcome. Ask an administrator to check Brevo before sending another reply.'], 409);
        }

        $topic = trim((string) ($inquiry['topic'] ?? ''));
        $subjectPart = preg_replace('/[\r\n]+/', ' ', $topic) ?: 'Customer enquiry';
        $subject = 'Fragrance Flair — Re: ' . mb_substr($subjectPart, 0, 100);
        $insert = $pdo->prepare("INSERT INTO inquiry_messages (inquiry_id,admin_user_id,sender_role,channel,provider,idempotency_key,request_fingerprint,message_body,delivery_status) VALUES (:inquiry,:staff,:role,'email','brevo',:key,:fingerprint,:body,'pending')");
        try {
            $insert->execute(['inquiry' => $inquiryId, 'staff' => $user['id'], 'role' => $user['role'], 'key' => $requestKey, 'fingerprint' => $fingerprint, 'body' => $message]);
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((string) $exception->getCode() === '23000') inquiry_admin_json(['ok' => false, 'message' => 'This reply request is already being processed. Reload the enquiry before taking another action.'], 409);
            throw $exception;
        }
        $messageId = (int) $pdo->lastInsertId();
        $pdo->commit();

        // A durable pending row is committed before contacting Brevo. A repeated request key never sends twice.
        $outcome = brevo_send_inquiry_email($provider, (string) $inquiry['email'], (string) $inquiry['name'], $subject, $message, $requestKey);
        if ($outcome['state'] === 'unavailable') {
            $deliveryStatus = 'failed';
            $failureCode = $outcome['failure_code'];
        } else {
            $deliveryStatus = $outcome['state'];
            $failureCode = $outcome['failure_code'];
        }
        try {
            $pdo->beginTransaction();
            $update = $pdo->prepare('UPDATE inquiry_messages SET delivery_status=:status,provider_message_id=:reference,failure_code=:failure,accepted_at=:accepted WHERE id=:id AND delivery_status=\'pending\'');
            $update->execute(['status' => $deliveryStatus, 'reference' => $outcome['provider_reference'], 'failure' => $failureCode, 'accepted' => $deliveryStatus === 'accepted' ? date('Y-m-d H:i:s') : null, 'id' => $messageId]);
            if ($deliveryStatus === 'accepted') {
                $responded = $pdo->prepare('UPDATE inquiries SET last_responded_at=NOW() WHERE id=:id');
                $responded->execute(['id' => $inquiryId]);
            }
            $pdo->commit();
        } catch (Throwable $databaseError) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            // Do not log message content or provider credentials; the pending row/key prevents a blind resend.
            error_log('Enquiry email result could not be saved; reconciliation required for message row ' . $messageId . '.');
            inquiry_admin_json(['ok' => false, 'delivery_status' => 'unknown', 'message' => 'The provider may have accepted this email, but the CRM could not confirm its history. Do not resend it; ask an administrator to reconcile the attempt.'], 202);
        }
        if ($deliveryStatus === 'accepted') inquiry_admin_json(['ok' => true, 'delivery_status' => 'accepted', 'message' => 'Email accepted by Brevo and added to the enquiry conversation.', 'provider_reference' => $outcome['provider_reference']]);
        if ($deliveryStatus === 'unknown') inquiry_admin_json(['ok' => false, 'delivery_status' => 'unknown', 'message' => 'Brevo’s response could not confirm whether the email was accepted. Do not resend it; ask an administrator to reconcile the attempt.'], 202);
        inquiry_admin_json(['ok' => false, 'delivery_status' => 'failed', 'message' => 'Brevo did not accept the email. The attempt is recorded internally; no customer-visible reply was added.'], 502);
    }

    if ($action === 'manual_note') {
        $note = trim((string) ($_POST['message'] ?? ''));
        if (mb_strlen($note) < 2 || mb_strlen($note) > 5000) inquiry_admin_json(['ok' => false, 'message' => 'Enter an internal note of 2–5000 characters.'], 422);
        $pdo->beginTransaction();
        $statement = $pdo->prepare('SELECT id,assigned_to FROM inquiries WHERE id=:id FOR UPDATE');
        $statement->execute(['id' => $inquiryId]);
        $lockedInquiry = $statement->fetch();
        if (!$lockedInquiry || !inquiry_user_can_access($lockedInquiry, $user)) { $pdo->rollBack(); inquiry_admin_json(['ok' => false, 'message' => 'This enquiry was not found in your assigned queue.'], 404); }
        $insert = $pdo->prepare('INSERT INTO inquiry_responses (inquiry_id,admin_user_id,response_message) VALUES (:inquiry,:staff,:message)');
        $insert->execute(['inquiry' => $inquiryId, 'staff' => $user['id'], 'message' => $note]);
        $update = $pdo->prepare('UPDATE inquiries SET last_responded_at=NOW() WHERE id=:id');
        $update->execute(['id' => $inquiryId]);
        $pdo->commit();
        inquiry_admin_json(['ok' => true, 'message' => 'Internal note saved. It was not sent to the customer.']);
    }

    inquiry_admin_json(['ok' => false, 'message' => 'This enquiry action is not supported.'], 422);
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('CRM enquiry conversation action failed: ' . $exception->getMessage());
    inquiry_admin_json(['ok' => false, 'message' => 'The enquiry action could not be completed. Please reload and try again.'], 503);
}
