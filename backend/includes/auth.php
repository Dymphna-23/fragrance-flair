<?php
/** Session-based administrator identity and active-account access guard. */
declare(strict_types=1);

function current_admin(): ?array
{
    if (empty($_SESSION['admin_id'])) {
        return null;
    }
    return [
        'id' => (int) $_SESSION['admin_id'],
        'name' => (string) ($_SESSION['admin_name'] ?? 'Administrator'),
        'role' => (string) ($_SESSION['admin_role'] ?? 'staff'),
    ];
}

function require_admin(): array
{
    $admin = current_admin();
    if ($admin === null) {
        header('Location: login.php');
        exit;
    }

    // Recheck active status from the database so a disabled account loses access immediately.
    try {
        $statement = db()->prepare('SELECT display_name, role, is_active FROM admin_users WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $admin['id']]);
        $record = $statement->fetch();
    } catch (Throwable $exception) {
        error_log('Fragrance Flair admin session check failed: ' . $exception->getMessage());
        http_response_code(503);
        exit('The CRM database is temporarily unavailable.');
    }

    if (!$record || (int) $record['is_active'] !== 1) {
        $_SESSION = [];
        session_regenerate_id(true);
        header('Location: login.php');
        exit;
    }
    $_SESSION['admin_name'] = $record['display_name'];
    $_SESSION['admin_role'] = $record['role'];
    return $admin;
}
