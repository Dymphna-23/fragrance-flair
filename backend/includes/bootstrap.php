<?php
/** Shared boot sequence for administrator endpoints. */
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
try {
    // Validate the server configuration before processing an authenticated request.
    ff_config();
} catch (Throwable $error) {
    error_log('[Fragrance Flair] Configuration validation failed: ' . $error->getMessage());
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'The application is temporarily unavailable because its server configuration is incomplete.';
    exit;
}

date_default_timezone_set('Africa/Lagos');
ini_set('session.use_only_cookies', '1');
ini_set('session.use_strict_mode', '1');

// Keep PHP session files in a private, protected project runtime folder when it is writable.
$sessionDirectory = __DIR__ . '/../runtime/sessions';
if (!is_dir($sessionDirectory)) {
    @mkdir($sessionDirectory, 0700, true);
}
if (is_dir($sessionDirectory) && is_writable($sessionDirectory)) {
    session_save_path($sessionDirectory);
} elseif (is_writable(sys_get_temp_dir())) {
    // Shared hosts and sandboxed local tools may deny writes inside the web root.
    session_save_path(sys_get_temp_dir());
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/auth.php';
