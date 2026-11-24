<?php
/** Save a public contact-form enquiry to the CRM and assign it to the least-loaded active staff member. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/customer_auth.php';
require_once __DIR__ . '/../includes/team_assignments.php';
require_customer_post();

if (trim((string) ($_POST['website'] ?? '')) !== '') {
    customer_json(['ok' => true, 'message' => 'Thank you. Your enquiry has been received.']);
}
if (!empty($_SESSION['inquiry_submitted_at']) && time() - (int) $_SESSION['inquiry_submitted_at'] < 8) {
    customer_json(['ok' => false, 'message' => 'Please wait a few seconds before sending another enquiry.'], 429);
}

$name = trim((string) ($_POST['name'] ?? ''));
$email = strtolower(trim((string) ($_POST['email'] ?? '')));
$phone = trim((string) ($_POST['phone'] ?? ''));
$topic = trim((string) ($_POST['interest'] ?? ''));
$message = trim((string) ($_POST['message'] ?? ''));
if (mb_strlen($name) < 2 || mb_strlen($name) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190
    || strlen($phone) > 32 || mb_strlen($topic) > 120 || mb_strlen($message) < 10 || mb_strlen($message) > 2000) {
    customer_json(['ok' => false, 'message' => 'Please check your name, email, phone number, and message.'], 422);
}

try {
    $pdo = db();
    $pdo->beginTransaction();
    $staffId = choose_staff_for_new_inquiry($pdo);
    $insert = $pdo->prepare('INSERT INTO inquiries (assigned_to, assigned_at, name, email, phone, topic, message, status) VALUES (:assigned_to, :assigned_at, :name, :email, :phone, :topic, :message, \'new\')');
    $insert->execute(['assigned_to' => $staffId, 'assigned_at' => $staffId ? date('Y-m-d H:i:s') : null, 'name' => $name, 'email' => $email, 'phone' => $phone ?: null, 'topic' => $topic ?: null, 'message' => $message]);
    $pdo->commit();
    $_SESSION['inquiry_submitted_at'] = time();
    customer_json(['ok' => true, 'message' => 'Thank you. Your enquiry has been added to our customer-support queue.']);
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('Fragrance Flair public enquiry submission failed: ' . $exception->getMessage());
    customer_json(['ok' => false, 'message' => 'We could not save your enquiry. Please try again later.'], 503);
}
