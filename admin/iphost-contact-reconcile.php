<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if(!admin()){http_response_code(403);exit('Forbidden');}
require_once __DIR__.'/../includes/iphost-contact-reconcile.php';
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
if(empty($_SESSION['wn_contact_reconcile_csrf']))$_SESSION['wn_contact_reconcile_csrf']=bin2hex(random_bytes(32));
function wn_cr_h(string $value):string{return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
$customer='';$contact='';$error='';$success=false;$checks=null;$preview=null;
if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
    $csrf=$_POST['csrf']??null;
    if(!is_string($csrf)||!hash_equals($_SESSION['wn_contact_reconcile_csrf'],$csrf)){http_response_code(403);exit('Invalid CSRF token');}
    try{
        foreach(['customer_id','contact_id','action'] as $key){
            if(!is_string($_POST[$key]??null))throw new RuntimeException('HOLD: invalid input.');
        }
        $customer=trim($_POST['customer_id']);$contact=trim($_POST['contact_id']);
        if(!preg_match('/^[1-9][0-9]{0,8}$/D',$customer)||!preg_match('/^[1-9][0-9]{0,17}$/D',$contact))throw new RuntimeException('HOLD: invalid IDs.');
        if($_POST['action']==='inspect'){
            unset($_SESSION['wn_contact_reconcile_preview']);
            $payload=wn_sync_payload($pdo,(int)$customer);
            if(wn_iphost_business_name_limit_exceeded($payload))throw new RuntimeException('HOLD: business name exceeds 60 characters.');
            $checks=wn_contact_reconcile_get($pdo,$contact,$payload);
            $preview=['customer_id'=>$customer,'contact_id'=>$contact,'hash'=>wn_contact_reconcile_hash($payload),'expires'=>time()+600];
            $_SESSION['wn_contact_reconcile_preview']=$preview;
        }elseif($_POST['action']==='bind'){
            $review=$_SESSION['wn_contact_reconcile_preview']??null;
            unset($_SESSION['wn_contact_reconcile_preview']);
            if(!is_array($review)||$review['expires']<time()||$review['customer_id']!==$customer||$review['contact_id']!==$contact ||
                ($_POST['attest']??null)!=='1'||($_POST['typed_contact']??null)!==$contact||!is_string($_POST['evidence']??null)){
                throw new RuntimeException('HOLD: fresh preview and explicit company-form confirmation required.');
            }
            wn_contact_reconcile_bind($pdo,(int)$_SESSION['uid'],(int)$customer,$contact,$review['hash'],$_POST['evidence']);
            $success=true;
        }else{throw new RuntimeException('HOLD: unknown action.');}
    }catch(Throwable $e){
        http_response_code(409);
        error_log('WN contact reconciliation: '.get_class($e).' '.$e->getMessage());
        $error=$e instanceof RuntimeException&&!$e instanceof PDOException?$e->getMessage():'HOLD: reconciliation failed. Inspect the server log.';
    }
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>IPHOST Contact Reconciliation</title><link rel="stylesheet" href="/assets/css/r22-control.css?v=2"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php';?>
<main><header><h1>Σύνδεση ήδη δημιουργημένης εταιρικής επαφής IPHOST</h1><p>Μόνο GET στην IPHOST. Καμία δημιουργία, ενημέρωση επαφής, χρέωση ή αγορά domain.</p></header>
<section class="panel">
<?php if($error!==''):?><p role="alert"><?=wn_cr_h($error)?></p><?php endif;?>
<?php if($success):?><h2>Η σύνδεση αποθηκεύτηκε με καταγραφή χειροκίνητου ελέγχου.</h2><p>Customer #<?=wn_cr_h($customer)?> / Contact <?=wn_cr_h($contact)?></p><a href="/admin/iphost-contact-sync-status.php?id=<?=wn_cr_h($customer)?>">Έλεγχος αποθηκευμένης κατάστασης</a><?php endif;?>
<form method="post"><input type="hidden" name="csrf" value="<?=wn_cr_h($_SESSION['wn_contact_reconcile_csrf'])?>"><input type="hidden" name="action" value="inspect">
<p><label>Customer ID <input name="customer_id" required pattern="[1-9][0-9]{0,8}" value="<?=wn_cr_h($customer)?>"></label></p>
<p><label>IPHOST Contact ID <input name="contact_id" required pattern="[1-9][0-9]{0,17}" value="<?=wn_cr_h($contact)?>"></label></p>
<button type="submit">Έλεγχος υπάρχουσας επαφής — GET only</button></form>
<?php if($preview!==null):?>
<h2>Τα συγκρίσιμα πεδία API συμφωνούν</h2><ul><?php foreach(array_keys($checks) as $field):?><li><?=wn_cr_h($field)?>: MATCH</li><?php endforeach;?></ul>
<p>Αυτό δεν πιστοποιεί όλα τα πεδία. Έλεγξε στην επίσημη φόρμα IPHOST τον εταιρικό τύπο, επωνυμία, διεθνείς μορφές, ΑΦΜ, διεύθυνση, χώρα και όλα τα τηλέφωνα. Η σύνδεση είναι χειροκίνητη συμφωνία στοιχείων, όχι αυτόματη πιστοποίηση νομικού δικαιούχου ή έγκριση κατοχύρωσης.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=wn_cr_h($_SESSION['wn_contact_reconcile_csrf'])?>"><input type="hidden" name="action" value="bind">
<input type="hidden" name="customer_id" value="<?=wn_cr_h($customer)?>"><input type="hidden" name="contact_id" value="<?=wn_cr_h($contact)?>">
<p><label><input type="checkbox" name="attest" value="1" required> Έλεγξα όλα τα παραπάνω στην επαφή IPHOST και συμφωνούν με τον συγκεκριμένο πελάτη.</label></p>
<p><label>Πληκτρολόγησε ξανά το Contact ID <input name="typed_contact" required></label></p>
<p><label>Τεκμηρίωση ελέγχου (20–1000 χαρακτήρες, χωρίς προσωπικά στοιχεία) <textarea name="evidence" required minlength="20" maxlength="1000"></textarea></label></p>
<button type="submit">Αποθήκευση σύνδεσης — μόνο τοπική εγγραφή</button></form>
<?php endif;?>
<p>Επιτρέπεται μόνο υπάρχουσα ασύνδετη απόπειρα με HTTP 422. Δεν διαγράφεται το ιστορικό: η προηγούμενη κατάσταση και τα hashes διατηρούνται στο audit. Αποτυχία audit ακυρώνει τη σύνδεση.</p>
</section></main></body></html>
