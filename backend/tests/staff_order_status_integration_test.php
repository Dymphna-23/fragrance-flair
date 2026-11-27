<?php
/** Local disposable HTTP checks for staff order-status authorization and payment gating. */
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
$baseUrl = rtrim((string)(getenv('FF_ORDER_TEST_URL') ?: 'http://localhost/fragrance-flair'), '/');
$pdo = db();
if ((string)$pdo->query('SELECT DATABASE()')->fetchColumn() !== 'fragrance_flair_crm') throw new RuntimeException('Wrong test database.');
$run=bin2hex(random_bytes(5));$password='Temporary-Staff-'.$run;$customerId=0;$staffIds=[];$orderIds=[];$transactionId=0;
$assert=static function(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);};

function status_http(array &$client,string $path,?array $data=null):array{
    $c=curl_init($GLOBALS['baseUrl'].$path);curl_setopt_array($c,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_COOKIE=>$client['cookie']??'',CURLOPT_HEADERFUNCTION=>static function($c,string $h)use(&$client):int{if(preg_match('/^Set-Cookie:\s*([^;]+)/i',$h,$m))$client['cookie']=$m[1];return strlen($h);},CURLOPT_TIMEOUT=>20]);
    if($data!==null){curl_setopt($c,CURLOPT_POST,true);curl_setopt($c,CURLOPT_POSTFIELDS,http_build_query($data));}$body=curl_exec($c);$code=(int)curl_getinfo($c,CURLINFO_RESPONSE_CODE);$err=curl_error($c);curl_close($c);if(!is_string($body))throw new RuntimeException($err);return ['code'=>$code,'body'=>$body];
}
function status_login(string $email,string $password):array{
    $c=['cookie'=>''];$page=status_http($c,'/admin/login.php');if(!preg_match('/name="csrf_token" value="([^"]+)"/',$page['body'],$m))throw new RuntimeException('Login CSRF not found.');
    status_http($c,'/admin/login.php',['csrf_token'=>$m[1],'login_role'=>'staff','email'=>$email,'password'=>$password]);return $c;
}
function status_post(array &$c,int $orderId,string $value,string $forgedPayment=''):array{
    $page=status_http($c,'/admin/orders.php');if(!preg_match('/name="csrf_token" value="([^"]+)"/',$page['body'],$m))throw new RuntimeException('Order queue CSRF not found.');
    return status_http($c,'/admin/orders.php',['csrf_token'=>$m[1],'action'=>'status','order_id'=>$orderId,'order_status'=>$value,'payment_status'=>$forgedPayment]);
}

