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
        'session_version' => (int) ($_SESSION['admin_session_version'] ?? 0),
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
        $statement = db()->prepare('SELECT display_name, role, is_active, session_version FROM admin_users WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $admin['id']]);
        $record = $statement->fetch();
    } catch (Throwable $exception) {
        error_log('Fragrance Flair admin session check failed: ' . $exception->getMessage());
        http_response_code(503);
        exit('The CRM database is temporarily unavailable.');
    }

    if (!$record || (int) $record['is_active'] !== 1 || (int) $record['session_version'] !== $admin['session_version']) {
        $_SESSION = [];
        session_regenerate_id(true);
        header('Location: login.php');
        exit;
    }
    $_SESSION['admin_name'] = $record['display_name'];
    $_SESSION['admin_role'] = $record['role'];
    $admin['name'] = $record['display_name'];
    $admin['role'] = $record['role'];
    $admin['session_version'] = (int) $record['session_version'];
    return $admin;
}

/** Stop lower-privilege staff from opening administrator-only tools. */
function require_admin_role(array $admin, array $allowedRoles): void
{
    if (!in_array($admin['role'], $allowedRoles, true)) {
        http_response_code(403);
        exit('Your CRM account does not have access to this page.');
    }
}
