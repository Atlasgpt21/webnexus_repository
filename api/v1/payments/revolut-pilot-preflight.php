<?php
declare(strict_types=1);
require dirname(__DIR__,3).'/includes/bootstrap.php';
require_once dirname(__DIR__,3).'/includes/r22-revolut-checkout.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
function wn_pilot_reply(int $status,array $data): never { http_response_code($status); echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR); exit; }
if (($_SERVER['REQUEST_METHOD']??'')!=='GET') wn_pilot_reply(405,['ok'=>false,'error'=>'method_not_allowed']);
$uid=(int)($_SESSION['uid']??0);
if ($uid<1 || ($_SESSION['role']??'')!=='client' || !empty($_SESSION['preauth_uid']) || !touch_session($pdo,$uid)) wn_pilot_reply(401,['ok'=>false,'error'=>'login_required']);
$oid=filter_input(INPUT_GET,'order_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if ($oid!==17) wn_pilot_reply(403,['ok'=>false,'error'=>'pilot_order_only']);
$s=$pdo->prepare('SELECT id,user_id,total,currency,status,payment_status,provisioning_status FROM orders WHERE id=? AND user_id=? LIMIT 1');
$s->execute([17,$uid]);$order=$s->fetch(PDO::FETCH_ASSOC);
if (!$order) wn_pilot_reply(404,['ok'=>false,'error'=>'order_not_found']);
$pilot=(string)(getenv('WN_R22_PILOT_ORDER_ID')?:'');
$valid=$pilot==='17' && $order['currency']==='EUR' && WnR22ProductionCheckoutPolicy::amountMinor((string)$order['total'])===100 && $order['status']==='pending_payment' && $order['payment_status']==='unpaid' && $order['provisioning_status']==='not_started';
$provider=WnR22ProductionClient::configured();
$production=WnR22ProductionClient::enabled();
try {$s=$pdo->query("SELECT enabled,mode FROM payment_gateways WHERE gateway='revolut' LIMIT 1");$g=$s->fetch(PDO::FETCH_ASSOC);$gateway=!!$g && (int)$g['enabled']===1 && $g['mode']==='live';}
catch(Throwable $e){error_log('WN pilot preflight gateway check failed');$gateway=false;}
wn_pilot_reply(200,['ok'=>true,'order_id'=>17,'amount'=>'1.00','currency'=>'EUR','pilot_order_valid'=>$valid,'provider_configured'=>$provider,'production_enabled'=>$production,'gateway_live'=>$gateway,'checkout_available'=>$valid&&$provider&&$production&&$gateway,'charge_initiated'=>false]);
