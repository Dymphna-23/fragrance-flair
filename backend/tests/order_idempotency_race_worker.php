<?php
/** Second-connection worker used only by order_idempotency_integration_test.php. */
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
$input = json_decode((string) stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
$pdo = db();
fwrite(STDOUT, "READY\n");
fflush(STDOUT);
try {
    $insert = $pdo->prepare("INSERT INTO orders (order_number,request_key,request_fingerprint,customer_id,contact_name,contact_phone,shipping_address_line1,shipping_city,shipping_state_region) VALUES (:number,:key,:fingerprint,:customer_id,'Race Test','08000000000','1 Race Street','Lagos','Lagos')");
    $insert->execute(['number' => 'FF-RACE-' . strtoupper(bin2hex(random_bytes(4))), 'key' => $input['key'], 'fingerprint' => $input['fingerprint'], 'customer_id' => (int) $input['customer_id']]);
    fwrite(STDOUT, "INSERTED\n");
} catch (PDOException $exception) {
    $driverCode = (int) ($exception->errorInfo[1] ?? 0);
    fwrite(STDOUT, 'CONFLICT:' . $exception->getCode() . ':' . $driverCode . "\n");
}
