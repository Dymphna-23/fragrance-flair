<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/public_inquiry.php';

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) throw new RuntimeException('FAIL: ' . $message);
};

$fields = [
    'name' => 'Fragrance Customer',
    'email' => 'fragranceflair88@gmail.com',
    'phone' => '08012345678',
    'topic' => 'Fine perfumes',
    'message' => 'I would like more information about your fragrances.',
];

$assert(!public_inquiry_honeypot_is_spam('', [$fields['name'], $fields['email'], $fields['phone']]), 'An empty honeypot permits a legitimate enquiry.');
$assert(!public_inquiry_honeypot_is_spam(' FragranceFlair88@Gmail.com ', [$fields['name'], $fields['email'], $fields['phone']]), 'A browser-autofilled copy of the legitimate email is not classified as spam.');
$assert(public_inquiry_honeypot_is_spam('https://spam.example', [$fields['name'], $fields['email'], $fields['phone']]), 'A genuinely populated honeypot still blocks the submission.');

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("CREATE TABLE inquiries (id INTEGER PRIMARY KEY AUTOINCREMENT, customer_id INTEGER NULL, assigned_to INTEGER NULL, assigned_at TEXT NULL, name TEXT NOT NULL, email TEXT NOT NULL, phone TEXT NULL, topic TEXT NULL, message TEXT NOT NULL, status TEXT NOT NULL)");
$staffAssigner = static fn(PDO $connection): ?int => null;
$id = public_inquiry_create($pdo, $fields, 17, $staffAssigner);
$saved = $pdo->query('SELECT * FROM inquiries WHERE id=' . $id)->fetch(PDO::FETCH_ASSOC);
$assert($id > 0 && $saved['email'] === $fields['email'] && (int) $saved['customer_id'] === 17 && $saved['status'] === 'new', 'An empty-honeypot legitimate request is saved and retains its customer association.');

$pdo->exec("CREATE TRIGGER reject_inquiry BEFORE INSERT ON inquiries BEGIN SELECT RAISE(ABORT, 'simulated insert failure'); END");
$failureThrown = false;
try {
    public_inquiry_create($pdo, $fields, 17, $staffAssigner);
} catch (PDOException) {
    $failureThrown = true;
}
$assert($failureThrown && !$pdo->inTransaction() && (int) $pdo->query('SELECT COUNT(*) FROM inquiries')->fetchColumn() === 1, 'A failed insert throws and rolls back without leaving a partial enquiry.');

$endpoint = file_get_contents(__DIR__ . '/../public/submit_inquiry.php');
$assert(is_string($endpoint)
    && strpos($endpoint, 'public_inquiry_create(') < strpos($endpoint, 'Thank you. Your enquiry has been added to our customer-support queue.')
    && str_contains($endpoint, "'We could not save your enquiry. Please try again later.'"), 'The genuine success acknowledgement follows the committed persistence helper; database failures return an error.');
$assert(is_string($endpoint) && str_contains($endpoint, "'ok' => false, 'message' => 'The form could not be processed.") && !str_contains($endpoint, "'ok' => true, 'message' => 'Thank you. Your enquiry has been received.'"), 'Spam handling no longer returns a success acknowledgement before insertion.');

fwrite(STDOUT, "PASS: $checks public enquiry checks; SQLite only, no messages sent.\n");
