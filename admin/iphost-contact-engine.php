<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require __DIR__.'/../includes/iphost-contact-engine.php';
require_auth();if(!admin()){http_response_code(403);exit('Forbidden');}
header('Cache-Control: no-store, private');header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'");
function ceh($s):string{return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
$order=filter_input(INPUT_GET,'order_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:20;
$message='';$error='';$rows=[];$events=[];
try {
 if($_SERVER['REQUEST_METHOD']==='POST'){
  if(!verify_csrf())throw new RuntimeException('Μη έγκυρο CSRF token.');
  if(($_POST['action']??'')!=='seed')throw new RuntimeException('Μη έγκυρη ενέργεια.');
  $id=filter_var($_POST['ledger_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$id)throw new RuntimeException('Μη έγκυρο Ledger ID.');
  $q=$pdo->prepare('SELECT COUNT(*) FROM iphost_contact_attempt_ledger l JOIN order_items oi ON oi.id=l.order_item_id WHERE l.id=? AND oi.order_id=?');$q->execute([$id,$order]);if(!(int)$q->fetchColumn())throw new RuntimeException('Ledger not in order');
  $message=wn_ce_seed($pdo,$id);
 }
 $q=$pdo->prepare("SELECT l.id ledger_id,oi.reference,l.payload_sha256,l.status ledger_state,j.id job_id,j.state job_state,j.attempts,j.contact_id,j.updated_at FROM iphost_contact_attempt_ledger l JOIN order_items oi ON oi.id=l.order_item_id LEFT JOIN iphost_contact_engine_jobs j ON j.ledger_id=l.id WHERE oi.order_id=? ORDER BY l.id DESC LIMIT 30");$q->execute([$order]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
 $q=$pdo->prepare("SELECT e.job_id,e.event,e.created_at FROM iphost_contact_engine_events e JOIN iphost_contact_engine_jobs j ON j.id=e.job_id JOIN order_items oi ON oi.id=j.order_item_id WHERE oi.order_id=? ORDER BY e.id DESC LIMIT 30");$q->execute([$order]);$events=$q->fetchAll(PDO::FETCH_ASSOC);
}catch(Throwable $e){$error='Αποτυχία: '.($e instanceof RuntimeException?$e->getMessage():'Ελέγξτε το SQL migration και τα logs.');}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus IPHOST Contact Engine</title><style>
*{box-sizing:border-box}body{background:#f0f4fc;color:#122b4d;font:14px system-ui,Arial;margin:0}.wrap{max-width:960px;margin:24px auto;padding:0 14px}.hero{background:linear-gradient(115deg,#102343,#1d58a8);color:#fff;padding:28px;border-radius:16px}.hero h1{margin:8px 0}.warn{display:inline-block;background:#ffe7e7;color:#a02020;font-weight:800;padding:9px;border-radius:7px}.card{background:#fff;border:1px solid #d9e5f5;border-radius:14px;padding:22px;margin-top:15px;overflow-x:auto}table{width:100%;border-collapse:collapse}th,td{padding:11px 8px;text-align:left;border-bottom:1px solid #e1eaf5}button{background:#245fd6;color:#fff;border:0;border-radius:6px;padding:9px 13px;cursor:pointer}input{padding:9px;border:1px solid #cbd7e9;border-radius:6px;width:95px}.ok{color:#087846}.bad{color:#b32626}.muted{color:#607595}code{overflow-wrap:anywhere}a{color:#225cc7}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><small>WEBNEXUS · IPHOST · CONTACT PROVISIONING</small><h1>Contact Engine — Controlled Simulation</h1><span class="warn">LIVE DISABLED · NO POST /contact · NO DOMAIN REGISTRATION</span><p>Ασφαλής ουρά, atomic claim, lease, audit και quarantine. Η εκτέλεση επιτρέπεται μόνο μέσω CLI simulation.</p></header>
<section class="card"><form method="get">Παραγγελία # <input type="number" name="order_id" min="1" value="<?=ceh($order)?>"> <button>Φόρτωση</button></form></section>
<?php if($message):?><section class="card ok"><?=ceh($message)?></section><?php endif;?><?php if($error):?><section class="card bad"><?=ceh($error)?></section><?php endif;?>
<section class="card"><h2>Ledger → Engine Jobs</h2><table><tr><th>Ledger</th><th>Domain</th><th>Ledger status</th><th>Job</th><th>State</th><th>Attempts</th><th>Ενέργεια</th></tr>
<?php foreach($rows as $r):?><tr><td><?=ceh($r['ledger_id'])?></td><td><?=ceh($r['reference'])?></td><td><?=ceh($r['ledger_state'])?></td><td><?=ceh($r['job_id']??'—')?></td><td><?=ceh($r['job_state']??'—')?></td><td><?=ceh($r['attempts']??0)?></td><td><?php if(!$r['job_id']):?><form method="post" action="?order_id=<?=(int)$order?>"><input type="hidden" name="csrf" value="<?=ceh(csrf())?>"><input type="hidden" name="action" value="seed"><input type="hidden" name="ledger_id" value="<?=ceh($r['ledger_id'])?>"><button>Προσθήκη (LOCKED)</button></form><?php else:?>—<?php endif;?></td></tr><?php endforeach;?></table><?php if(!$rows):?><p class="muted">Δεν υπάρχουν ledger εγγραφές.</p><?php endif;?></section>
<section class="card"><h2>Ιστορικό εκτέλεσης</h2><table><tr><th>Job</th><th>Event</th><th>Ημερομηνία</th></tr><?php foreach($events as $e):?><tr><td><?=ceh($e['job_id'])?></td><td><?=ceh($e['event'])?></td><td><?=ceh($e['created_at'])?></td></tr><?php endforeach;?></table></section>
<section class="card muted"><strong>Ασφάλεια:</strong> Κανένα LIVE endpoint δεν υπάρχει στο πακέτο. Τα expired leases οδηγούνται σε uncertain_locked χωρίς αυτόματη επανάληψη. Δεν αποθηκεύεται contact_id μέχρι να σχεδιαστεί και να εγκριθεί η πραγματική επαλήθευση από IPHOST. Μην προσθέσεις cron για πραγματική εκτέλεση.</section></main></body></html>
