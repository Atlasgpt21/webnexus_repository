<?php
declare(strict_types=1);
/** Production signed-event read-only provider evidence. No writes, charges, or settlement. */
require __DIR__.'/../includes/bootstrap.php';
require_auth(); if(!admin()){http_response_code(403);exit('Forbidden');}
require_once __DIR__.'/../includes/r22-production-client.php';
header('Cache-Control: no-store');
function evh(mixed $x): string {return htmlspecialchars((string)$x,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
$result=null;$error='';$rows=[];
try {
 $q=$pdo->query("SELECT provider_order_id,MAX(id) last_event FROM wn_revolut_webhook_events WHERE environment='live' AND provider_order_id IS NOT NULL GROUP BY provider_order_id ORDER BY last_event DESC LIMIT 20");
 $rows=$q->fetchAll(PDO::FETCH_ASSOC);
} catch(Throwable $e) {$error='Ο πίνακας Production audit δεν είναι διαθέσιμος.';}
if(($_SERVER['REQUEST_METHOD']??'')==='POST') {
 if(!verify_csrf()) {$error='CSRF rejected';}
 else {
  $id=(string)($_POST['provider_order_id']??'');$found=false;
  foreach($rows as $r){if(hash_equals(strtolower((string)$r['provider_order_id']),strtolower($id))){$found=true;break;}}
  if(!$found) {$error='Επίλεξε μόνο Order ID από τις καταγεγραμμένες υπογεγραμμένες Production ειδοποιήσεις.';}
  else {$result=WnR22ProductionClient::inspectOrderReadOnly($id);}
 }
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Revolut Production · Evidence</title><link rel="stylesheet" href="/assets/css/r22-control.css"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main><header><small>WEBNEXUS / PAYMENTS</small><h1>Production Payment Evidence</h1><p>Ανεξάρτητος έλεγχος πραγματικών Revolut Orders. Μόνο ανάγνωση — χωρίς χρεώσεις, refunds ή εξόφληση παραγγελιών.</p></header><section class="panel"><h2>Έλεγχος πραγματικής ειδοποίησης</h2><p>Επιτρέπεται έλεγχος μόνο για Order ID που υπάρχει ήδη στον πίνακα υπογεγραμμένων Production Webhooks. Η απάντηση διαβάζεται απευθείας από το Merchant API.</p><?php if($error):?><p><?=evh($error)?></p><?php endif;?><?php if(!$rows):?><p>Δεν υπάρχουν ακόμη πραγματικά Production events. Δεν μπορεί να γίνει live verification.</p><?php else:?><form method="post"><input type="hidden" name="csrf" value="<?=evh(csrf())?>"><label>Revolut Order ID <select name="provider_order_id" required><?php foreach($rows as $r):?><option value="<?=evh($r['provider_order_id'])?>"><?=evh($r['provider_order_id'])?></option><?php endforeach;?></select></label><button type="submit">Έλεγχος μόνο ανάγνωσης</button></form><?php endif;?><?php if($result!==null):?><?php if(!($result['ok']??false)):?><p>Η επαλήθευση απέτυχε: <?=evh($result['error']??'Provider unavailable')?> · HTTP <?=evh($result['http']??'—')?></p><?php else:?><p><strong>Authenticated Merchant API response · HTTP <?=evh($result['http'])?></strong></p><p>Revolut ID: <?=evh($result['id'])?></p><p>State: <?=evh($result['state'])?></p><p>Amount (minor units): <?=evh($result['amount_minor'])?> · <?=evh($result['currency'])?></p><p>Merchant reference: <?=evh($result['merchant_reference']??'MISSING')?></p><p>Verified UTC: <?=evh($result['verified_at'])?></p><p><strong>Δεν έχει ενημερωθεί καμία παραγγελία.</strong> Απαιτείται ανεξάρτητος έλεγχος ποσού, αναφοράς και atomic settlement.</p><?php endif;?><?php endif;?></section><section class="panel"><p>Production Gate: παραμένει CLOSED. Η σελίδα δεν τροποποιεί ρυθμίσεις.</p><a href="/admin/r22-production-webhooks.php">← Production Webhooks</a></section></main></body></html>
