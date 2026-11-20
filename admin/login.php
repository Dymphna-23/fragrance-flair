<?php
/** Administrator login: validates the form token, verifies a password hash, and starts a session. */
declare(strict_types=1);
require_once __DIR__ . '/../backend/includes/bootstrap.php';

if (current_admin() !== null) {
    header('Location: index.php');
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $email = trim((string) ($_POST['email'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
        $error = 'Enter a valid email address and password.';
    } else {
        try {
            $statement = db()->prepare('SELECT id, display_name, email, password_hash, role, is_active FROM admin_users WHERE email = :email LIMIT 1');
            $statement->execute(['email' => $email]);
            $record = $statement->fetch();
            if ($record && (int) $record['is_active'] === 1 && password_verify($password, $record['password_hash'])) {
                session_regenerate_id(true);
                $_SESSION['admin_id'] = (int) $record['id'];
                $_SESSION['admin_name'] = $record['display_name'];
                $_SESSION['admin_role'] = $record['role'];
                unset($_SESSION['csrf_token']);
                $update = db()->prepare('UPDATE admin_users SET last_login_at = NOW() WHERE id = :id');
                $update->execute(['id' => (int) $record['id']]);
                header('Location: index.php');
                exit;
            }
            $error = 'Email or password was not recognized.';
        } catch (Throwable $exception) {
            error_log('Fragrance Flair admin sign-in failed: ' . $exception->getMessage());
            $error = 'The admin database is not ready yet. Follow the setup guide, then try again.';
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Admin Sign In | Fragrance Flair</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link rel="stylesheet" href="assets/admin.css">
</head>
<body class="admin-login-page">
  <main class="admin-login-card">
    <a class="admin-wordmark" href="../index.html">FRAGRANCE <strong>FLAIR</strong></a>
    <p class="admin-kicker">SECURE ADMIN AREA</p>
    <h1>Sign in</h1>
    <p class="text-secondary">Manage customer relationships and the product catalogue.</p>
    <?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= h($error) ?></div><?php endif; ?>
    <form method="post" action="login.php" autocomplete="on">
      <?= csrf_field() ?>
      <div class="mb-3"><label class="form-label" for="email">Admin email</label><input class="form-control" id="email" name="email" type="email" autocomplete="username" required maxlength="190" value="<?= h((string) ($_POST['email'] ?? '')) ?>"></div>
      <div class="mb-4"><label class="form-label" for="password">Password</label><input class="form-control" id="password" name="password" type="password" autocomplete="current-password" required></div>
      <button class="btn btn-dark w-100" type="submit">Sign in to CRM</button>
    </form>
    <p class="admin-login-note">Administrator accounts are created through the secure command-line setup script.</p>
  </main>
</body>
</html>
