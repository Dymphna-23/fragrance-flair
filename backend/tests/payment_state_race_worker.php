<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/payments.php';

$job = json_decode((string) fgets(STDIN), true, 512, JSON_THROW_ON_ERROR);
fwrite(STDOUT, "READY\n");
if (trim((string) fgets(STDIN)) !== 'GO') exit(2);
$pdo = db();
$query = $pdo->prepare('SELECT * FROM payment_transactions WHERE id=:id LIMIT 1');
$query->execute(['id' => $job['transaction_id']]);
$transaction = $query->fetch();
if (!$transaction) exit(3);
record_product_payment($pdo, $transaction, $job['status'], null, $job['status'] === 'failed' ? 'Synthetic provider failure.' : null, $job['status'] !== 'pending');
fwrite(STDOUT, "DONE\n");
