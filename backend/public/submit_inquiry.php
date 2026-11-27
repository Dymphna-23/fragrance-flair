<?php
/** Save a public contact-form enquiry to the CRM and assign it to the least-loaded active staff member. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/customer_auth.php';
require_once __DIR__ . '/../includes/team_assignments.php';
require_once __DIR__ . '/../includes/public_inquiry.php';
require_customer_post();

if (!empty($_SESSION['inquiry_submitted_at']) && time() - (int) $_SESSION['inquiry_submitted_at'] < 8) {
    customer_json(['ok' => false, 'message' => 'Please wait a few seconds before sending another enquiry.'], 429);
}

$name = trim((string) ($_POST['name'] ?? ''));
$email = strtolower(trim((string) ($_POST['email'] ?? '')));
$phone = trim((string) ($_POST['phone'] ?? ''));
$topic = trim((string) ($_POST['interest'] ?? ''));
$message = trim((string) ($_POST['message'] ?? ''));
$honeypotValues = [$_POST['ff_contact_check'] ?? '', $_POST['website'] ?? ''];
foreach ($honeypotValues as $honeypotValue) {
    if (public_inquiry_honeypot_is_spam($honeypotValue, [$name, $email, $phone])) {
        // Do not claim this request was saved; the successful acknowledgement is reserved for committed inserts.
        customer_json(['ok' => false, 'message' => 'The form could not be processed. Please refresh the page and try again.'], 422);
    }
}
if (mb_strlen($name) < 2 || mb_strlen($name) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190
    || strlen($phone) > 32 || mb_strlen($topic) > 120 || mb_strlen($message) < 10 || mb_strlen($message) > 2000) {
    customer_json(['ok' => false, 'message' => 'Please check your name, email, phone number, and message.'], 422);
}

try {
    $pdo = db();
    // Preserve ownership when a signed-in customer submits the public contact form.
    $customer = current_customer() !== null ? require_customer() : null;
    public_inquiry_create($pdo, ['name' => $name, 'email' => $email, 'phone' => $phone, 'topic' => $topic, 'message' => $message], $customer['id'] ?? null, static fn(PDO $connection): ?int => choose_staff_for_new_inquiry($connection));
    $_SESSION['inquiry_submitted_at'] = time();
    customer_json(['ok' => true, 'message' => 'Thank you. Your enquiry has been added to our customer-support queue.']);
} catch (Throwable $exception) {
    error_log('Fragrance Flair public enquiry submission failed: ' . $exception->getMessage());
    customer_json(['ok' => false, 'message' => 'We could not save your enquiry. Please try again later.'], 503);
}
