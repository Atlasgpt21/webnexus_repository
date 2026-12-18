<?php
declare(strict_types=1);
/** IPHOST order reference binding and audit-only polling. No provider POST, no cron. */
require __DIR__.'/../includes/bootstrap.php';
require_auth(); if(!admin()){http_response_code(403);exit('Forbidden');}
require_once __DIR__.'/../includes/iphost-order-monitor.php';
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'");
function wnos_h($x):string{return htmlspecialchars((string)$x,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
$order=filter_input(INPUT_GET,'order_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:20;
$msg='';$err='';$items=[];$history=[];
try{
 $q=$pdo->prepare("SELECT oi.id,oi.reference,oi.item_type,o.payment_status FROM order_items oi JOIN orders o ON o.id=oi.order_id WHERE oi.order_id=? AND oi.item_type='domain_registration' ORDER BY oi.id");
 $q->execute([$order]);$items=$q->fetchAll(PDO::FETCH_ASSOC);
 if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
  if(!verify_csrf())throw new RuntimeException('Μη έγκυρο CSRF token.');
  $item=filter_var($_POST['item_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$item || !in_array($item,array_map(static fn($r)=>(int)$r['id'],$items),true))throw new RuntimeException('Το domain δεν ανήκει στην παραγγελία.');
  $action=(string)($_POST['action']??'');
  if($action==='attach'){
   $providerId=trim((string)($_POST['provider_order_id']??''));
   if(!preg_match('/^[0-9]{1,32}$/D',$providerId))throw new RuntimeException('Το IPHOST Order ID πρέπει να είναι αριθμητικό.');
   // Binding must be explicitly confirmed from IPHOST records, not guessed from a WebNexus ID.
   if(($_POST['verified_source']??'')!=='1')throw new RuntimeException('Απαιτείται επιβεβαίωση της πηγής του IPHOST Order ID.');
   // A provider order must never be attached to two different WebNexus items.
   // MySQL advisory lock serializes concurrent administrator submissions.
   $lockName='wn_iphost_bind_'.hash('sha256',$providerId);
   $lockStmt=$pdo->prepare('SELECT GET_LOCK(?, 5)');
   $lockStmt->execute([$lockName]);
   if((int)$lockStmt->fetchColumn()!==1)throw new RuntimeException('Δεν αποκτήθηκε κλείδωμα αντιστοίχισης IPHOST. Δοκιμάστε αργότερα.');
   try {
   $pdo->beginTransaction();
   $dupe=$pdo->prepare('SELECT order_id,order_item_id FROM iphost_order_tracking WHERE provider_order_id=? AND order_item_id<>? LIMIT 1 FOR UPDATE');
   $dupe->execute([$providerId,$item]);
   if($dupe->fetch(PDO::FETCH_ASSOC))throw new RuntimeException('Το IPHOST Order ID είναι ήδη συνδεδεμένο με διαφορετικό domain. Απαιτείται χειροκίνητη διερεύνηση.');
   $q=$pdo->prepare('SELECT provider_order_id FROM iphost_order_tracking WHERE order_item_id=? FOR UPDATE');$q->execute([$item]);$old=$q->fetchColumn();
   if($old!==false && (string)$old!==$providerId)throw new RuntimeException('Υπάρχει διαφορετικό IPHOST Order ID. Δεν επιτρέπεται αντικατάσταση χωρίς χειροκίνητη διερεύνηση.');
   $q=$pdo->prepare("INSERT INTO iphost_order_tracking(order_id,order_item_id,provider_order_id,last_state) VALUES(?,?,?,'verification_pending') ON DUPLICATE KEY UPDATE updated_at=updated_at");
   $q->execute([$order,$item,$providerId]);
   // Operator attestation is NOT provider verification. Keep verified_at NULL until independently correlated provider evidence exists.
   // No provider registration status is inferred from a manually entered ID.
   $pdo->commit();$msg='Η αναφορά IPHOST συνδέθηκε ως ΜΗ ΕΠΑΛΗΘΕΥΜΕΝΗ. Δεν πραγματοποιήθηκε αγορά.';
   } finally {
     if($pdo->inTransaction())$pdo->rollBack();
     $release=$pdo->prepare('SELECT RELEASE_LOCK(?)');$release->execute([$lockName]);
   }
  }elseif($action==='detach'){
   $pdo->beginTransaction();
   $q=$pdo->prepare('SELECT provider_order_id FROM iphost_order_tracking WHERE order_id=? AND order_item_id=? FOR UPDATE');
   $q->execute([$order,$item]);$old=$q->fetchColumn();
   if($old===false)throw new RuntimeException('Δεν υπάρχει συνδεδεμένο IPHOST ID.');
   $confirm=(string)($_POST['confirm_provider_id']??'');
   if(!hash_equals((string)$old,$confirm))throw new RuntimeException('Το ID επιβεβαίωσης δεν συμφωνεί.');
   // Do not erase an association with uncertain provider outcome: a later retry could double-register.
   $q=$pdo->prepare('SELECT last_state,last_http_status FROM iphost_order_tracking WHERE order_id=? AND order_item_id=? FOR UPDATE');
   $q->execute([$order,$item]);$existing=$q->fetch(PDO::FETCH_ASSOC);
   if($existing && !in_array((string)$existing['last_state'],['verification_pending','rejected','failed'],true)) throw new RuntimeException('Δεν επιτρέπεται αποσύνδεση: η κατάσταση απαιτεί διερεύνηση.');
   $q=$pdo->prepare('INSERT INTO iphost_order_binding_audit(order_id,order_item_id,provider_order_id,action,actor_id) VALUES(?,?,?,?,?)');
   $q->execute([$order,$item,$old,'detached',isset($_SESSION['uid'])?(int)$_SESSION['uid']:null]);
   $q=$pdo->prepare('DELETE FROM iphost_order_tracking WHERE order_id=? AND order_item_id=? AND provider_order_id=?');
   $q->execute([$order,$item,$old]);
   $pdo->commit();$msg='Η λανθασμένη αντιστοίχιση αφαιρέθηκε. Το ιστορικό ελέγχων διατηρήθηκε.';
  }elseif($action==='poll'){
   $q=$pdo->prepare('SELECT provider_order_id FROM iphost_order_tracking WHERE order_id=? AND order_item_id=?');$q->execute([$order,$item]);$providerId=$q->fetchColumn();
   if($providerId===false)throw new RuntimeException('Πρέπει πρώτα να συνδεθεί πραγματικό IPHOST Order ID.');
   $r=wn_iphost_order_probe($pdo,(string)$providerId);
   $q=$pdo->prepare("UPDATE iphost_order_tracking SET last_checked_at=NOW(),last_http_status=?,last_state='verification_pending',last_reason=?,updated_at=NOW() WHERE order_id=? AND order_item_id=? AND provider_order_id=?");
   $q->execute([(int)$r['http_status'],(string)$r['reason'],$order,$item,$providerId]);
   $q=$pdo->prepare('INSERT INTO iphost_order_check_history(order_id,order_item_id,provider_order_id,http_status,provider_success,reason,response_bytes,field_names_json) VALUES(?,?,?,?,?,?,?,?)');
   $q->execute([$order,$item,$providerId,(int)$r['http_status'],$r['provider_success']===null?null:($r['provider_success']?1:0),(string)$r['reason'],(int)$r['response_bytes'],json_encode($r['fields'],JSON_THROW_ON_ERROR)]);
   $msg='Ο έλεγχος ολοκληρώθηκε. Η κατοχύρωση παραμένει σε αναμονή επαλήθευσης.';
  }else throw new RuntimeException('Άγνωστη ενέργεια.');
 }
 $q=$pdo->prepare('SELECT t.*,oi.reference FROM iphost_order_tracking t JOIN order_items oi ON oi.id=t.order_item_id WHERE t.order_id=? ORDER BY t.id');$q->execute([$order]);$tracking=$q->fetchAll(PDO::FETCH_ASSOC);
 $q=$pdo->prepare('SELECT h.*,oi.reference FROM iphost_order_check_history h JOIN order_items oi ON oi.id=h.order_item_id WHERE h.order_id=? ORDER BY h.id DESC LIMIT 40');$q->execute([$order]);$history=$q->fetchAll(PDO::FETCH_ASSOC);
}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();$err=$e instanceof RuntimeException?$e->getMessage():'Σφάλμα αποθήκευσης ή απουσία SQL migration. Ελέγξτε τα server logs.';}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · IPHOST Order Sync</title><style>*{box-sizing:border-box}body{font:14px system-ui,Arial;background:#f0f4fb;color:#142847;margin:0}.wrap{max-width:1080px;margin:25px auto;padding:0 15px}.hero{background:linear-gradient(110deg,#102541,#245daf);color:white;padding:28px;border-radius:15px}.card{background:white;border:1px solid #dce6f3;border-radius:12px;padding:22px;margin-top:16px;overflow:auto}table{width:100%;border-collapse:collapse}td,th{padding:10px;text-align:left;border-bottom:1px solid #e1e9f3}input{padding:9px;border:1px solid #bfcfe5;border-radius:6px;max-width:100%}button{padding:10px 14px;background:#245cc4;border:0;border-radius:6px;color:white;cursor:pointer}a{color:#245cc4}.warning{background:#ffedcc;color:#7c4b00;display:inline-block;padding:8px 12px;border-radius:7px;font-weight:700}.error{color:#a12020}.ok{color:#0a7050}.small{color:#586e8c;font-size:12px}form{margin:6px 0}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><small>WEBNEXUS · IPHOST</small><h1>Domain Order Sync</h1><span class="warning">PROVIDER GET ONLY · PURCHASE DISABLED</span><p>Σύνδεση πραγματικού IPHOST Order ID με συγκεκριμένο domain και αποθήκευση ιστορικού ελέγχων. Κανένα POST προς IPHOST.</p></header><section class="card"><a href="/admin/orders.php">← Παραγγελίες</a><form method="get">WebNexus Order # <input type="number" min="1" name="order_id" value="<?=wnos_h($order)?>" required> <button>Φόρτωση</button></form></section><?php if($msg):?><section class="card ok"><?=wnos_h($msg)?></section><?php endif;?><?php if($err):?><section class="card error"><?=wnos_h($err)?></section><?php endif;?><section class="card"><h2>Domains της παραγγελίας #<?=wnos_h($order)?></h2><?php if(!$items):?><p>Δεν βρέθηκαν domains προς καταχώριση.</p><?php endif;?><?php foreach($items as $it): $bound=null;foreach(($tracking??[]) as $t){if((int)$t['order_item_id']===(int)$it['id']){$bound=$t;break;}} ?><h3><?=wnos_h($it['reference'])?> <span class="small">(item #<?=wnos_h($it['id'])?>, payment: <?=wnos_h($it['payment_status'])?>)</span></h3><?php if(!$bound):?><form method="post" action="?order_id=<?=(int)$order?>"><input type="hidden" name="csrf" value="<?=wnos_h(csrf())?>"><input type="hidden" name="action" value="attach"><input type="hidden" name="item_id" value="<?=(int)$it['id']?>"><label>Πραγματικό IPHOST Order ID <input name="provider_order_id" inputmode="numeric" pattern="[0-9]+" maxlength="32" required></label><p><label><input type="checkbox" name="verified_source" value="1" required> Επιβεβαίωσα ότι το ID ανήκει σε αυτή την παραγγελία από στοιχεία της IPHOST</label></p><button>Σύνδεση ID (χωρίς αγορά)</button></form><?php else:?><p>IPHOST ID: <strong><?=wnos_h($bound['provider_order_id'])?></strong> · <span class="warning">Αναμονή επαλήθευσης</span> · Τελευταίος έλεγχος: <?=wnos_h($bound['last_checked_at']??'—')?> · <?=wnos_h($bound['last_reason']??'—')?></p><form method="post" action="?order_id=<?=(int)$order?>"><input type="hidden" name="csrf" value="<?=wnos_h(csrf())?>"><input type="hidden" name="action" value="poll"><input type="hidden" name="item_id" value="<?=(int)$it['id']?>"><button>Έλεγχος IPHOST (GET)</button></form><details><summary>Αποσύνδεση λανθασμένου IPHOST ID</summary><p class="small">Το ιστορικό διατηρείται. Η αποσύνδεση δεν ακυρώνει καμία παραγγελία στην IPHOST.</p><form method="post" action="?order_id=<?=(int)$order?>"><input type="hidden" name="csrf" value="<?=wnos_h(csrf())?>"><input type="hidden" name="action" value="detach"><input type="hidden" name="item_id" value="<?=(int)$it['id']?>"><label>Πληκτρολόγησε το IPHOST ID για επιβεβαίωση <input name="confirm_provider_id" required pattern="[0-9]+" autocomplete="off"></label> <button>Αποσύνδεση ID</button></form></details><?php endif;?><hr><?php endforeach;?></section><section class="card"><h2>Ιστορικό ελέγχων</h2><table><thead><tr><th>Ημερομηνία</th><th>Domain</th><th>IPHOST ID</th><th>HTTP</th><th>success</th><th>Αιτία</th></tr></thead><tbody><?php foreach($history as $h):?><tr><td><?=wnos_h($h['created_at'])?></td><td><?=wnos_h($h['reference'])?></td><td><?=wnos_h($h['provider_order_id'])?></td><td><?=wnos_h($h['http_status'])?></td><td><?=wnos_h($h['provider_success']===null?'unknown':((int)$h['provider_success']===1?'true':'false'))?></td><td><?=wnos_h($h['reason'])?></td></tr><?php endforeach;?></tbody></table><?php if(!$history):?><p>Δεν υπάρχουν έλεγχοι.</p><?php endif;?></section><section class="card small">Οι καταστάσεις παραμένουν verification_pending ανεξάρτητα από HTTP 200 ή success:true. Δεν μεταβάλλονται orders, domains ή πληρωμές. Το ID της τεκμηρίωσης δεν πρέπει να συνδεθεί με πραγματική παραγγελία.</section></main></body></html>
