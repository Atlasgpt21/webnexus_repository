<?php
declare(strict_types=1);
/** Local-only, fail-closed reconciliation. Never calls registrar or changes registrant data. */
require_once __DIR__.'/wn-iphost-auto-sync.php';
function wn_sl_norm($v): string {return preg_replace('/\s+/u',' ',mb_strtolower(trim((string)$v),'UTF-8')) ?? '';}
function wn_sl_digits($v): string {return preg_replace('/\D+/','',(string)$v) ?? '';}
/** Strict region equivalence: only verified alternate spellings of Attica. */
function wn_sl_region_norm($v): string {
 $value=wn_sl_norm($v);
 if(in_array($value, ['attikh','attiki','αττικη','αττική'], true)) return 'region:attica';
 return $value;
}

function wn_sl_match(PDO $pdo,int $orderId): array {
 $q=$pdo->prepare("SELECT o.user_id,u.name AS customer_name,p.country_code AS customer_country,s.id,s.order_item_id,s.domain,s.registrant_json,s.registrant_confirmed,s.pointer_contact_handle,s.pointer_contact_verified_at FROM domain_registration_snapshots s JOIN orders o ON o.id=s.order_id JOIN users u ON u.id=o.user_id JOIN customer_profiles p ON p.user_id=u.id WHERE s.order_id=? AND s.registrar_provider='iphost' ORDER BY s.id");$q->execute([$orderId]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
 if(!$rows)return ['status'=>'no_snapshot','eligible'=>[]];
 $uid=(int)$rows[0]['user_id'];
 $q=$pdo->prepare('SELECT contact_id,state,synced_at,payload_hash FROM wn_iphost_auto_contacts WHERE customer_id=? LIMIT 1');$q->execute([$uid]);$c=$q->fetch(PDO::FETCH_ASSOC);
 if(!$c||$c['state']!=='synced'||!preg_match('/^[1-9][0-9]{0,17}$/D',(string)$c['contact_id'])||empty($c['synced_at']))return ['status'=>'contact_not_synced','eligible'=>[]];
 try{$p=wn_sync_payload($pdo,$uid);}catch(Throwable $e){error_log('WN IPHOST snapshot profile unavailable for order '.$orderId.': '.get_class($e));return ['status'=>'profile_incomplete','eligible'=>[]];}
 $hash=hash('sha256',json_encode($p,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
 if(!is_string($c['payload_hash'])||!hash_equals($c['payload_hash'],$hash))return ['status'=>'contact_payload_changed','eligible'=>[]];
 $eligible=[];$rejected=[];
 foreach($rows as $s){
  $j=json_decode((string)$s['registrant_json'],true);
  if(!is_array($j)||(int)$s['registrant_confirmed']!==1){$rejected[]=$s['domain'].': unconfirmed';continue;}
  $business=(int)$p['type']===2;
  // Checkout snapshots retain the local officer in full_name and legal company in organization.
  $expectedName=$business?(string)$s['customer_name']:trim($p['name'].' '.($p['surname']??''));
  $tests=[
   wn_sl_norm($j['full_name']??'')!=='' && wn_sl_norm($j['full_name']??'')===wn_sl_norm($expectedName),
   wn_sl_norm($j['email']??'')===wn_sl_norm($p['email']),
   wn_sl_norm($j['address_line1']??'')===wn_sl_norm($p['address']),
   wn_sl_norm($j['city']??'')===wn_sl_norm($p['city']),
   wn_sl_region_norm($j['state_province']??'')===wn_sl_region_norm($p['province']),
   wn_sl_norm($j['postal_code']??'')===wn_sl_norm($p['postcode']),
   ($j['customer_type']??null)===($business?'business':'individual'),
   !$business || wn_sl_norm($j['organization']??'')===wn_sl_norm($p['name']),
   preg_match('/^[A-Z]{2}$/D',strtoupper(trim((string)($j['country_code']??''))))===1
    && strtoupper(trim((string)$j['country_code']))===strtoupper(trim((string)$s['customer_country'])),
  ];
  // Phone values may be represented differently; require equivalent national number.
  $phone=wn_sl_digits($j['phone']??'');$phones=array_merge($p['telephones'],$p['mobiles']);
  $tests[]= $phone!=='' && count(array_filter($phones,static function($n)use($phone){$d=wn_sl_digits($n);return $d===$phone || (strlen($d)>=10&&strlen($phone)>=10&&substr($d,-10)===substr($phone,-10));}))>0;
  if(in_array(false,$tests,true)){$rejected[]=$s['domain'].': profile mismatch';continue;}
  if(!empty($s['pointer_contact_handle']) && (string)$s['pointer_contact_handle']!==(string)$c['contact_id']){$rejected[]=$s['domain'].': conflicting handle';continue;}
  $eligible[]=(int)$s['id'];
 }
 return ['status'=>$rejected?'partial_or_mismatch':'matched','eligible'=>$eligible,'rejected'=>$rejected,'contact_id'=>(string)$c['contact_id'],'synced_at'=>$c['synced_at']];
}
function wn_sl_apply(PDO $pdo,int $orderId):array {
 $pdo->beginTransaction();
 try{
  $result=wn_sl_match($pdo,$orderId);
  if(!$result['eligible']){$pdo->commit();return $result;}
  $s=$pdo->prepare("UPDATE domain_registration_snapshots SET pointer_contact_handle=?,pointer_contact_verified_at=? WHERE id=? AND registrar_provider='iphost' AND (pointer_contact_handle IS NULL OR pointer_contact_handle=?)");
  $count=0;foreach($result['eligible'] as $id){$s->execute([$result['contact_id'],$result['synced_at'],$id,$result['contact_id']]);$count+=$s->rowCount();}
  $pdo->commit();$result['updated']=$count;return $result;
 }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
