<?php
/** Retrieve one enquiry conversation only when it belongs to the authenticated customer. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/customer_auth.php';
require_once __DIR__ . '/../includes/inquiry_messaging.php';
$customer = require_customer();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') customer_json(['ok' => false, 'message' => 'Use the account page to view your enquiry.'], 405);
$id = filter_var($_GET['enquiry_id'] ?? 0, FILTER_VALIDATE_INT) ?: 0;
if ($id < 1) customer_json(['ok' => false, 'message' => 'Enquiry not found.'], 404);
try {
    $pdo = db();
    $query = $pdo->prepare('SELECT id,topic,message,status,received_at FROM inquiries WHERE id=:id AND customer_id=:customer_id LIMIT 1');
    $query->execute(['id' => $id, 'customer_id' => $customer['id']]);
    $enquiry = $query->fetch();
    if (!$enquiry) customer_json(['ok' => false, 'message' => 'Enquiry not found.'], 404);
    $messages = [[
        'sender' => 'You', 'sender_type' => 'customer', 'channel' => 'Website',
        'message' => (string) $enquiry['message'], 'sent_at' => (string) $enquiry['received_at'],
        'delivery_status' => 'Received',
    ]];
    $replies = $pdo->prepare("SELECT message_body,delivery_status,created_at,accepted_at FROM inquiry_messages WHERE inquiry_id=:id AND channel='email' AND delivery_status IN ('accepted','delivered') ORDER BY created_at,id");
    $replies->execute(['id' => $id]);
    foreach ($replies->fetchAll() as $reply) $messages[] = inquiry_customer_message_projection($reply);
    customer_json(['ok' => true, 'enquiry' => [
        'reference' => 'FF-ENQ-' . str_pad((string) (int) $enquiry['id'], 6, '0', STR_PAD_LEFT),
        'subject' => (string) ($enquiry['topic'] ?: 'Customer enquiry'),
        'status' => (string) $enquiry['status'], 'received_at' => (string) $enquiry['received_at'], 'messages' => $messages,
    ]]);
} catch (Throwable $exception) {
    error_log('Customer enquiry detail failed: ' . $exception->getMessage());
    customer_json(['ok' => false, 'message' => 'This enquiry is temporarily unavailable.'], 503);
}
