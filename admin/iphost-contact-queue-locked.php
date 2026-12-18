<?php
declare(strict_types=1);
/** Admin-only LOCAL contact queue staging. No registrar calls, no live approval or processing. */
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'");
function escq($v): string { return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
$order=filter_input(INPUT_GET,'order_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 20;
$item=filter_input(INPUT_GET,'item_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
$error='';$notice='';$record=null;$runs=[];$jobs=[];$ready=false;$hash='';
try {
 $sql="SELECT oi.id AS item_id, oi.reference, o.payment_status, s.registrant_confirmed, d.draft_json, d.confirmed_at FROM order_items oi JOIN orders o ON o.id=oi.order_id LEFT JOIN domain_registration_snapshots s ON s.order_item_id=oi.id LEFT JOIN iphost_contact_drafts d ON d.order_item_id=oi.id WHERE o.id=? AND oi.item_type='domain_registration'".($item?' AND oi.id=?':'')." ORDER BY oi.id LIMIT 1";
 $q=$pdo->prepare($sql);$q->execute($item?[$order,$item]:[$order]);$record=$q->fetch(PDO::FETCH_ASSOC);
 if (!$record) throw new RuntimeException('Δεν βρέθηκε domain item.');
 $item=(int)$record['item_id'];
 if (!$record['confirmed_at'] || !is_string($record['draft_json'])) throw new RuntimeException('Δεν υπάρχει επιβεβαιωμένο Contact Draft.');
 $draft=json_decode($record['draft_json'],true,512,JSON_THROW_ON_ERROR);
 if (!is_array($draft)) throw new RuntimeException('Μη έγκυρο Contact Draft.');
 // The dry-run fingerprint is the validated canonical payload, not the raw draft JSON.
 // Only a previously successful dry run for the current draft is eligible for local staging.
 $countries=json_decode((string)@file_get_contents(__DIR__.'/../data/iphost-countries-reference.json'),true);
 if (!is_array($countries)) $countries=[];
 $v=static fn(string $k):string => is_string($draft[$k]??null)?trim($draft[$k]):'';
 $type=$v('type');$cc=strtoupper($v('country_code'));
 $tel=$v('telephone');$mob=$v('mobile');
 $payload=['type'=>(int)$type,'name'=>$v('name'),'int_name'=>$v('int_name'),'surname'=>$type==='1'?$v('surname'):'','int_surname'=>$type==='1'?$v('int_surname'):'','organization'=>$type==='2'?$v('organization'):'','int_organization'=>$type==='2'?$v('int_organization'):'','email'=>$v('email'),'address'=>$v('address'),'int_address'=>$v('int_address'),'city'=>$v('city'),'int_city'=>$v('int_city'),'province'=>$v('province'),'int_province'=>$v('int_province'),'postcode'=>$v('postcode'),'country_id'=>$countries[$cc]['id']??null,'telephones'=>$tel?[$tel]:[],'mobiles'=>$mob?[$mob]:[],'faxes'=>[],'tax_id'=>$v('tax_id'),'tax_office'=>$v('tax_office'),'occupation'=>$v('occupation')];
 $hash=hash('sha256',json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
 $q=$pdo->prepare("SELECT id,result_status,issue_count,created_at FROM iphost_contact_dry_runs WHERE order_item_id=? AND payload_sha256=? ORDER BY id DESC LIMIT 1");$q->execute([$item,$hash]);$run=$q->fetch(PDO::FETCH_ASSOC);
 $ready=($record['payment_status']==='paid' && (int)$record['registrant_confirmed']===1 && $run && $run['result_status']==='simulated' && (int)$run['issue_count']===0);
 if ($_SERVER['REQUEST_METHOD']==='POST') {
  if (!verify_csrf()) throw new RuntimeException('Αποτυχία ελέγχου CSRF.');
  if ((int)($_POST['item_id']??0)!==$item || !hash_equals($hash,(string)($_POST['fingerprint']??''))) throw new RuntimeException('Το προσχέδιο άλλαξε. Ανανέωσε τη σελίδα.');
  if (!$ready) throw new RuntimeException('Απαιτείται επιτυχές Dry Run για τα τρέχοντα δεδομένα.');
  $q=$pdo->prepare("INSERT INTO iphost_contact_queue_locked (order_item_id,payload_sha256,state,created_by) VALUES (?,?,'awaiting_review',?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)");
  $q->execute([$item,$hash,(int)($_SESSION['uid']??0)]);
  $notice=$q->rowCount()===1?'Καταχωρίστηκε τοπικά ως awaiting_review. Καμία εντολή στην IPHOST.':'Υπάρχει ήδη η ίδια τοπική εγγραφή — δεν δημιουργήθηκε διπλή.';
 }
 $q=$pdo->prepare('SELECT id,payload_sha256,state,created_at FROM iphost_contact_queue_locked WHERE order_item_id=? ORDER BY id DESC LIMIT 20');$q->execute([$item]);$jobs=$q->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $error=$e instanceof RuntimeException?$e->getMessage():'Αδυναμία ανάγνωσης ή εγγραφής. Έλεγξε ότι εγκαταστάθηκε ο πίνακας SQL.'; }
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · IPHOST Contact Queue Locked</title><style>*{box-sizing:border-box}body{margin:0;background:#f1f5fc;color:#152b4e;font:14px system-ui,Arial}.wrap{max-width:960px;margin:28px auto;padding:0 16px}.hero{background:linear-gradient(110deg,#091e3c,#1858ad);color:white;border-radius:18px;padding:28px}.hero h1{margin:9px 0}.hero p{color:#dce9fa;line-height:1.6}.lock{display:inline-block;background:#ffe4e2;color:#a32929;padding:9px;border-radius:8px;font-weight:800}.panel{background:white;border:1px solid #dce6f3;border-radius:15px;padding:22px;margin-top:16px}.muted{color:#5e7595}.btn{background:#2460d4;border:0;border-radius:8px;color:white;padding:11px 14px;font-weight:700;cursor:pointer}.btn:disabled{opacity:.45;cursor:not-allowed}.ok{color:#137c44}.bad{color:#ac2525}a{color:#1759b7}table{width:100%;border-collapse:collapse}th,td{text-align:left;border-bottom:1px solid #e0e8f3;padding:10px;overflow-wrap:anywhere}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><small>WEBNEXUS · IPHOST · LOCAL STAGING</small><h1>Contact Provisioning Queue — Locked Mode</h1><span class="lock">NO IPHOST HTTP · NO LIVE APPROVAL · NO DOMAIN REGISTRATION</span><p>Τοπική προετοιμασία ουράς μόνο μετά από επιτυχημένο Dry Run. Δεν υπάρχει worker, εντολή δημιουργίας επαφής ή δυνατότητα LIVE έγκρισης σε αυτή τη σελίδα.</p></header><p><a href="/admin/iphost-contact-dry-run.php?order_id=<?= (int)$order ?>&amp;item_id=<?= (int)$item ?>">← Dry Run</a> · <a href="/admin/orders.php">Παραγγελίες</a></p><section class="panel"><form method="get"><label>Παραγγελία # <input type="number" min="1" name="order_id" value="<?= (int)$order ?>" required></label> <button class="btn">Φόρτωση</button></form></section><?php if($error):?><section class="panel bad"><?=escq($error)?></section><?php else: ?><section class="panel"><h2>Παραγγελία #<?= (int)$order ?> · <?=escq($record['reference'])?></h2><p class="muted">Item #<?= (int)$item ?> · Payment: <?=escq($record['payment_status'])?> · Confirmed Draft: <?=escq($record['confirmed_at'])?></p><h3 class="<?= $ready?'ok':'bad' ?>"><?= $ready?'READY FOR LOCAL STAGING':'BLOCKED — απαιτείται επιτυχές Dry Run για τα τρέχοντα στοιχεία' ?></h3><p class="muted">Fingerprint: <?=escq($hash)?></p><form method="post"><input type="hidden" name="csrf" value="<?=escq(csrf())?>"><input type="hidden" name="item_id" value="<?= (int)$item ?>"><input type="hidden" name="fingerprint" value="<?=escq($hash)?>"><button class="btn" <?= $ready?'':'disabled' ?> type="submit">Καταχώριση στην τοπική ουρά (LOCKED)</button></form><?php if($notice):?><p class="ok"><?=escq($notice)?></p><?php endif ?></section><section class="panel"><h3>Ιστορικό τοπικής ουράς</h3><?php if(!$jobs):?><p class="muted">Δεν υπάρχουν εγγραφές.</p><?php else:?><table><thead><tr><th>ID</th><th>Κατάσταση</th><th>Fingerprint</th><th>Ημερομηνία</th></tr></thead><tbody><?php foreach($jobs as $job):?><tr><td><?= (int)$job['id'] ?></td><td><?=escq($job['state'])?></td><td><?=escq(substr($job['payload_sha256'],0,16))?>…</td><td><?=escq($job['created_at'])?></td></tr><?php endforeach ?></tbody></table><?php endif ?></section><?php endif ?></main></body></html>
