<?php
declare(strict_types=1);
/** R2A safe authorization boundary. Read-only, no Revolut call, no payment mutation. */
require dirname(__DIR__,3).'/includes/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
function wn_r2_out(int $status,array $body): never {http_response_code($status);echo json_encode($body,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);exit;}
$allowed=['https://webnexus.gr','https://www.webnexus.gr'];
$origin=(string)($_SERVER['HTTP_ORIGIN']??'');
if ($origin!=='' && !in_array($origin,$allowed,true)) wn_r2_out(403,['ok'=>false,'error'=>'origin_denied']);
if ($origin!=='') {header('Access-Control-Allow-Origin: '.$origin);header('Access-Control-Allow-Credentials: true');header('Vary: Origin');header('Access-Control-Allow-Headers: Content-Type');header('Access-Control-Allow-Methods: POST, OPTIONS');}
if (($_SERVER['REQUEST_METHOD']??'')==='OPTIONS') {http_response_code(204);exit;}
if (($_SERVER['REQUEST_METHOD']??'')!=='POST') wn_r2_out(405,['ok'=>false,'error'=>'method_not_allowed']);
if (stripos((string)($_SERVER['CONTENT_TYPE']??''),'application/json')!==0) wn_r2_out(415,['ok'=>false,'error'=>'json_required']);
$raw=file_get_contents('php://input');if (!is_string($raw)||strlen($raw)>2048) wn_r2_out(400,['ok'=>false,'error'=>'invalid_body']);
$data=json_decode($raw,true);if (!is_array($data)) wn_r2_out(400,['ok'=>false,'error'=>'invalid_json']);
$orderId=filter_var($data['order_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if ($orderId===false || $orderId===null) wn_r2_out(422,['ok'=>false,'error'=>'invalid_order']);
$grant=$_SESSION['wn_checkout_order_grants'][(string)$orderId]??null;
if (!is_array($grant) || (int)($grant['expires']??0)<time() || (int)($grant['user_id']??0)<1) wn_r2_out(403,['ok'=>false,'error'=>'order_access_denied']);
try {
 $stmt=$pdo->prepare('SELECT id,user_id,total,currency,payment_status,status FROM orders WHERE id=? LIMIT 1');
 $stmt->execute([$orderId]);$order=$stmt->fetch();
 if (!$order || (int)$order['user_id']!==(int)$grant['user_id']) wn_r2_out(403,['ok'=>false,'error'=>'order_access_denied']);
 if ((string)$order['payment_status']!=='unpaid' || (string)$order['status']!=='pending_payment') wn_r2_out(409,['ok'=>false,'error'=>'order_not_payable']);
 if ((string)$order['currency']!=='EUR' || !is_numeric($order['total']) || (float)$order['total']<=0) wn_r2_out(409,['ok'=>false,'error'=>'invalid_order_amount']);
 $s=$pdo->prepare('SELECT item_type FROM order_items WHERE order_id=?');$s->execute([$orderId]);
 $types=$s->fetchAll(PDO::FETCH_COLUMN);
 if (count($types)!==1 || !in_array((string)$types[0],['domain_registration','hosting'],true)) wn_r2_out(409,['ok'=>false,'error'=>'unsupported_order_items']);
 wn_r2_out(200,['ok'=>true,'order_id'=>(int)$order['id'],'authorized'=>true,'mode'=>'sandbox_preflight_only','payment_created'=>false]);
} catch(Throwable $e) {wn_r2_out(503,['ok'=>false,'error'=>'authorization_unavailable']);}
