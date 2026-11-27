<?php
/** Isolated in-memory tests for late product-payment review decisions. No provider calls or project DB writes. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/payment_review.php';

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) throw new RuntimeException('PDO SQLite is required for this isolated test.');
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE orders (id INTEGER PRIMARY KEY, order_number TEXT, customer_id INTEGER, subtotal NUMERIC, currency TEXT, payment_status TEXT, product_payment_status TEXT, payment_reference TEXT, payment_review_status TEXT, refund_status TEXT, order_status TEXT, delivery_payment_status TEXT, payment_review_decided_by INTEGER NULL, payment_review_decided_at TEXT NULL, payment_review_notes TEXT NULL, refund_reference TEXT NULL, refund_verified_by INTEGER NULL, refund_verified_at TEXT NULL, refund_verification_notes TEXT NULL)");
$pdo->exec("CREATE TABLE payment_transactions (id INTEGER PRIMARY KEY, order_id INTEGER, customer_id INTEGER, payment_type TEXT, provider TEXT, mode TEXT, status TEXT, verified_at TEXT, reference TEXT, amount_kobo INTEGER, currency TEXT)");
$pdo->exec("CREATE TABLE order_payment_review_audit (id INTEGER PRIMARY KEY AUTOINCREMENT, order_id INTEGER, staff_user_id INTEGER NULL, action TEXT, previous_status TEXT, new_status TEXT, notes TEXT, refund_reference TEXT NULL, created_at TEXT)");
$pdo->exec("INSERT INTO orders VALUES (1,'FF-TEST-APPROVE',101,33000,'NGN','paid','paid','PAY-APPROVE','pending','not_required','quote_requested','awaiting_transfer',NULL,NULL,NULL,NULL,NULL,NULL,NULL)");
$pdo->exec("INSERT INTO orders VALUES (2,'FF-TEST-REFUND',102,48000,'NGN','paid','paid','PAY-REFUND','pending','not_required','quote_requested','not_confirmed',NULL,NULL,NULL,NULL,NULL,NULL,NULL)");
$payment = $pdo->prepare("INSERT INTO payment_transactions VALUES (NULL,:order,:customer,'product','paystack','test','success','2026-11-27 10:00:00',:reference,:amount,'NGN')");
$payment->execute(['order'=>1,'customer'=>101,'reference'=>'PAY-APPROVE','amount'=>3300000]);
$payment->execute(['order'=>2,'customer'=>102,'reference'=>'PAY-REFUND','amount'=>4800000]);
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$expect = static function (callable $call, string $class): void { try { $call(); } catch (Throwable $error) { if ($error instanceof $class) return; throw $error; } throw new RuntimeException('Expected ' . $class . ' was not thrown.'); };
$manager = ['id'=>7,'role'=>'manager'];
$admin = ['id'=>8,'role'=>'admin'];
$staff = ['id'=>9,'role'=>'staff'];

// A pending review cannot be approved by staff, and unauthorized attempts leave no audit event.
$expect(static fn()=>decide_product_payment_review($pdo,1,$staff,'approve','Verified and approved after review.'), DomainException::class);
$assert((string)$pdo->query('SELECT payment_review_status FROM orders WHERE id=1')->fetchColumn()==='pending','Unauthorized action changed review state.');
$assert((int)$pdo->query('SELECT COUNT(*) FROM order_payment_review_audit')->fetchColumn()===0,'Unauthorized action wrote an audit row.');

// Approval resolves review only; order/payment/delivery state and the original ledger stay intact.
$approved=decide_product_payment_review($pdo,1,$manager,'approve','Verified against the bank and approved.');
$assert($approved['review_status']==='approved','Authorized approval did not resolve the review.');
$state=$pdo->query('SELECT * FROM orders WHERE id=1')->fetch();
$assert($state['order_status']==='quote_requested' && $state['payment_status']==='paid' && $state['product_payment_status']==='paid','Approval changed order or product-payment state.');
$assert($state['delivery_payment_status']==='awaiting_transfer','Approval changed delivery-payment state.');
$expect(static fn()=>decide_product_payment_review($pdo,1,$admin,'approve','Duplicate approval attempt.'), PaymentReviewConflict::class);
$expect(static fn()=>decide_product_payment_review($pdo,1,$admin,'require_refund','Conflicting decision after approval.'), PaymentReviewConflict::class);

// Refund-required preserves successful Paystack history and blocks fulfilment, without starting a refund.
$refundRequired=decide_product_payment_review($pdo,2,$admin,'require_refund','Customer requested a refund after review.');
$assert($refundRequired['review_status']==='refund_required' && $refundRequired['refund_status']==='required','Refund-required state was not recorded.');
$assert(payment_review_blocks_fulfilment('refund_required','required'),'Fulfilment was not blocked while refund is outstanding.');
$assert(payment_review_blocks_fulfilment('pending','not_required'),'Fulfilment was not blocked while review is pending.');
$assert(!payment_review_blocks_fulfilment('approved','not_required'),'Approved order remains incorrectly blocked.');
$assert(str_contains(customer_payment_review_message('pending',true),'awaiting manual review'),'Customer does not see pending review.');
$assert(str_contains(customer_payment_review_message('approved',true),'review was approved'),'Customer does not see approval outcome.');
$assert(str_contains(customer_payment_review_message('refund_required',true),'refund is required'),'Customer does not see refund-required outcome.');
$assert(str_contains(customer_payment_review_message('refund_completed',true),'recorded as verified'),'Customer does not see verified-refund outcome.');
$assert(!str_contains(customer_payment_review_message('refund_required',true),'provider reference'),'Customer copy exposes a provider reference.');
$beforePayments=(int)$pdo->query('SELECT COUNT(*) FROM payment_transactions')->fetchColumn();
$assert((string)$pdo->query('SELECT status FROM payment_transactions WHERE order_id=2')->fetchColumn()==='success','Original successful payment was altered.');
$assert((int)$pdo->query('SELECT COUNT(*) FROM payment_transactions')->fetchColumn()===$beforePayments,'A refund/payment transaction was created automatically.');
$expect(static fn()=>decide_product_payment_review($pdo,2,$manager,'approve','Conflicting approval after refund required.'), PaymentReviewConflict::class);

// Refund completion requires the refund-required state, a reference and evidence notes.
$expect(static fn()=>decide_product_payment_review($pdo,1,$manager,'verify_refund','No refund was required.','REF-APPROVE'), PaymentReviewConflict::class);
$completed=decide_product_payment_review($pdo,2,$manager,'verify_refund','Provider dashboard independently confirms the refund.','RF-2026-TEST-002');
$assert($completed['review_status']==='refund_completed' && $completed['refund_status']==='completed_verified','Refund verification state was not saved.');
$state=$pdo->query('SELECT * FROM orders WHERE id=2')->fetch();
$assert((int)$state['refund_verified_by']===7 && $state['refund_verified_at']!==null && $state['refund_reference']==='RF-2026-TEST-002','Refund verifier, timestamp or reference was not recorded.');
$assert($state['payment_status']==='paid' && $state['product_payment_status']==='paid' && $state['delivery_payment_status']==='not_confirmed' && $state['order_status']==='quote_requested','Refund completion changed payment or fulfilment status outside review fields.');
$expect(static fn()=>decide_product_payment_review($pdo,2,$admin,'verify_refund','Duplicate refund verification attempt.','RF-2026-TEST-002'), PaymentReviewConflict::class);

$events=$pdo->query('SELECT action,staff_user_id,previous_status,new_status,notes,refund_reference,created_at FROM order_payment_review_audit ORDER BY id')->fetchAll();
$assert(count($events)===3,'Expected approval, refund-required, and refund-verified audit entries.');
$assert($events[0]['action']==='approved' && (int)$events[0]['staff_user_id']===7 && $events[0]['previous_status']==='pending' && $events[0]['new_status']==='approved' && $events[0]['created_at']!==null,'Approval audit record is incomplete.');
$assert($events[1]['action']==='refund_required' && $events[2]['action']==='refund_verified' && $events[2]['refund_reference']==='RF-2026-TEST-002','Refund audit trail is incomplete.');
$assert((int)$pdo->query('SELECT COUNT(*) FROM payment_transactions')->fetchColumn()===$beforePayments,'Review decisions created or removed product/delivery payment ledger rows.');
fwrite(STDOUT,"PASS: pending review, manager/admin permissions, approval, refund-required, verified refund, conflict/duplicate protection, audit, fulfillment hold and payment-state independence.\n");
