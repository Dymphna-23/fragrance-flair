<?php
/** Local HTTP/database fixtures for delivery-fee authorization, calculation, and rollback. */
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
if (!extension_loaded('curl')) throw new RuntimeException('The PHP cURL extension is required.');
$baseUrl = rtrim((string) (getenv('FF_DELIVERY_FEE_TEST_URL') ?: 'http://localhost/fragrance-flair'), '/');
$pdo = db();
if ((string) $pdo->query('SELECT DATABASE()')->fetchColumn() !== 'fragrance_flair_crm') {
    throw new RuntimeException('Refusing delivery-fee integration tests outside fragrance_flair_crm.');
}

$run = bin2hex(random_bytes(6));
$password = 'Temp-Delivery-' . bin2hex(random_bytes(8));
$customerId = 0;
$adminIds = [];
$orders = [];
$triggerName = 'trg_ff_delivery_fee_' . $run;
$triggerCreated = false;

function delivery_fee_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function delivery_fee_http(array &$client, string $path, ?array $fields = null): array
{
    $handle = curl_init($GLOBALS['baseUrl'] . $path);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIE => (string) ($client['cookie'] ?? ''),
        CURLOPT_HEADERFUNCTION => static function ($curl, string $header) use (&$client): int {
            if (preg_match('/^Set-Cookie:\s*([^;]+)/i', $header, $match)) $client['cookie'] = $match[1];
            return strlen($header);
        },
        CURLOPT_TIMEOUT => 20,
    ]);
    if ($fields !== null) {
        curl_setopt($handle, CURLOPT_POST, true);
        curl_setopt($handle, CURLOPT_POSTFIELDS, http_build_query($fields));
    }
    $body = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $error = curl_error($handle);
    curl_close($handle);
    if (!is_string($body)) throw new RuntimeException('Local HTTP request failed: ' . $error);
    return ['status' => $status, 'body' => $body];
}

function delivery_fee_admin_login(string $email, string $password, string $loginRole): array
{
    $client = ['cookie' => ''];
    $page = delivery_fee_http($client, '/admin/login.php');
    if (!preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $match)) {
        throw new RuntimeException('Admin login CSRF token not found.');
    }
    delivery_fee_http($client, '/admin/login.php', [
        'csrf_token' => $match[1], 'login_role' => $loginRole, 'email' => $email, 'password' => $password,
    ]);
    return $client;
}

function delivery_fee_customer_login(string $email, string $password): array
{
    $client = ['cookie' => ''];
    $session = delivery_fee_http($client, '/backend/customer/session.php');
    $sessionData = json_decode($session['body'], true);
    if ($session['status'] !== 200 || !isset($sessionData['csrf_token'])) throw new RuntimeException('Customer session token not found.');
    $login = delivery_fee_http($client, '/backend/customer/login.php', [
        'csrf_token' => $sessionData['csrf_token'], 'email' => $email, 'password' => $password,
    ]);
    $loginData = json_decode($login['body'], true);
    if ($login['status'] !== 200 || !($loginData['ok'] ?? false)) throw new RuntimeException('Temporary customer login failed.');
    return $client;
}

function delivery_fee_post(array &$client, int $orderId, string $amount, ?string $csrfOverride = null): array
{
    $page = delivery_fee_http($client, '/admin/orders.php');
    if (!preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $match)) {
        throw new RuntimeException('Order queue CSRF token not found.');
    }
    return delivery_fee_http($client, '/admin/orders.php', [
        'csrf_token' => $csrfOverride ?? $match[1],
        'action' => 'delivery_fee', 'order_id' => (string) $orderId, 'delivery_fee' => $amount,
    ]);
}

function delivery_confirmation_post(array &$client, int $orderId, string $amount, ?string $csrfOverride = null): array
{
    $page = delivery_fee_http($client, '/admin/orders.php');
    if (!preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $match)) throw new RuntimeException('Order queue CSRF token not found.');
    return delivery_fee_http($client, '/admin/orders.php', [
        'csrf_token' => $csrfOverride ?? $match[1], 'action' => 'confirm_delivery_payment',
        'order_id' => (string) $orderId, 'confirmation_amount' => $amount,
        'delivery_payment_status' => 'paid', // An untrusted browser status must have no effect.
    ]);
}

