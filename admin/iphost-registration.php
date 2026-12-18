<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if(!admin()){http_response_code(403);exit('Forbidden');}
require_once __DIR__.'/../includes/iphost-create-pipeline.php';
require_once __DIR__.'/../includes/iphost-manual-confirmation.php';
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'");
$orderId=filter_var($_GET['order_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0;
$items=[];$checks=[];$error='';$result=null;$confirmations=[];
try{
 $checks=WnIphostManualConfirmation::storageChecks($pdo);
 if($orderId){
  $q=$pdo->prepare("SELECT oi.id,oi.reference,o.payment_status,o.provisioning_status FROM order_items oi JOIN orders o ON o.id=oi.order_id WHERE o.id=? AND oi.item_type='domain_registration' ORDER BY oi.id");
  $q->execute([$orderId]);$items=$q->fetchAll(PDO::FETCH_ASSOC);
 }
 if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
  if(!verify_csrf())throw new RuntimeException('Η συνεδρία έληξε. Ανανέωσε τη σελίδα.');
  $itemId=filter_var($_POST['item_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$itemId || !in_array($itemId,array_map(static fn(array $r):int=>(int)$r['id'],$items),true))throw new RuntimeException('Το item δεν ανήκει στην παραγγελία.');
  $action=(string)($_POST['action']??'');
  if($action==='reserve_manual'){
   if(($_POST['manual_only']??'')!=='1' || !is_string($_POST['manual_domain']??null))throw new RuntimeException('Απαιτείται ρητή επιλογή χειροκίνητης υποβολής.');
   $result=WnIphostManualConfirmation::reserveManual($pdo,(int)$_SESSION['uid'],$orderId,$itemId,trim($_POST['manual_domain']));
  }elseif($action==='confirm_manual'){
   $result=WnIphostManualConfirmation::confirm($pdo,(int)$_SESSION['uid'],$orderId,$itemId,$_POST);
  }elseif($action==='inspect'){
   $result=WnIphostCreateBindingBridge::reconcile($pdo,$itemId);
  }elseif($action==='prepare'){
   unset($_SESSION['wn_iphost_registration_approval']);
   if(in_array(false,array_column($checks,'ok'),true))throw new RuntimeException('Η αποθήκευση δεν πληροί τις προϋποθέσεις. Δεν έγινε κλήση παρόχου.');
   $payload=WnIphostCreatePipeline::payloadForOrder($pdo,$orderId,$itemId);
   $domain=$payload['domains'][0]['name'];$parts=explode('.',$domain);$tld=array_pop($parts);
   [$ok,$availability]=wn_iphost_check($pdo,implode('.',$parts),[$tld]);
   if(!$ok || count($availability)!==1 || $availability[0]['domain']!==$domain || $availability[0]['available']!==true)throw new RuntimeException('Η διαθεσιμότητα δεν επιβεβαιώθηκε. Δεν υποβλήθηκε κατοχύρωση.');
   $hash=hash('sha256',json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
   $_SESSION['wn_iphost_registration_approval']=['order_id'=>$orderId,'item_id'=>$itemId,'domain'=>$domain,'hash'=>$hash,'expires'=>time()+600];
   $result=['decision'=>'PREPARED_NOT_SUBMITTED','live_enabled'=>WnIphostCreatePipeline::liveEnabled(),'domain'=>$domain,'retry_allowed'=>false];
  }elseif($action==='submit'){
   $approval=$_SESSION['wn_iphost_registration_approval']??null;
   unset($_SESSION['wn_iphost_registration_approval']);
   if(!WnIphostCreatePipeline::liveEnabled())throw new RuntimeException('Η πραγματική κατοχύρωση παραμένει κλειδωμένη.');
   if(!is_array($approval) || $approval['order_id']!==$orderId || $approval['item_id']!==$itemId
       || $approval['expires']<time() || (string)($_POST['confirm_domain']??'')!==$approval['domain']
       || ($_POST['approve_purchase']??'')!=='1')throw new RuntimeException('Απαιτείται νέα προετοιμασία και ρητή επιβεβαίωση αγοράς.');
   $payload=WnIphostCreatePipeline::payloadForOrder($pdo,$orderId,$itemId);
   $hash=hash('sha256',json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
   if(!hash_equals($approval['hash'],$hash))throw new RuntimeException('Τα στοιχεία άλλαξαν. Προετοίμασε ξανά την εντολή.');
   $result=WnIphostCreatePipeline::execute($pdo,$orderId,$itemId,$payload);
  }else throw new RuntimeException('Μη έγκυρη ενέργεια.');
 }
 if($orderId && !in_array(false,array_column($checks,'ok'),true)){
  $q=$pdo->prepare('SELECT order_item_id,provider_order_id,provider_domain_id,owner_contact_id,registered_at,expires_at,confirmed_by,confirmed_at,evidence FROM wn_iphost_manual_confirmations WHERE order_id=? ORDER BY id');
  $q->execute([$orderId]);$confirmations=$q->fetchAll(PDO::FETCH_ASSOC);
 }
}catch(Throwable $e){
 error_log('WN IPHOST registration control: '.get_class($e).' order '.$orderId);
 $error=($e instanceof RuntimeException || $e instanceof InvalidArgumentException) && !($e instanceof PDOException)
  ?$e->getMessage():'Ο έλεγχος απέτυχε. Ελέγξτε τα server logs και την εγκατάσταση. Μην επαναλάβετε πιθανή υποβολή χωρίς συμφωνία με την IPHOST.';
}
$approval=$_SESSION['wn_iphost_registration_approval']??null;
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Ελεγχόμενη κατοχύρωση | WebNexus</title><link rel="stylesheet" href="/assets/css/r22-control.css?v=2"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"><link rel="stylesheet" href="/assets/css/iphost-manual-control.css?v=20261029-2"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="manual-control"><header><small>WEBNEXUS · REGISTRATION CONTROL · 20261029-3</small><h1>Ελεγχόμενη κατοχύρωση IPHOST</h1><p>Παλιό κουμπί LIVE: <strong><?=WnIphostCreatePipeline::liveEnabled()?'ENABLED':'LOCKED'?></strong> · Τεχνική επαφή: 141415 · Κάτοχος/διοικητική/billing: πελάτης.</p><p>Για αυτόματη αγορά μέσω API χρησιμοποίησε τη <a href="/admin/iphost-automation.php">χωριστή ουρά αυτόματων αγορών</a>. Η τελική επιβεβαίωση ολοκλήρωσης παραμένει χωριστή από την υποβολή.</p></header>
<?php if($error):?><section class="panel" role="alert"><?=e($error)?></section><?php endif;?>
<section class="panel"><h2>Εγκατεστημένα αρχεία</h2><table><thead><tr><th>Αρχείο</th><th>SHA-256</th></tr></thead><tbody>
<?php foreach(['iphost-create-pipeline.php','iphost-create-outcome-guard.php','iphost-create-binding-bridge.php','wn-iphost-snapshot-link.php','iphost-manual-confirmation.php','bank-transfer-confirmation.php'] as $file):?>
<tr><td><?=e($file)?></td><td style="overflow-wrap:anywhere"><?=e((string)hash_file('sha256',__DIR__.'/../includes/'.$file))?></td></tr><?php endforeach;?>
</tbody></table><h2>Συναλλακτική αποθήκευση</h2><table><tbody><?php foreach($checks as $check):?><tr><td><?=e($check['label'])?></td><td><?=$check['ok']?'PASS':'HOLD'?></td></tr><?php endforeach;?></tbody></table></section>
<section class="panel"><form method="get"><label>Παραγγελία # <input name="order_id" type="number" min="1" value="<?=$orderId?:''?>" required></label><button type="submit">Φόρτωση</button></form>
<?php if($orderId && !$items):?><p>Δεν βρέθηκε domain registration στην παραγγελία.</p><?php endif;?>
<?php foreach($items as $item):?><h2><?=e($item['reference'])?></h2><p>Item #<?=(int)$item['id']?> · Πληρωμή: <?=e($item['payment_status'])?> · Provisioning: <?=e($item['provisioning_status'])?></p>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="item_id" value="<?=(int)$item['id']?>"><button name="action" value="prepare">Έλεγχος και προετοιμασία — χωρίς αγορά</button> <button name="action" value="inspect">Ανάγνωση υπάρχουσας απόπειρας — χωρίς επανάληψη</button></form>
<details><summary>Δέσμευση για χειροκίνητη υποβολή στην IPHOST</summary>
<p>Μόνο αν ΔΕΝ έχει ήδη υποβληθεί κατοχύρωση. Η ενέργεια καταγράφει μόνιμα την απόπειρα και αποκλείει αυτόματη αποστολή. Δεν πραγματοποιεί αγορά. Μετά τη δέσμευση υποβάλλεις μία φορά στην IPHOST, με τα στοιχεία της παραγγελίας. Αν υπάρχει αμφιβολία, χρησιμοποίησε τον έλεγχο υπάρχουσας απόπειρας — όχι νέα υποβολή.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="item_id" value="<?=(int)$item['id']?>">
<p><label>Γράψε το domain <input name="manual_domain" required maxlength="253" autocomplete="off"></label></p>
<p><label><input type="checkbox" name="manual_only" value="1" required> Επιλέγω χειροκίνητη υποβολή, δεν έχει σταλεί ήδη εντολή και δεν θα υποβάλω και από το Portal.</label></p>
<button name="action" value="reserve_manual">Καταγραφή απόπειρας — χωρίς κλήση IPHOST</button></form></details>
<details><summary>Χειροκίνητη επιβεβαίωση ολοκληρωμένης κατοχύρωσης</summary>
<p>Μόνο για ήδη καταγεγραμμένη απόπειρα και πλήρως επαληθευμένη πληρωμή: LIVE Merchant ή καταθέσεις επιβεβαιωμένες από διαχειριστή. Δεν υποβάλλει νέα κατοχύρωση. Έλεγξε στην IPHOST το συγκεκριμένο order, το domain, τον κάτοχο και τις πραγματικές ημερομηνίες. Μην επιβεβαιώσεις βάσει μόνο του success:true ή της παρουσίας του domain.</p>
<form method="post">
<input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="item_id" value="<?=(int)$item['id']?>">
<p><label>Γράψε ακριβώς το domain <input name="domain" required autocomplete="off" maxlength="253"></label></p>
<p><label>IPHOST order ID <input name="provider_order_id" required pattern="[1-9][0-9]{0,31}" maxlength="32"></label></p>
<p><label>IPHOST domain ID <input name="provider_domain_id" required pattern="[1-9][0-9]{0,31}" maxlength="32"></label></p>
<p><label>IPHOST contact ID του κατόχου <input name="owner_contact_id" required pattern="[1-9][0-9]{0,31}" maxlength="32"></label></p>
<p><label>Πραγματική ημερομηνία κατοχύρωσης <input type="date" name="registered_at" required></label></p>
<p><label>Πραγματική ημερομηνία λήξης <input type="date" name="expires_at" required></label></p>
<p><label>Τεκμηρίωση ελέγχου / αριθμός επιβεβαίωσης ή ticket (χωρίς κωδικούς, στοιχεία κάρτας ή προσωπικά δεδομένα) <textarea name="evidence" required minlength="20" maxlength="2000" rows="4"></textarea></label></p>
<p><label><input type="checkbox" name="checked_owner" value="1" required> Έλεγξα ότι ο κάτοχος είναι ο πελάτης της παραγγελίας.</label></p>
<p><label><input type="checkbox" name="checked_duration" value="1" required> Έλεγξα ότι η διάρκεια συμφωνεί με την παραγγελία και αντέγραψα τις πραγματικές ημερομηνίες.</label></p>
<p><label><input type="checkbox" name="checked_registration" value="1" required> Έλεγξα ότι ολοκληρώθηκε η κατοχύρωση της συγκεκριμένης παραγγελίας, όχι απλώς ότι έγινε αποδεκτή.</label></p>
<button name="action" value="confirm_manual">Επιβεβαίωση και ενεργοποίηση domain στο Portal — χωρίς αγορά</button>
</form></details>
<?php endforeach;?></section>
<?php if($confirmations):?><section class="panel"><h2>Καταγεγραμμένες ανθρώπινες επιβεβαιώσεις</h2>
<?php foreach($confirmations as $confirmation):?><details><summary>Item #<?=(int)$confirmation['order_item_id']?> · Διαχειριστής #<?=(int)$confirmation['confirmed_by']?> · <?=e($confirmation['confirmed_at'])?></summary>
<dl><?php foreach($confirmation as $key=>$value):?><dt><?=e($key)?></dt><dd style="overflow-wrap:anywhere;white-space:pre-wrap"><?=e((string)$value)?></dd><?php endforeach;?></dl></details><?php endforeach;?></section><?php endif;?>
<?php if($result!==null):?><section class="panel"><h2>Αποτέλεσμα</h2><pre style="white-space:pre-wrap;overflow-wrap:anywhere"><?=e(json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR))?></pre><p>MANUALLY_CONFIRMED / ALREADY_MANUALLY_CONFIRMED σημαίνει καταγεγραμμένη ανθρώπινη επιβεβαίωση, όχι αυτόματη πιστοποίηση API. Η απλή αποδοχή εντολής δεν πιστοποιεί ολοκλήρωση.</p></section><?php endif;?>
<?php if(WnIphostCreatePipeline::liveEnabled() && is_array($approval) && $approval['order_id']===$orderId && $approval['expires']>=time()):?>
<section class="panel"><h2>Πραγματική υποβολή</h2><p>Μόνο μετά από έλεγχο τελικής τιμής, υπολοίπου IPHOST και έγκριση πελάτη. Καμία αυτόματη επανάληψη.</p><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="item_id" value="<?=(int)$approval['item_id']?>"><label>Γράψε το domain <input name="confirm_domain" required autocomplete="off"></label><label><input type="checkbox" name="approve_purchase" value="1" required> Εγκρίνω την πραγματική αγορά με τα ελεγμένα στοιχεία και κόστος.</label><button name="action" value="submit">Υποβολή πραγματικής κατοχύρωσης</button></form></section>
<?php endif;?>
<section class="panel"><h2>Όρια ενεργοποίησης</h2><p>Η χειροκίνητη διαδικασία δέχεται πλήρως εξοφλημένες παραγγελίες με LIVE Merchant πληρωμή ή επιβεβαιωμένες τραπεζικές πιστώσεις. Η προκαταβολή δεν αρκεί. Το παλιό κουμπί LIVE παραμένει κλειδωμένο. Η χωριστή ουρά αυτόματων API αγορών απαιτεί ρητή ενεργοποίηση και cron και δέχεται τις ίδιες αποδείξεις πλήρους εξόφλησης. Δεν συμπεραίνεται τελικό IPHOST status χωρίς τεκμηρίωση. Οι ειδοποιήσεις καταγράφονται μέσα στο Portal, όχι ως email.</p><a href="/admin/iphost-automation.php">Αυτόματες αγορές API</a> · <a href="/admin/orders.php">Παραγγελίες</a> · <a href="/admin/bank-transfer-confirmation.php?order_id=<?=$orderId?>">Επιβεβαίωση τραπεζικής κατάθεσης</a> · <a href="/admin/iphost-domain-execution-preflight.php">Αναλυτικός έλεγχος</a></section></main></body></html>
