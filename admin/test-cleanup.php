<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/test-cleanup.php';
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
$preview=null; $deleted=null; $error=''; $rehearsed=false;
if (!in_array($_SERVER['REQUEST_METHOD']??'',['GET','POST'],true)) {
    header('Allow: GET, POST'); http_response_code(405); exit('Method not allowed');
}
try {
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if (!verify_csrf()) throw new RuntimeException('HOLD: invalid CSRF token.');
        $action=$_POST['action']??'';
        if ($action==='preview') {
            $preview=WnTestCleanup::inspect($pdo,(int)$_SESSION['uid']);
            $_SESSION['wn_cleanup_preview']=['digest'=>$preview['digest'],'expires'=>time()+600];
            unset($_SESSION['wn_cleanup_rehearsal']);
        } elseif ($action==='rehearse') {
            $saved=$_SESSION['wn_cleanup_preview']??null;
            unset($_SESSION['wn_cleanup_rehearsal']);
            if (!is_array($saved) || ($saved['expires']??0)<time() ||
                !is_string($saved['digest']??null) || !is_string($_POST['digest']??null) ||
                !hash_equals($saved['digest'],$_POST['digest'])) {
                throw new RuntimeException('HOLD: preview missing or expired.');
            }
            WnTestCleanup::execute($pdo,(int)$_SESSION['uid'],$saved['digest'],true);
            $preview=WnTestCleanup::inspect($pdo,(int)$_SESSION['uid']);
            if (!hash_equals($saved['digest'],$preview['digest'])) throw new RuntimeException('HOLD: data changed after rehearsal.');
            $_SESSION['wn_cleanup_rehearsal']=$preview['digest'];
            $rehearsed=true;
        } elseif ($action==='execute') {
            $saved=$_SESSION['wn_cleanup_preview']??null;
            $rehearsalDigest=$_SESSION['wn_cleanup_rehearsal']??null;
            unset($_SESSION['wn_cleanup_preview']);
            unset($_SESSION['wn_cleanup_rehearsal']);
            if (!is_array($saved) || ($saved['expires']??0)<time() ||
                !is_string($saved['digest']??null) || !is_string($_POST['digest']??null) ||
                !hash_equals($saved['digest'],$_POST['digest'])) {
                throw new RuntimeException('HOLD: preview missing or expired.');
            }
            if (!is_string($rehearsalDigest) || !hash_equals($saved['digest'],$rehearsalDigest)) {
                throw new RuntimeException('HOLD: successful rollback rehearsal required for this exact preview.');
            }
            foreach (['backup','maintenance','external','retention'] as $confirmation) {
                if (($_POST[$confirmation]??'')!=='1') throw new RuntimeException('HOLD: all operational confirmations are required.');
            }
            if (($_POST['confirmation']??'')!=='CLEAR TEST CUSTOMERS AND ORDERS') {
                throw new RuntimeException('HOLD: confirmation text does not match.');
            }
            $deleted=WnTestCleanup::execute($pdo,(int)$_SESSION['uid'],$saved['digest']);
        } else {
            throw new RuntimeException('HOLD: unknown action.');
        }
    }
} catch (Throwable $e) {
    error_log('WN scoped cleanup failed: '.get_class($e).' '.$e->getMessage());
    http_response_code(409);
    $error=$e instanceof RuntimeException && str_starts_with($e->getMessage(),'HOLD:')
        ?$e->getMessage():'HOLD: cleanup failed. Check server logs privately. If the connection failed during commit, verify current data before retrying.';
}
?>
<!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Scoped Test Cleanup | WebNexus</title><link rel="stylesheet" href="/assets/css/r22-control.css?v=2">
<link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main><h1>Καθαρισμός δοκιμαστικών πελατών και συναλλαγών</h1>
<section class="panel"><p>Η προεπισκόπηση δεν διαγράφει δεδομένα. Η εκτέλεση διαγράφει τα σχετικά δεδομένα, μαζί με την τοπική αρχειοθετημένη LIVE πληρωμή και τα τεχνικά payment/contact ledgers.</p>
<p>Διατηρούνται: διαχειριστές και τα στοιχεία ασφαλείας τους, audit_log, ρυθμίσεις, κλειδιά, τιμές, HPF, hosting packages, περιεχόμενο, mail accounts, monitored domains και system portal notifications. Αυτές οι λίστες δεν αποτελούν παραγγελίες πελατών.</p>
<p>Δεν γίνεται ακύρωση, επιστροφή χρημάτων ή διαγραφή στη Revolut/IPHOST. Οι Sandbox #17/#18 παραμένουν εξωτερικά όπως είναι. Διαγραφή της σύνδεσης IPHOST σημαίνει ότι νέα εγγραφή πελάτη μπορεί να δημιουργήσει νέα επαφή. Μην επανεγγράψεις τον πελάτη πριν οριστεί ο χειρισμός της υπάρχουσας επαφής.</p>
<p>Δεν διαγράφονται backup ή λογιστικά αποδεικτικά εκτός της βάσης. Δεν μηδενίζονται AUTO_INCREMENT και δεν επαναχρησιμοποιούνται παλιά IDs.</p></section>
<?php if($error!==''): ?><section class="panel" role="alert"><?=e($error)?></section><?php endif; ?>
<?php if($deleted!==null): ?><section class="panel"><h2>Ο καθαρισμός ολοκληρώθηκε και έγινε commit</h2>
<p>Διαγράφηκαν <?=(int)array_sum($deleted)?> εγγραφές. Οι προστατευμένες εγγραφές ελέγχθηκαν αμετάβλητες και καταγράφηκε audit εντός της συναλλαγής. Αφαίρεσε το προσωρινό εργαλείο από το hosting.</p></section>
<?php else: ?><section class="panel"><form method="post">
<input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="preview">
<button type="submit">Προεπισκόπηση μόνο — χωρίς διαγραφή</button></form></section><?php endif; ?>
<?php if($preview!==null): ?><section class="panel"><h2>Συγκεκριμένο τρέχον εύρος διαγραφής</h2>
<p>Ισχύει για 10 λεπτά και μόνο εφόσον δεν αλλάξει κανένα δεδομένο της βάσης. Άγνωστοι πίνακες, triggers, εξαρτήσεις ή αποτυχία ελέγχων μπλοκάρουν την εκτέλεση.</p>
<table><tr><th>Πίνακας</th><th>Εγγραφές προς διαγραφή</th></tr>
<?php foreach($preview['counts'] as $table=>$count): ?><tr><td><?=e($table)?></td><td><?=(int)$count?></td></tr><?php endforeach; ?>
</table>
<?php if(!$rehearsed): ?><p>Πριν ενεργοποιηθεί η οριστική εκτέλεση απαιτείται δοκιμή στην πραγματική βάση: οι ίδιες διαγραφές και έλεγχοι μέσα σε συναλλαγή, υποχρεωτικό rollback και επανέλεγχος επαναφοράς. Μπορεί να δεσμεύσει προσωρινά πίνακες. Δεν καλεί παρόχους. Ενδέχεται να αφήσει μόνο κενό στην αρίθμηση audit λόγω AUTO_INCREMENT.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>">
<input type="hidden" name="action" value="rehearse"><input type="hidden" name="digest" value="<?=e($preview['digest'])?>">
<button type="submit">Δοκιμή με υποχρεωτικό rollback — χωρίς commit</button></form>
<?php else: ?><p><strong>Η δοκιμή διαγραφής/rollback πέρασε και επαληθεύτηκε η επαναφορά των δεδομένων.</strong></p>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>">
<input type="hidden" name="action" value="execute"><input type="hidden" name="digest" value="<?=e($preview['digest'])?>">
<p><label><input type="checkbox" name="backup" value="1" required> Έχω πρόσφατο πλήρες backup και επιβεβαιωμένη δυνατότητα επαναφοράς.</label></p>
<p><label><input type="checkbox" name="maintenance" value="1" required> Έχω σταματήσει προσωρινά checkout, εγγραφές/αλλαγές πελατών και σχετικά cron/workers. Δεν εκκρεμεί εξωτερική κλήση από worker.</label></p>
<p><label><input type="checkbox" name="external" value="1" required> Κατανοώ ότι δεν ακυρώνονται εξωτερικές πράξεις και ότι διαγράφονται οι τοπικές αναφορές/συνδέσεις. Δεν θα επανεγγράψω πελάτη πριν ελεγχθεί η υπάρχουσα IPHOST επαφή.</label></p>
<p><label><input type="checkbox" name="retention" value="1" required> Τα απαιτούμενα αποδεικτικά πραγματικής χρέωσης παραμένουν διαθέσιμα εκτός αυτής της βάσης.</label></p>
<p><label>Γράψε CLEAR TEST CUSTOMERS AND ORDERS <input type="text" name="confirmation" required autocomplete="off"></label></p>
<button type="submit">Οριστική διαγραφή του παραπάνω εύρους</button>
</form><?php endif; ?></section><?php endif; ?></main></body></html>