try{
    $email='staff-status-'.$run.'@example.test';$q=$pdo->prepare("INSERT INTO customers(first_name,last_name,email,phone,source) VALUES('Temp','Status',:e,'08000000000','staff-status-test')");$q->execute(['e'=>$email]);$customerId=(int)$pdo->lastInsertId();
    $q=$pdo->prepare("INSERT INTO admin_users(display_name,email,password_hash,role,is_active) VALUES(:n,:e,:p,'staff',1)");
    foreach(['a','b'] as $key){$staffEmail="status-{$key}-{$run}@example.test";$q->execute(['n'=>'Temp '.$key,'e'=>$staffEmail,'p'=>password_hash($password,PASSWORD_DEFAULT)]);$staffIds[$key]=(int)$pdo->lastInsertId();}
    $newOrder=$pdo->prepare("INSERT INTO orders(order_number,customer_id,assigned_to,contact_name,contact_phone,shipping_address_line1,shipping_city,shipping_state_region,subtotal,discount_amount,delivery_fee,total_amount,currency,order_status,payment_status,product_payment_status,delivery_payment_status,quote_accepted_at_utc) VALUES(:n,:c,:s,'Temp Customer','08000000000','1 Test Street','Lagos','Lagos',33000,0,NULL,NULL,'NGN',:os,:ps,:pps,'not_confirmed',UTC_TIMESTAMP())");
    foreach([['unpaid','quote_requested','unpaid','unpaid',$staffIds['a']],['verified','quote_requested','paid','paid',$staffIds['a']],['legacy','confirmed','paid','paid',$staffIds['a']],['other','quote_requested','unpaid','unpaid',$staffIds['b']]] as $i=>$row){$newOrder->execute(['n'=>'FF-ST-'.$run.'-'.$i,'c'=>$customerId,'s'=>$row[4],'os'=>$row[1],'ps'=>$row[2],'pps'=>$row[3]]);$orderIds[$row[0]]=(int)$pdo->lastInsertId();}
    $ref='FFP-ST-'.$run;$q=$pdo->prepare("INSERT INTO payment_transactions(order_id,customer_id,payment_type,provider,mode,reference,amount_kobo,currency,status,verified_at) VALUES(:o,:c,'product','paystack','test',:r,3300000,'NGN','success',UTC_TIMESTAMP())");$q->execute(['o'=>$orderIds['verified'],'c'=>$customerId,'r'=>$ref]);$transactionId=(int)$pdo->lastInsertId();
    $pdo->prepare("UPDATE orders SET payment_provider='paystack',payment_reference=:r WHERE id=:id")->execute(['r'=>$ref,'id'=>$orderIds['verified']]);

    $staff=status_login('status-a-'.$run.'@example.test',$password);$queue=status_http($staff,'/admin/orders.php');
    $assert(str_contains($queue['body'],'Product payment must be verified before this order can be confirmed.'),'Unpaid order shows the confirmation explanation.');
    $rowStart=strpos($queue['body'],'FF-ST-'.$run.'-0');$rowEnd=$rowStart===false?false:strpos($queue['body'],'</tr>',$rowStart);$unpaidRow=$rowStart===false||$rowEnd===false?'':substr($queue['body'],$rowStart,$rowEnd-$rowStart);
    $assert($unpaidRow!==''&&!preg_match('/<option[^>]*value="confirmed"(?![^>]*disabled)/',$unpaidRow),'Unpaid order does not offer Confirmed.');
    $blocked=status_post($staff,$orderIds['unpaid'],'confirmed','paid');$q=$pdo->prepare('SELECT order_status,payment_status,product_payment_status FROM orders WHERE id=:id');$q->execute(['id'=>$orderIds['unpaid']]);$unpaid=$q->fetch();
    $assert(str_contains($blocked['body'],'Product payment must be verified before this order can be confirmed.')&&$unpaid['order_status']==='quote_requested'&&$unpaid['payment_status']==='unpaid'&&$unpaid['product_payment_status']==='unpaid','Forged request is rejected and payment fields are unchanged.');
    $normal=status_post($staff,$orderIds['unpaid'],'processing');$q->execute(['id'=>$orderIds['unpaid']]);$unpaid=$q->fetch();$assert($unpaid['order_status']==='processing'&&$unpaid['payment_status']==='unpaid'&&str_contains($normal['body'],'Order status updated.'),'Other authorized status transitions still work.');
    $paid=status_post($staff,$orderIds['verified'],'confirmed');$q->execute(['id'=>$orderIds['verified']]);$assert($q->fetch()['order_status']==='confirmed'&&str_contains($paid['body'],'Order status updated.'),'Verified transaction permits confirmation.');
    $legacy=status_post($staff,$orderIds['legacy'],'confirmed');$q->execute(['id'=>$orderIds['legacy']]);$assert($q->fetch()['order_status']==='confirmed'&&str_contains($legacy['body'],'Order status updated.'),'Legacy paid order without a ledger remains compatible.');
    $other=status_login('status-b-'.$run.'@example.test',$password);$denied=status_post($other,$orderIds['unpaid'],'confirmed');$q->execute(['id'=>$orderIds['unpaid']]);$assert(str_contains($denied['body'],'Order not found in your queue.')&&$q->fetch()['order_status']==='processing','A different staff member cannot update this order.');
    fwrite(STDOUT,"PASS: unpaid/direct confirmation blocked; verified and legacy paid orders confirmed; authorization and other status transitions preserved.\n");
}finally{
    if($transactionId)$pdo->prepare('DELETE FROM payment_transactions WHERE id=:id')->execute(['id'=>$transactionId]);
    if($orderIds){$ids=implode(',',array_map('intval',$orderIds));$pdo->exec("DELETE FROM order_items WHERE order_id IN ({$ids})");$pdo->exec("DELETE FROM orders WHERE id IN ({$ids})");}
    foreach($staffIds as $id)$pdo->prepare('DELETE FROM admin_users WHERE id=:id')->execute(['id'=>$id]);
    if($customerId){$pdo->prepare('DELETE FROM customer_accounts WHERE customer_id=:id')->execute(['id'=>$customerId]);$pdo->prepare('DELETE FROM customers WHERE id=:id')->execute(['id'=>$customerId]);}
}
fwrite(STDOUT,"All staff order-status integration tests passed; temporary records were removed.\n");
