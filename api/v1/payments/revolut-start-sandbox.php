<?php
declare(strict_types=1);
/** WebNexus Stage 2: customer-authorized Sandbox-only order creation.
 * Fail closed for any existing attempt; no payment settlement or provisioning.
 */
require dirname(__DIR__, 3) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 3) . '/includes/revolut-sandbox-client.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
function wn_rs_out(int $code, array $body): never { http_response_code($code); echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); exit; }
$origin=(string)($_SERVER['HTTP_ORIGIN']??'');
$allowed=['https://webnexus.gr','https://www.webnexus.gr','https://portal.webnexus.gr'];
if ($origin!=='' && !in_array($origin,$allowed,true)) wn_rs_out(403,['ok'=>false,'error'=>'origin_denied']);
if ($origin!=='') {header('Access-Control-Allow-Origin: '.$origin);header('Access-Control-Allow-Credentials: true');header('Access-Control-Allow-Headers: Content-Type');header('Access-Control-Allow-Methods: POST, OPTIONS');header('Vary: Origin');}
if (($_SERVER['REQUEST_METHOD']??'')==='OPTIONS') {http_response_code(204);exit;}
if (($_SERVER['REQUEST_METHOD']??'')!=='POST') wn_rs_out(405,['ok'=>false,'error'=>'method_not_allowed']);
if (stripos((string)($_SERVER['CONTENT_TYPE']??''),'application/json')!==0) wn_rs_out(415,['ok'=>false,'error'=>'json_required']);
$raw=file_get_contents('php://input');
if (!is_string($raw)||strlen($raw)>2048) wn_rs_out(400,['ok'=>false,'error'=>'invalid_body']);
$d=json_decode($raw,true);
if (!is_array($d)) wn_rs_out(400,['ok'=>false,'error'=>'invalid_json']);
$oid=filter_var($d['order_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if (!$oid) wn_rs_out(422,['ok'=>false,'error'=>'invalid_order']);
$grant=$_SESSION['wn_checkout_order_grants'][(string)$oid]??null;
if (!is_array($grant)||(int)($grant['expires']??0)<time()||(int)($grant['user_id']??0)<1) wn_rs_out(403,['ok'=>false,'error'=>'order_access_denied']);
if (!WnRevolutSandboxClient::keyConfigured()) wn_rs_out(503,['ok'=>false,'error'=>'sandbox_not_configured']);
$attemptId=0;$minor=0;$reference='';
try {
    $pdo->beginTransaction();
    $s=$pdo->prepare('SELECT id,user_id,total,currency,payment_status,status FROM orders WHERE id=? FOR UPDATE');
    $s->execute([$oid]);$order=$s->fetch(PDO::FETCH_ASSOC);
    if (!$order||(int)$order['user_id']!==(int)$grant['user_id']) wn_rs_out_tx(403,'order_access_denied');
    if ($order['payment_status']!=='unpaid'||$order['status']!=='pending_payment'||$order['currency']!=='EUR') wn_rs_out_tx(409,'order_not_payable');
    if (!preg_match('/^\d{1,8}\.\d{2}$/D',(string)$order['total'])) wn_rs_out_tx(409,'invalid_amount');
    [$eu,$ct]=explode('.',(string)$order['total']);$minor=(int)$eu*100+(int)$ct;
    if ($minor<1||$minor>100000000) wn_rs_out_tx(409,'invalid_amount');
    $s=$pdo->prepare('SELECT item_type,quantity,unit_gross FROM order_items WHERE order_id=?');$s->execute([$oid]);$items=$s->fetchAll(PDO::FETCH_ASSOC);
    if (count($items)!==1||!in_array((string)$items[0]['item_type'],['domain_registration','hosting'],true)) wn_rs_out_tx(409,'unsupported_items');
    $sum=0;
    foreach($items as $item){
        if (!preg_match('/^\d{1,8}\.\d{2}$/D',(string)$item['unit_gross'])||(int)$item['quantity']<1) wn_rs_out_tx(409,'invalid_items');
        [$a,$b]=explode('.',(string)$item['unit_gross']);$sum+=((int)$a*100+(int)$b)*(int)$item['quantity'];
    }
    if ($sum!==$minor) wn_rs_out_tx(409,'amount_mismatch');
    // Existing attempts may represent unknown remote outcomes. Never auto-create another.
    $s=$pdo->prepare('SELECT id FROM wn_revolut_sandbox_payment_attempts WHERE webnexus_order_id=? LIMIT 1');$s->execute([$oid]);
    if ($s->fetchColumn()) wn_rs_out_tx(409,'existing_attempt_requires_review');
    $reference='wn-sbx-'.$oid.'-'.bin2hex(random_bytes(12));
    $fingerprint=hash('sha256',$reference.'|'.$minor.'|EUR');
    $s=$pdo->prepare("INSERT INTO wn_revolut_sandbox_payment_attempts (webnexus_order_id,attempt_reference,amount_minor,currency,state,request_fingerprint) VALUES (?,?,?,'EUR','requesting',?)");
    $s->execute([$oid,$reference,$minor,$fingerprint]);$attemptId=(int)$pdo->lastInsertId();
    $pdo->commit();
} catch(Throwable $e) {if ($pdo->inTransaction())$pdo->rollBack();wn_rs_out(503,['ok'=>false,'error'=>'attempt_reservation_unavailable']);}
$result=WnRevolutSandboxClient::createSandboxOrder($minor,$reference,$oid);
$state=($result['ok']??false)?'provider_pending':(($result['uncertain']??false)?'requires_reconciliation':'provider_rejected');
try {
    $s=$pdo->prepare("UPDATE wn_revolut_sandbox_payment_attempts SET state=?,provider_order_id=?,last_http_status=?,last_error_code=?,updated_at=NOW() WHERE id=? AND state='requesting'");
    $s->execute([$state,$result['id']??null,$result['status']??null,($result['ok']??false)?null:(($result['uncertain']??false)?'UNKNOWN_REMOTE_OUTCOME':'PROVIDER_REJECTED'),$attemptId]);
    if ($s->rowCount()!==1) wn_rs_out(503,['ok'=>false,'error'=>'attempt_state_uncertain']);
} catch(Throwable $e) {wn_rs_out(503,['ok'=>false,'error'=>'attempt_state_uncertain']);}
if (!($result['ok']??false)) wn_rs_out(502,['ok'=>false,'error'=>'sandbox_provider_unavailable','requires_review'=>true]);
$providerId=(string)$result['id'];
$remote=WnRevolutSandboxClient::retrieveSandboxOrder($providerId);
if (!($remote['ok']??false)||(int)($remote['amount']??-1)!==$minor||($remote['currency']??null)!=='EUR'||($remote['reference']??null)!==$reference||($remote['state']??null)!=='pending') wn_rs_out(409,['ok'=>false,'error'=>'provider_order_verification_failed','requires_review'=>true]);
$link=WnRevolutSandboxClient::retrieveSandboxCheckout($providerId);
if (!($link['ok']??false)||(int)($link['amount']??-1)!==$minor||($link['currency']??null)!=='EUR'||($link['state']??null)!=='pending'||!is_string($link['checkout_url']??null)||$link['checkout_url']==='') wn_rs_out(409,['ok'=>false,'error'=>'checkout_url_unavailable','requires_review'=>true]);
wn_rs_out(201,['ok'=>true,'order_id'=>$oid,'checkout_url'=>$link['checkout_url'],'mode'=>'sandbox','payment_status'=>'unpaid']);
function wn_rs_out_tx(int $code,string $error):never {global $pdo;if($pdo->inTransaction())$pdo->rollBack();wn_rs_out($code,['ok'=>false,'error'=>$error]);}
