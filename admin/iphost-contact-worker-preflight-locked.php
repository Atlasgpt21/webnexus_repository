<?php
declare(strict_types=1);
/** WebNexus IPHOST contact worker preflight: READ ONLY. No HTTP, no DB writes. */
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; base-uri 'none'; form-action 'self'");
function wh($x): string {return htmlspecialchars((string)$x,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
$order=filter_input(INPUT_GET,'order_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:20;
$error='';$items=[];
try {
 $q=$pdo->prepare("SELECT oi.id item_id,oi.reference,o.payment_status,s.registrant_confirmed,d.confirmed_at,d.draft_json FROM order_items oi JOIN orders o ON o.id=oi.order_id LEFT JOIN domain_registration_snapshots s ON s.order_item_id=oi.id LEFT JOIN iphost_contact_drafts d ON d.order_item_id=oi.id WHERE o.id=? AND oi.item_type='domain_registration' ORDER BY oi.id");
 $q->execute([$order]);
 $rows=$q->fetchAll(PDO::FETCH_ASSOC);
 $countries=json_decode((string)@file_get_contents(__DIR__.'/../data/iphost-countries-reference.json'),true);
 if(!is_array($countries))$countries=[];
 foreach($rows as $r){
  $item=(int)$r['item_id'];$draft=json_decode((string)($r['draft_json']??''),true);$draft=is_array($draft)?$draft:[];
  $v=static fn(string $k):string=>is_string($draft[$k]??null)?trim($draft[$k]):'';
  $type=$v('type');$cc=strtoupper($v('country_code'));
  $payload=['type'=>(int)$type,'name'=>$v('name'),'int_name'=>$v('int_name'),'surname'=>$type==='1'?$v('surname'):'','int_surname'=>$type==='1'?$v('int_surname'):'','organization'=>$type==='2'?$v('organization'):'','int_organization'=>$type==='2'?$v('int_organization'):'','email'=>$v('email'),'address'=>$v('address'),'int_address'=>$v('int_address'),'city'=>$v('city'),'int_city'=>$v('int_city'),'province'=>$v('province'),'int_province'=>$v('int_province'),'postcode'=>$v('postcode'),'country_id'=>$countries[$cc]['id']??null,'telephones'=>$v('telephone')?[$v('telephone')]:[],'mobiles'=>$v('mobile')?[$v('mobile')]:[],'faxes'=>[],'tax_id'=>$v('tax_id'),'tax_office'=>$v('tax_office'),'occupation'=>$v('occupation')];
  $hash=hash('sha256',json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
  $q=$pdo->prepare('SELECT id,state,payload_sha256 FROM iphost_contact_queue_locked WHERE order_item_id=? AND payload_sha256=? ORDER BY id DESC LIMIT 1');$q->execute([$item,$hash]);$queue=$q->fetch(PDO::FETCH_ASSOC)?:null;
  $q=$pdo->prepare('SELECT id,queue_id,status,payload_sha256,created_at FROM iphost_contact_attempt_ledger WHERE order_item_id=? AND payload_sha256=? ORDER BY id DESC LIMIT 10');$q->execute([$item,$hash]);$ledger=$q->fetchAll(PDO::FETCH_ASSOC);
  $q=$pdo->prepare("SELECT COUNT(*) FROM iphost_contact_dry_runs WHERE order_item_id=? AND payload_sha256=? AND result_status='simulated' AND issue_count=0");$q->execute([$item,$hash]);$dry=(int)$q->fetchColumn()>0;
  $audit=false;
  if($queue){$q=$pdo->prepare("SELECT COUNT(*) FROM iphost_contact_review_audit WHERE queue_id=? AND order_item_id=? AND payload_sha256=? AND action='approve'");$q->execute([(int)$queue['id'],$item,$hash]);$audit=(int)$q->fetchColumn()>0;}
  $checks=[
   ['Πληρωμή paid',$r['payment_status']==='paid'],
   ['Επιβεβαιωμένο registrant snapshot',(int)$r['registrant_confirmed']===1],
   ['Επιβεβαιωμένο draft',!empty($r['confirmed_at'])],
   ['Επιτυχές Dry Run ίδιου fingerprint',$dry],
   ['Queue approved_locked ίδιου fingerprint',$queue&&$queue['state']==='approved_locked'],
   ['Audit εσωτερικής έγκρισης',$audit],
   ['Ακριβώς μία τοπική εγγραφή ledger',count($ledger)===1],
   ['Ledger prepared_locked συνδεδεμένο με queue',$queue&&count($ledger)===1&&$ledger[0]['status']==='prepared_locked'&&(int)$ledger[0]['queue_id']===(int)$queue['id']],
  ];
  $items[]=['item'=>$item,'reference'=>$r['reference'],'hash'=>$hash,'queue'=>$queue,'ledger'=>$ledger,'checks'=>$checks];
 }
}catch(Throwable $e){$error='Αδυναμία ανάγνωσης προϋποθέσεων. Ελέγξτε τα logs και τη δομή των πινάκων.';error_log('IPHOST worker preflight: '.$e->getMessage());}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · Contact Worker Preflight (Locked)</title><style>
*{box-sizing:border-box}body{margin:0;background:#f0f4fc;color:#11294d;font:15px system-ui,Arial,sans-serif}.wrap{max-width:920px;margin:28px auto;padding:0 14px}.hero{background:linear-gradient(110deg,#0e2345,#1b58a9);color:white;border-radius:18px;padding:30px}.hero h1{margin:7px 0 12px;font-size:27px}.warning{display:inline-block;background:#ffeded;color:#aa2222;padding:8px 12px;border-radius:8px;font-weight:800}.card{background:white;border:1px solid #d9e5f5;border-radius:15px;padding:24px;margin-top:16px}.muted{color:#607593;font-size:13px}.good{color:#087b45;font-weight:700}.bad{color:#ad2525;font-weight:700}.btn{background:#245dd6;color:white;border:0;border-radius:7px;padding:10px 14px;font-weight:700;cursor:pointer}input{padding:9px;border:1px solid #c8d5e9;border-radius:6px;max-width:130px}table{width:100%;border-collapse:collapse;font-size:13px}td,th{padding:11px 7px;border-bottom:1px solid #e0e9f5;text-align:left}a{color:#245dd6}code{overflow-wrap:anywhere}
</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><small>WEBNEXUS · IPHOST · WORKER PREFLIGHT</small><h1>Contact Worker — Locked Preflight</h1><span class="warning">READ ONLY · NO HTTP · NO POST /contact · NO DOMAIN REGISTRATION</span><p>Επαλήθευση τοπικών προϋποθέσεων πριν την ανάπτυξη του πραγματικού worker. Δεν εκτελείται καμία εργασία.</p></header>
<p><a href="iphost-contact-attempt-ledger-locked.php?order_id=<?= (int)$order ?>">← Attempt Ledger</a> · <a href="iphost-contact-live-readiness-locked.php?order_id=<?= (int)$order ?>">LIVE Readiness</a></p>
<section class="card"><form method="get"><label>Παραγγελία # <input type="number" name="order_id" min="1" value="<?= (int)$order ?>"></label> <button class="btn" type="submit">Φόρτωση</button></form></section>
<?php if($error):?><section class="card bad"><?=wh($error)?></section><?php endif;?>
<?php if(!$error&&!$items):?><section class="card">Δεν βρέθηκαν domain items.</section><?php endif;?>
<?php foreach($items as $it):?>
<section class="card"><h2>Item #<?= (int)$it['item'] ?> · <?=wh($it['reference'])?></h2><p class="muted">Fingerprint: <code><?=wh($it['hash'])?></code></p><table><thead><tr><th>Τοπικός έλεγχος</th><th>Αποτέλεσμα</th></tr></thead><tbody><?php foreach($it['checks'] as [$label,$pass]):?><tr><td><?=wh($label)?></td><td class="<?= $pass?'good':'bad' ?>"><?= $pass?'PASS':'BLOCKED' ?></td></tr><?php endforeach;?></tbody></table>
<p class="bad">LIVE EXECUTION: DISABLED — ακόμη και όλα τα PASS δεν αποτελούν άδεια εκτέλεσης.</p>
<h3>Τοπικό ιστορικό ledger</h3><table><thead><tr><th>ID</th><th>Queue</th><th>Κατάσταση</th><th>Ημερομηνία</th></tr></thead><tbody><?php foreach($it['ledger'] as $l):?><tr><td><?= (int)$l['id'] ?></td><td><?= (int)$l['queue_id'] ?></td><td><?=wh($l['status'])?></td><td><?=wh($l['created_at'])?></td></tr><?php endforeach;?></tbody></table></section>
<?php endforeach;?>
<section class="card"><h3>Απαραίτητα πριν από πραγματικό worker</h3><p>Χρειάζονται ανεξάρτητη εξουσιοδότηση LIVE, ασφαλές claim/lease εργασίας, καταγραφή αιτήματος πριν από το HTTP, κατάσταση uncertain σε timeout, ανάκτηση/ταυτοποίηση μέσω IPHOST και επαληθευμένο contact_id. Καμία αυτόματη επανάληψη POST όταν η έκβαση είναι αβέβαιη.</p><p class="muted">Το παρόν εργαλείο δεν ανακτά επαφές από IPHOST, δεν κάνει matching, δεν δημιουργεί επαφές και δεν καταχωρίζει domain.</p></section></main></body></html>
