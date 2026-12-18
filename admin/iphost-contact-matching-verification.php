<?php
declare(strict_types=1);
/** IPHOST Contact Matching Verification. GET-only, no SQL writes, no contact IDs exposed. */
require __DIR__.'/../includes/bootstrap.php';
require_once __DIR__.'/../includes/iphost-domain.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'");
if(session_status()!==PHP_SESSION_ACTIVE)session_start();
if(empty($_SESSION['wn_match_verify_csrf']))$_SESSION['wn_match_verify_csrf']=bin2hex(random_bytes(24));
function mv_h($v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function mv_norm($v):string{return mb_strtolower(trim(preg_replace('/\s+/u',' ',(string)$v)??''),'UTF-8');}
function mv_get(string $token,int $page):array{
 $raw='';$overflow=false;
 $ch=curl_init('https://api.portal.iphost.net/contact');
 curl_setopt_array($ch,[CURLOPT_CUSTOMREQUEST=>'GET',CURLOPT_POSTFIELDS=>json_encode(['pagination'=>5,'page'=>$page],JSON_THROW_ON_ERROR),CURLOPT_HTTPHEADER=>['Accept: application/json','Content-Type: application/json','Authorization: Bearer '.$token],CURLOPT_RETURNTRANSFER=>false,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_WRITEFUNCTION=>static function($c,string $part)use(&$raw,&$overflow):int{if(strlen($raw)+strlen($part)>262144){$overflow=true;return 0;}$raw.=$part;return strlen($part);}]);
 $ok=curl_exec($ch);$http=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
 if($ok===false||$overflow||$http!==200)throw new RuntimeException('Αποτυχία ανάγνωσης επαφών (HTTP '.$http.'). Δεν μπορεί να εξαχθεί συμπέρασμα.');
 $j=json_decode($raw,true);unset($raw);
 if(!is_array($j)||($j['success']??false)!==true||!isset($j['contacts']['data'])||!is_array($j['contacts']['data'])||!array_is_list($j['contacts']['data']))throw new RuntimeException('Μη αναγνωρισμένη απόκριση IPHOST.');
 $box=$j['contacts'];$last=filter_var($box['last_page']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
 $current=filter_var($box['current_page']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
 return ['data'=>$box['data'],'last'=>$last?:null,'current'=>$current?:null,'total'=>$box['total']??null];
}
$order=filter_input(INPUT_GET,'order_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:20;
$out=null;$error='';
if($_SERVER['REQUEST_METHOD']==='POST'){
 $order=filter_var($_POST['order_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0;
 if(!$order||!hash_equals((string)$_SESSION['wn_match_verify_csrf'],(string)($_POST['csrf']??'')))$error='Μη έγκυρο αίτημα ή CSRF.';
 else try{
  $q=$pdo->prepare("SELECT oi.id AS item_id,oi.reference,d.draft_json,d.confirmed_at FROM order_items oi LEFT JOIN iphost_contact_drafts d ON d.order_item_id=oi.id WHERE oi.order_id=? AND oi.item_type='domain_registration' ORDER BY oi.id");$q->execute([$order]);$items=$q->fetchAll(PDO::FETCH_ASSOC);
  if(!$items)throw new RuntimeException('Δεν βρέθηκαν domain items.');
  $token=wn_iphost_token($pdo);if(!$token||!function_exists('curl_init'))throw new RuntimeException('Δεν είναι διαθέσιμη η σύνδεση IPHOST.');
  $contacts=[];$pages=0;$last=null;$total=null;$complete=false;
  for($page=1;$page<=5;$page++){
   $r=mv_get($token,$page);$pages++;$last=$r['last'];$total=$r['total'];
   if($r['current']!==null&&$r['current']!==$page)throw new RuntimeException('Ασυμφωνία σελιδοποίησης IPHOST.');
   foreach($r['data'] as $contact)if(is_array($contact))$contacts[]=$contact;
   if($last!==null&&$page>=$last){$complete=true;break;}
   if($last===null)break;
  }
  unset($token);
  $results=[];
  foreach($items as $item){
   $d=json_decode((string)($item['draft_json']??''),true);if(!is_array($d))$d=[];
   $email=mv_norm($d['email']??'');$type=(string)($d['type']??'');$org=mv_norm($d['organization']??'');$orgLatin=mv_norm($d['int_organization']??'');
   $name=mv_norm($d['name']??'');$surname=mv_norm($d['surname']??'');$possible=0;$review=0;$emailHits=0;
   foreach($contacts as $c){
    $ce=mv_norm($c['email']??'');if($email===''||$ce!==$email)continue;
    $emailHits++;
    $ct=(string)($c['type']??'');$sameType=$ct!==''&&$ct===$type;
    $sameIdentity=false;
    if($type==='2'){$co=mv_norm($c['organization']??'');$ci=mv_norm($c['int_organization']??'');$sameIdentity=($org!==''&&$co!==''&&$org===$co)||($orgLatin!==''&&$ci!==''&&$orgLatin===$ci);}
    elseif($type==='1')$sameIdentity=$name!==''&&$surname!==''&&$name===mv_norm($c['name']??'')&&$surname===mv_norm($c['surname']??'');
    if($sameType&&$sameIdentity)$possible++;else $review++;
   }
   $results[]=['item_id'=>(int)$item['item_id'],'draft_confirmed'=>!empty($item['confirmed_at']),'same_email_records'=>$emailHits,'possible_identity_matches'=>$possible,'needs_human_review'=>$review,'conclusion'=>!$complete?'INCOMPLETE_SCAN':($possible>0||$review>0?'REVIEW_REQUIRED':'NO_CANDIDATE_OBSERVED')];
  }
  $out=['scan'=>'READ_ONLY','pages_checked'=>$pages,'last_page_reported'=>$last,'records_scanned'=>count($contacts),'scan_complete'=>$complete,'items'=>$results,'important'=>'Δεν επιβεβαιώνεται η ταυτότητα επαφής ή η απουσία διπλοεγγραφών. Δεν επιλέχθηκε contact_id. Καμία εγγραφή στη βάση.'];
 }catch(Throwable $e){$error=$e instanceof RuntimeException?$e->getMessage():'Αδυναμία ολοκλήρωσης ελέγχου.';}
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · Contact Matching Verification</title><style>*{box-sizing:border-box}body{margin:0;background:#f1f5fc;color:#152b4e;font:14px system-ui,Arial}.wrap{max-width:920px;margin:25px auto;padding:0 16px}.hero{background:linear-gradient(110deg,#091e3c,#1858ad);color:white;border-radius:18px;padding:28px}.hero h1{margin:9px 0}.hero p{color:#dce9fa;line-height:1.6}.lock{display:inline-block;background:#ffe4e2;color:#a32929;padding:9px;border-radius:8px;font-weight:800}.panel{background:white;border:1px solid #dce6f3;border-radius:15px;padding:22px;margin-top:16px}.muted{color:#5e7595}.btn{background:#2460d4;border:0;border-radius:8px;color:white;padding:10px 13px;font-weight:700;cursor:pointer}a{color:#1759b7}input{padding:8px;border:1px solid #cbd7e7;border-radius:7px}pre{background:#0b1d37;color:#e3f0ff;border-radius:10px;padding:18px;white-space:pre-wrap;overflow-wrap:anywhere}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><small>WEBNEXUS · IPHOST · GET-ONLY</small><h1>Contact Matching Verification — Locked Mode</h1><span class="lock">NO POST /contact · NO SQL WRITE · NO DOMAIN REGISTRATION</span><p>Έλεγχος πραγματικών επαφών μόνο μετά από χειροκίνητη εντολή. Δεν εμφανίζονται προσωπικά δεδομένα ή contact IDs. Δεν πραγματοποιείται αντιστοίχιση.</p></header><p><a href="/admin/iphost-contact-live-readiness-locked.php?order_id=<?= (int)$order ?>">← LIVE Readiness</a> · <a href="/admin/iphost-contact-matching.php">Παλαιό Matching</a></p><section class="panel"><h2>Έλεγχος επαφών</h2><form method="post"><input type="hidden" name="csrf" value="<?=mv_h($_SESSION['wn_match_verify_csrf'])?>"><label>Παραγγελία # <input type="number" min="1" name="order_id" value="<?= (int)$order ?>" required></label> <button class="btn">Έλεγχος GET /contact</button></form><p class="muted">Μέγιστο 5 σελίδες. Μερική σάρωση ή μη αναγνωρισμένη απόκριση δεν σημαίνει ότι δεν υπάρχει επαφή.</p></section><?php if($error):?><section class="panel" style="color:#a32929"><?=mv_h($error)?></section><?php endif ?><?php if($out):?><section class="panel"><h2>Αποτέλεσμα χωρίς προσωπικά δεδομένα</h2><pre><?=mv_h(json_encode($out,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE))?></pre></section><?php endif ?><section class="panel"><strong>Σημαντικό:</strong> Το αποτέλεσμα είναι διαγνωστικό, όχι πιστοποιημένη ταυτοποίηση. Το LIVE Readiness θα παραμείνει BLOCKED. Δεν δημιουργείται contact_id ούτε αποθηκεύεται απόφαση matching.</section></main></body></html>
