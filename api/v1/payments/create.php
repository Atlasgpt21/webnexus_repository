<?php
declare(strict_types=1);
require dirname(__DIR__,3).'/includes/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
header('Vary: Origin');
function wn_payment_out(int $status,array $body): never {http_response_code($status);echo json_encode($body,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;}
$origin=(string)($_SERVER['HTTP_ORIGIN']??'');
$allowed=['https://portal.webnexus.gr','https://webnexus.gr','https://www.webnexus.gr'];
if($origin!==''&&!in_array($origin,$allowed,true)) wn_payment_out(403,['ok'=>false,'error'=>'origin_not_allowed']);
if($origin!=='') {header('Access-Control-Allow-Origin: '.$origin);header('Access-Control-Allow-Credentials: true');header('Access-Control-Allow-Headers: Content-Type');header('Access-Control-Allow-Methods: POST, OPTIONS');}
if($_SERVER['REQUEST_METHOD']==='OPTIONS'){http_response_code(204);exit;}
if($_SERVER['REQUEST_METHOD']!=='POST') wn_payment_out(405,['ok'=>false,'error'=>'method_not_allowed']);
// The customer session must be present; never trust a supplied user_id.
$uid=(int)($_SESSION['uid']??0);
if($uid<1||!empty($_SESSION['preauth_uid'])) wn_payment_out(401,['ok'=>false,'error'=>'login_required']);
$last=(int)($_SESSION['last_activity']??0);
if(($last>0&&time()-$last>1800)||!touch_session($pdo,$uid)) wn_payment_out(401,['ok'=>false,'error'=>'session_expired']);
$u=$pdo->prepare('SELECT id FROM users WHERE id=? AND role=? AND status=? LIMIT 1');
$u->execute([$uid,'client','active']);
if(!$u->fetch()) wn_payment_out(403,['ok'=>false,'error'=>'client_required']);
// This staged release must never create a live provider transaction.
if(!paypal_configured($pdo)||strtolower((string)paypal_mode($pdo))!=='sandbox') wn_payment_out(503,['ok'=>false,'error'=>'sandbox_required']);
$d=json_decode(file_get_contents('php://input')?:'',true);
if(!is_array($d)) wn_payment_out(422,['ok'=>false,'error'=>'invalid_json']);
$oid=filter_var($d['order_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if(!$oid) wn_payment_out(422,['ok'=>false,'error'=>'invalid_order']);
$s=$pdo->prepare('SELECT id,user_id,total,payment_status FROM orders WHERE id=? AND user_id=? LIMIT 1');
$s->execute([(int)$oid,$uid]);$o=$s->fetch();
if(!$o) wn_payment_out(404,['ok'=>false,'error'=>'order_not_found']);
if($o['payment_status']!=='unpaid') wn_payment_out(409,['ok'=>false,'error'=>'order_not_unpaid']);
$amount=number_format((float)$o['total'],2,'.','');
if((float)$amount<=0) wn_payment_out(422,['ok'=>false,'error'=>'invalid_amount']);
// Reuse only a provider order that is still valid for this exact attempt.
// A previously CREATED order may have a failed card submission: do not reuse it indefinitely.
$s=$pdo->prepare("SELECT id,gateway_reference,status FROM payments WHERE order_id=? AND user_id=? AND gateway='paypal' ORDER BY id DESC LIMIT 1");
$s->execute([(int)$oid,$uid]);$existing=$s->fetch(PDO::FETCH_ASSOC);
if($existing&&$existing['gateway_reference']&&$existing['status']==='pending') {
    $previous=(string)$existing['gateway_reference'];
    [$readOk,$provider]=paypal_request($pdo,'GET','/v2/checkout/orders/'.rawurlencode($previous));
    if(!$readOk) wn_payment_out(502,['ok'=>false,'error'=>'previous_payment_status_unavailable']);
    $providerStatus=(string)($provider['status']??'UNKNOWN');
    if($providerStatus==='APPROVED'||$providerStatus==='COMPLETED') {
        wn_payment_out(200,['ok'=>true,'paypal_order_id'=>$previous]);
    }
    // If provider has not approved the earlier attempt, use a fresh provider order.
    // Keep its local record for audit; do not mark it paid or delete it.
}
$payload=['intent'=>'CAPTURE','purchase_units'=>[['reference_id'=>'WN-'.$oid,'custom_id'=>(string)$oid,'description'=>'WebNexus Order #'.$oid,'amount'=>['currency_code'=>'EUR','value'=>$amount]]]];
[$ok,$response]=paypal_request($pdo,'POST','/v2/checkout/orders',$payload,['PayPal-Request-Id: WN-ORDER-'.$oid.'-'.bin2hex(random_bytes(12))]);
if(!$ok||empty($response['id'])) wn_payment_out(502,['ok'=>false,'error'=>'paypal_create_failed']);
$pdo->prepare("INSERT INTO payments(order_id,user_id,gateway,gateway_reference,amount,fee_amount,currency,status,mode) VALUES(?,?,'paypal',?,?,0,'EUR','pending','test')")->execute([(int)$oid,$uid,(string)$response['id'],(float)$amount]);
audit($pdo,'payment.paypal.created',$uid,['order_id'=>(int)$oid,'mode'=>'sandbox']);
wn_payment_out(201,['ok'=>true,'paypal_order_id'=>(string)$response['id']]);
