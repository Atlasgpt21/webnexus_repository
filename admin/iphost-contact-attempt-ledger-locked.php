<?php
declare(strict_types=1);
/** Local-only LIVE attempt preparation ledger. NO HTTP/registrar calls. */
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'");
function hl($x): string { return htmlspecialchars((string)$x,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
$order=filter_input(INPUT_GET,'order_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 20;
$item=filter_input(INPUT_GET,'item_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
$error='';$notice='';$record=null;$jobs=[];$ledger=[];$hash='';$eligible=false;
try {
 $sql="SELECT oi.id item_id,oi.reference,o.payment_status,s.registrant_confirmed,d.confirmed_at,d.draft_json FROM order_items oi JOIN orders o ON o.id=oi.order_id LEFT JOIN domain_registration_snapshots s ON s.order_item_id=oi.id LEFT JOIN iphost_contact_drafts d ON d.order_item_id=oi.id WHERE o.id=? AND oi.item_type='domain_registration'".($item?' AND oi.id=?':'')." ORDER BY oi.id LIMIT 1";
 $q=$pdo->prepare($sql);$q->execute($item?[$order,$item]:[$order]);$record=$q->fetch(PDO::FETCH_ASSOC);
 if(!$record)throw new RuntimeException('Δεν βρέθηκε domain item.');
 $item=(int)$record['item_id'];
 $draft=is_string($record['draft_json']??null)?json_decode($record['draft_json'],true):null;
 if(!is_array($draft))throw new RuntimeException('Δεν υπάρχει έγκυρο Contact Draft.');
 $countries=json_decode((string)@file_get_contents(__DIR__.'/../data/iphost-countries-reference.json'),true);if(!is_array($countries))$countries=[];
 $v=static fn(string $k):string=>is_string($draft[$k]??null)?trim($draft[$k]):'';
 $type=$v('type');$cc=strtoupper($v('country_code'));$tel=$v('telephone');$mob=$v('mobile');
 $payload=['type'=>(int)$type,'name'=>$v('name'),'int_name'=>$v('int_name'),'surname'=>$type==='1'?$v('surname'):'','int_surname'=>$type==='1'?$v('int_surname'):'','organization'=>$type==='2'?$v('organization'):'','int_organization'=>$type==='2'?$v('int_organization'):'','email'=>$v('email'),'address'=>$v('address'),'int_address'=>$v('int_address'),'city'=>$v('city'),'int_city'=>$v('int_city'),'province'=>$v('province'),'int_province'=>$v('int_province'),'postcode'=>$v('postcode'),'country_id'=>$countries[$cc]['id']??null,'telephones'=>$tel?[$tel]:[],'mobiles'=>$mob?[$mob]:[],'faxes'=>[],'tax_id'=>$v('tax_id'),'tax_office'=>$v('tax_office'),'occupation'=>$v('occupation')];
 $hash=hash('sha256',json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
 $q=$pdo->prepare("SELECT id FROM iphost_contact_dry_runs WHERE order_item_id=? AND payload_sha256=? AND result_status='simulated' AND issue_count=0 LIMIT 1");$q->execute([$item,$hash]);$dry=(bool)$q->fetchColumn();
 $q=$pdo->prepare("SELECT id,state AS status FROM iphost_contact_queue_locked WHERE order_item_id=? AND payload_sha256=? LIMIT 1");$q->execute([$item,$hash]);$job=$q->fetch(PDO::FETCH_ASSOC);
 $eligible=$record['payment_status']==='paid' && (int)$record['registrant_confirmed']===1 && !empty($record['confirmed_at']) && $dry && $job && $job['status']==='approved_locked';
 if($_SERVER['REQUEST_METHOD']==='POST'){
  if(!verify_csrf())throw new RuntimeException('Μη έγκυρο CSRF token.');
  if(!$eligible)throw new RuntimeException('Η εργασία δεν είναι εγκεκριμένη για το τρέχον fingerprint.');
  if(($_POST['action']??'')!=='prepare')throw new RuntimeException('Μη έγκυρη ενέργεια.');
  $q=$pdo->prepare("INSERT IGNORE INTO iphost_contact_attempt_ledger (order_item_id,queue_id,payload_sha256,status) VALUES (?,?,?,'prepared_locked')");
  $q->execute([$item,(int)$job['id'],$hash]);
  $notice=$q->rowCount()===1?'Δημιουργήθηκε τοπική εγγραφή προετοιμασίας. Καμία εντολή προς IPHOST.':'Υπάρχει ήδη εγγραφή για αυτό το fingerprint — δεν δημιουργήθηκε διπλή.';
 }
 $q=$pdo->prepare('SELECT id,queue_id,payload_sha256,status,created_at FROM iphost_contact_attempt_ledger WHERE order_item_id=? ORDER BY id DESC LIMIT 20');$q->execute([$item]);$ledger=$q->fetchAll(PDO::FETCH_ASSOC);
}catch(Throwable $ex){$error=$ex->getMessage();}
?>
<!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>IPHOST LIVE Attempt Ledger — Locked</title><style>
*{box-sizing:border-box}body{margin:0;background:#f0f4fc;color:#11294d;font:15px system-ui,Arial,sans-serif}.wrap{max-width:860px;margin:28px auto;padding:0 14px}.hero{background:linear-gradient(110deg,#0e2345,#1b58a9);color:white;border-radius:18px;padding:30px}.hero h1{margin:6px 0 12px;font-size:27px}.warning{display:inline-block;background:#ffeded;color:#aa2222;padding:8px 12px;border-radius:8px;font-weight:800}.card{background:white;border:1px solid #d9e5f5;border-radius:15px;padding:24px;margin-top:16px}.muted{color:#607593;font-size:13px}.good{color:#087b45;font-weight:700}.bad{color:#ad2525;font-weight:700}.btn{background:#245dd6;color:white;border:0;border-radius:7px;padding:10px 14px;font-weight:700;cursor:pointer}.btn:disabled{opacity:.5;cursor:not-allowed}input{padding:9px;border:1px solid #c8d5e9;border-radius:6px;max-width:130px}table{width:100%;border-collapse:collapse;font-size:13px}td,th{padding:11px 7px;border-bottom:1px solid #e0e9f5;text-align:left}a{color:#245dd6}.notice{color:#087b45}.error{color:#ad2525}code{overflow-wrap:anywhere}
</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><small>WEBNEXUS · IPHOST · LOCAL LEDGER</small><h1>LIVE Attempt Ledger — Locked Mode</h1><span class="warning">NO HTTP · NO POST /contact · NO DOMAIN REGISTRATION</span><p>Προετοιμασία και μοναδική καταγραφή ανά fingerprint. Δεν υπάρχει worker ή πραγματική εκτέλεση.</p></header>
<p><a href="iphost-contact-live-readiness-locked.php?order_id=<?=hl($order)?>">← LIVE Readiness</a> · <a href="iphost-contact-review-locked.php?order_id=<?=hl($order)?>">Contact Approval</a></p>
<section class="card"><form method="get"><label>Παραγγελία # <input type="number" name="order_id" min="1" value="<?=hl($order)?>"></label> <button class="btn" type="submit">Φόρτωση</button></form></section>
<?php if($error):?><section class="card error"><?=hl($error)?></section><?php endif;?>
<?php if($record):?><section class="card"><h2>Παραγγελία #<?=hl($order)?> · <?=hl($record['reference'])?></h2><p class="muted">Item #<?=hl($item)?> · Payment: <?=hl($record['payment_status'])?> · Queue: <?=hl($job['status']??'missing')?></p><p class="<?= $eligible?'good':'bad' ?>"><?= $eligible?'READY FOR LOCAL LEDGER PREPARATION':'BLOCKED — Απαιτείται εγκεκριμένη τοπική ουρά ίδιου fingerprint' ?></p><p class="muted">Fingerprint: <code><?=hl($hash)?></code></p><form method="post" action="?order_id=<?=hl($order)?>&amp;item_id=<?=hl($item)?>"><input type="hidden" name="csrf" value="<?=hl(csrf())?>"><input type="hidden" name="action" value="prepare"><button class="btn" type="submit" <?= $eligible?'':'disabled' ?>>Καταχώριση στο LIVE Ledger (LOCKED)</button></form><?php if($notice):?><p class="notice"><?=hl($notice)?></p><?php endif;?></section>
<section class="card"><h3>Ιστορικό μητρώου</h3><table><thead><tr><th>ID</th><th>Queue</th><th>Κατάσταση</th><th>Fingerprint</th><th>Ημερομηνία</th></tr></thead><tbody><?php foreach($ledger as $l):?><tr><td><?=hl($l['id'])?></td><td><?=hl($l['queue_id'])?></td><td><?=hl($l['status'])?></td><td><?=hl(substr($l['payload_sha256'],0,16))?>…</td><td><?=hl($l['created_at'])?></td></tr><?php endforeach;?></tbody></table><?php if(!$ledger):?><p class="muted">Δεν υπάρχουν εγγραφές ακόμη.</p><?php endif;?></section><?php endif;?>
<section class="card muted"><strong>Περιορισμός:</strong> Το ledger καταγράφει μόνο τοπική προετοιμασία. Δεν αποδεικνύει matching, δεν παρέχει LIVE authorization, δεν κάνει HTTP και δεν μεταβάλλει κατάσταση σε in_progress/succeeded/uncertain. Για πραγματική εκτέλεση απαιτείται ξεχωριστή υλοποίηση recovery και ρητή έγκριση.</section></main></body></html>
