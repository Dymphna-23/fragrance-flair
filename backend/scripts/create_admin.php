<?php
/** Create the first administrator from a local CLI session; this file refuses browser requests. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../includes/bootstrap.php';

function ask(string $label): string
{
    fwrite(STDOUT, $label);
    return trim((string) fgets(STDIN));
}
$email = getenv('FF_ADMIN_EMAIL') ?: ask('Account email: ');
$name = getenv('FF_ADMIN_NAME') ?: ask('Display name: ');
$role = strtolower(getenv('FF_ADMIN_ROLE') ?: ask('Role (admin/staff; press Enter for admin): '));
$role = $role === '' ? 'admin' : $role;
$password = getenv('FF_ADMIN_PASSWORD') ?: ask('Password (terminal input may be visible): ');
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $name === '' || !in_array($role, ['admin', 'staff'], true) || strlen($password) < 12) {
    fwrite(STDERR, "Provide a valid email, display name, role (admin or staff), and password of at least 12 characters.\n");
    exit(1);
}
$check = db()->prepare('SELECT id FROM admin_users WHERE email = :email LIMIT 1');
$check->execute(['email' => $email]);
if ($check->fetch()) {
    fwrite(STDERR, "An admin account already uses that email.\n");
    exit(1);
}
$insert = db()->prepare('INSERT INTO admin_users (display_name, email, password_hash, role) VALUES (:name, :email, :hash, :role)');
$insert->execute(['name' => $name, 'email' => $email, 'hash' => password_hash($password, PASSWORD_DEFAULT), 'role' => $role]);
unset($password);
fwrite(STDOUT, ucfirst($role) . " account created. Sign in at /admin/login.php.\n");
