<?php
declare(strict_types=1);
require dirname(__DIR__,3).'/includes/bootstrap.php';
require_once dirname(__DIR__,3).'/includes/r22-revolut-checkout.php';
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
function reply(int $code,array $v):never {http_response_code($code);echo json_encode($v,JSON_UNESCAPED_UNICODE);exit;}
if (($_SERVER['REQUEST_METHOD']??'')!=='POST') reply(405,['ok'=>false,'error'=>'method_not_allowed']);
$origin=(string)($_SERVER['HTTP_ORIGIN']??'');if($origin!=='' && $origin!=='https://portal.webnexus.gr') reply(403,['ok'=>false,'error'=>'origin_rejected']);
if ($origin==='') { $ref=(string)($_SERVER['HTTP_REFERER']??''); if (!str_starts_with($ref,'https://portal.webnexus.gr/')) reply(403,['ok'=>false,'error'=>'origin_required']); }
$uid=(int)($_SESSION['uid']??0);
if ($uid<1||($_SESSION['role']??'')!=='client'||!empty($_SESSION['preauth_uid'])||!touch_session($pdo,$uid)) reply(401,['ok'=>false,'error'=>'login_required']);
$body=file_get_contents('php://input',false,null,0,2048);$data=json_decode($body?:'',true);$oid=filter_var($data['order_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if (!$oid) reply(422,['ok'=>false,'error'=>'invalid_order']);
$r=WnR22RevolutCheckout::start($pdo,$uid,(int)$oid);reply($r['ok']?200:409,$r);
