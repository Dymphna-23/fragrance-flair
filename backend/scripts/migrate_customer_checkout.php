<?php
/** Apply the additive customer/address/order schema from a local command line. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/database.php';
$path = __DIR__ . '/../schema/002_customer_addresses_and_orders.sql';
$sql = file_get_contents($path);
if ($sql === false) {
    fwrite(STDERR, "Could not read the customer checkout migration.\n");
    exit(1);
}

// This migration has only CREATE TABLE IF NOT EXISTS statements; remove SQL comment lines before splitting.
$sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;
$statements = array_filter(array_map('trim', explode(';', $sql)));
try {
    $pdo = db();
    foreach ($statements as $statement) {
        $pdo->exec($statement);
    }
    fwrite(STDOUT, "Customer accounts, saved addresses, and order tables are ready.\n");
} catch (Throwable $exception) {
    fwrite(STDERR, 'Migration failed: ' . $exception->getMessage() . "\n");
    exit(1);
}
