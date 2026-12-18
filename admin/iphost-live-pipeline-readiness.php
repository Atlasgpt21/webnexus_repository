<?php
declare(strict_types=1);
/** WebNexus IPHOST: strictly read-only pipeline report. No HTTP and no SQL mutations. */
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'");
function wh($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
$orderId=filter_input(INPUT_GET,'order_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 20;
$items=[];$warnings=[];
try {
 $q=$pdo->prepare("SELECT oi.id,oi.reference,o.payment_status,s.registrant_confirmed,d.confirmed_at FROM order_items oi JOIN orders o ON o.id=oi.order_id LEFT JOIN domain_registration_snapshots s ON s.order_item_id=oi.id LEFT JOIN iphost_contact_drafts d ON d.order_item_id=oi.id WHERE oi.order_id=? AND oi.item_type='domain_registration' ORDER BY oi.id");
 $q->execute([$orderId]); $items=$q->fetchAll(PDO::FETCH_ASSOC);
} catch(Throwable $e) { $warnings[]='Δεν ήταν δυνατή η ανάκτηση της παραγγελίας. Ελέγξτε τη δομή της βάσης.'; }
function wh_lookup(PDO $pdo,string $sql,int $id): ?array {
 try { $q=$pdo->prepare($sql);$q->execute([$id]);$v=$q->fetch(PDO::FETCH_ASSOC);return $v?:null; }
 catch(Throwable $e){ return ['_unavailable'=>true]; }
}
foreach($items as &$r){
 $id=(int)$r['id'];
 $r['queue']=wh_lookup($pdo,'SELECT id,state,payload_sha256 FROM iphost_contact_queue_locked WHERE order_item_id=? ORDER BY id DESC LIMIT 1',$id);
 $r['ledger']=wh_lookup($pdo,'SELECT id,status,payload_sha256 FROM iphost_contact_attempt_ledger WHERE order_item_id=? ORDER BY id DESC LIMIT 1',$id);
 $r['job']=wh_lookup($pdo,'SELECT id,state,attempts,contact_id,payload_sha256 FROM iphost_contact_engine_jobs WHERE order_item_id=? ORDER BY id DESC LIMIT 1',$id);
 $r['dry']=wh_lookup($pdo,'SELECT id,result_status,issue_count,payload_sha256 FROM iphost_contact_dry_runs WHERE order_item_id=? ORDER BY id DESC LIMIT 1',$id);
 $r['provider_order']='NOT_SUBMITTED';
 $r['contact_verified']=false;
 $r['ready']=($r['payment_status']==='paid' && (int)$r['registrant_confirmed']===1 && !empty($r['confirmed_at']) && is_array($r['queue']) && ($r['queue']['state']??'')==='approved_locked' && is_array($r['ledger']) && ($r['ledger']['status']??'')==='prepared_locked' && is_array($r['job']) && in_array(($r['job']['state']??''),['queued_locked','simulated_locked'],true) && !empty($r['queue']['payload_sha256']) && hash_equals((string)$r['queue']['payload_sha256'],(string)($r['ledger']['payload_sha256']??'')) && hash_equals((string)$r['queue']['payload_sha256'],(string)($r['job']['payload_sha256']??'')));
}
unset($r);
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · IPHOST LIVE Pipeline</title><style>*{box-sizing:border-box}body{margin:0;background:#f0f4fc;color:#132b4d;font:14px system-ui,Arial}.wrap{max-width:980px;margin:25px auto;padding:0 16px}.hero{background:linear-gradient(115deg,#102444,#205eaf);color:white;border-radius:18px;padding:28px}.hero h1{margin:8px 0}.warn{display:inline-block;padding:8px 11px;background:#ffe8e8;color:#a52020;border-radius:8px;font-weight:800}.card{background:#fff;border:1px solid #dce6f5;border-radius:14px;padding:22px;margin-top:15px;overflow-x:auto}input{padding:9px;border:1px solid #bfcde0;border-radius:7px;width:100px}button{padding:10px 14px;background:#225ed5;color:white;border:0;border-radius:8px}table{width:100%;border-collapse:collapse;min-width:630px}th,td{padding:12px 9px;text-align:left;border-bottom:1px solid #e4ebf6}th{font-size:12px;color:#607392}a{color:#245fca}.ok{color:#087846;font-weight:700}.bad{color:#b52a2a;font-weight:700}.muted{color:#637b9c}.grid{display:flex;gap:8px;flex-wrap:wrap}.grid a{padding:9px;background:#eef4ff;border-radius:8px;text-decoration:none;font-size:12px}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><small>WEBNEXUS · IPHOST · INTEGRATION ROADMAP</small><h1>LIVE Domain Pipeline — Read-Only</h1><span class="warn">NO POST /contact · NO POST /domain · NO DB WRITES</span><p>Ενιαίος έλεγχος της διαδρομής WebNexus → Contact → Registration → IPHOST Order → Monitoring. Δεν πραγματοποιούνται κλήσεις API.</p></header><section class="card"><form method="get">Παραγγελία WebNexus # <input type="number" name="order_id" min="1" value="<?=wh($orderId)?>"> <button type="submit">Φόρτωση</button></form></section><?php foreach($warnings as $w):?><section class="card bad"><?=wh($w)?></section><?php endforeach;?><?php foreach($items as $r):?><section class="card"><h2>Παραγγελία #<?=wh($orderId)?> · <?=wh($r['reference'])?></h2><p class="muted">Item #<?=wh($r['id'])?> · Τοπική ετοιμότητα: <strong class="<?= $r['ready']?'ok':'bad' ?>"><?= $r['ready']?'CHECKS PASS (LOCKED)':'INCOMPLETE / REVIEW' ?></strong></p><table><thead><tr><th>Βήμα</th><th>Κατάσταση</th><th>Ερμηνεία</th></tr></thead><tbody>
<tr><td>Πληρωμή</td><td><?=wh($r['payment_status'])?></td><td>Το paid στη βάση δεν αποδεικνύει από μόνο του production settlement.</td></tr>
<tr><td>Registrant snapshot</td><td><?=((int)$r['registrant_confirmed']===1)?'confirmed':'unconfirmed'?></td><td>Απαιτείται επιβεβαίωση πραγματικής ταυτότητας.</td></tr>
<tr><td>Contact draft</td><td><?=!empty($r['confirmed_at'])?'confirmed':'missing'?></td><td>Τοπικό προσχέδιο, όχι επαφή IPHOST.</td></tr>
<tr><td>Dry run</td><td><?=wh($r['dry']['result_status']??'missing')?></td><td>Issues: <?=wh($r['dry']['issue_count']??'—')?></td></tr>
<tr><td>Contact queue</td><td><?=wh($r['queue']['state']??'missing')?></td><td>Τοπική έγκριση.</td></tr>
<tr><td>Attempt ledger</td><td><?=wh($r['ledger']['status']??'missing')?></td><td>Τοπική προετοιμασία.</td></tr>
<tr><td>Contact engine</td><td><?=wh($r['job']['state']??'missing')?></td><td>Job #<?=wh($r['job']['id']??'—')?> · Δεν σημαίνει δημιουργία επαφής.</td></tr>
<tr><td>IPHOST contact</td><td class="bad">NOT VERIFIED</td><td>Δεν επιτρέπεται η χρήση τοπικού ID ως contact_id.</td></tr>
<tr><td>POST /domain</td><td class="bad">DISABLED</td><td>Δεν έχει υποβληθεί καταχώριση.</td></tr>
<tr><td>IPHOST Order ID</td><td class="bad">NOT AVAILABLE</td><td>Δεν είναι το WebNexus Order #<?=wh($orderId)?>.</td></tr>
<tr><td>LIVE monitoring</td><td class="bad">PENDING</td><td>Απαιτείται πραγματικό IPHOST Order ID και επιβεβαιωμένο response contract.</td></tr>
</tbody></table><h3>Υπάρχοντα εργαλεία</h3><div class="grid"><a href="iphost-contact-draft.php?order_id=<?=wh($orderId)?>">Contact Draft</a><a href="iphost-contact-engine.php?order_id=<?=wh($orderId)?>">Contact Engine</a><a href="iphost-contact-attempt-ledger-locked.php?order_id=<?=wh($orderId)?>">Ledger</a><a href="iphost-live-locked.php?order_id=<?=wh($orderId)?>">Registration Preview</a></div></section><?php endforeach;?><?php if(!$items && !$warnings):?><section class="card">Δεν βρέθηκε domain registration σε αυτή την παραγγελία.</section><?php endif;?><section class="card"><h3>Απαραίτητα πριν από LIVE</h3><p>Επιβεβαίωση IPHOST contact identity και contact_id, ασφαλής worker με recovery, ανεξάρτητη εξουσιοδότηση πραγματικής αγοράς, επιβεβαίωση πληρωμής production, υποβολή POST /domain μόνο κατόπιν έγκρισης, ανάκτηση IPHOST Order ID και επαλήθευση τελικής κατάστασης. Καμία από αυτές τις ενέργειες δεν υλοποιείται από την παρούσα σελίδα.</p></section></main></body></html>
