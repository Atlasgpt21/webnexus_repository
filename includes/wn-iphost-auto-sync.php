<?php
declare(strict_types=1);
/** WebNexus IPHOST contact sync. Install migration before enabling. */
require_once __DIR__.'/iphost-domain.php';
if(!function_exists('wn_elot743'))require_once __DIR__.'/wn-customer360-shared.php';
require_once __DIR__.'/iphost-contact-payload.php';
function wn_sync_http(PDO $pdo,string $method,string $path,?array $payload=null):array {
 $token=wn_iphost_token($pdo);if($token==='')throw new RuntimeException('IPHOST token missing');
 $ch=curl_init('https://api.portal.iphost.net'.$path);if(!$ch)throw new RuntimeException('cURL unavailable');
 $body='';$tooBig=false;
 $opts=[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_RETURNTRANSFER=>false,CURLOPT_CONNECTTIMEOUT=>7,CURLOPT_TIMEOUT=>25,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Accept: application/json','Content-Type: application/json'],CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk)use(&$body,&$tooBig):int{if(strlen($body)+strlen($chunk)>131072){$tooBig=true;return 0;}$body.=$chunk;return strlen($chunk);}];
 if($payload!==null)$opts[CURLOPT_POSTFIELDS]=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
 curl_setopt_array($ch,$opts);$ok=curl_exec($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
 if($ok===false||$tooBig)throw new RuntimeException('IPHOST response uncertain');
 $decoded=json_decode($body,true,512,JSON_THROW_ON_ERROR);
 if(!is_array($decoded))throw new RuntimeException('IPHOST response is not a JSON object');
 return [$http,$decoded];
}
function wn_sync_payload(PDO $pdo,int $uid):array {
 $q=$pdo->prepare("SELECT u.name,u.email,p.* FROM users u JOIN customer_profiles p ON p.user_id=u.id WHERE u.id=? AND u.role='client' LIMIT 1");$q->execute([$uid]);$c=$q->fetch(PDO::FETCH_ASSOC);if(!$c)throw new RuntimeException('Customer not found');
 $q=$pdo->prepare('SELECT * FROM wn_customer_iphost_fields WHERE user_id=?');$q->execute([$uid]);foreach(($q->fetch(PDO::FETCH_ASSOC)?:[]) as $key=>$value)if($key!=='user_id')$c['ip_'.$key]=$value;
 $q=$pdo->prepare('SELECT region FROM wn_customer_regions WHERE user_id=?');$q->execute([$uid]);$c['billing_region']=$q->fetchColumn()?:'';
 $raw=file_get_contents(__DIR__.'/../data/iphost-countries-reference.json');
 if($raw===false)throw new RuntimeException('IPHOST country reference unavailable');
 $ref=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
 if(!is_array($ref))throw new RuntimeException('Invalid IPHOST country reference');
 return wn_iphost_contact_payload($c,$ref);
}
/** Never retry an ambiguous POST; retain locked state for manual reconciliation. */
function wn_iphost_auto_sync(PDO $pdo,int $uid):string {
 try {
  $p=wn_sync_payload($pdo,$uid);$hash=hash('sha256',json_encode($p,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
  if(wn_iphost_business_name_limit_exceeded($p)){
   error_log('WN IPHOST business name exceeds provider 60-character limit for customer '.$uid);
   return 'manual_review_business_name_limit_60';
  }
  $pdo->beginTransaction();
  $s=$pdo->prepare('SELECT * FROM wn_iphost_auto_contacts WHERE customer_id=? FOR UPDATE');$s->execute([$uid]);$r=$s->fetch(PDO::FETCH_ASSOC);
  if(!$r){
   $s=$pdo->prepare('SELECT contact_id,state FROM wn_iphost_contact_live_attempts WHERE customer_id=? LIMIT 1');$s->execute([$uid]);$old=$s->fetch(PDO::FETCH_ASSOC);
   $oldId=($old&&$old['state']==='created'&&ctype_digit((string)$old['contact_id']))?(string)$old['contact_id']:null;
   if($old && !$oldId){$pdo->rollBack();return 'manual_review_legacy_attempt';}
   $pdo->prepare("INSERT INTO wn_iphost_auto_contacts(customer_id,contact_id,state) VALUES (?,?,?)")->execute([$uid,$oldId,$oldId?'ready':'new']);
   $s=$pdo->prepare('SELECT * FROM wn_iphost_auto_contacts WHERE customer_id=? FOR UPDATE');$s->execute([$uid]);$r=$s->fetch(PDO::FETCH_ASSOC);
  }
  if(in_array($r['state'],['sending','uncertain','manual_review'],true)){$pdo->commit();return 'manual_review_required';}
  if($r['state']==='synced'&&hash_equals((string)$r['payload_hash'],$hash)){$pdo->commit();return 'already_synced';}
  $contactId=trim((string)($r['contact_id']??''));$method=$contactId!==''?'PUT':'POST';
  if($method==='PUT' && $p['type']===2){
   error_log('WN IPHOST business contact requires explicit identity review before update for customer '.$uid);
   $pdo->commit();return 'manual_review_business_contact';
  }
  if($method==='POST' && $r['contact_id']!==null)throw new RuntimeException('Invalid saved contact identity; manual review required');
  $pdo->prepare("UPDATE wn_iphost_auto_contacts SET state='sending',payload_hash=?,last_error=NULL,updated_at=NOW() WHERE customer_id=?")->execute([$hash,$uid]);$pdo->commit();
  try {
   // Existing contacts must be confirmed by GET before a PUT.
   if($method==='PUT'){
    [$getStatus,$get]=wn_sync_http($pdo,'GET','/contact/'.rawurlencode($contactId));
    if($getStatus!==200)throw new RuntimeException('Existing contact GET failed');
    $remote=$get['contact']??$get['data']??$get;
    if(!is_array($remote)||(string)($remote['id']??'')!==$contactId)throw new RuntimeException('Existing contact ID mismatch');
    $remoteType=$remote['type']??null;
    if($remoteType!==null&&(int)$remoteType!==(int)$p['type'])throw new RuntimeException('Contact type mismatch');
   }
   [$status,$result]=wn_sync_http($pdo,$method,$method==='PUT'?'/contact/'.rawurlencode($contactId):'/contact',$p);
   if($status<200||$status>=300||($result['success']??null)!==true)throw new RuntimeException('IPHOST response not confirmed, HTTP '.$status);
   if($method==='POST'){
    $contactId=wn_iphost_created_contact_id($result);
    $saved=$pdo->prepare("UPDATE wn_iphost_auto_contacts SET contact_id=?,updated_at=NOW() WHERE customer_id=? AND state='sending' AND contact_id IS NULL");
    $saved->execute([$contactId,$uid]);
    if($saved->rowCount()!==1)throw new RuntimeException('Created contact ID could not be durably associated');
   }
   // Read-back ensures contact ID exists and is the intended resource.
   [$getStatus,$get]=wn_sync_http($pdo,'GET','/contact/'.rawurlencode($contactId));$remote=$get['contact']??$get['data']??$get;
   if($getStatus!==200||!is_array($remote)||(string)($remote['id']??'')!==$contactId)throw new RuntimeException('IPHOST read-back unconfirmed');
   $saved=$pdo->prepare("UPDATE wn_iphost_auto_contacts SET contact_id=?,state='synced',synced_at=NOW(),last_error=NULL,updated_at=NOW() WHERE customer_id=? AND state='sending'");
   $saved->execute([$contactId,$uid]);
   if($saved->rowCount()!==1)throw new RuntimeException('Contact synchronization state conflict');
   return 'synced';
  }catch(Throwable $e){
   // All ambiguous outcomes are locked: no automatic retry / duplicate POST.
   error_log('WN IPHOST sync customer '.$uid.': '.get_class($e).' '.$e->getMessage());
   $pdo->prepare("UPDATE wn_iphost_auto_contacts SET state='uncertain',last_error=?,updated_at=NOW() WHERE customer_id=? AND state='sending'")->execute([substr($e->getMessage(),0,240),$uid]);return 'manual_review_required';
  }
 }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();error_log('WN IPHOST preflight '.$uid.': '.$e->getMessage());return 'pending_incomplete_or_unavailable';}
}
