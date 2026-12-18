<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if(!admin()){http_response_code(403);exit('Forbidden');}
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
$id=filter_input(INPUT_GET,'id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if(!$id){http_response_code(400);exit('Invalid customer ID');}
$report=['customer_id'=>$id,'mode'=>'LOCAL_READ_ONLY','retry_allowed'=>false];$failed=false;
try{
 $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='client'");
 $q->execute([$id]);
 if(!$q->fetchColumn()){http_response_code(404);exit('Customer not found');}
 $q=$pdo->prepare('SELECT contact_id,state,synced_at,updated_at,last_error FROM wn_iphost_auto_contacts WHERE customer_id=? LIMIT 1');
 $q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
 if(!$row){$report['state']='NO_SYNC_RECORD';}
 else{
  $states=['new','ready','sending','uncertain','manual_review','synced'];
  $report['state']=in_array($row['state'],$states,true)?$row['state']:'UNKNOWN_STATE';
  $candidate=(string)($row['contact_id']??'');
  $report['contact_id']=preg_match('/^[1-9][0-9]{0,17}$/D',$candidate)?$candidate:null;
  foreach(['synced_at','updated_at'] as $key){
   $value=(string)($row[$key]??'');
   $report[$key]=preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D',$value)?$value:null;
  }
  $error=(string)($row['last_error']??'');
  $known=['IPHOST response uncertain','IPHOST response is not a JSON object',
   'Created contact ID could not be durably associated','IPHOST read-back unconfirmed',
   'Contact synchronization state conflict','Existing contact GET failed',
   'Existing contact ID mismatch','Contact type mismatch'];
  if(in_array($error,$known,true))$report['reason']=$error;
  elseif(preg_match('/^IPHOST response not confirmed, HTTP ([0-9]{3})$/D',$error,$match)){
   $report['reason']='PROVIDER_RESPONSE_NOT_CONFIRMED';$report['http_status']=(int)$match[1];
  }elseif(str_starts_with($error,'IPHOST: η απάντηση δημιουργίας δεν περιέχει έγκυρο contact_id.')){
   $report['reason']='CREATE_RESPONSE_CONTACT_ID_NOT_RECOGNIZED';
  }else{
   $report['reason']=$error===''?'NO_RECORDED_ERROR':'ERROR_DETAILS_RETAINED_IN_SERVER_LOG';
  }
 }
}catch(Throwable $e){
 $failed=true;http_response_code(503);
 error_log('WN contact sync status customer '.$id.': '.get_class($e));
 $report['error']='LOCAL_STATUS_UNAVAILABLE';$report['error_class']=get_class($e);
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>IPHOST Contact Sync Status</title><link rel="stylesheet" href="/assets/css/r22-control.css?v=2"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php';?>
<main><header><small>WEBNEXUS · CONTACT SYNC STATUS · 20261029-1</small><h1>Κατάσταση επαφής IPHOST</h1></header>
<section class="panel"><p>Μόνο ανάγνωση της τοπικής απόπειρας. Καμία κλήση στην IPHOST, ενημέρωση βάσης ή επανάληψη δημιουργίας.</p>
<pre><?=htmlspecialchars(json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')?></pre>
<p>Τυχόν Contact ID δεν αποτελεί μόνο του επιβεβαίωση επιτυχούς συγχρονισμού. Μην επαναλάβεις την αποθήκευση ή δημιουργήσεις δεύτερη επαφή πριν από έλεγχο.</p>
<a href="/admin/customer.php?id=<?=$id?>">Επιστροφή στον πελάτη</a></section></main></body></html>
