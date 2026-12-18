<?php
declare(strict_types=1);
require dirname(__DIR__, 3) . '/includes/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private, max-age=0');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
$origin=(string)($_SERVER['HTTP_ORIGIN']??'');
$allowed=['https://webnexus.gr','https://www.webnexus.gr'];
if($origin!==''){
 if(!in_array($origin,$allowed,true)){http_response_code(403);echo json_encode(['ok'=>false,'error'=>'origin_not_allowed']);exit;}
 header('Access-Control-Allow-Origin: '.$origin);
 header('Access-Control-Allow-Credentials: true');
 header('Vary: Origin');
}
if(($_SERVER['REQUEST_METHOD']??'')!=='GET'){http_response_code(405);header('Allow: GET');echo json_encode(['ok'=>false,'error'=>'method_not_allowed']);exit;}
if(empty($_SESSION['uid'])||!empty($_SESSION['preauth_uid'])||($_SESSION['role']??'')!=='client') {http_response_code(401);echo json_encode(['ok'=>false,'authenticated'=>false]);exit;}
$uid=(int)$_SESSION['uid'];
if($uid<1||(!empty($_SESSION['last_activity'])&&time()-(int)$_SESSION['last_activity']>1800)||!touch_session($pdo,$uid)){
 http_response_code(401);echo json_encode(['ok'=>false,'authenticated'=>false]);exit;
}
try{
 $q=$pdo->prepare("SELECT id,name,email FROM users WHERE id=? AND role='client' AND status='active' LIMIT 1");$q->execute([$uid]);$u=$q->fetch(PDO::FETCH_ASSOC);
 if(!$u){http_response_code(401);echo json_encode(['ok'=>false,'authenticated'=>false]);exit;}
 $q=$pdo->prepare('SELECT customer_type,company_name,tax_id,phone,address_line1,address_line2,city,postal_code,country_code FROM customer_profiles WHERE user_id=? LIMIT 1');$q->execute([$uid]);$p=$q->fetch(PDO::FETCH_ASSOC)?:[];
 $q=$pdo->prepare('SELECT billing_type,vat,company_name,trade_name,doy,street,street_no,postal_code,city,legal_form,verified_at FROM wn_customer_billing_preferences WHERE user_id=? LIMIT 1');$q->execute([$uid]);$b=$q->fetch(PDO::FETCH_ASSOC)?:[];
 // R5.7.1: Read only actual stored values; never derive a region from a city or postcode.
 $columns = static function(PDO $db,string $table):array {
  try { $stmt=$db->query('SHOW COLUMNS FROM `'.$table.'`'); return array_column($stmt->fetchAll(PDO::FETCH_ASSOC),'Field'); }
  catch(Throwable $e){ return []; }
 };
 $first = static function(array $row,array $keys):string {
  foreach($keys as $key){ if(isset($row[$key]) && trim((string)$row[$key])!=='')return trim((string)$row[$key]); }
  return '';
 };
 $phone=$first($p,['phone','mobile','telephone','billing_phone','contact_phone']);
 $region=$first($p,['billing_region','region','prefecture','nomos','state','province','billing_state']);
 $neededProfile=array_diff(['mobile','telephone','billing_phone','contact_phone','billing_region','region','prefecture','nomos','state','province','billing_state'],array_keys($p));
 $profileCols=$columns($pdo,'customer_profiles');
 $extraProfile=array_values(array_intersect($neededProfile,$profileCols));
 if($extraProfile){
  $fields=implode(',',array_map(static fn($x)=>'`'.$x.'`',$extraProfile));
  $st=$pdo->prepare('SELECT '.$fields.' FROM `customer_profiles` WHERE user_id=? LIMIT 1');$st->execute([$uid]);
  $extra=$st->fetch(PDO::FETCH_ASSOC)?:[];
  if($phone==='')$phone=$first($extra,['mobile','telephone','billing_phone','contact_phone']);
  if($region==='')$region=$first($extra,['billing_region','region','prefecture','nomos','state','province','billing_state']);
 }
 if($phone===''){
  $userCols=$columns($pdo,'users');$userPhone=array_values(array_intersect(['phone','mobile','telephone','contact_phone'],$userCols));
  if($userPhone){$fields=implode(',',array_map(static fn($x)=>'`'.$x.'`',$userPhone));$st=$pdo->prepare('SELECT '.$fields.' FROM `users` WHERE id=? LIMIT 1');$st->execute([$uid]);$phone=$first($st->fetch(PDO::FETCH_ASSOC)?:[],$userPhone);}
 }
 if($region===''){
  $billingCols=$columns($pdo,'wn_customer_billing_preferences');$regionCols=array_values(array_intersect(['region','prefecture','nomos','state','province','billing_region'],$billingCols));
  if($regionCols){$fields=implode(',',array_map(static fn($x)=>'`'.$x.'`',$regionCols));$st=$pdo->prepare('SELECT '.$fields.' FROM `wn_customer_billing_preferences` WHERE user_id=? LIMIT 1');$st->execute([$uid]);$region=$first($st->fetch(PDO::FETCH_ASSOC)?:[],$regionCols);}
 }
 $_SESSION['last_activity']=time();
 echo json_encode(['ok'=>true,'authenticated'=>true,'customer'=>['name'=>$u['name'],'email'=>$u['email'],'phone'=>$phone,'region'=>$region,'address'=>$p['address_line1']??'','address2'=>$p['address_line2']??'','city'=>$p['city']??'','postcode'=>$p['postal_code']??'','country'=>$p['country_code']??'GR'],'billing'=>['type'=>$b['billing_type']??'receipt','vat'=>$b['vat']??'','company_name'=>$b['company_name']??'','trade_name'=>$b['trade_name']??'','doy'=>$b['doy']??'','street'=>$b['street']??'','number'=>$b['street_no']??'','postcode'=>$b['postal_code']??'','city'=>$b['city']??'','legal_form'=>$b['legal_form']??'','verified_at'=>$b['verified_at']??null]],JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
}catch(Throwable $e){http_response_code(503);echo json_encode(['ok'=>false,'error'=>'profile_unavailable']);}
