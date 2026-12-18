<?php
declare(strict_types=1);
/** Read-only preflight. Absolutely no registrar HTTP and no SQL mutations. */
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; base-uri 'none'; form-action 'self'");
function hready($v):string { return htmlspecialchars((string)$v, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
$order=filter_input(INPUT_GET,'order_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:20;
$item=filter_input(INPUT_GET,'item_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0;
$checks=[];$error='';$record=null;$job=null;$fingerprint='';
function checkready(array &$checks,string $label,bool $pass,string $detail):void {$checks[]=compact('label','pass','detail');}
try {
 $sql="SELECT oi.id item_id,oi.reference,o.payment_status,s.registrant_confirmed,d.confirmed_at,d.draft_json FROM order_items oi JOIN orders o ON o.id=oi.order_id LEFT JOIN domain_registration_snapshots s ON s.order_item_id=oi.id LEFT JOIN iphost_contact_drafts d ON d.order_item_id=oi.id WHERE o.id=? AND oi.item_type='domain_registration'".($item?' AND oi.id=?':'')." ORDER BY oi.id LIMIT 1";
 $q=$pdo->prepare($sql);$q->execute($item?[$order,$item]:[$order]);$record=$q->fetch(PDO::FETCH_ASSOC);
 if(!$record)throw new RuntimeException('Δεν βρέθηκε domain item στην παραγγελία.');
 $item=(int)$record['item_id'];
 $draft=is_string($record['draft_json']??null)?json_decode($record['draft_json'],true):null;
 $countries=json_decode((string)@file_get_contents(__DIR__.'/../data/iphost-countries-reference.json'),true);
 if(!is_array($countries))$countries=[];
 $v=static fn(string $k):string=>is_array($draft)&&is_string($draft[$k]??null)?trim($draft[$k]):'';
 $type=$v('type');$cc=strtoupper($v('country_code'));$tel=$v('telephone');$mob=$v('mobile');
 $payload=['type'=>(int)$type,'name'=>$v('name'),'int_name'=>$v('int_name'),'surname'=>$type==='1'?$v('surname'):'','int_surname'=>$type==='1'?$v('int_surname'):'','organization'=>$type==='2'?$v('organization'):'','int_organization'=>$type==='2'?$v('int_organization'):'','email'=>$v('email'),'address'=>$v('address'),'int_address'=>$v('int_address'),'city'=>$v('city'),'int_city'=>$v('int_city'),'province'=>$v('province'),'int_province'=>$v('int_province'),'postcode'=>$v('postcode'),'country_id'=>$countries[$cc]['id']??null,'telephones'=>$tel?[$tel]:[],'mobiles'=>$mob?[$mob]:[],'faxes'=>[],'tax_id'=>$v('tax_id'),'tax_office'=>$v('tax_office'),'occupation'=>$v('occupation')];
 $fingerprint=hash('sha256',json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
 checkready($checks,'Πληρωμένη παραγγελία',$record['payment_status']==='paid','Απαιτείται paid.');
 checkready($checks,'Επιβεβαιωμένο snapshot',(int)$record['registrant_confirmed']===1,'Το αρχικό snapshot πρέπει να έχει επιβεβαιωθεί.');
 checkready($checks,'Επιβεβαιωμένο Contact Draft',is_array($draft)&&!empty($record['confirmed_at']),'Το προσχέδιο πρέπει να είναι αποθηκευμένο και επιβεβαιωμένο.');
 $q=$pdo->prepare("SELECT id FROM iphost_contact_dry_runs WHERE order_item_id=? AND payload_sha256=? AND result_status='simulated' AND issue_count=0 LIMIT 1");$q->execute([$item,$fingerprint]);
 checkready($checks,'Dry Run ίδιου fingerprint',(bool)$q->fetchColumn(),'Πρέπει να υπάρχει επιτυχές Dry Run για το τρέχον payload.');
 $q=$pdo->prepare('SELECT id,state,payload_sha256 FROM iphost_contact_queue_locked WHERE order_item_id=? AND payload_sha256=? ORDER BY id DESC LIMIT 1');$q->execute([$item,$fingerprint]);$job=$q->fetch(PDO::FETCH_ASSOC)?:null;
 checkready($checks,'Εσωτερική έγκριση ίδιου fingerprint',$job!==null&&$job['state']==='approved_locked','Απαιτείται approved_locked για το τρέχον fingerprint.');
 $approvedAudit=false;
 if($job){$q=$pdo->prepare("SELECT id FROM iphost_contact_review_audit WHERE queue_id=? AND order_item_id=? AND payload_sha256=? AND action='approve' LIMIT 1");$q->execute([(int)$job['id'],$item,$fingerprint]);$approvedAudit=(bool)$q->fetchColumn();}
 checkready($checks,'Audit έγκρισης',$approvedAudit,'Η απόφαση έγκρισης πρέπει να υπάρχει στο audit.');
 $latinFields=['int_name','int_address','int_city','int_province'];if($type==='1')$latinFields[]='int_surname';if($type==='2')$latinFields[]='int_organization';
 $latinOk=in_array($type,['1','2'],true)&&$v('name')!==''&&filter_var($v('email'),FILTER_VALIDATE_EMAIL)!==false&&$v('address')!==''&&$v('city')!==''&&$v('province')!==''&&$v('postcode')!==''&&isset($countries[$cc]['id']);
 foreach($latinFields as $field){if($v($field)===''||!preg_match('/^[\x20-\x7E]+$/D',$v($field)))$latinOk=false;}
 if($type==='2'&&$v('organization')==='')$latinOk=false;
 if($type==='1'&&$v('surname')==='')$latinOk=false;
 $phoneOk=(bool)(preg_match('/^\+[1-9][0-9]{0,2}\.[0-9]{5,14}$/D',$tel)||preg_match('/^\+[1-9][0-9]{0,2}\.[0-9]{5,14}$/D',$mob));
 if($tel!==''&&!preg_match('/^\+[1-9][0-9]{0,2}\.[0-9]{5,14}$/D',$tel))$phoneOk=false;
 if($mob!==''&&!preg_match('/^\+[1-9][0-9]{0,2}\.[0-9]{5,14}$/D',$mob))$phoneOk=false;
 checkready($checks,'Βασικά πεδία και λατινική γραφή',$latinOk,'Έλεγχος τύπου, email, χώρας, πεδίων και ASCII στα λατινικά πεδία.');
 checkready($checks,'Τηλέφωνα IPHOST',$phoneOk,'Τουλάχιστον ένα τηλέφωνο σε μορφή +30.6971234567.');
 // Critical: no persisted real contact identity / attempt journal exists in this locked workflow.
 checkready($checks,'Επαληθευμένο matching υπάρχουσας επαφής',false,'Δεν υπάρχει αποθηκευμένη, ελεγμένη απόφαση matching/identity για LIVE χρήση.');
 checkready($checks,'Ασφαλές μητρώο πραγματικών αιτημάτων',false,'Δεν υπάρχει εδώ επιβεβαιωμένο LIVE attempt ledger με recovery για timeouts και contact_id.');
 checkready($checks,'Ρητή έγκριση πραγματικής εντολής',false,'Η κατάσταση approved_locked ΔΕΝ αποτελεί εξουσιοδότηση για POST /contact.');
} catch(Throwable $e){$error=$e instanceof RuntimeException?$e->getMessage():'Αδυναμία ανάγνωσης. Έλεγξε τη βάση και τους πίνακες.';}
$allPass=$checks!==[]&&count(array_filter($checks,static fn($c)=>!$c['pass']))===0;
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · Contact LIVE Readiness Locked</title><style>*{box-sizing:border-box}body{margin:0;background:#f1f5fc;color:#152b4e;font:14px system-ui,Arial}.wrap{max-width:960px;margin:28px auto;padding:0 16px}.hero{background:linear-gradient(110deg,#091e3c,#1858ad);color:white;border-radius:18px;padding:28px}.hero h1{margin:9px 0}.hero p{color:#dce9fa;line-height:1.6}.lock{display:inline-block;background:#ffe4e2;color:#a32929;padding:9px;border-radius:8px;font-weight:800}.panel{background:white;border:1px solid #dce6f3;border-radius:15px;padding:22px;margin-top:16px}.muted{color:#5e7595}.btn{background:#2460d4;border:0;border-radius:8px;color:white;padding:10px 13px;font-weight:700;cursor:pointer}a{color:#1759b7}.status{font-weight:800}.ok{color:#137c44}.bad{color:#ac2525}table{width:100%;border-collapse:collapse}th,td{text-align:left;border-bottom:1px solid #e0e8f3;padding:11px;vertical-align:top}input{padding:8px;border:1px solid #cbd7e7;border-radius:7px}td small{display:block;color:#5e7595;margin-top:4px}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><small>WEBNEXUS · IPHOST · READ-ONLY PREFLIGHT</small><h1>Contact LIVE Readiness — Locked Mode</h1><span class="lock">NO HTTP · NO SQL WRITE · NO POST /contact · NO DOMAIN REGISTRATION</span><p>Διαγνωστικός έλεγχος μόνο. Ακόμη και η επιτυχής τοπική έγκριση δεν επιτρέπει πραγματική δημιουργία επαφής.</p></header><p><a href="/admin/iphost-contact-review-locked.php?order_id=<?= (int)$order ?>">← Contact Approval</a> · <a href="/admin/orders.php">Παραγγελίες</a></p><section class="panel"><form method="get">Παραγγελία # <input type="number" min="1" name="order_id" value="<?= (int)$order ?>" required> <button class="btn">Φόρτωση</button></form></section><?php if($error):?><section class="panel bad"><?=hready($error)?></section><?php elseif($record):?><section class="panel"><h2>Παραγγελία #<?= (int)$order ?> · <?=hready($record['reference'])?></h2><p class="muted">Item #<?= (int)$item ?> · Payment: <?=hready($record['payment_status'])?> · Queue: <?= $job?'#'.(int)$job['id'].' / '.hready($job['state']):'—' ?></p><p class="muted">Fingerprint: <?=hready(substr($fingerprint,0,20))?>…</p><h3 class="bad">LIVE CONTACT CREATION: BLOCKED</h3><p>Το αποτέλεσμα αυτής της σελίδας δεν ενεργοποιεί LIVE εντολές.</p></section><section class="panel"><h3>Έλεγχοι ετοιμότητας</h3><table><thead><tr><th>Έλεγχος</th><th>Αποτέλεσμα</th></tr></thead><tbody><?php foreach($checks as $c):?><tr><td><strong><?=hready($c['label'])?></strong><small><?=hready($c['detail'])?></small></td><td class="status <?= $c['pass']?'ok':'bad' ?>"><?= $c['pass']?'PASS':'BLOCKED' ?></td></tr><?php endforeach ?></tbody></table><p class="muted">Οι έλεγχοι είναι ενδεικτικοί και δεν αποτελούν απόδειξη ότι δεν υπάρχει ήδη επαφή στην IPHOST.</p></section><?php endif ?></main></body></html>
