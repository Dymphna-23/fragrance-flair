<?php
/** Isolated transition-graph tests. Uses in-memory SQLite; no project database or provider calls. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/order_status.php';

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) throw new RuntimeException('PDO SQLite is required for this isolated test.');
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE orders (
    id INTEGER PRIMARY KEY, order_number TEXT, customer_id INTEGER, assigned_to INTEGER,
    order_status TEXT, subtotal NUMERIC, currency TEXT, payment_status TEXT,
    product_payment_status TEXT, payment_reference TEXT, payment_review_status TEXT,
    refund_status TEXT, delivery_payment_status TEXT
)");
$pdo->exec("CREATE TABLE payment_transactions (
    id INTEGER PRIMARY KEY, order_id INTEGER, customer_id INTEGER, payment_type TEXT,
    provider TEXT, mode TEXT, status TEXT, verified_at TEXT, reference TEXT,
    amount_kobo INTEGER, currency TEXT
)");
$pdo->exec("CREATE TABLE order_status_history (
    id INTEGER PRIMARY KEY AUTOINCREMENT, order_id INTEGER, actor_user_id INTEGER,
    previous_status TEXT, new_status TEXT, reason TEXT, created_at_utc TEXT
)");

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$expect = static function (callable $call, string $class, string $contains = ''): Throwable {
    try { $call(); } catch (Throwable $error) {
        if (!$error instanceof $class) throw $error;
        if ($contains !== '' && !str_contains($error->getMessage(), $contains)) {
            throw new RuntimeException('Expected error message to include: ' . $contains . '; got: ' . $error->getMessage());
        }
        return $error;
    }
    throw new RuntimeException('Expected ' . $class . ' was not thrown.');
};
$seed = static function (int $id, string $status, array $overrides = []) use ($pdo): void {
    $row = array_merge([
        'order_number' => 'FF-STATUS-' . $id, 'customer_id' => 100 + $id, 'assigned_to' => 21,
        'order_status' => $status, 'subtotal' => '25000.00', 'currency' => 'NGN',
        'payment_status' => 'unpaid', 'product_payment_status' => 'unpaid',
        'payment_reference' => null, 'payment_review_status' => 'not_required',
        'refund_status' => 'not_required', 'delivery_payment_status' => 'awaiting_transfer',
    ], $overrides);
    $insert = $pdo->prepare('INSERT INTO orders (id,order_number,customer_id,assigned_to,order_status,subtotal,currency,payment_status,product_payment_status,payment_reference,payment_review_status,refund_status,delivery_payment_status) VALUES (:id,:order_number,:customer_id,:assigned_to,:order_status,:subtotal,:currency,:payment_status,:product_payment_status,:payment_reference,:payment_review_status,:refund_status,:delivery_payment_status)');
    $insert->execute(['id'=>$id] + $row);
};
$pay = static function (int $id) use ($pdo): void {
    $order = $pdo->query('SELECT customer_id,subtotal FROM orders WHERE id=' . $id)->fetch();
    $reference = 'PAY-STATUS-' . $id;
    $pdo->prepare("UPDATE orders SET payment_status='paid',product_payment_status='paid',payment_reference=:reference WHERE id=:id")->execute(['reference'=>$reference,'id'=>$id]);
    $pdo->prepare("INSERT INTO payment_transactions (order_id,customer_id,payment_type,provider,mode,status,verified_at,reference,amount_kobo,currency) VALUES (:id,:customer,'product','paystack','test','success','2026-11-27 10:00:00',:reference,:amount,'NGN')")
        ->execute(['id'=>$id,'customer'=>$order['customer_id'],'reference'=>$reference,'amount'=>(int)round((float)$order['subtotal']*100)]);
};
$admin = ['id'=>1,'role'=>'admin'];
$manager = ['id'=>2,'role'=>'manager'];
$assignedStaff = ['id'=>21,'role'=>'staff'];
$otherStaff = ['id'=>22,'role'=>'staff'];

$seed(1,'quote_requested');
$result=change_order_status($pdo,1,'pending_payment',$admin,'quote_requested');
$assert($result['changed'] && $result['previous_status']==='quote_requested','Quote Requested → Pending Payment failed.');
$pay(1);
$change=change_order_status($pdo,1,'confirmed',$manager,'pending_payment');
$assert($change['changed'],'Pending Payment → Confirmed failed.');
$change=change_order_status($pdo,1,'processing',$assignedStaff,'confirmed');
$assert($change['changed'],'Confirmed → Processing failed.');
$change=change_order_status($pdo,1,'shipped',$assignedStaff,'processing');
$assert($change['changed'],'Processing → Shipped failed.');
$change=change_order_status($pdo,1,'delivered',$manager,'shipped');
$assert($change['changed'],'Shipped → Delivered failed.');
$final=$pdo->query('SELECT order_status,payment_status,product_payment_status,delivery_payment_status FROM orders WHERE id=1')->fetch();
$assert($final['order_status']==='delivered' && $final['payment_status']==='paid' && $final['product_payment_status']==='paid' && $final['delivery_payment_status']==='awaiting_transfer','Status progression changed independent payment states.');

$seed(2,'quote_requested');
$expect(static fn()=>change_order_status($pdo,2,'confirmed',$admin,'quote_requested'),DomainException::class,'Permitted next');
$expect(static fn()=>change_order_status($pdo,2,'shipped',$admin,'quote_requested'),DomainException::class,'Permitted next');
$expect(static fn()=>change_order_status($pdo,2,'pending_payment',$admin,'pending_payment'),OrderStatusConflict::class,'updated by another user');

$seed(3,'pending_payment');
$expect(static fn()=>change_order_status($pdo,3,'confirmed',$admin,'pending_payment'),DomainException::class,'Product payment must be verified');
$beforeCount=(int)$pdo->query('SELECT COUNT(*) FROM order_status_history')->fetchColumn();
$expect(static fn()=>change_order_status($pdo,1,'processing',$otherStaff,'delivered'),DomainException::class,'assigned queue');
$assert((int)$pdo->query('SELECT COUNT(*) FROM order_status_history')->fetchColumn()===$beforeCount,'Unauthorized staff wrote status history.');

$seed(4,'quote_requested');
$expect(static fn()=>change_order_status($pdo,4,'cancelled',$admin,'quote_requested','short'),InvalidArgumentException::class,'10–500');
$cancel=change_order_status($pdo,4,'cancelled',$admin,'quote_requested','Customer withdrew the order request.');
$assert($cancel['new_status']==='cancelled','Permitted unpaid cancellation failed.');
$expect(static fn()=>change_order_status($pdo,4,'pending_payment',$admin,'cancelled'),DomainException::class,'cannot be reopened');
foreach ([11=>'pending_payment',12=>'confirmed',13=>'processing'] as $cancelId=>$cancelFrom) {
    $seed($cancelId,$cancelFrom);
    $cancelled=change_order_status($pdo,$cancelId,'cancelled',$admin,$cancelFrom,'Customer requested order cancellation.');
    $assert($cancelled['new_status']==='cancelled','Permitted cancellation from '.$cancelFrom.' failed.');
}
$seed(14,'shipped');
$expect(static fn()=>change_order_status($pdo,14,'cancelled',$admin,'shipped','Customer requested cancellation after shipment.'),DomainException::class,'Permitted next');

$seed(5,'pending_payment',['payment_review_status'=>'pending']);
$pay(5);
$expect(static fn()=>change_order_status($pdo,5,'confirmed',$admin,'pending_payment'),DomainException::class,'payment review');
$seed(6,'confirmed',['payment_review_status'=>'refund_required','refund_status'=>'required']);
$pay(6);
$expect(static fn()=>change_order_status($pdo,6,'processing',$admin,'confirmed'),DomainException::class,'payment review');
$seed(7,'processing',['payment_review_status'=>'refund_completed','refund_status'=>'completed_verified']);
$pay(7);
$expect(static fn()=>change_order_status($pdo,7,'shipped',$admin,'processing'),DomainException::class,'payment review');

$seed(8,'pending_payment');
$pay(8);
$expect(static fn()=>change_order_status($pdo,8,'cancelled',$admin,'pending_payment','Customer changed their mind after payment.'),DomainException::class,'recorded product payment');

$seed(9,'quote_requested');
$first=change_order_status($pdo,9,'pending_payment',$admin,'quote_requested');
$historyCount=(int)$pdo->query('SELECT COUNT(*) FROM order_status_history')->fetchColumn();
$expect(static fn()=>change_order_status($pdo,9,'cancelled',$admin,'quote_requested','Stale tab cancellation note.'),OrderStatusConflict::class,'updated by another user');
$assert((int)$pdo->query('SELECT COUNT(*) FROM order_status_history')->fetchColumn()===$historyCount,'Stale request wrote another audit entry.');

$history=$pdo->query('SELECT order_id,actor_user_id,previous_status,new_status,reason,created_at_utc FROM order_status_history WHERE order_id=1 ORDER BY id')->fetchAll();
$assert(count($history)===5 && (int)$history[0]['actor_user_id']===1 && $history[0]['previous_status']==='quote_requested' && $history[0]['new_status']==='pending_payment' && $history[0]['created_at_utc']!==null,'Status audit history is incomplete.');

$pdo->exec("CREATE TRIGGER reject_status_history BEFORE INSERT ON order_status_history BEGIN SELECT RAISE(ABORT, 'simulated audit failure'); END");
$seed(10,'quote_requested');
$expect(static fn()=>change_order_status($pdo,10,'pending_payment',$admin,'quote_requested'),PDOException::class,'simulated audit failure');
$rollback=$pdo->query('SELECT order_status FROM orders WHERE id=10')->fetchColumn();
$assert($rollback==='quote_requested','Status update was not rolled back when audit insert failed.');

$ordersPage=file_get_contents(__DIR__ . '/../../admin/orders.php');
$assert(is_string($ordersPage) && str_contains($ordersPage,'require_valid_csrf()') && str_contains($ordersPage,'expected_order_status'),'CRM action must retain CSRF and submit its expected status for stale-update detection.');
fwrite(STDOUT,"PASS: normal progression, invalid jumps, role/assignment checks, cancellation guards, payment/review gates, payment independence, stale requests, audit trail, and rollback.\n");



