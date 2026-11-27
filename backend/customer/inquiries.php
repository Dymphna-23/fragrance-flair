<?php
/** List only enquiries explicitly linked to the signed-in customer, with customer-visible replies. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/customer_auth.php';
require_once __DIR__ . '/../includes/inquiry_messaging.php';
$customer = require_customer();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') customer_json(['ok' => false, 'message' => 'Use the account page to view your enquiries.'], 405);
try {
    $pdo = db();
    $query = $pdo->prepare('SELECT id,topic,message,status,received_at FROM inquiries WHERE customer_id=:customer_id ORDER BY received_at DESC,id DESC LIMIT 100');
    $query->execute(['customer_id' => $customer['id']]);
    $enquiries = $query->fetchAll();
    $replyQuery = $pdo->prepare("SELECT id,message_body,delivery_status,created_at,accepted_at FROM inquiry_messages WHERE inquiry_id=:inquiry_id AND channel='email' AND delivery_status IN ('accepted','delivered') ORDER BY created_at,id");
    foreach ($enquiries as &$enquiry) {
        $id = (int) $enquiry['id'];
        $enquiry['reference'] = 'FF-ENQ-' . str_pad((string) $id, 6, '0', STR_PAD_LEFT);
        $enquiry['id'] = $id;
        $enquiry['subject'] = (string) ($enquiry['topic'] ?: 'Customer enquiry');
        $enquiry['preview'] = mb_substr((string) $enquiry['message'], 0, 180);
        $enquiry['messages'] = [[
            'sender' => 'You', 'sender_type' => 'customer', 'channel' => 'Website',
            'message' => (string) $enquiry['message'], 'sent_at' => (string) $enquiry['received_at'],
            'delivery_status' => 'Received',
        ]];
        $replyQuery->execute(['inquiry_id' => $id]);
        foreach ($replyQuery->fetchAll() as $reply) $enquiry['messages'][] = inquiry_customer_message_projection($reply);
        unset($enquiry['message']);
        unset($enquiry['topic']);
    }
    unset($enquiry);
    customer_json(['ok' => true, 'enquiries' => $enquiries]);
} catch (Throwable $exception) {
    error_log('Customer enquiry list failed: ' . $exception->getMessage());
    customer_json(['ok' => false, 'message' => 'Your enquiry history is temporarily unavailable.'], 503);
}
