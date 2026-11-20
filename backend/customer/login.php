<?php
/** Authenticate a customer using the stored password hash. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/customer_auth.php';
require_customer_post();

$email = strtolower(trim((string) ($_POST['email'] ?? '')));
$password = (string) ($_POST['password'] ?? '');
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '' || strlen($password) > 128) {
    customer_json(['ok' => false, 'message' => 'Enter your email address and password.'], 422);
}

try {
    $statement = db()->prepare('SELECT a.customer_id, a.email, a.password_hash, a.is_active, c.first_name, c.last_name FROM customer_accounts a INNER JOIN customers c ON c.id = a.customer_id WHERE a.email = :email LIMIT 1');
    $statement->execute(['email' => $email]);
    $account = $statement->fetch();
    if (!$account || (int) $account['is_active'] !== 1 || !password_verify($password, $account['password_hash'])) {
        customer_json(['ok' => false, 'message' => 'Email or password is incorrect.'], 401);
    }
    db()->prepare('UPDATE customer_accounts SET last_login_at = NOW() WHERE customer_id = :id')->execute(['id' => $account['customer_id']]);
    refresh_customer_session([
        'id' => (int) $account['customer_id'],
        'name' => trim($account['first_name'] . ' ' . $account['last_name']),
        'email' => $account['email'],
    ]);
    customer_json(['ok' => true, 'message' => 'You are signed in.', 'next' => safe_customer_return_path($_POST['next'] ?? null)]);
} catch (Throwable $exception) {
    error_log('Fragrance Flair customer login failed: ' . $exception->getMessage());
    customer_json(['ok' => false, 'message' => 'Sign-in is temporarily unavailable. Please try again.'], 503);
}
