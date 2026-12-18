<?php
declare(strict_types=1);
require __DIR__.'/../../../includes/bootstrap.php';
require_once __DIR__.'/../../../includes/customer-account-functions.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {http_response_code(405);echo json_encode(['ok'=>false]);exit;}
$wait=$_SESSION['wn_verify_wait']??null;
if (!is_array($wait) || !isset($wait['uid'],$wait['created'],$wait['secret']) || !is_int($wait['uid']) || !is_int($wait['created']) || !is_string($wait['secret']) || time()-$wait['created']>1800) {
 unset($_SESSION['wn_verify_wait']);http_response_code(401);echo json_encode(['ok'=>false,'state'=>'expired']);exit;
}
try {
 $stmt=$pdo->prepare('SELECT id,name,role,status FROM users WHERE id=? LIMIT 1');$stmt->execute([$wait['uid']]);$u=$stmt->fetch();
 if(!$u || $u['role']!=='client'){http_response_code(401);echo json_encode(['ok'=>false,'state'=>'expired']);exit;}
 if($u['status']!=='active'){echo json_encode(['ok'=>true,'state'=>'waiting']);exit;}
 // Only the same browser session that submitted registration can complete login.
 session_regenerate_id(true);
 $pending=$_SESSION['wn_pending_domain']??null;
 $_SESSION=['uid'=>(int)$u['id'],'role'=>'client','name'=>(string)$u['name'],'last_activity'=>time(),'csrf'=>bin2hex(random_bytes(32))];
 if(is_string($pending))$_SESSION['wn_pending_domain']=$pending;
 register_session($pdo,(int)$u['id']);
 audit($pdo,'customer.login.after_email_verification',(int)$u['id']);
 $fallback=isset($pending)?'/domain-store.php?resume=1':'https://webnexus.gr/cart/';
 $redirect=wn_customer_safe_return((string)($wait['return']??''),$fallback);
 echo json_encode(['ok'=>true,'state'=>'verified','redirect'=>$redirect],JSON_UNESCAPED_SLASHES);
} catch(Throwable $e){error_log('Registration verification status: '.$e->getMessage());http_response_code(500);echo json_encode(['ok'=>false,'state'=>'error']);}
