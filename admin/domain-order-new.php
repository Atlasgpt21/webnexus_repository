<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if(!admin()){http_response_code(403);exit('Forbidden');}
require_once __DIR__.'/../includes/admin-domain-order.php';
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
function wn_ado_h(string $value):string{return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
$customerId=filter_var($_GET['customer_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0;
$input=['customer_id'=>$customerId?(string)$customerId:'','domain'=>'','years'=>''];
$error='';$preview=null;$requestKey='';$evidence='';
if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
    if(!is_string($_POST['csrf']??null)||!verify_csrf()){http_response_code(403);exit('Invalid CSRF token');}
    try{
        if(($_POST['action']??null)==='preview'){
            foreach(array_keys($input) as $key)$input[$key]=is_string($_POST[$key]??null)?$_POST[$key]:'';
            $preview=WnAdminDomainOrder::preview($pdo,$_POST);
            $requestKey=bin2hex(random_bytes(32));
            if(!isset($_SESSION['wn_admin_domain_quotes'])||!is_array($_SESSION['wn_admin_domain_quotes']))$_SESSION['wn_admin_domain_quotes']=[];
            foreach($_SESSION['wn_admin_domain_quotes'] as $key=>$quote){
                if(!is_array($quote)||($quote['expires']??0)<time())unset($_SESSION['wn_admin_domain_quotes'][$key]);
            }
            if(count($_SESSION['wn_admin_domain_quotes'])>=10)throw new RuntimeException('Υπάρχουν πολλές ενεργές προεπισκοπήσεις. Περίμενε 10 λεπτά ή ολοκλήρωσε μία.');
            $_SESSION['wn_admin_domain_quotes'][$requestKey]=['preview'=>$preview,'expires'=>time()+600];
        }elseif(($_POST['action']??null)==='create'){
            $requestKey=is_string($_POST['request_key']??null)?$_POST['request_key']:'';
            $review=$_SESSION['wn_admin_domain_quotes'][$requestKey]??null;
            if(!preg_match('/^[a-f0-9]{64}$/D',$requestKey)||!is_array($review)||$review['expires']<time()){
                throw new RuntimeException('Η προεπισκόπηση έληξε. Έλεγξε πρώτα τις παραγγελίες για τυχόν προηγούμενη υποβολή.');
            }
            $preview=$review['preview'];
            $input=['customer_id'=>(string)$preview['customer_id'],'domain'=>$preview['quote']['domain'],'years'=>(string)intdiv($preview['quote']['months'],12)];
            $evidence=is_string($_POST['evidence']??null)?trim($_POST['evidence']):'';
            if(($_POST['mandate']??null)!=='1'||($_POST['owner_checked']??null)!=='1'||($_POST['quote_accepted']??null)!=='1'){
                throw new RuntimeException('Επιβεβαίωσε την ανάθεση, τον κάτοχο και την τιμή/διάρκεια.');
            }
            $orderId=WnAdminDomainOrder::create($pdo,(int)$_SESSION['uid'],$preview,$requestKey,$evidence);
            // Retain the short-lived token so a replay resolves to the same audited order.
            header('Location: /admin/domain-order-new.php?created_order_id='.$orderId,true,303);exit;
        }else{throw new InvalidArgumentException('Μη έγκυρη ενέργεια.');}
    }catch(Throwable $e){
        http_response_code(409);
        error_log('WN admin domain order: '.get_class($e).' '.$e->getMessage());
        $error=($e instanceof InvalidArgumentException||($e instanceof RuntimeException&&!($e instanceof PDOException)))?$e->getMessage():'Η παραγγελία δεν επιβεβαιώθηκε. Έλεγξε τις παραγγελίες και το PHP log πριν από νέα υποβολή.';
    }
}
$createdId=filter_var($_GET['created_order_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0;
$created=null;$customers=[];
try{
    $customers=$pdo->query("SELECT id,name FROM users WHERE role='client' AND status='active' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
    if($createdId){
        $q=$pdo->prepare("SELECT o.id,o.user_id,o.total,o.status,o.payment_status,oi.reference,s.registration_months,s.pointer_contact_handle FROM orders o JOIN order_items oi ON oi.order_id=o.id JOIN domain_registration_snapshots s ON s.order_item_id=oi.id AND s.order_id=o.id WHERE o.id=? AND o.order_source='admin' AND oi.item_type='domain_registration'");
        $q->execute([$createdId]);$created=$q->fetch(PDO::FETCH_ASSOC);
        if(!$created)throw new RuntimeException('Η παραγγελία δεν βρέθηκε.');
    }
}catch(Throwable $e){
    http_response_code(503);error_log('WN admin domain order load: '.get_class($e).' '.$e->getMessage());
    $error='Δεν ήταν δυνατή η φόρτωση πελατών ή παραγγελίας. Έλεγξε το PHP log.';$created=null;
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Παραγγελία domain για πελάτη | WebNexus</title><link rel="stylesheet" href="/assets/css/r22-control.css?v=2"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"><link rel="stylesheet" href="/assets/css/admin-domain-order.css?v=1"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php';?>
<main class="admin-domain-order"><header><small>WEBNEXUS · ADMIN DOMAIN ORDER · 20261029-1</small><h1>Παραγγελία domain για πελάτη</h1><p>Χωρίς σύνδεση του πελάτη. Η παραγγελία καταχωρίζεται στον λογαριασμό του, όχι στον διαχειριστή.</p></header>
<?php if($error!==''):?><section class="panel" role="alert"><?=wn_ado_h($error)?></section><?php endif;?>
<?php if($created):?><section class="panel"><h2>Παραγγελία #<?=(int)$created['id']?></h2><p><?=wn_ado_h($created['reference'])?> · <?=(int)$created['registration_months']?> μήνες · <?=wn_ado_h((string)$created['total'])?> EUR</p><p>Κατάσταση: <?=wn_ado_h($created['status'])?> · Πληρωμή: <?=wn_ado_h($created['payment_status'])?> · IPHOST Contact <?=wn_ado_h((string)$created['pointer_contact_handle'])?></p><p>Η δημιουργία της παραγγελίας δεν χρεώνει ούτε κατοχυρώνει το domain. Η καταχώριση δεν αποτελεί κράτηση του domain.</p>
<ol><li><a href="/admin/customer.php?id=<?=(int)$created['user_id']?>">Προβολή πελάτη</a></li><li><a href="/admin/bank-transfer-confirmation.php?order_id=<?=(int)$created['id']?>">Δική σου επιβεβαίωση πραγματικής τραπεζικής πίστωσης</a></li><li><a href="/admin/iphost-registration.php?order_id=<?=(int)$created['id']?>">Ελεγχόμενη κατοχύρωση, μόνο μετά την πλήρη εξόφληση</a></li></ol></section><?php endif;?>
<section class="panel"><h2>1. Πελάτης και domain</h2><form method="post"><input type="hidden" name="csrf" value="<?=wn_ado_h(csrf())?>"><input type="hidden" name="action" value="preview">
<label>Υπάρχων ενεργός πελάτης <select name="customer_id" required><option value="">Επίλεξε πελάτη</option><?php foreach($customers as $customer):?><option value="<?=(int)$customer['id']?>" <?=$input['customer_id']===(string)$customer['id']?'selected':''?>>#<?=(int)$customer['id']?> · <?=wn_ado_h($customer['name'])?></option><?php endforeach;?></select></label>
<label>Domain <input name="domain" required maxlength="253" placeholder="example.gr" value="<?=wn_ado_h($input['domain'])?>"></label>
<label>Διάρκεια σε έτη <input name="years" type="number" min="1" max="20" placeholder="Συντομότερη διαθέσιμη" value="<?=wn_ado_h($input['years'])?>"></label><p>Κενή διάρκεια: επιλέγεται η συντομότερη διαθέσιμη στον κατάλογο IPHOST. Η τελική διάρκεια εμφανίζεται πριν την επιβεβαίωση. Δεν προστίθενται hosting ή κατασκευή.</p>
<button type="submit">Έλεγχος διαθεσιμότητας και προεπισκόπηση</button></form></section>
<?php if($preview!==null && $requestKey!=='' && isset($_SESSION['wn_admin_domain_quotes'][$requestKey])):
 $q=$preview['quote'];$owner=$preview['customer']['snapshot'];?>
<section class="panel"><h2>2. Έλεγχος κατόχου και εμπορικών στοιχείων</h2><dl>
<dt>Domain</dt><dd><?=wn_ado_h($q['domain'])?></dd><dt>Διάρκεια</dt><dd><?=intdiv($q['months'],12)?> έτη (<?=$q['months']?> μήνες)</dd>
<dt>Σύνολο με ΦΠΑ 24%</dt><dd><?=wn_ado_h($q['gross'])?> EUR</dd><dt>Καθαρή αξία</dt><dd><?=wn_ado_h($q['net'])?> EUR</dd>
<dt>Κάτοχος</dt><dd><?=wn_ado_h($owner['organization']??$owner['full_name'])?> · Πελάτης #<?=$preview['customer_id']?> · IPHOST <?=wn_ado_h($preview['customer']['contact_id'])?></dd>
<dt>Επικοινωνία κατόχου</dt><dd><?=wn_ado_h($owner['email'])?> · <?=wn_ado_h($owner['phone'])?></dd><dt>Διεύθυνση κατόχου</dt><dd><?=wn_ado_h(implode(', ',[$owner['address_line1'],$owner['city'],$owner['state_province'],$owner['postal_code'],$owner['country_code']]))?></dd>
<dt>Nameservers</dt><dd><?=wn_ado_h(implode(' / ',$q['nameservers']))?></dd><dt>Πληρωμή</dt><dd>Τραπεζική κατάθεση, με χωριστή επιβεβαίωση admin</dd></dl>
<p>Τεχνική επαφή στη ροή κατοχύρωσης: WebNexus (141415). Κάτοχος παραμένει ο πελάτης. Η διαθεσιμότητα δεν είναι δέσμευση domain. Η προσφορά λήγει σε 10 λεπτά.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=wn_ado_h(csrf())?>"><input type="hidden" name="action" value="create"><input type="hidden" name="request_key" value="<?=wn_ado_h($requestKey)?>">
<label class="check"><input type="checkbox" name="mandate" value="1" required> Έχω ανάθεση από τον πελάτη για την αγορά και διαχείριση του συγκεκριμένου domain.</label>
<label class="check"><input type="checkbox" name="owner_checked" value="1" required> Έλεγξα τον πελάτη, τον νόμιμο κάτοχο και τα στοιχεία επικοινωνίας.</label>
<label class="check"><input type="checkbox" name="quote_accepted" value="1" required> Επιβεβαιώνω την παραπάνω τιμή, διάρκεια και nameservers εκ μέρους του πελάτη.</label>
<label>Τεκμηρίωση ανάθεσης (20–1000 χαρακτήρες) <textarea name="evidence" required minlength="20" maxlength="1000" placeholder="Π.χ. ημερομηνία και αναφορά συμφωνίας, χωρίς προσωπικά δεδομένα ή κωδικούς."><?=wn_ado_h($evidence)?></textarea></label>
<button type="submit">Δημιουργία παραγγελίας — χωρίς χρέωση ή κατοχύρωση</button></form></section><?php endif;?>
<section class="panel"><p>Η ενέργεια καταγράφεται ως εντολή διαχειριστή βάσει ανάθεσης, όχι ως αποδοχή όρων από τον ίδιο τον πελάτη. Δεν αλλάζει το προφίλ, δεν στέλνει κωδικούς και δεν δημιουργεί επαφή IPHOST. Προκαταβολή δεν αρκεί για κατοχύρωση: απαιτείται πλήρης εξόφληση του domain.</p><a href="/admin/orders.php">Όλες οι παραγγελίες</a></section></main></body></html>
