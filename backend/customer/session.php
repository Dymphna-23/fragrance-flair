<?php
/** Let the storefront know if this browser has a customer session and provide a CSRF token. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/customer_auth.php';

customer_json([
    'ok' => true,
    'authenticated' => current_customer() !== null,
    'customer' => current_customer(),
    'csrf_token' => csrf_token(),
]);
