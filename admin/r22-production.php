<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';require_auth();if(!admin()){http_response_code(403);exit('Forbidden');}
require_once __DIR__.'/../includes/r22-production-client.php';
$message='';$details=null;$connectionResult=null;
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  if(!verify_csrf())throw new RuntimeException('Invalid CSRF');
  if(($_POST['action']??'')==='check_connection') {
   $connectionResult=WnR22ProductionClient::checkConnection();
  } else {
  $id=trim((string)($_POST['provider_order_id']??''));
  $r=WnR22ProductionClient::getOrder($id);
  if(!($r['ok']??false))throw new RuntimeException((string)($r['error']??'Provider lookup failed'));
  $d=$r['data'];$details=['id'=>$d['id']??'','state'=>$d['state']??'','amount'=>$d['amount']??'','currency'=>$d['currency']??'','refunded_amount'=>$d['refunded_amount']??''];
  }
 }catch(Throwable $e){$message=$e->getMessage();}
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>R22 · Revolut Production</title><link rel="stylesheet" href="/assets/css/r22-control.css"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main><header><small>WEBNEXUS / PAYMENTS</small><h1>Revolut Production</h1><p>Ελεγχόμενη σύνδεση με το πραγματικό Merchant API · χωρίς δημιουργία πληρωμών.</p><strong class="pill">PRODUCTION <?=WnR22ProductionClient::enabled()?'ENABLED':'LOCKED'?></strong></header><section class="panel"><h2>Κατάσταση διασύνδεσης</h2><p>Production API key: <strong><?=WnR22ProductionClient::configured()?'Configured':'Missing'?></strong></p><p>Production gate: <strong><?=WnR22ProductionClient::enabled()?'OPEN':'CLOSED'?></strong></p><p>Live refunds gate: <strong><?=WnR22ProductionClient::refundsEnabled()?'OPEN':'CLOSED'?></strong></p><p>Τα κλειδιά δεν εμφανίζονται ούτε αποθηκεύονται από αυτή τη σελίδα.</p></section><section class="panel"><h2>Έλεγχος σύνδεσης Revolut</h2><p>Ασφαλής έλεγχος ταυτοποίησης με GET. Δεν δημιουργεί πληρωμές ή επιστροφές και δεν ανοίγει το Production gate.</p><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="check_connection"><button type="submit" style="background:#1758d4;color:#fff;border:0;border-radius:8px;padding:12px 18px;cursor:pointer">Έλεγχος σύνδεσης Revolut</button></form><?php if($connectionResult!==null):?><p role="status" style="margin-top:14px;color:<?=($connectionResult['ok']??false)?'#086b45':'#a12d28'?>"><strong><?=($connectionResult['ok']??false)?'Επιτυχής επικοινωνία και ταυτοποίηση':'Η σύνδεση δεν επαληθεύτηκε'?></strong> · HTTP <?=e((string)($connectionResult['http']??'—'))?><?php if(!($connectionResult['ok']??false)):?> · <?=e((string)($connectionResult['error']??'Unknown error'))?><?php endif;?></p><?php endif;?></section><section class="panel"><h2>Read-only έλεγχος παραγγελίας Revolut</h2><p>Μόνο με πραγματικό provider UUID και εφόσον έχει ενεργοποιηθεί το Production gate.</p><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input name="provider_order_id" required maxlength="36" placeholder="xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx" style="padding:12px;width:min(100%,420px)"><button type="submit">Έλεγχος κατάστασης</button></form><?php if($message):?><p><?=e($message)?></p><?php endif;?><?php if($details):?><table><tbody><?php foreach($details as $key=>$value):?><tr><th><?=e($key)?></th><td><?=e((string)$value)?></td></tr><?php endforeach;?></tbody></table><?php endif;?></section><section class="panel"><a href="/admin/payments.php">← Πληρωμές</a> · <a href="/admin/r22-refunds.php">Refund Requests</a> · <a href="/admin/r22-reconciliation.php">Reconciliation</a></section></main></body></html>
