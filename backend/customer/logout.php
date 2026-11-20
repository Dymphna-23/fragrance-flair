<?php
/** End the customer session without disturbing an administrator session. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/customer_auth.php';
require_customer_post();

unset($_SESSION['customer_id'], $_SESSION['customer_name'], $_SESSION['customer_email']);
$_SESSION['csrf_token'] = bin2hex(random_bytes(32));
customer_json(['ok' => true, 'message' => 'You have signed out.']);
