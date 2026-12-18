<?php
declare(strict_types=1);
/** WebNexus customer contact: read-only IPHOST duplicate discovery. Never POST /contact. */
require __DIR__.'/../includes/bootstrap.php';
require_once __DIR__.'/../includes/iphost-domain.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'");
if (session_status()!==PHP_SESSION_ACTIVE) session_start();
if (empty($_SESSION['wn_contact_livecheck_csrf'])) $_SESSION['wn_contact_livecheck_csrf']=bin2hex(random_bytes(24));
function wnl_h($v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function wnl_norm($v):string{return mb_strtolower(trim(preg_replace('/\s+/u',' ',(string)$v)??''),'UTF-8');}
function wnl_page(string $token,int $page):array {
 $raw='';$overflow=false;
 $ch=curl_init('https://api.portal.iphost.net/contact');
 if($ch===false)throw new RuntimeException('Δεν μπορεί να αρχικοποιηθεί το API.');
 curl_setopt_array($ch,[CURLOPT_CUSTOMREQUEST=>'GET',CURLOPT_POSTFIELDS=>json_encode(['pagination'=>5,'page'=>$page],JSON_THROW_ON_ERROR),CURLOPT_HTTPHEADER=>['Accept: application/json','Content-Type: application/json','Authorization: Bearer '.$token],CURLOPT_RETURNTRANSFER=>false,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk)use(&$raw,&$overflow):int {if(strlen($raw)+strlen($chunk)>262144){$overflow=true;return 0;}$raw.=$chunk;return strlen($chunk);}]);
 $ok=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
 if($ok===false||$overflow||$status!==200)throw new RuntimeException('Η ανάγνωση επαφών απέτυχε (HTTP '.$status.').');
 $j=json_decode($raw,true);unset($raw);
 if(!is_array($j)||($j['success']??null)!==true||!isset($j['contacts']['data'])||!is_array($j['contacts']['data'])||!array_is_list($j['contacts']['data']))throw new RuntimeException('Άγνωστη δομή απάντησης IPHOST.');
 $box=$j['contacts'];$last=filter_var($box['last_page']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);$current=filter_var($box['current_page']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
 if(!$last||!$current||$current!==$page)throw new RuntimeException('Δεν επιβεβαιώθηκε η σελιδοποίηση.');
 return ['data'=>$box['data'],'last'=>$last];
}
$id=filter_input(INPUT_GET,'id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:7;
$error='';$result=null;
if($_SERVER['REQUEST_METHOD']==='POST'){
 $id=filter_var($_POST['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0;
 if(!$id||!hash_equals((string)$_SESSION['wn_contact_livecheck_csrf'],(string)($_POST['csrf']??'')))$error='Μη έγκυρο αίτημα.';
 else try {
  $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='client' LIMIT 1");$q->execute([$id]);if(!$q->fetchColumn())throw new RuntimeException('Δεν βρέθηκε πελάτης.');
  $q=$pdo->prepare('SELECT draft_json FROM wn_iphost_customer_contact_drafts WHERE customer_id=? LIMIT 1');$q->execute([$id]);$draft=json_decode((string)$q->fetchColumn(),true);
  if(!is_array($draft))throw new RuntimeException('Δεν υπάρχει έγκυρο αποθηκευμένο προσχέδιο.');
  $email=wnl_norm($draft['email']??'');$type=(string)($draft['type']??'');
  if($email===''||!in_array($type,['1','2'],true))throw new RuntimeException('Ελλιπές email ή τύπος επαφής.');
  if(!function_exists('curl_init')||!function_exists('mb_strtolower'))throw new RuntimeException('Απαιτούνται PHP curl και mbstring.');
  $token=wn_iphost_token($pdo);if(!$token)throw new RuntimeException('Δεν υπάρχει διαθέσιμο IPHOST token.');
  $pages=0;$scanned=0;$sameEmail=0;$possible=0;$review=0;$complete=false;
  for($p=1;$p<=100;$p++){
   $response=wnl_page($token,$p);$pages++;
   foreach($response['data'] as $c){if(!is_array($c))continue;$scanned++;
    if(wnl_norm($c['email']??'')!==$email)continue;
    $sameEmail++;$sameType=(string)($c['type']??'')===$type;$sameIdentity=false;
    if($type==='2'){
     foreach(['organization','int_organization'] as $field){$a=wnl_norm($draft[$field]??'');$b=wnl_norm($c[$field]??'');if($a!==''&&$b!==''&&$a===$b)$sameIdentity=true;}
    }else{$a=wnl_norm($draft['name']??'');$b=wnl_norm($draft['surname']??'');$sameIdentity=$a!==''&&$b!==''&&$a===wnl_norm($c['name']??'')&&$b===wnl_norm($c['surname']??'');}
    if($sameType&&$sameIdentity)$possible++;else $review++;
   }
   if($p>=$response['last']){$complete=true;break;}
  }
  unset($token);
  $result=['customer_id'=>$id,'mode'=>'GET ONLY — NO WRITES','pages_scanned'=>$pages,'contacts_scanned'=>$scanned,'complete_scan'=>$complete,'scan_limit_pages'=>100,'same_email'=>$sameEmail,'possible_matches'=>$possible,'manual_review'=>$review,'decision'=>!$complete?'INCOMPLETE — BLOCK LIVE':($sameEmail>0?'REVIEW REQUIRED — BLOCK LIVE':'NO CANDIDATE OBSERVED — NOT PROOF OF UNIQUENESS')];
 }catch(Throwable $e){$error=$e instanceof RuntimeException?$e->getMessage():'Ο έλεγχος απέτυχε.';}
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · IPHOST Customer Contact LIVE Check</title><style>body{font:15px system-ui;background:#eef3fa;color:#172d4a;margin:0}.wrap{max-width:850px;margin:30px auto;padding:0 18px}.hero{background:#0b2750;color:white;border-radius:16px;padding:26px}.card{background:white;border-radius:14px;padding:24px;margin-top:16px;border:1px solid #d9e2ef}.danger{color:#a41e29;font-weight:bold}button{background:#205dc4;color:white;border:0;border-radius:8px;padding:12px 17px;cursor:pointer}input{padding:9px;border:1px solid #aebed1;border-radius:7px}pre{white-space:pre-wrap;overflow-wrap:anywhere;background:#122641;color:#eaf3ff;padding:18px;border-radius:9px}a{color:#1655b6}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><h1>IPHOST · Customer Contact Matching</h1><p>Προετοιμασία πρώτης LIVE δοκιμής — έλεγχος μόνο ανάγνωσης.</p><strong>NO POST /contact · NO SQL WRITE · NO DOMAIN ORDER</strong></header><section class="card"><p><a href="iphost-customer-contact-preflight.php?id=<?= (int)$id ?>">← Προεπισκόπηση JSON</a></p><p>Ο έλεγχος GET /contact γίνεται μόνο όταν πατήσεις το κουμπί. Ελέγχονται έως 100 σελίδες· αν υπάρχουν περισσότερες, ο έλεγχος χαρακτηρίζεται ελλιπής. Δεν αποθηκεύεται contact_id ούτε θεωρείται ασφαλές να δημιουργηθεί νέα επαφή αυτόματα.</p><form method="post"><input type="hidden" name="csrf" value="<?=wnl_h($_SESSION['wn_contact_livecheck_csrf'])?>"><label>Customer ID <input type="number" min="1" name="id" value="<?= (int)$id ?>" required></label> <button type="submit">Έλεγχος υπάρχουσας επαφής</button></form></section><?php if($error):?><section class="card danger"><?=wnl_h($error)?></section><?php endif;?><?php if($result):?><section class="card"><h2>Αποτέλεσμα ελέγχου</h2><pre><?=wnl_h(json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR))?></pre><p class="danger">Το αποτέλεσμα δεν εγκρίνει LIVE POST. Χρειάζεται ανθρώπινη επιβεβαίωση ταυτότητας, payload και μοναδικότητας.</p></section><?php endif;?></main></body></html>
