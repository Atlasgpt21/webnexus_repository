<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if(!admin()){http_response_code(403);exit('Forbidden');}
require_once __DIR__.'/../includes/bank-transfer-confirmation.php';
require_once __DIR__.'/../includes/bank-receipts.php';
require_once __DIR__.'/../includes/managed-project.php';
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
$orderId=filter_var($_GET['order_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0;
$checks=[];$order=null;$credits=[];$receipts=[];$project=null;$error='';$result=null;$isDomainOrder=false;
$noticeKey='wn_bank_confirmation_'.$orderId;
if(($_SERVER['REQUEST_METHOD']??'GET')==='GET'){
 $result=$_SESSION[$noticeKey]??null;
 unset($_SESSION[$noticeKey]);
}
try{
 $checks=array_merge(WnBankTransferConfirmation::storageChecks($pdo),WnManagedProject::storageChecks($pdo));
 if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
  if(!verify_csrf())throw new RuntimeException('Η συνεδρία έληξε. Ανανέωσε τη σελίδα.');
  if(($_POST['action']??'')==='install_storage'){
   if(($_POST['approve_storage']??'')!=='1')throw new RuntimeException('Απαιτείται ρητή έγκριση δημιουργίας των πινάκων ιστορικού και κατανομών.');
   if($pdo->inTransaction())throw new RuntimeException('Η εγκατάσταση απαιτεί ξεχωριστή σύνδεση χωρίς συναλλαγή.');
   $statements=[];
   foreach(['20261029-bank-transfer-confirmation.sql'=>'4082d3c2eb2dce30ad83dfcd9e4ca33cce72e8548b2bb47a2b73751cd99591fe',
       '20261029-iphost-manual-confirmation.sql'=>'b14abadcd7dda8fdc628aa21f37e8ae012f80640f8a66089e98d922c5ca5b243',
       '20261029-bank-receipts.sql'=>'b769dc76a67fb940212c883bf88f2b649277ef6996b5794bca82924bb0bf451f',
       '20261029-bank-allocations.sql'=>'115d5cc09b44d99624d8d543e3df640c84d3a8c979572fc6ce49c30cca6dc956',
       '20261029-managed-projects.sql'=>'1fbbcde451d1d09ed2021cfb3e463cdd08df57e867559e7870bc2154d0f493ae'] as $file=>$expectedHash){
    $path=__DIR__.'/../migrations/'.$file;
    if(!is_readable($path))throw new RuntimeException('Λείπει ή δεν διαβάζεται το αρχείο εγκατάστασης: migrations/'.$file.'. Ανέβασε το πλήρες πακέτο.');
    $sql=file_get_contents($path);
    if(!is_string($sql))throw new RuntimeException('Αποτυχία ανάγνωσης αρχείου εγκατάστασης: migrations/'.$file);
    $sql=trim(str_replace(["\r\n","\r"],"\n",preg_replace('/^\xEF\xBB\xBF/','',$sql)));
    if(!hash_equals($expectedHash,hash('sha256',$sql)))throw new RuntimeException('Διαφορετικό περιεχόμενο αρχείου εγκατάστασης: migrations/'.$file.'. Ανέβασε ξανά το πλήρες πακέτο. Δεν εκτελείται αυθαίρετο SQL.');
    $statements[]=$sql;
   }
   foreach($statements as $sql)$pdo->exec($sql);
   $q=$pdo->prepare('INSERT INTO audit_log(user_id,event,ip,meta,created_at) VALUES(?,?,?,?,NOW())');
   $q->execute([(int)$_SESSION['uid'],'manual_launch.storage_created',client_ip(),'{"tables":["wn_bank_transfer_credits","wn_iphost_manual_confirmations","wn_bank_receipts","wn_bank_receipt_allocations","wn_managed_projects"]}']);
   $checks=array_merge(WnBankTransferConfirmation::storageChecks($pdo),WnManagedProject::storageChecks($pdo));
   if(in_array(false,array_column($checks,'ok'),true))throw new RuntimeException('Η εγκατάσταση εκτελέστηκε αλλά παραμένει HOLD. Δεν καταχωρίστηκε πληρωμή. Απαιτείται έλεγχος αποθήκευσης.');
   $result=['decision'=>'STORAGE_CREATION_REQUESTED_CHECK_PASS','payments_changed'=>false,'registrations_submitted'=>0];
  }elseif(($_POST['action']??'')==='create_project'){
   $serviceId=WnManagedProject::create($pdo,(int)$_SESSION['uid'],$orderId,$_POST);
   $result=['decision'=>'PROJECT_RECORDED','construction_order_id'=>$serviceId,'payments_changed'=>false,'registrations_submitted'=>0];
  }elseif(($_POST['action']??'')==='record_receipt'){
   if(!$orderId)throw new RuntimeException('Φόρτωσε πρώτα την παραγγελία του πελάτη.');
   $q=$pdo->prepare('SELECT user_id FROM orders WHERE id=?');$q->execute([$orderId]);
   $customerId=(int)($q->fetchColumn()?:0);
   if(!$customerId)throw new RuntimeException('Η παραγγελία δεν βρέθηκε.');
   $id=WnBankReceipts::record($pdo,(int)$_SESSION['uid'],$customerId,$_POST);
   $result=['decision'=>'RECEIPT_RECORDED','receipt_id'=>$id,'order_payment_changed'=>false,'registrations_submitted'=>0];
  }elseif(($_POST['action']??'')==='allocate_receipt'){
   $receiptId=filter_var($_POST['receipt_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0;
   $result=WnBankTransferConfirmation::allocate($pdo,(int)$_SESSION['uid'],$orderId,$receiptId,$_POST);
  }else{
   $result=WnBankTransferConfirmation::confirm($pdo,(int)$_SESSION['uid'],$orderId,$_POST);
  }
  $_SESSION[$noticeKey]=$result;
  header('Location: /admin/bank-transfer-confirmation.php?order_id='.$orderId,true,303);
  exit;
 }
 if($orderId){
  $q=$pdo->prepare('SELECT id,user_id,total,currency,status,payment_status FROM orders WHERE id=?');
  $q->execute([$orderId]);$order=$q->fetch(PDO::FETCH_ASSOC);
  if(!$order)throw new RuntimeException('Η παραγγελία δεν βρέθηκε.');
  $q=$pdo->prepare("SELECT COUNT(*) FROM order_items WHERE order_id=? AND item_type='domain_registration'");
  $q->execute([$orderId]);$isDomainOrder=(int)$q->fetchColumn()===1;
  if(!in_array(false,array_column($checks,'ok'),true)){
   $q=$pdo->prepare('SELECT bank_reference,amount_minor,credited_on,evidence,confirmed_by,confirmed_at FROM wn_bank_transfer_credits WHERE order_id=? ORDER BY id');
   $q->execute([$orderId]);$credits=$q->fetchAll(PDO::FETCH_ASSOC);
   $q=$pdo->prepare('SELECT r.id,r.bank_reference,r.amount_minor,r.credited_on,COALESCE((SELECT SUM(a.amount_minor) FROM wn_bank_receipt_allocations a WHERE a.receipt_id=r.id),0) AS allocated_minor FROM wn_bank_receipts r WHERE r.customer_id=? ORDER BY r.id DESC');
   $q->execute([$order['user_id']]);$receipts=$q->fetchAll(PDO::FETCH_ASSOC);
   $project=WnManagedProject::find($pdo,$orderId);
  }
 }
}catch(Throwable $e){
 error_log('WN bank confirmation order '.$orderId.': '.get_class($e));
 $error=($e instanceof RuntimeException || $e instanceof InvalidArgumentException) && !($e instanceof PDOException)
  ?$e->getMessage():'Ο έλεγχος ή η καταχώριση απέτυχε. Ελέγξτε την εγκατάσταση και τα server logs.';
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Συμφωνία και πληρωμές πελάτη | WebNexus</title><link rel="stylesheet" href="/assets/css/r22-control.css?v=2"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"><link rel="stylesheet" href="/assets/css/iphost-manual-control.css?v=20261029-4"><script src="/assets/js/bank-payment-workflow.js?v=20261029-4" defer></script></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php';?>
<main class="manual-control"><header><small>WEBNEXUS · BANK CONFIRMATION · 20261029-4</small><h1>Συμφωνία και πληρωμές πελάτη</h1><p>1. Τι συμφωνήσατε συνολικά → 2. Τι χρήματα μπήκαν στην τράπεζα → 3. Πού κατανέμονται τα χρήματα.</p><p>Καμία ενέργεια εδώ δεν χρεώνει λογαριασμό και δεν αγοράζει το domain.</p></header>
<?php if($error):?><section class="panel" role="alert"><?=e($error)?></section><?php endif;?>
<?php if($result):?><section class="panel" role="status"><h2>Η καταχώριση ολοκληρώθηκε</h2><p><?=e(match($result['decision']??''){
 'STORAGE_CREATION_REQUESTED_CHECK_PASS'=>'Η αποθήκευση είναι έτοιμη. Δεν καταχωρίστηκε πληρωμή.',
 'PROJECT_RECORDED'=>'Αποθηκεύτηκε η συμφωνία. Συνέχισε στο βήμα 2 για την προκαταβολή.',
 'RECEIPT_RECORDED'=>'Καταγράφηκε ολόκληρη η κατάθεση. Συνέχισε στο βήμα 3 για την κατανομή στις παραγγελίες.',
 default=>'Ελέγξτε παρακάτω τα ποσά και το υπόλοιπο της παραγγελίας.',
})?></p><details><summary>Τεχνικές λεπτομέρειες καταχώρισης</summary><pre><?=e(json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR))?></pre></details></section><?php endif;?>
<?php $storageReady=!in_array(false,array_column($checks,'ok'),true);?>
<section class="panel"><details <?=$storageReady?'':'open'?>><summary><?=$storageReady?'Τεχνικός έλεγχος: όλα PASS — δεν απαιτείται εγκατάσταση':'Απαιτείται εγκατάσταση / έλεγχος HOLD πριν τις πληρωμές'?></summary><h2>Αποθήκευση</h2><table><tbody><?php foreach($checks as $check):?><tr><td><?=e($check['label'])?></td><td><?=$check['ok']?'PASS':'HOLD'?></td></tr><?php endforeach;?></tbody></table></details></section>
<?php if(!$storageReady):?><section class="panel"><details><summary>Εφάπαξ εγκατάσταση νέων πινάκων ιστορικού</summary>
<p>Πάρε πρώτα αντίγραφο ασφαλείας της βάσης. Η ενέργεια εκτελεί μόνο τα πέντε σταθερά CREATE TABLE IF NOT EXISTS του πακέτου: ιστορικό πιστώσεων, χειροκίνητες κατοχυρώσεις, συνολικές καταθέσεις, κατανομές και σύνοψη έργων. Οι ήδη υπάρχοντες πίνακες μένουν ανέπαφοι. Δεν αλλάζει πληρωμές ή παραγγελίες. Δεν διορθώνει άλλες ενδείξεις HOLD. Η δημιουργία πινάκων δεν είναι συναλλακτική· αν διακοπεί, έλεγξε τις ενδείξεις πριν συνεχίσεις.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="install_storage">
<label><input type="checkbox" name="approve_storage" value="1" required> Έχω αντίγραφο ασφαλείας και εγκρίνω τη δημιουργία των πινάκων ιστορικού και κατανομών που λείπουν.</label>
<button>Δημιουργία πινάκων ιστορικού — χωρίς πληρωμή ή αγορά</button></form></details></section><?php endif;?>
<section class="panel"><form method="get"><label>Παραγγελία # <input name="order_id" type="number" min="1" value="<?=$orderId?:''?>" required></label><button>Φόρτωση</button></form>
<?php if($order):?><h2>Παραγγελία #<?=(int)$order['id']?> · <?=$isDomainOrder?'Domain':'Υπηρεσία / κατασκευή'?></h2><p>Πελάτης #<?=(int)$order['user_id']?> · <?=e($order['status'])?> / <?=e($order['payment_status'])?></p>
<p class="payment-note"><strong><?=$isDomainOrder?'Κόστος domain (ήδη στην παραγγελία)':'Ποσό αυτής της παραγγελίας'?>: <?=e($order['total'])?> <?=e($order['currency'])?></strong><br>Δεν το πληκτρολογείς ξανά και δεν είναι το συνολικό ποσό της συμφωνίας.</p>
<p>Επιβεβαίωσε την αντιστοίχιση του καταθέτη με τον πελάτη της <a href="/admin/order.php?id=<?=$orderId?>">παραγγελίας</a>. Καταχώρισε κάθε πραγματική πίστωση μία φορά. Μερική καταβολή δεν εξοφλεί την παραγγελία. Υπερπληρωμές και συνδυασμός κάρτας/κατάθεσης απαιτούν ξεχωριστή συμφωνία.</p>
<?php if(!in_array(false,array_column($checks,'ok'),true)):?>
<div class="workflow-step" id="agreement"><h2>1. Συνολικό ποσό συμφωνίας</h2>
<?php if($project):?><h3>Συνολικό συμφωνημένο έργο (domain + κατασκευή) — αποθηκευμένο</h3>
<p>Συνολικό ποσό με ΦΠΑ: <strong><?=e(WnBankReceipts::money((int)$project['total_minor']))?> EUR</strong>. Domain: <?=e($project['domain_total'])?> EUR. Κατασκευή: <?=e($project['service_total'])?> EUR.</p>
<p>Κατανεμημένες πληρωμές έργου: <?=e(WnBankReceipts::money($project['paid_minor']))?> EUR. Υπόλοιπο μετά τις κατανεμημένες πληρωμές: <strong><?=e(WnBankReceipts::money($project['remaining_minor']))?> EUR</strong>.</p>
<p>Τυχόν ακατάνεμητες καταθέσεις εμφανίζονται χωριστά παρακάτω και δεν αφαιρούνται δεύτερη φορά. Κατάνειμε την προκαταβολή στις δύο παραγγελίες για σωστό υπόλοιπο έργου.</p>
<p><a href="?order_id=<?=(int)$project['domain_order_id']?>">Domain #<?=(int)$project['domain_order_id']?></a> · <a href="?order_id=<?=(int)$project['service_order_id']?>">Κατασκευή #<?=(int)$project['service_order_id']?></a></p>
<?php elseif($isDomainOrder):?><p><strong>Εδώ βάζεις όλο το ποσό που συμφώνησες με τον πελάτη για domain ΚΑΙ κατασκευή, με ΦΠΑ — όχι την προκαταβολή.</strong></p><p>Παράδειγμα μόνο: συμφωνία 400,00 EUR με domain 25,69 EUR σημαίνει κατασκευή 374,31 EUR. Συμπλήρωσε το δικό σου πραγματικό συνολικό ποσό. Δημιουργείται χωριστή ανεξόφλητη παραγγελία κατασκευής για τη διαφορά, χωρίς δεύτερη χρέωση domain.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="create_project">
<p><label>Συνολική συμφωνία: domain + κατασκευή, με ΦΠΑ (EUR) <input name="project_total" required inputmode="decimal" pattern="(0|[1-9][0-9]{0,7})([.,][0-9]{1,2})?" title="Π.χ. 300 ή 300,50, χωρίς διαχωριστικά χιλιάδων" aria-describedby="agreement-help"></label><small id="agreement-help">Δέχεται π.χ. 300 ή 300,50. Όλο το συμφωνημένο ποσό, όχι το υπόλοιπο εξόφλησης. Δεν αφαιρείς την προκαταβολή ή το domain.</small></p>
<p><label>Πού έχει καταγραφεί η συμφωνία; (20–1000 χαρακτήρες) <textarea name="project_evidence" required minlength="20" maxlength="1000" placeholder="Π.χ. εγκεκριμένη προσφορά με αριθμό και ημερομηνία για domain και κατασκευή."></textarea></label></p>
<p><label><input type="checkbox" name="project_checked" value="1" required> Το ποσό είναι η πραγματική συμφωνία, περιλαμβάνει το domain και εγκρίνω τη χωριστή παραγγελία κατασκευής για τη διαφορά.</label></p>
<button>Αποθήκευση συμφωνίας — όχι πληρωμής</button></form>
<?php else:?><p>Για συμφωνία domain + κατασκευή, άνοιξε την υπάρχουσα παραγγελία domain. Μην δημιουργήσεις δεύτερη παραγγελία domain.</p><?php endif;?></div>
<?php endif;?>
<?php if($storageReady && in_array($order['status'],['pending_payment','processing','completed'],true) && in_array($order['payment_status'],['unpaid','partially_paid','paid'],true)):?>
<div class="workflow-step" id="deposit"><h2>2. Προκαταβολή ή επόμενη τραπεζική πληρωμή</h2>
<p><strong>Εδώ βάζεις μόνο τα χρήματα που μπήκαν πραγματικά στον εταιρικό λογαριασμό, ολόκληρα και μία φορά.</strong> Όχι το σύνολο της συμφωνίας και όχι μόνο το μέρος του domain.</p><p>Παράδειγμα: μπήκαν 100,00 EUR; Καταγράφεις 100,00 EUR. Όταν μπουν αργότερα χρήματα για εξόφληση, καταγράφεις νέα κατάθεση. Αν υπάρχει ήδη στο βήμα 3, μην την ξαναπεράσεις.</p>
<form method="post" id="receipt-form"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="record_receipt">
<p><label>Ποσό που μπήκε στην τράπεζα (EUR) <input name="amount" required inputmode="decimal" pattern="(0|[1-9][0-9]{0,7})([.,][0-9]{1,2})?" title="Π.χ. 100 ή 100,50, χωρίς διαχωριστικά χιλιάδων" placeholder="π.χ. 100"></label></p>
<p><label>Πώς ταυτοποιείται η τραπεζική πίστωση; <select name="reference_kind" id="reference-kind"><option value="bank">Υπάρχει μοναδική αναφορά / ID της τράπεζας</option><option value="document" disabled>Δεν εμφανίζεται ID — χρήση τραπεζικού PDF</option></select></label></p>
<fieldset id="bank-reference-fields"><legend>Με τραπεζική αναφορά</legend><label>Μοναδική αναφορά / ID από την τράπεζα <input name="bank_reference" required minlength="6" maxlength="190" autocomplete="off"></label><small>Από τις λεπτομέρειες της κίνησης ή το PDF. Όχι η αιτιολογία του πελάτη, ούτε τυχαίος δικός σου αριθμός.</small></fieldset>
<fieldset id="document-reference-fields" hidden disabled><legend>Χωρίς εμφανές τραπεζικό ID</legend><p>Επίλεξε το αυθεντικό τραπεζικό PDF για αυτή την πίστωση. Υπολογίζεται ψηφιακό αποτύπωμα στον browser. <strong>Το αρχείο δεν ανεβαίνει και δεν αποθηκεύεται στο Portal.</strong> Κράτησέ το στο ασφαλές εταιρικό αρχείο σου.</p><label>Τραπεζικό PDF <input id="receipt-document" type="file" accept=".pdf,application/pdf" required></label><input type="hidden" name="document_sha256" id="document-sha256"><p id="document-status" role="status" aria-live="polite"></p><label><input type="checkbox" name="document_checked" value="1" required> Δεν εμφανίζεται μοναδικό τραπεζικό ID. Το PDF αφορά αυτή την πίστωση και έλεγξα ότι δεν έχει ήδη καταγραφεί, ακόμη και με άλλο αρχείο.</label><small>Το WN-DOC- είναι εσωτερική αναφορά τεκμηρίωσης, όχι τραπεζικό transaction ID. Ίδιο ποσό και ημερομηνία του πελάτη μπορεί να απαιτήσουν συμφωνία για αποφυγή διπλοκαταχώρισης.</small></fieldset>
<noscript><p>Για τεκμηρίωση PDF χρειάζεται JavaScript και ασφαλής σύνδεση HTTPS. Μην επινοήσεις τραπεζικό ID.</p></noscript>
<p><label>Ημερομηνία πραγματικής πίστωσης <input type="date" name="credited_on" required></label></p>
<p><label>Πού φυλάσσεται το αποδεικτικό και πώς έγινε η αντιστοίχιση με τον πελάτη; <textarea name="evidence" required minlength="20" maxlength="1900" placeholder="Αναφορά στο ασφαλές εταιρικό αρχείο και τεκμηρίωση αντιστοίχισης καταθέτη / πελάτη. Χωρίς IBAN ή κωδικούς."></textarea></label><small>20–1900 χαρακτήρες. Αν ο καταθέτης έχει άλλο όνομα, τεκμηρίωσε γιατί αφορά τον συγκεκριμένο πελάτη.</small></p>
<p><label><input type="checkbox" name="credited_checked" value="1" required> Έλεγξα την πραγματική συνολική πίστωση στον εταιρικό λογαριασμό και ότι ανήκει σε αυτόν τον πελάτη.</label></p>
<button>Καταγραφή κατάθεσης — μετά προχωρώ στην κατανομή</button></form></div>
<?php endif;?>
<?php if($storageReady):?><div class="workflow-step" id="allocation"><h2>3. Κατανομή χρημάτων στο domain ή στην κατασκευή</h2><p><strong>Δεν είναι νέα κατάθεση.</strong> Επιλέγεις μία από τις καταθέσεις του βήματος 2 και ορίζεις πόσα από αυτά τα χρήματα πληρώνουν την παραγγελία που βλέπεις τώρα.</p>
<?php if($receipts):?>
<h3>Καταθέσεις του πελάτη που έχουν ήδη καταγραφεί</h3><table><thead><tr><th>Κατάθεση / ημερομηνία</th><th>Ποσό τράπεζας</th><th>Κατανεμημένα</th><th>Διαθέσιμα</th></tr></thead><tbody>
<?php foreach($receipts as $receipt):?><tr><td>#<?=(int)$receipt['id']?> · <?=e($receipt['credited_on'])?></td><td><?=e(WnBankReceipts::money((int)$receipt['amount_minor']))?> EUR</td><td><?=e(WnBankReceipts::money((int)$receipt['allocated_minor']))?> EUR</td><td><?=e(WnBankReceipts::money((int)$receipt['amount_minor']-(int)$receipt['allocated_minor']))?> EUR</td></tr><?php endforeach;?></tbody></table>
<?php endif;?>
<?php if(!in_array(false,array_column($checks,'ok'),true) && $order['status']==='pending_payment' && in_array($order['payment_status'],['unpaid','partially_paid'],true)):?>
<?php if($receipts):?><h3>Πληρωμή <?=$isDomainOrder?'domain':'υπηρεσίας / κατασκευής'?> · παραγγελία #<?=$orderId?></h3><p>Παράδειγμα προκαταβολής 100,00 EUR: 25,69 EUR στο domain και 74,31 EUR στην κατασκευή. Μετά την πρώτη κατανομή άνοιξε την κατασκευή από το βήμα 1 και χρησιμοποίησε την ίδια κατάθεση για τα υπόλοιπα χρήματα. Τα ποσά του παραδείγματος δεν αποθηκεύονται αυτόματα.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="allocate_receipt">
<p><label>Πραγματική πίστωση <select name="receipt_id" required><option value="">Επίλεξε πίστωση</option><?php foreach($receipts as $receipt):if((int)$receipt['amount_minor']<=(int)$receipt['allocated_minor'])continue;?><option value="<?=(int)$receipt['id']?>">#<?=(int)$receipt['id']?> · <?=e($receipt['credited_on'])?> · <?=e(WnBankReceipts::money((int)$receipt['amount_minor']-(int)$receipt['allocated_minor']))?> EUR διαθέσιμα</option><?php endforeach;?></select></label></p>
<p><label>Ποσό από την κατάθεση για <?=$isDomainOrder?'το domain':'αυτή την υπηρεσία / κατασκευή'?> (EUR) <input name="amount" required inputmode="decimal" pattern="(0|[1-9][0-9]{0,7})([.,][0-9]{1,2})?" title="Θετικό ποσό με έως δύο δεκαδικά, χωρίς διαχωριστικά χιλιάδων"></label><small>Μόνο για την παραγγελία #<?=$orderId?>. Δεν μπορεί να υπερβαίνει το διαθέσιμο της κατάθεσης ή το ανεξόφλητο της παραγγελίας.</small></p>
<p><label>Τεκμηρίωση επιμερισμού (20–2000 χαρακτήρες) <textarea name="evidence" required minlength="20" maxlength="2000" placeholder="Κατανομή μέρους της συνολικής προκαταβολής για την παραγγελία domain. Το υπόλοιπο αφορά την κατασκευή."></textarea></label></p>
<p><label><input type="checkbox" name="credited_checked" value="1" required> Εγκρίνω την κατανομή από την ελεγμένη πίστωση του ίδιου πελάτη.</label></p>
<button>Κατανομή στην παραγγελία — χωρίς αγορά domain</button></form><?php endif;?>
<?php else:?><p>Η παραγγελία δεν επιδέχεται άλλη κατανομή. Αν εξοφλήθηκε το domain, άνοιξε την κατασκευή από το βήμα 1 και κατάνειμε εκεί το υπόλοιπο.</p><?php endif;?>
<?php if(!$receipts):?><p class="payment-note">Δεν έχει καταγραφεί κατάθεση για αυτόν τον πελάτη. Ολοκλήρωσε πρώτα το βήμα 2.</p><?php endif;?></div><?php endif;?>
<p><a href="/admin/iphost-automation.php">Αυτόματη αγορά μέσω API — ρύθμιση και κατάσταση ουράς</a> · <a href="/admin/iphost-registration.php?order_id=<?=$orderId?>">Έλεγχος ολοκλήρωσης κατοχύρωσης IPHOST</a></p><?php endif;?></section>
<?php if($credits):?><section class="panel"><h2>Επιβεβαιωμένες πιστώσεις (αμετάβλητο ιστορικό)</h2><?php foreach($credits as $credit):?><dl><?php foreach($credit as $key=>$value):?><dt><?=e($key)?></dt><dd><?=e((string)$value)?></dd><?php endforeach;?></dl><?php endforeach;?></section><?php endif;?>
</main></body></html>
