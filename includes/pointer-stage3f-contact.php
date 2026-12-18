<?php
declare(strict_types=1);
/** Stage 3F: contact-only controlled send. NEVER touches domain registration or provisioning status. */
final class WnPointerStage3F {
 static function run(PDO $pdo,array $job): array {
  if (strtolower((string)$job['provider'])!=='pointer'||strtolower((string)$job['action'])!=='register_domain'||strtolower((string)$job['mode'])!=='test') throw new RuntimeException('Only Pointer TEST registration jobs are eligible.');
  require_once __DIR__.'/pointer-stage3e-contact.php';
  $preview=WnPointerStage3EContact::preview($pdo,$job);
  if(empty($preview['valid'])||empty($preview['xml'])) throw new RuntimeException('Stage 3E.1 contact payload is not valid.');
  $id=(int)$job['id'];
  $pdo->beginTransaction();
  try {
   $s=$pdo->prepare('SELECT * FROM pointer_contact_executions WHERE job_id=? FOR UPDATE');$s->execute([$id]);$prior=$s->fetch(PDO::FETCH_ASSOC);
   if($prior) throw new RuntimeException('Contact execution already exists ('.$prior['status'].'). Do not retry until reconciled.');
   $s=$pdo->prepare("INSERT INTO pointer_contact_executions(job_id,order_id,order_item_id,status,created_at) VALUES(?,?,?,'reserved',NOW())");
   $s->execute([$id,(int)$job['order_id'],(int)$job['item_id']]);$pdo->commit();
  }catch(Throwable $e){$pdo->rollBack();throw $e;}
  // Reservation committed BEFORE network IO. Ambiguous outcomes must never auto-retry.
  $state='uncertain';$handle=null;$code=null;$note='Request may have reached provider; reconciliation required.';
  try {
   $url=provider_get($pdo,'pointer','api_url','https://www.pointer.gr/api');
   $u=provider_get($pdo,'pointer','username');$p=provider_get($pdo,'pointer','password');
   if($u===''||$p==='') throw new RuntimeException('Pointer credentials missing.');
   $esc=static fn($x)=>htmlspecialchars((string)$x,ENT_XML1|ENT_QUOTES,'UTF-8');
   $login='<?xml version="1.0" encoding="UTF-8"?><pointer><login><password>'.md5($p).'</password></login><username>'.$esc($u).'</username><chksum>'.md5($u.$p.'login').'</chksum></pointer>';
   [$ok,$body,$http]=http_post_xml($url,$login,['testserver: 0']);
   if(!$ok||$http!==200) throw new RuntimeException('Pointer login transport error.');
   $sx=simplexml_load_string($body,'SimpleXMLElement',LIBXML_NONET);$key=$sx?trim((string)($sx->login->key??'')):'';
   if($key==='') throw new RuntimeException('Pointer login session missing.');
   try {
    // Reuse validated immutable preview; remove the NO SEND marker and attach session authentication.
    $xml=preg_replace('~\s*<!-- key and checksum intentionally omitted; NO SEND -->~','',$preview['xml']);
    $xml=str_replace('</pointer>','<key>'.$esc($key).'</key><username>'.$esc($u).'</username><chksum>'.md5($u.$p.'contactDomainCreate'.$key).'</chksum></pointer>',$xml);
    [$sent,$response,$status]=http_post_xml($url,$xml,['testserver: 0']);
    if(!$sent||$status!==200) throw new RuntimeException('Pointer contact request transport/HTTP failure.');
    if(strlen($response)>1048576) throw new RuntimeException('Provider response too large.');
    $rx=simplexml_load_string($response,'SimpleXMLElement',LIBXML_NONET);
    if(!$rx||$rx->getName()!=='pointer') throw new RuntimeException('Invalid provider XML.');
    $code=trim((string)($rx->code??''));
    // Provider response shape must be explicitly verified. Never guess a handle or mark verified.
    if($code==='200'){$state='needs_verification';$note='Provider returned success; handle extraction and verification require confirmed response schema.';}
    else {$state='provider_rejected';$note='Provider returned code '.substr($code,0,12).'; review before retry.';}
   } finally {
    $logout='<pointer><logout></logout><key>'.$esc($key).'</key><username>'.$esc($u).'</username><chksum>'.md5($u.$p.'logout'.$key).'</chksum></pointer>';
    http_post_xml($url,$logout,['testserver: 0']);
   }
  }catch(Throwable $e){$note='Uncertain provider outcome; manual reconciliation required.';}
  $s=$pdo->prepare('UPDATE pointer_contact_executions SET status=?,provider_code=?,note=?,updated_at=NOW() WHERE job_id=?');$s->execute([$state,$code,$note,$id]);
  return ['status'=>$state,'note'=>$note,'handle'=>$handle];
 }
}
