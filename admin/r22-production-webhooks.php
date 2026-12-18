<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php'; require_auth(); if(!admin()){http_response_code(403);exit('Forbidden');}
require_once __DIR__.'/../includes/r22-webhook-manager.php';
require_once __DIR__.'/../includes/revolut-production-webhook-audit.php';
require_once __DIR__.'/../includes/revolut-webhook-verifier.php';
require_once __DIR__.'/../includes/revolut-webhook-receiver-core.php';
$diagSecret=WnRevolutProductionWebhookAudit::signingSecret();
$diagEnabled=WnRevolutProductionWebhookAudit::enabled();
$diagCore=class_exists('WnRevolutWebhookReceiverCore')&&class_exists('WnRevolutWebhookVerifier');
$diagStorage='Unavailable';
try {if(isset($pdo)&&$pdo instanceof PDO){$stmt=$pdo->query("SHOW TABLES LIKE 'wn_revolut_webhook_events'");$diagStorage=$stmt->fetchColumn()!==false?'Available':'Missing';}}catch(Throwable $ignored){}

// Read-only Production webhook observations; no synthetic events are written.
$liveEvents=[];$liveCount=null;$liveError=false;
try {
 if(isset($pdo) && $pdo instanceof PDO && $diagStorage==='Available') {
  $count=$pdo->query("SELECT COUNT(*) FROM wn_revolut_webhook_events WHERE environment='live'");
  $liveCount=(int)$count->fetchColumn();
  $stmt=$pdo->query("SELECT id,event_type,provider_order_id,processing_status FROM wn_revolut_webhook_events WHERE environment='live' ORDER BY id DESC LIMIT 15");
  $liveEvents=$stmt->fetchAll(PDO::FETCH_ASSOC);
 }
} catch(Throwable $ignored){$liveError=true;}
// Local-only HMAC test using the configured live signing secret. No HTTP requests, no writes.
$localTest='Not available';
if($diagSecret!==null && $diagCore) {
 try {
  $stamp=(string)((int)floor(microtime(true)*1000));
  $body=json_encode(['event'=>'WEBNEXUS_LOCAL_DIAGNOSTIC','order_id'=>'00000000-0000-4000-8000-000000000000'],JSON_THROW_ON_ERROR);
  $sig='v1='.hash_hmac('sha256','v1.'.$stamp.'.'.$body,$diagSecret);
  $headers=['revolut-request-timestamp'=>$stamp,'revolut-signature'=>$sig];
  $good=WnRevolutWebhookReceiverCore::inspect($body,$headers,[$diagSecret]);
  $bad=WnRevolutWebhookReceiverCore::inspect($body.' ', $headers,[$diagSecret]);
  $localTest=(($good['ok']??false)===true && ($bad['ok']??false)===false)?'PASS (valid accepted; tampering rejected)':'FAIL';
 } catch(Throwable $ignored){$localTest='FAIL';}
}
header('Cache-Control: no-store');
$url='https://portal.webnexus.gr/api/v1/revolut/production-webhook.php';
$message='';$created=null;$listing=null;
if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
 try {
  if(!verify_csrf()) throw new RuntimeException('Invalid CSRF');
  $action=(string)($_POST['action']??'');
  if($action==='list'){$listing=WnR22WebhookManager::call('GET');}
  elseif($action==='create'){
   if(($_POST['confirm']??'')!=='REGISTER WEBHOOK') throw new RuntimeException('Απαιτείται ρητή επιβεβαίωση.');
   $existing=WnR22WebhookManager::call('GET');
   if(!$existing['ok']) throw new RuntimeException('Αδυναμία ελέγχου υφιστάμενων webhooks.');
   foreach(($existing['data']['webhooks']??[]) as $w){if(($w['url']??'')===$url)throw new RuntimeException('Το endpoint είναι ήδη καταχωρισμένο. Δεν έγινε νέα εγγραφή.');}
   $created=WnR22WebhookManager::call('POST',['url'=>$url,'events'=>['ORDER_COMPLETED','ORDER_AUTHORISED','ORDER_CANCELLED']]);
   if(!$created['ok']) $message='Η Revolut δεν ολοκλήρωσε την εγγραφή (HTTP '.(int)($created['http']??0).'). Ελέγξτε ξανά τη λίστα πριν επαναλάβετε.';
  } else throw new RuntimeException('Άγνωστη ενέργεια.');
 }catch(Throwable $e){$message=$e->getMessage();}
}
function whh(mixed $v): string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>R22 · Production Webhooks</title><link rel="stylesheet" href="/assets/css/r22-control.css"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main><header><small>WEBNEXUS / PAYMENTS</small><h1>Revolut Production Webhooks</h1><p>Καταχώριση και έλεγχος ειδοποιήσεων. Δεν ενεργοποιούνται χρεώσεις ή επιστροφές.</p></header><section class="panel"><h2>Endpoint</h2><p><code><?=whh($url)?></code></p><p>Η κατάσταση του signing secret και του audit receiver εμφανίζεται στον παρακάτω διαγνωστικό έλεγχο.</p><p>Production Gate: CLOSED (η σελίδα δεν αλλάζει gates).</p></section><section class="panel"><h2>Έλεγχος Webhook Receiver</h2><p>Διαγνωστικός έλεγχος μόνο ανάγνωσης. Δεν αποστέλλει ειδοποίηση, δεν εκτελεί χρέωση και δεν αλλάζει ρυθμίσεις.</p><p><strong>Signing Secret:</strong> <?= $diagSecret!==null?'Configured':'Missing / invalid' ?></p><p><strong>Audit Receiver:</strong> <?= $diagEnabled?'Enabled':'Disabled' ?></p><p><strong>Signature verifier:</strong> <?= $diagCore?'Available':'Missing' ?></p><p><strong>Event storage:</strong> <?=whh($diagStorage)?></p><p><strong>Ετοιμότητα:</strong> <?=($diagSecret!==null&&$diagEnabled&&$diagCore&&$diagStorage==='Available')?'Ready for a genuine signed Revolut webhook (not yet tested)':'Configuration incomplete'?></p><?php if(!$diagEnabled):?><p>Για να ενεργοποιήσεις μόνο την καταγραφή υπογεγραμμένων ειδοποιήσεων, όρισε στο περιβάλλον του server τη μεταβλητή <code>WN_REVOLUT_PRODUCTION_WEBHOOK_AUDIT_ENABLED=yes</code>. Αυτό δεν ανοίγει το Production Gate.</p><?php endif;?></section><section class="panel"><h2>Δοκιμή υπογραφής &amp; πραγματικές ειδοποιήσεις</h2>
<p>Η τοπική δοκιμή ελέγχει τον μηχανισμό υπογραφής χωρίς να αποστείλει αίτημα στη Revolut, χωρίς να δημιουργήσει ψεύτικο Production event και χωρίς να ενημερώσει παραγγελία.</p>
<p><strong>Local HMAC self-test:</strong> <?=whh($localTest)?></p>
<p><strong>Καταγεγραμμένα Production events:</strong> <?= $liveCount===null?'Μη διαθέσιμο':(int)$liveCount ?></p>
<?php if($liveError):?><p>Δεν ήταν δυνατή η ανάγνωση του audit πίνακα.</p><?php elseif($liveCount===0):?><p>Δεν έχει καταγραφεί ακόμη πραγματική υπογεγραμμένη ειδοποίηση. Η επιτυχία της τοπικής δοκιμής δεν αποδεικνύει παράδοση από τη Revolut.</p><?php elseif($liveEvents):?>
<div style="overflow-x:auto"><table style="width:100%;border-collapse:collapse"><thead><tr><th>ID</th><th>Event</th><th>Revolut Order ID</th><th>Κατάσταση</th></tr></thead><tbody>
<?php foreach($liveEvents as $ev):?><tr><td><?= (int)$ev['id'] ?></td><td><?=whh($ev['event_type']??'')?></td><td><code><?=whh($ev['provider_order_id']??'')?></code></td><td><?=whh($ev['processing_status']??'')?></td></tr><?php endforeach;?>
</tbody></table></div><?php endif;?>
<p>Η καταγραφή webhook είναι μόνο audit. Δεν αποδεικνύει ακόμη εξόφληση ή αυτόματη ενημέρωση παραγγελίας. Το Production Gate δεν αλλάζει.</p></section><section class="panel"><h2>1. Έλεγχος υφιστάμενων</h2><form method="post"><input type="hidden" name="csrf" value="<?=whh(csrf())?>"><input type="hidden" name="action" value="list"><button type="submit">Έλεγχος Webhooks στη Revolut</button></form><?php if($listing):?><?php if(!$listing['ok']):?><p>Σφάλμα API · HTTP <?=whh($listing['http']??'—')?></p><?php else:?><?php foreach(($listing['data']['webhooks']??[]) as $w):?><p><strong><?=whh($w['url']??'')?></strong> · <?=whh(implode(', ',(array)($w['events']??[])))?></p><?php endforeach;?><?php if(empty($listing['data']['webhooks'])):?><p>Δεν υπάρχουν καταχωρισμένα webhooks.</p><?php endif;?><?php endif;?><?php endif;?></section><section class="panel"><h2>2. Καταχώριση (μόνο με επιβεβαίωση)</h2><p>Η ενέργεια καταχωρίζει νέο webhook στη Revolut. Δεν εκτελεί πληρωμή. Αν υπάρχει ήδη το ίδιο endpoint, δεν δημιουργείται δεύτερο.</p><form method="post"><input type="hidden" name="csrf" value="<?=whh(csrf())?>"><input type="hidden" name="action" value="create"><label>Πληκτρολόγησε REGISTER WEBHOOK για επιβεβαίωση <input name="confirm" autocomplete="off" required></label><button type="submit">Καταχώριση στη Revolut</button></form><?php if($message):?><p><?=whh($message)?></p><?php endif;?><?php if($created&&$created['ok']):?><p><strong>Το webhook καταχωρίστηκε.</strong> ID: <?=whh($created['data']['id']??'')?></p><p><strong>Signing secret (εμφανίζεται μόνο τώρα):</strong></p><textarea readonly rows="3" style="width:100%" autocomplete="off"><?=whh($created['data']['signing_secret']??'')?></textarea><p>Αποθήκευσέ το στο περιβάλλον του server ως <code>WN_REVOLUT_PRODUCTION_WEBHOOK_SIGNING_SECRET</code>. Μην το αποθηκεύσεις στο config.php ή στον κώδικα και μην το στείλεις στη συνομιλία. Αν χαθεί, ανακτάται μέσω του Merchant API από εξουσιοδοτημένο διαχειριστή.</p><?php endif;?></section><section class="panel"><h2>Production Order Evidence</h2><p>Έλεγχος μόνο ανάγνωσης για πραγματικά υπογεγραμμένα events.</p><a href="/admin/r22-production-evidence.php">Άνοιγμα Production Evidence →</a></section><section class="panel"><a href="/admin/r22-production.php">← Revolut Production</a></section></main></body></html>