function delivery_fee_order(PDO $pdo, int $customerId, int $staffId, string $number, string $subtotal, string $discount): int
{
    $statement = $pdo->prepare("INSERT INTO orders (order_number,customer_id,assigned_to,contact_name,contact_phone,shipping_address_line1,shipping_city,shipping_state_region,subtotal,discount_amount,delivery_fee,total_amount,currency,order_status,payment_status,product_payment_status,delivery_payment_status,quote_accepted_at_utc) VALUES (:number,:customer,:staff,'Temporary Delivery Test','08000000000','1 Test Street','Lagos','Lagos',:subtotal,:discount,NULL,NULL,'NGN','quote_requested','pending','pending','not_confirmed',UTC_TIMESTAMP())");
    $statement->execute(['number' => $number, 'customer' => $customerId, 'staff' => $staffId, 'subtotal' => $subtotal, 'discount' => $discount]);
    return (int) $pdo->lastInsertId();
}

try {
    $customerEmail = 'delivery-fee-' . $run . '@example.test';
    $customer = $pdo->prepare("INSERT INTO customers (first_name,last_name,email,phone,source) VALUES ('Temporary','Delivery Fee',:email,'08000000000','delivery-fee-test')");
    $customer->execute(['email' => $customerEmail]);
    $customerId = (int) $pdo->lastInsertId();
    $customerAccount = $pdo->prepare('INSERT INTO customer_accounts (customer_id,email,password_hash,is_active) VALUES (:customer_id,:email,:password_hash,1)');
    $customerAccount->execute(['customer_id' => $customerId, 'email' => $customerEmail, 'password_hash' => password_hash($password, PASSWORD_DEFAULT)]);

    $insertUser = $pdo->prepare('INSERT INTO admin_users (display_name,email,password_hash,role,is_active) VALUES (:name,:email,:password_hash,:role,1)');
    foreach (['admin', 'manager', 'staff_a', 'staff_b'] as $key) {
        $role = $key === 'staff_a' || $key === 'staff_b' ? 'staff' : $key;
        $insertUser->execute(['name' => 'Temporary ' . $key, 'email' => 'delivery-' . $key . '-' . $run . '@example.test', 'password_hash' => password_hash($password, PASSWORD_DEFAULT), 'role' => $role]);
        $adminIds[$key] = (int) $pdo->lastInsertId();
    }

    // This saved subtotal is already net of the 5,000 discount: 28,000 + fee is the final total.
    $orders['shared'] = delivery_fee_order($pdo, $customerId, $adminIds['staff_b'], 'FF-FEE-' . $run . '-SHARED', '28000.00', '5000.00');
    $orders['assigned'] = delivery_fee_order($pdo, $customerId, $adminIds['staff_a'], 'FF-FEE-' . $run . '-ASSIGNED', '7000.00', '0.00');
    $orders['rollback'] = delivery_fee_order($pdo, $customerId, $adminIds['staff_a'], 'FF-FEE-' . $run . '-ROLLBACK', '9000.00', '0.00');
    $orders['admin_confirm'] = delivery_fee_order($pdo, $customerId, $adminIds['staff_b'], 'FF-FEE-' . $run . '-ADMIN-CONFIRM', '11000.00', '0.00');
    $orders['confirm_rollback'] = delivery_fee_order($pdo, $customerId, $adminIds['staff_a'], 'FF-FEE-' . $run . '-CONFIRM-ROLLBACK', '12000.00', '0.00');

    $admin = delivery_fee_admin_login('delivery-admin-' . $run . '@example.test', $password, 'admin');
    $manager = delivery_fee_admin_login('delivery-manager-' . $run . '@example.test', $password, 'admin');
    $staff = delivery_fee_admin_login('delivery-staff_a-' . $run . '@example.test', $password, 'staff');
    $otherStaff = delivery_fee_admin_login('delivery-staff_b-' . $run . '@example.test', $password, 'staff');

    $queue = delivery_fee_http($staff, '/admin/orders.php');
    delivery_fee_assert(str_contains($queue['body'], 'Save Delivery Fee') && str_contains($queue['body'], 'type="number"') && str_contains($queue['body'], 'step="0.01"'), 'The assigned staff queue should show a decimal delivery-fee control.');
    $ordersPageSource = file_get_contents(__DIR__ . '/../../admin/orders.php');
    delivery_fee_assert(is_string($ordersPageSource) && str_contains($ordersPageSource, 'Confirm Transfer Received') && str_contains($ordersPageSource, 'return confirm(this.dataset.confirmMessage)') && str_contains($ordersPageSource, 'confirmation_amount'), 'The CRM requires explicit confirmation and submits the saved amount snapshot.');

    $savedByAdmin = delivery_fee_post($admin, $orders['shared'], '1250.75');
    delivery_fee_assert($savedByAdmin['status'] === 200 && str_contains($savedByAdmin['body'], 'Delivery fee saved.'), 'Admin should save a fee and receive confirmation.');
    $savedByManager = delivery_fee_post($manager, $orders['shared'], '42.25');
    delivery_fee_assert($savedByManager['status'] === 200 && str_contains($savedByManager['body'], 'Final total: NGN 28,042.25.'), 'Manager should update a fee and see the calculated total.');
    $savedByStaff = delivery_fee_post($staff, $orders['assigned'], '0.50');
    delivery_fee_assert($savedByStaff['status'] === 200 && str_contains($savedByStaff['body'], 'Final total: NGN 7,000.50.'), 'Assigned staff should save a fractional fee.');

    $stateQuery = $pdo->prepare('SELECT delivery_fee,total_amount,subtotal,discount_amount,order_status,payment_status,product_payment_status,delivery_payment_status FROM orders WHERE id=:id');
    $stateQuery->execute(['id' => $orders['shared']]);
    $savedState = $stateQuery->fetch();
    delivery_fee_assert($savedState['delivery_fee'] === '42.25' && $savedState['total_amount'] === '28042.25', 'The total is saved subtotal plus fee; the saved discount is not subtracted twice.');
    delivery_fee_assert($savedState['order_status'] === 'quote_requested' && $savedState['payment_status'] === 'pending' && $savedState['product_payment_status'] === 'pending' && $savedState['delivery_payment_status'] === 'awaiting_transfer', 'Saving a fee changes only delivery payment to awaiting_transfer.');

    $withoutFee = delivery_confirmation_post($admin, $orders['rollback'], '0.00');
    delivery_fee_assert(str_contains($withoutFee['body'], 'Save the delivery fee before confirming its payment.'), 'A delivery transfer cannot be confirmed before a delivery fee exists.');
    $stateQuery->execute(['id' => $orders['rollback']]);
    $noFeeState = $stateQuery->fetch();
    delivery_fee_assert($noFeeState['delivery_fee'] === null && $noFeeState['delivery_payment_status'] === 'not_confirmed', 'An order without a delivery fee remains not_confirmed.');

    $notAssigned = delivery_confirmation_post($staff, $orders['shared'], '42.25');
    delivery_fee_assert(str_contains($notAssigned['body'], 'Order not found in your queue.'), 'Staff cannot confirm delivery payment for an order assigned to someone else.');
    $wrongAmount = delivery_confirmation_post($manager, $orders['shared'], '42.24');
    delivery_fee_assert(str_contains($wrongAmount['body'], 'must match the saved delivery fee'), 'A submitted confirmation amount that differs from the saved fee is rejected.');

    $managerConfirmation = delivery_confirmation_post($manager, $orders['shared'], '42.25');
    delivery_fee_assert($managerConfirmation['status'] === 200 && str_contains($managerConfirmation['body'], 'Delivery bank transfer confirmed: NGN 42.25.'), 'A manager can confirm the saved delivery transfer.');
    $adminSavedFee = delivery_fee_post($admin, $orders['admin_confirm'], '15.00');
    $adminConfirmation = delivery_confirmation_post($admin, $orders['admin_confirm'], '15.00');
    delivery_fee_assert($adminSavedFee['status'] === 200 && $adminConfirmation['status'] === 200, 'An administrator can confirm a delivery transfer after saving its fee.');
    $staffConfirmation = delivery_confirmation_post($staff, $orders['assigned'], '0.50');
    delivery_fee_assert($staffConfirmation['status'] === 200, 'Assigned staff can confirm their order delivery transfer.');

    $confirmStateQuery = $pdo->prepare('SELECT order_status,payment_status,product_payment_status,delivery_payment_status,delivery_fee,total_amount FROM orders WHERE id=:id');
    $confirmStateQuery->execute(['id' => $orders['shared']]);
    $paidDelivery = $confirmStateQuery->fetch();
    $confirmationRow = $pdo->prepare('SELECT amount,currency,confirmed_by,confirmed_at_utc FROM order_delivery_payment_confirmations WHERE order_id=:id');
    $confirmationRow->execute(['id' => $orders['shared']]);
    $confirmation = $confirmationRow->fetch();
    delivery_fee_assert($paidDelivery['delivery_payment_status'] === 'paid' && $confirmation && $confirmation['amount'] === '42.25' && (int)$confirmation['confirmed_by'] === $adminIds['manager'] && $confirmation['confirmed_at_utc'] !== null, 'Confirmation saves the fee snapshot, staff identity, and timestamp.');
    delivery_fee_assert($paidDelivery['order_status'] === 'quote_requested' && $paidDelivery['payment_status'] === 'pending' && $paidDelivery['product_payment_status'] === 'pending' && $paidDelivery['delivery_fee'] === '42.25' && $paidDelivery['total_amount'] === '28042.25', 'Delivery confirmation leaves order state, product-payment state, fee, and total unchanged.');
    $duplicateConfirmation = delivery_confirmation_post($manager, $orders['shared'], '42.25');
    $confirmationRow->execute(['id' => $orders['shared']]);
    delivery_fee_assert(str_contains($duplicateConfirmation['body'], 'already been confirmed') && count($confirmationRow->fetchAll()) === 1, 'A duplicate confirmation is rejected and does not create a second history row.');
    $attemptedFeeEdit = delivery_fee_post($manager, $orders['shared'], '99.00');
    $confirmStateQuery->execute(['id' => $orders['shared']]);
    delivery_fee_assert(str_contains($attemptedFeeEdit['body'], 'cannot be changed after delivery payment processing') && $confirmStateQuery->fetch()['delivery_fee'] === '42.25', 'A confirmed delivery amount cannot be changed through ordinary fee editing.');
    $badCsrfConfirmation = delivery_confirmation_post($manager, $orders['assigned'], '0.50', 'invalid-csrf-token');
    delivery_fee_assert($badCsrfConfirmation['status'] === 403, 'Delivery confirmation requires the existing CSRF token.');

    $preparedRollbackFee = delivery_fee_post($staff, $orders['confirm_rollback'], '70.00');
    delivery_fee_assert($preparedRollbackFee['status'] === 200, 'Assigned staff can prepare a temporary order for the confirmation rollback test.');

    $denied = delivery_fee_post($staff, $orders['shared'], '300.00');
    $stateQuery->execute(['id' => $orders['shared']]);
    $afterDenied = $stateQuery->fetch();
    delivery_fee_assert(str_contains($denied['body'], 'Order not found in your queue.') && $afterDenied['delivery_fee'] === '42.25', 'Staff cannot update an order assigned to another staff member.');

    foreach (['-1', '12.345', '1e3', '12abc', ''] as $invalidFee) {
        $invalid = delivery_fee_post($staff, $orders['confirm_rollback'], $invalidFee);
        $stateQuery->execute(['id' => $orders['confirm_rollback']]);
        $unchanged = $stateQuery->fetch();
        delivery_fee_assert(str_contains($invalid['body'], 'non-negative delivery fee') && $unchanged['delivery_fee'] === '70.00' && $unchanged['total_amount'] === '12070.00', 'Malformed, negative, empty, exponent, or over-precision fees must be rejected without changing an order awaiting transfer.');
    }
    $invalidIdPage = delivery_fee_http($staff, '/admin/orders.php');
    preg_match('/name="csrf_token" value="([^"]+)"/', $invalidIdPage['body'], $csrfMatch);
    $invalidId = delivery_fee_http($staff, '/admin/orders.php', ['csrf_token' => $csrfMatch[1] ?? '', 'action' => 'delivery_fee', 'order_id' => 'not-an-id', 'delivery_fee' => '1.00']);
    delivery_fee_assert(str_contains($invalidId['body'], 'Choose a valid order.'), 'Invalid order identifiers are rejected.');

    $csrfRejected = delivery_fee_post($staff, $orders['confirm_rollback'], '99.00', 'invalid-csrf-token');
    $stateQuery->execute(['id' => $orders['confirm_rollback']]);
    $afterCsrf = $stateQuery->fetch();
    delivery_fee_assert($csrfRejected['status'] === 403 && $afterCsrf['delivery_fee'] === '70.00', 'Invalid CSRF tokens are rejected without changing the fee.');

    $triggerSql = 'CREATE TRIGGER `' . $triggerName . '` BEFORE UPDATE ON orders FOR EACH ROW BEGIN IF OLD.order_number = ' . $pdo->quote('FF-FEE-' . $run . '-ROLLBACK') . " THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Forced delivery-fee rollback test'; END IF; END";
    $pdo->exec($triggerSql);
    $triggerCreated = true;
    $rollbackResponse = delivery_fee_post($staff, $orders['rollback'], '150.00');
    $stateQuery->execute(['id' => $orders['rollback']]);
    $afterRollback = $stateQuery->fetch();
    delivery_fee_assert(str_contains($rollbackResponse['body'], 'The order action could not be completed.') && $afterRollback['delivery_fee'] === null && $afterRollback['total_amount'] === null, 'A database failure rolls back both delivery fee and final total.');
    $pdo->exec('DROP TRIGGER `' . $triggerName . '`');
    $triggerCreated = false;

    $pdo->exec('CREATE TRIGGER `' . $triggerName . '` BEFORE UPDATE ON orders FOR EACH ROW BEGIN IF OLD.id = ' . (int)$orders['confirm_rollback'] . " AND NEW.delivery_payment_status = 'paid' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Forced delivery-confirmation rollback test'; END IF; END");
    $triggerCreated = true;
    $confirmationRollbackResponse = delivery_confirmation_post($staff, $orders['confirm_rollback'], '70.00');
    $confirmStateQuery->execute(['id' => $orders['confirm_rollback']]);
    $rolledBackState = $confirmStateQuery->fetch();
    $confirmationRow->execute(['id' => $orders['confirm_rollback']]);
    delivery_fee_assert(str_contains($confirmationRollbackResponse['body'], 'The order action could not be completed.') && $rolledBackState['delivery_payment_status'] === 'awaiting_transfer' && count($confirmationRow->fetchAll()) === 0, 'A failed status update rolls back the audit insert and does not confirm the transfer.');
    $pdo->exec('DROP TRIGGER `' . $triggerName . '`');
    $triggerCreated = false;

    $customerClient = delivery_fee_customer_login($customerEmail, $password);
    $historyResponse = delivery_fee_http($customerClient, '/backend/customer/orders.php');
    $history = json_decode($historyResponse['body'], true);
    $customerOrder = array_values(array_filter($history['orders'] ?? [], static fn(array $order): bool => $order['order_number'] === 'FF-FEE-' . $run . '-SHARED'))[0] ?? null;
    delivery_fee_assert($historyResponse['status'] === 200 && $customerOrder && $customerOrder['delivery_fee'] === '42.25' && $customerOrder['total_amount'] === '28042.25' && $customerOrder['delivery_payment_status'] === 'paid' && $customerOrder['delivery_payment_confirmed_amount'] === '42.25' && $customerOrder['delivery_payment_confirmed_at'], 'Customer order history returns the fee, total, paid delivery status, amount, and confirmation date.');
    $profileJs = file_get_contents(__DIR__ . '/../../js/profile.js');
    delivery_fee_assert(is_string($profileJs) && str_contains($profileJs, "money(order.delivery_fee, order.currency)") && str_contains($profileJs, "money(order.total_amount, order.currency)") && str_contains($profileJs, 'order.delivery_payment_status') && str_contains($profileJs, 'order.delivery_payment_confirmed_at') && str_contains($profileJs, "amount === null || amount === undefined"), 'The profile renders delivery-payment status/date and keeps null amounts pending.');

    fwrite(STDOUT, "PASS: admin, manager, and assigned staff can save fees and confirm transfers; other staff are denied.\n");
    fwrite(STDOUT, "PASS: validation, CSRF, amount matching, duplicate prevention, payment independence, customer display, and rollback.\n");
} finally {
    if ($triggerCreated) $pdo->exec('DROP TRIGGER IF EXISTS `' . $triggerName . '`');
    if ($orders) {
        $ids = implode(',', array_map('intval', $orders));
        $pdo->exec("DELETE FROM order_delivery_payment_confirmations WHERE order_id IN ({$ids})");
        $pdo->exec("DELETE FROM payment_transactions WHERE order_id IN ({$ids})");
        $pdo->exec("DELETE FROM order_items WHERE order_id IN ({$ids})");
        $pdo->exec("DELETE FROM orders WHERE id IN ({$ids})");
    }
    foreach ($adminIds as $id) $pdo->prepare('DELETE FROM admin_users WHERE id=:id')->execute(['id' => $id]);
    if ($customerId) {
        $pdo->prepare('DELETE FROM customer_accounts WHERE customer_id=:id')->execute(['id' => $customerId]);
        $pdo->prepare('DELETE FROM customers WHERE id=:id')->execute(['id' => $customerId]);
    }
}

fwrite(STDOUT, "All delivery-fee integration tests passed; temporary records were removed.\n");
