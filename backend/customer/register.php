<?php
/** Create a customer and password account in one transaction. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/customer_auth.php';
require_customer_post();

$name = trim((string) ($_POST['name'] ?? ''));
$email = strtolower(trim((string) ($_POST['email'] ?? '')));
$phone = trim((string) ($_POST['phone'] ?? ''));
$password = (string) ($_POST['password'] ?? '');
$parts = preg_split('/\s+/', $name, 2) ?: [];
$firstName = trim($parts[0] ?? '');
$lastName = trim($parts[1] ?? '');

if (mb_strlen($name) < 2 || mb_strlen($name) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL)
    || strlen($email) > 190 || strlen($phone) < 7 || strlen($phone) > 32 || strlen($password) < 8 || strlen($password) > 128) {
    customer_json(['ok' => false, 'message' => 'Enter a valid name, email, phone number, and password of at least 8 characters.'], 422);
}

try {
    $pdo = db();
    $pdo->beginTransaction();
    $check = $pdo->prepare('SELECT id FROM customer_accounts WHERE email = :email LIMIT 1');
    $check->execute(['email' => $email]);
    if ($check->fetch()) {
        $pdo->rollBack();
        customer_json(['ok' => false, 'message' => 'An account with this email already exists. Please sign in instead.'], 409);
    }
    $insertCustomer = $pdo->prepare('INSERT INTO customers (first_name, last_name, email, phone, source) VALUES (:first_name, :last_name, :email, :phone, :source)');
    $insertCustomer->execute(['first_name' => $firstName, 'last_name' => $lastName, 'email' => $email, 'phone' => $phone, 'source' => 'storefront']);
    $customerId = (int) $pdo->lastInsertId();
    $insertAccount = $pdo->prepare('INSERT INTO customer_accounts (customer_id, email, password_hash) VALUES (:customer_id, :email, :password_hash)');
    $insertAccount->execute(['customer_id' => $customerId, 'email' => $email, 'password_hash' => password_hash($password, PASSWORD_DEFAULT)]);
    $pdo->commit();
    refresh_customer_session(['id' => $customerId, 'name' => $name, 'email' => $email]);
    customer_json(['ok' => true, 'message' => 'Your account is ready.', 'next' => safe_customer_return_path($_POST['next'] ?? null)]);
} catch (PDOException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    if ((string) $exception->getCode() === '23000') {
        customer_json(['ok' => false, 'message' => 'An account with this email already exists. Please sign in instead.'], 409);
    }
    error_log('Fragrance Flair customer registration failed: ' . $exception->getMessage());
    customer_json(['ok' => false, 'message' => 'Registration is temporarily unavailable. Please try again.'], 503);
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('Fragrance Flair customer registration failed: ' . $exception->getMessage());
    customer_json(['ok' => false, 'message' => 'Registration is temporarily unavailable. Please try again.'], 503);
}
