<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if(!admin()){http_response_code(403);exit('Forbidden');}
require_once __DIR__.'/../includes/iphost-registration-automation.php';
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
$error='';$notice='';$checks=[];$jobs=[];$settings=['enabled'=>false,'min_item'=>null];
try{
 if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
  if(!verify_csrf())throw new RuntimeException('Η συνεδρία έληξε. Ανανέωσε τη σελίδα.');
  $action=$_POST['action']??'';
  if($action==='install'){
   if(($_POST['backup_checked']??'')!=='1')throw new RuntimeException('Πάρε backup και επιβεβαίωσε την εγκατάσταση.');
   $sql=file_get_contents(__DIR__.'/../migrations/20261029-iphost-registration-queue.sql');
   if(!is_string($sql))throw new RuntimeException('Λείπει η σταθερή migration ουράς.');
   $sql=trim(str_replace(["\r\n","\r"],"\n",preg_replace('/^\xEF\xBB\xBF/','',$sql)));
   if(!hash_equals('cee1e62cb8fd50833216b160e87bfb4c1fff8eedb4f243f3cba4128ba3b27b7a',hash('sha256',$sql)))throw new RuntimeException('Το αρχείο migration διαφέρει. Δεν εκτελείται SQL.');
   $pdo->exec($sql);
   WnIphostRegistrationAutomation::requireStorage($pdo);
   $notice='Ο πίνακας ουράς είναι έτοιμος. Δεν ενεργοποιήθηκε αγορά.';
  }elseif($action==='enable' || $action==='disable'){
   if($action==='enable' && (($_POST['approve_api_charge']??'')!=='1' || ($_POST['cron_ready']??'')!=='1')){
    throw new RuntimeException('Απαιτείται έγκριση χρεώσεων API και εγκατεστημένο cron.');
   }
   WnIphostRegistrationAutomation::setEnabled($pdo,(int)$_SESSION['uid'],$action==='enable');
   $notice=$action==='enable'?'Η αυτόματη υποβολή ενεργοποιήθηκε για νέες παραγγελίες. Οι παλιές δεν υποβάλλονται χωρίς χωριστή έγκριση.':'Η αυτόματη υποβολή απενεργοποιήθηκε. Ήδη ξεκινήμενη εντολή μπορεί να ολοκληρωθεί.';
  }elseif($action==='enroll'){
   $order=filter_var($_POST['order_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
   $item=filter_var($_POST['item_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
   if(!$order || !$item || ($_POST['not_submitted']??'')!=='1')throw new RuntimeException('Επιβεβαίωσε ότι δεν έχει υποβληθεί αγορά από IPHOST ή άλλη εφαρμογή.');
   $result=WnIphostRegistrationAutomation::enqueue($pdo,$order,$item,(int)$_SESSION['uid'],true);
   $notice='Κατάσταση ουράς: '.$result['state'].'. Η πραγματική υποβολή εκτελείται από το cron. Μην ολοκληρώσεις παράλληλα το καλάθι IPHOST.';
  }else throw new RuntimeException('Μη έγκυρη ενέργεια.');
 }
 $checks=WnIphostRegistrationAutomation::storageChecks($pdo);$settings=WnIphostRegistrationAutomation::settings($pdo);
 if(!in_array(false,array_column($checks,'ok'),true)){
  $jobs=$pdo->query('SELECT q.order_id,q.order_item_id,q.domain,q.state,q.error_code,q.created_at,q.transport_started_at,q.finished_at,
   c.state AS create_state,c.http_status AS create_http_status,c.provider_order_id,c.observed_at AS create_observed_at
   FROM wn_iphost_registration_queue q LEFT JOIN wn_iphost_domain_create_outcomes c ON c.order_item_id=q.order_item_id
   ORDER BY q.id DESC LIMIT 50')->fetchAll(PDO::FETCH_ASSOC);
 }
}catch(Throwable $e){
 error_log('WN IPHOST automation admin: '.get_class($e));
 $error=$e instanceof PDOException?'Αποτυχία αποθήκευσης. Έλεγξε server logs. Μην επαναλάβεις πιθανή αγορά.':$e->getMessage();
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Αυτόματες αγορές domain | WebNexus</title><link rel="stylesheet" href="/assets/css/r22-control.css?v=2"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"><link rel="stylesheet" href="/assets/css/iphost-manual-control.css?v=20261029-4"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php';?>
<main class="manual-control"><header><small>WEBNEXUS · IPHOST API AUTOMATION · 20261029-3</small><h1>Αυτόματες αγορές domain</h1><p>Κατάσταση: <strong><?=$settings['enabled']?'ΕΝΕΡΓΗ':'ΑΝΕΝΕΡΓΗ'?></strong>. Η IPHOST διαχειρίζεται τη χρέωση της εταιρικής κάρτας βάσει της συμφωνίας σου. Το Portal δεν λαμβάνει στοιχεία κάρτας.</p></header>
<?php if($error):?><section class="panel" role="alert"><?=e($error)?></section><?php endif;?>
<?php if($notice):?><section class="panel" role="status"><?=e($notice)?></section><?php endif;?>
<section class="panel"><h2>Πώς λειτουργεί</h2><ol><li>Το domain εξοφλείται πλήρως με επιβεβαιωμένη τραπεζική κατανομή ή επαληθευμένη LIVE Merchant πληρωμή.</li><li>Το cron εξετάζει την παραγγελία και στέλνει μία εντολή API στην IPHOST. Απαιτούνται συνεπή στοιχεία κατόχου, snapshot, nameservers, διάρκεια και τιμή καταλόγου.</li><li>Η αποδοχή της εντολής εμφανίζεται ως submitted_unverified, όχι ως ολοκληρωμένη κατοχύρωση. Η τελική επιβεβαίωση παραμένει χωριστός έλεγχος μέχρι να τεκμηριωθεί το τελικό συμβόλαιο κατάστασης IPHOST.</li></ol><p>Αβεβαιότητα, timeout ή διακοπή μετά τη δέσμευση δεν επιτρέπουν αυτόματη επανάληψη. held / uncertain / παλιά dispatching χρειάζονται συμφωνία με την IPHOST. Η ανάγνωση της σελίδας δεν αγοράζει τίποτα.</p>
<p>Η εντολή API δεν περιέχει τεχνικό όριο χρέωσης: έλεγξε τους όρους IPHOST. Ελέγχεται η αποθηκευμένη τιμή προμηθευτή έναντι του τοπικού καταλόγου, όχι ζωντανή δεσμευτική προσφορά IPHOST. Η κάρτα δεν χρεώνεται από το Portal.</p></section>
<section class="panel"><h2>1. Εγκατάσταση και cron</h2><details><summary>Έλεγχοι αποθήκευσης</summary><table><tbody><?php foreach($checks as $check):?><tr><td><?=e($check['label'])?></td><td><?=$check['ok']?'PASS':'HOLD'?></td></tr><?php endforeach;?></tbody></table></details>
<?php if(in_array(false,array_column($checks,'ok'),true)):?><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="install"><label><input type="checkbox" name="backup_checked" value="1" required> Έχω backup βάσης και εγκρίνω τη δημιουργία του σταθερού πίνακα ουράς.</label><button>Εγκατάσταση ουράς — χωρίς αγορά</button></form><?php endif;?>
<p>Στον scheduler του hosting, κάθε λεπτό, με το πραγματικό απόλυτο path της εγκατάστασης:</p><pre>/path/to/php /absolute/portal/cli/iphost-registration-auto.php</pre><p>Μην χρησιμοποιήσεις Windows path στον server. Το CLI δεν εκτίθεται μέσω HTTP. Κράτησε τα σφάλματα cron ενεργά και παρακολούθησε τις εκτελέσεις.</p></section>
<section class="panel"><h2>2. Ενεργοποίηση νέων αγορών</h2>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="<?=$settings['enabled']?'disable':'enable'?>">
<?php if(!$settings['enabled']):?><label><input type="checkbox" name="approve_api_charge" value="1" required> Εγκρίνω αυτόματες πραγματικές API αγορές νέων domain μετά την πλήρη εξόφλησή τους και τις αντίστοιχες χρεώσεις IPHOST. Έχω επιβεβαιώσει τη χρέωση της εταιρικής κάρτας για API παραγγελίες.</label><label><input type="checkbox" name="cron_ready" value="1" required> Έχω ρυθμίσει και ελέγξει το cron και θα παρακολουθώ αποτυχίες / αβέβαιες υποβολές.</label><?php endif;?>
<button><?=$settings['enabled']?'Παύση νέων υποβολών API':'Ενεργοποίηση αυτόματων API αγορών'?></button></form><p>Οι παραγγελίες που υπήρχαν πριν από την πρώτη ενεργοποίηση δεν υποβάλλονται αυτόματα. Ελάχιστο item νέων παραγγελιών: <?=e((string)($settings['min_item']??'δεν έχει οριστεί'))?>.</p></section>
<section class="panel"><h2>3. Ρητή ένταξη υπάρχουσας παραγγελίας</h2><p>Βρες τον αριθμό παραγγελίας και το domain item στη σελίδα ελεγχόμενης κατοχύρωσης. Τυχόν υπάρχουσα δέσμευση πρέπει να είναι τεκμηριωμένα χειροκίνητη ΧΩΡΙΣ υποβολή. Δεν διαγράφεται το ιστορικό και δεν επιτρέπεται δεύτερη εντολή.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="enroll"><label>Παραγγελία # <input name="order_id" type="number" min="1" required></label><label>Domain item # <input name="item_id" type="number" min="1" required></label><label><input type="checkbox" name="not_submitted" value="1" required> Έλεγξα στην IPHOST ότι ΔΕΝ έχει υποβληθεί ή αγοραστεί το domain. Δεν θα ολοκληρώσω το καλάθι ούτε θα κάνω άλλη αγορά από δεύτερο σύστημα. Εγκρίνω μία πραγματική υποβολή μέσω API.</label><button>Έγκριση υπάρχουσας παραγγελίας για μία υποβολή API</button></form></section>
<section class="panel"><h2>Ουρά τελευταίων 50 εντολών</h2><p>Τα create_http_status / provider_order_id είναι αποθηκευμένες παρατηρήσεις της αρχικής απόπειρας, όχι νέα κλήση API. Κενό πεδίο σημαίνει ότι δεν καταγράφηκε τιμή. Ο HTTP κωδικός μόνος του δεν αποδεικνύει χρέωση, κατοχύρωση ή ασφαλή επανάληψη.</p><?php foreach($jobs as $job):?><h3><?=e($job['domain'])?> · <?=e($job['state'])?></h3><dl><?php foreach($job as $key=>$value):?><dt><?=e($key)?></dt><dd><?=e($value===null?'NOT_RECORDED':(string)$value)?></dd><?php endforeach;?></dl><p><a href="/admin/iphost-registration.php?order_id=<?=(int)$job['order_id']?>">Έλεγχος και τελική επιβεβαίωση</a></p><?php endforeach;?></section></main></body></html>
