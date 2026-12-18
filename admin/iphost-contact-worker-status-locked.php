<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
function hworker($v): string {return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
$order=filter_input(INPUT_GET,'order_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 20;
$error='';$rows=[];$schema=false;
try {
 $schema=(bool)$pdo->query("SHOW TABLES LIKE 'iphost_contact_worker_attempts'")->fetchColumn();
 $q=$pdo->prepare("SELECT l.id,l.status,l.payload_sha256,l.created_at,
 q.state AS queue_state,o.payment_status,oi.reference,
 (q.payload_sha256=l.payload_sha256) AS fingerprint_matches
 FROM iphost_contact_attempt_ledger l
 JOIN iphost_contact_queue_locked q ON q.id=l.queue_id AND q.order_item_id=l.order_item_id
 JOIN order_items oi ON oi.id=l.order_item_id
 JOIN orders o ON o.id=oi.order_id
 WHERE o.id=? ORDER BY l.id DESC LIMIT 30");
 $q->execute([$order]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
} catch(Throwable $ex){$error='Αδυναμία ανάγνωσης κατάστασης. Ελέγξτε το schema και τα logs.';}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>IPHOST Worker — Locked Foundation</title><style>
*{box-sizing:border-box}body{background:#f0f4fc;color:#11294d;font:15px system-ui,Arial;margin:0}.wrap{max-width:850px;margin:25px auto;padding:0 15px}.hero{background:linear-gradient(110deg,#102344,#205caa);color:white;padding:28px;border-radius:16px}.hero h1{margin:8px 0}.warning{background:#ffeded;color:#a31e1e;display:inline-block;padding:8px;border-radius:6px;font-weight:800}.card{background:white;border:1px solid #d9e5f5;border-radius:14px;margin-top:16px;padding:22px}table{border-collapse:collapse;width:100%}td,th{text-align:left;border-bottom:1px solid #e0e8f5;padding:11px 6px}input{padding:9px;border:1px solid #ccd8e9;border-radius:5px;width:100px}button{background:#245dd6;color:white;border:0;border-radius:6px;padding:10px 14px}.ok{color:#087b45;font-weight:700}.bad{color:#b31f24;font-weight:700}.muted{color:#607593;font-size:13px}code{overflow-wrap:anywhere}
</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><div class="hero"><small>WEBNEXUS · IPHOST · WORKER FOUNDATION</small><h1>Contact Worker — Locked Foundation</h1><span class="warning">NO HTTP · NO POST /contact · NO DOMAIN REGISTRATION</span><p>Έλεγχος δομής και προετοιμασμένων εργασιών. Καμία εκτέλεση.</p></div>
<section class="card"><form method="get">Παραγγελία # <input type="number" name="order_id" min="1" value="<?=hworker($order)?>"> <button>Φόρτωση</button></form></section>
<section class="card"><h2>Κατάσταση υποδομής</h2><p>Πίνακας worker attempts: <strong class="<?=$schema?'ok':'bad'?>"><?=$schema?'AVAILABLE':'MISSING — εκτέλεσε πρώτα το SQL migration'?></strong></p><p>LIVE execution: <strong class="bad">DISABLED</strong></p><p class="muted">Ο CLI worker διαβάζει μόνο το ledger και δεν αλλάζει καταστάσεις.</p></section>
<section class="card"><h2>Τοπικές εγγραφές</h2><?php if($error):?><p class="bad"><?=hworker($error)?></p><?php endif;?><table><tr><th>Ledger</th><th>Domain</th><th>Queue</th><th>Fingerprint</th><th>Preflight</th></tr>
<?php foreach($rows as $r):$pass=$r['status']==='prepared_locked' && $r['queue_state']==='approved_locked' && $r['payment_status']==='paid' && (int)$r['fingerprint_matches']===1;?><tr><td><?=hworker($r['id'])?></td><td><?=hworker($r['reference'])?></td><td><?=hworker($r['queue_state'])?></td><td><code><?=hworker(substr($r['payload_sha256'],0,14))?>…</code></td><td class="<?=$pass?'ok':'bad'?>"><?=$pass?'PASS':'BLOCKED'?></td></tr><?php endforeach;?></table><?php if(!$rows):?><p class="muted">Δεν υπάρχουν εγγραφές.</p><?php endif;?></section>
<section class="card muted">Δεν γίνεται ανάληψη εργασίας, κλήση API, δημιουργία επαφής ή domain. Το schema δεν παρέχει από μόνο του προστασία έναντι αβέβαιων αποτελεσμάτων· απαιτείται ξεχωριστός σχεδιασμός claim/lease, recovery και ρητή ενεργοποίηση πριν από οποιοδήποτε LIVE αίτημα.</section></main></body></html>
