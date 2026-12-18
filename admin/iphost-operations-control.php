<?php
declare(strict_types=1);
/** Unified read-only view. Never calls registrar, never writes SQL. */
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'");
function wnu_h($v): string {return htmlspecialchars((string)$v, ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
$orderId=filter_input(INPUT_GET,'order_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 20;
$items=[]; $errors=[];
try {
 $q=$pdo->prepare("SELECT oi.id item_id,oi.reference,o.payment_status,s.registrant_confirmed,d.confirmed_at FROM order_items oi JOIN orders o ON o.id=oi.order_id LEFT JOIN domain_registration_snapshots s ON s.order_item_id=oi.id LEFT JOIN iphost_contact_drafts d ON d.order_item_id=oi.id WHERE oi.order_id=? AND oi.item_type='domain_registration' ORDER BY oi.id");
 $q->execute([$orderId]); $items=$q->fetchAll(PDO::FETCH_ASSOC);
} catch(Throwable $e) {$errors[]='Αδυναμία ανάκτησης στοιχείων παραγγελίας.';}
function wnu_one(PDO $pdo,string $sql,int $id):array {
 try {$q=$pdo->prepare($sql);$q->execute([$id]);$r=$q->fetch(PDO::FETCH_ASSOC);return $r?:[];}
 catch(Throwable $e){return ['_error'=>'SCHEMA_UNAVAILABLE'];}
}
foreach($items as &$r) {
 $id=(int)$r['item_id'];
 $r['dry']=wnu_one($pdo,'SELECT result_status,issue_count,payload_sha256 FROM iphost_contact_dry_runs WHERE order_item_id=? ORDER BY id DESC LIMIT 1',$id);
 $r['queue']=wnu_one($pdo,'SELECT id,state,payload_sha256 FROM iphost_contact_queue_locked WHERE order_item_id=? ORDER BY id DESC LIMIT 1',$id);
 $r['ledger']=wnu_one($pdo,'SELECT id,status,payload_sha256 FROM iphost_contact_attempt_ledger WHERE order_item_id=? ORDER BY id DESC LIMIT 1',$id);
 $r['job']=wnu_one($pdo,'SELECT id,state,attempts,contact_id,payload_sha256 FROM iphost_contact_engine_jobs WHERE order_item_id=? ORDER BY id DESC LIMIT 1',$id);
 $hash=(string)($r['queue']['payload_sha256']??'');
 $r['local_ok']=$r['payment_status']==='paid' && (int)$r['registrant_confirmed']===1 && !empty($r['confirmed_at']) && ($r['dry']['result_status']??'')==='simulated' && (int)($r['dry']['issue_count']??-1)===0 && ($r['queue']['state']??'')==='approved_locked' && ($r['ledger']['status']??'')==='prepared_locked' && $hash!=='' && hash_equals($hash,(string)($r['ledger']['payload_sha256']??'')) && hash_equals($hash,(string)($r['job']['payload_sha256']??''));
}
unset($r);
$steps=[
 ['Πληρωμή production','Δεν τεκμηριώνεται μόνο από payment_status=paid'],
 ['IPHOST contact identity','Απαιτείται verified contact_id και ασφαλές matching'],
 ['Contact LIVE worker','Δεν έχει ενεργοποιηθεί πραγματικό POST /contact'],
 ['Ανεξάρτητη έγκριση αγοράς','Δεν υπάρχει ενεργοποίηση POST /domain'],
 ['Domain registration worker','Χρειάζεται idempotency, claim/lease, uncertain recovery'],
 ['IPHOST Order ID','Να προέρχεται από πραγματική απάντηση IPHOST'],
 ['Παρακολούθηση order/domain','Χρειάζεται τεκμηριωμένη ερμηνεία απαντήσεων API'],
 ['Ανανεώσεις και λήξεις','Χρειάζονται συγχρονισμός, ειδοποιήσεις και έλεγχος χρεώσεων']
];
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · IPHOST Control Center</title><style>
*{box-sizing:border-box}body{margin:0;background:#f0f4fc;color:#152c50;font:14px system-ui,Arial}.wrap{max-width:1050px;margin:25px auto;padding:0 15px}.hero{padding:29px;border-radius:17px;background:linear-gradient(110deg,#102445,#205cb0);color:#fff}.hero h1{margin:9px 0}.lock{display:inline-block;background:#ffe6e6;color:#a92121;font-weight:800;padding:9px 12px;border-radius:8px}.card{background:#fff;border:1px solid #dce6f5;border-radius:14px;padding:23px;margin-top:15px;overflow-x:auto}.card h2{margin-top:0}input{padding:10px;border:1px solid #c6d4e8;border-radius:8px;width:105px}button{padding:11px 15px;background:#235ed3;color:white;border:0;border-radius:8px;font-weight:700;cursor:pointer}table{width:100%;border-collapse:collapse;min-width:650px}th,td{padding:12px 9px;border-bottom:1px solid #e5ecf7;text-align:left}th{font-size:12px;color:#617797}.ok{color:#087b4a;font-weight:700}.bad{color:#b52222;font-weight:700}.muted{color:#627899}.links{display:flex;gap:8px;flex-wrap:wrap}.links a{background:#eaf1ff;color:#1f59c2;text-decoration:none;padding:9px 12px;border-radius:8px}code{overflow-wrap:anywhere}a{color:#1d5fc8}p{line-height:1.6}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><small>WEBNEXUS · IPHOST · INTEGRATION CONTROL</small><h1>Domain Operations — Control Center</h1><span class="lock">READ ONLY · NO HTTP · NO SQL WRITES · NO REGISTRATION</span><p>Ενοποιημένη εικόνα της τοπικής προετοιμασίας και των βημάτων που εκκρεμούν για πραγματικές αγορές και LIVE monitoring.</p></header>
<section class="card"><form method="get">Παραγγελία WebNexus # <input name="order_id" type="number" min="1" value="<?=wnu_h($orderId)?>"> <button>Φόρτωση</button></form></section>
<?php foreach($errors as $e):?><section class="card bad"><?=wnu_h($e)?></section><?php endforeach;?>
<?php foreach($items as $r):?><section class="card"><h2>#<?=wnu_h($orderId)?> · <?=wnu_h($r['reference'])?></h2><p>Item #<?=wnu_h($r['item_id'])?> · Τοπικός έλεγχος: <span class="<?= $r['local_ok']?'ok':'bad' ?>"><?= $r['local_ok']?'PASS (LOCKED)':'REVIEW REQUIRED' ?></span></p><table><tr><th>Στάδιο</th><th>Κατάσταση</th><th>Σημασία</th></tr>
<tr><td>Πληρωμή</td><td><?=wnu_h($r['payment_status'])?></td><td>Δεν αποδεικνύει production settlement</td></tr>
<tr><td>Registrant</td><td><?=((int)$r['registrant_confirmed']===1)?'confirmed':'not confirmed'?></td><td>Τοπική επιβεβαίωση</td></tr>
<tr><td>Contact Draft</td><td><?=!empty($r['confirmed_at'])?'confirmed':'missing'?></td><td>Δεν είναι IPHOST contact</td></tr>
<tr><td>Dry Run</td><td><?=wnu_h($r['dry']['result_status']??'missing')?> · issues <?=wnu_h($r['dry']['issue_count']??'—')?></td><td>Τοπική προσομοίωση</td></tr>
<tr><td>Contact Queue</td><td><?=wnu_h($r['queue']['state']??'missing')?></td><td>Εσωτερική έγκριση</td></tr>
<tr><td>Attempt Ledger</td><td><?=wnu_h($r['ledger']['status']??'missing')?></td><td>Ασφαλής τοπική προετοιμασία</td></tr>
<tr><td>Engine Job</td><td><?=wnu_h($r['job']['state']??'missing')?></td><td>Simulation μόνο</td></tr>
<tr><td>IPHOST Contact</td><td class="bad">NOT VERIFIED</td><td>Δεν χρησιμοποιείται τοπικό ID ως contact_id</td></tr>
<tr><td>IPHOST Domain Registration</td><td class="bad">DISABLED</td><td>Καμία πραγματική αγορά</td></tr>
<tr><td>IPHOST Order Monitoring</td><td class="bad">NOT CONNECTED</td><td>Απαιτείται πραγματικό IPHOST Order ID</td></tr></table></section><?php endforeach;?>
<?php if(!$items && !$errors):?><section class="card">Δεν βρέθηκε domain registration για αυτή την παραγγελία.</section><?php endif;?>
<section class="card"><h2>Εργαλεία Portal</h2><div class="links"><a href="iphost-contact-draft.php?order_id=<?=$orderId?>">Contact Draft</a><a href="iphost-contact-engine.php?order_id=<?=$orderId?>">Contact Engine</a><a href="iphost-contact-attempt-ledger-locked.php?order_id=<?=$orderId?>">Attempt Ledger</a><a href="iphost-contact-live-readiness-locked.php?order_id=<?=$orderId?>">LIVE Readiness</a><a href="iphost-live-locked.php?order_id=<?=$orderId?>">Registration Preview</a><a href="iphost-order-live-diagnostic.php">IPHOST Order GET Diagnostic</a></div></section>
<section class="card"><h2>Εκκρεμότητες πριν από LIVE</h2><table><tr><th>Εργασία</th><th>Κατάσταση</th><th>Απαίτηση</th></tr><?php foreach($steps as $s):?><tr><td><?=wnu_h($s[0])?></td><td class="bad">PENDING</td><td><?=wnu_h($s[1])?></td></tr><?php endforeach;?></table><p class="muted">Η ένδειξη PENDING είναι σκόπιμα συντηρητική. Δεν συνεπάγεται ότι μια υπηρεσία δεν υπάρχει αλλού, αλλά ότι δεν τεκμηριώνεται πλήρης παραγωγική διαδρομή από τα αρχεία που ελέγχθηκαν.</p></section></main></body></html>
