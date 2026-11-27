<?php
/** Customer session helpers are kept separate from the administrator CRM identity. */
declare(strict_types=1);

function current_customer(): ?array
{
    if (empty($_SESSION['customer_id'])) {
        return null;
    }
    return [
        'id' => (int) $_SESSION['customer_id'],
        'name' => (string) ($_SESSION['customer_name'] ?? ''),
        'email' => (string) ($_SESSION['customer_email'] ?? ''),
    ];
}

function require_customer(): array
{
    $customer = current_customer();
    if ($customer === null) {
        customer_json(['ok' => false, 'message' => 'Please sign in to continue.'], 401);
    }
    try {
        $statement = db()->prepare('SELECT is_active FROM customer_accounts WHERE customer_id = :id LIMIT 1');
        $statement->execute(['id' => $customer['id']]);
        if ((int) $statement->fetchColumn() !== 1) {
            unset($_SESSION['customer_id'], $_SESSION['customer_name'], $_SESSION['customer_email']);
            customer_json(['ok' => false, 'message' => 'Please sign in to continue.'], 401);
        }
    } catch (Throwable $exception) {
        error_log('Fragrance Flair customer session check failed: ' . $exception->getMessage());
        customer_json(['ok' => false, 'message' => 'Customer services are temporarily unavailable.'], 503);
    }
    return $customer;
}

function customer_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function require_customer_post(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        customer_json(['ok' => false, 'message' => 'Use the form to submit this request.'], 405);
    }
    $submitted = $_POST['csrf_token'] ?? '';
    if (!is_string($submitted) || !hash_equals(csrf_token(), $submitted)) {
        customer_json(['ok' => false, 'message' => 'The form expired. Reload the page and try again.'], 403);
    }
}

function refresh_customer_session(array $customer): void
{
    session_regenerate_id(true);
    $_SESSION['customer_id'] = (int) $customer['id'];
    $_SESSION['customer_name'] = (string) $customer['name'];
    $_SESSION['customer_email'] = (string) $customer['email'];
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function safe_customer_return_path(mixed $path): string
{
    // Only local storefront destinations are allowed, preventing open redirects.
    return in_array($path, ['checkout.html', 'cart.html', 'profile.html', 'index.html', 'payment-return.html'], true) ? $path : 'checkout.html';
}
