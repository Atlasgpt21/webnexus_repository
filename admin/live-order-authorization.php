<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/live-order-authorization.php';
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$error=''; $preview=null;
if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
    try {
        if (!verify_csrf()) throw new RuntimeException('Η συνεδρία έληξε. Ανανέωσε τη σελίδα.');
        if (($_POST['action']??null)==='preview') {
            $id=filter_var($_POST['order_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if (!$id) throw new InvalidArgumentException('Μη έγκυρη παραγγελία.');
            $preview=WnLiveOrderAuthorization::preview($pdo,(int)$id);
            $preview['token']=bin2hex(random_bytes(32));
            $preview['expires']=time()+600;
            $_SESSION['wn_live_order_preview']=$preview;
        } elseif (($_POST['action']??null)==='approve') {
            $preview=$_SESSION['wn_live_order_preview']??null;
            $token=$_POST['token']??null;
            if (!is_array($preview) || !is_string($token) || !hash_equals((string)$preview['token'],$token) ||
                (int)$preview['expires']<time()) throw new RuntimeException('Η προεπισκόπηση έληξε. Έλεγξε ξανά την παραγγελία.');
            $pilot=($preview['order']['order_source']??'')==='revolut_live_pilot';
            if ($pilot) {
                if (($_POST['pilot_own_card']??null)!=='1' || ($_POST['pilot_real_charge']??null)!=='1' ||
                    ($_POST['amount_checked']??null)!=='1') throw new InvalidArgumentException('Επιβεβαίωσε τον εσωτερικό έλεγχο με δική σου κάρτα και την πραγματική χρέωση 1 €.');
            } elseif (($_POST['real_order']??null)!=='1' || ($_POST['payment_due']??null)!=='1' ||
                ($_POST['amount_checked']??null)!=='1') {
                throw new InvalidArgumentException('Επιβεβαίωσε την πραγματική παραγγελία, το ποσό και ότι η πληρωμή οφείλεται τώρα.');
            }
            $reason=is_string($_POST['reason']??null)?trim($_POST['reason']):'';
            if ($pilot) WnLiveOrderAuthorization::approvePilot($pdo,(int)$_SESSION['uid'],(int)$preview['order']['id'],$reason,(string)$preview['hash']);
            else WnLiveOrderAuthorization::approve($pdo,(int)$_SESSION['uid'],(int)$preview['order']['id'],$reason,(string)$preview['hash']);
            unset($_SESSION['wn_live_order_preview']);
            header('Location: /admin/live-order-authorization.php?approved=1',true,303); exit;
        } else {
            throw new InvalidArgumentException('Μη έγκυρη ενέργεια.');
        }
    } catch (Throwable $e) {
        error_log('Live order authorization: '.get_class($e));
        $error=($e instanceof InvalidArgumentException || ($e instanceof RuntimeException && !($e instanceof PDOException)))
            ? $e->getMessage() : 'Η έγκριση δεν ολοκληρώθηκε. Έλεγξε τα server logs.';
    }
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Έγκριση πληρωμής παραγγελίας</title>
<link rel="stylesheet" href="/assets/css/r22-control.css?v=2"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main style="max-width:900px;margin:2rem auto;padding:1rem"><h1>Έγκριση πραγματικής πληρωμής</h1>
<p>Η έγκριση δεν πραγματοποιεί χρέωση. Κανονικές παραγγελίες εγκρίνονται μόνο όταν οφείλονται. Μια ειδικά χαρακτηρισμένη εσωτερική δοκιμή εγκρίνεται ξεχωριστά, μόνο για πραγματική χρέωση 1 € με δική σου κάρτα.</p>
<?php if ($error!==''): ?><p role="alert"><?=e($error)?></p><?php endif; ?>
<?php if (($_GET['approved']??'')==='1'): ?><p role="status">Η έγκριση αποθηκεύτηκε. Δεν πραγματοποιήθηκε χρέωση.</p><?php endif; ?>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="preview">
<label>Αριθμός παραγγελίας <input name="order_id" type="number" min="1" required></label> <button type="submit">Έλεγχος παραγγελίας</button></form>
<?php if ($preview): $order=$preview['order']; $pilot=$order['order_source']==='revolut_live_pilot'; ?><section><h2>Παραγγελία #<?=(int)$order['id']?></h2>
<?php if ($pilot): ?><p><strong>Εσωτερική δοκιμή Revolut — δεν αφορά υπηρεσία προς παράδοση.</strong></p><?php endif; ?>
<p>Πελάτης #<?=(int)$order['user_id']?> · Σύνολο <?=e((string)$order['total'])?> <?=e((string)$order['currency'])?></p>
<ul><?php foreach ($preview['items'] as $item): ?><li><?=e((string)$item['description'])?> · <?=e((string)$item['reference'])?> · <?=(int)$item['quantity']?> × <?=e((string)$item['unit_gross'])?> €</li><?php endforeach; ?></ul>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="approve">
<input type="hidden" name="token" value="<?=e($preview['token'])?>">
<?php if ($pilot): ?>
<p><label><input type="checkbox" name="pilot_own_card" value="1" required> Ο επιλεγμένος λογαριασμός και η κάρτα είναι δικά μου για την εσωτερική δοκιμή.</label></p>
<p><label><input type="checkbox" name="pilot_real_charge" value="1" required> Κατανοώ ότι η δοκιμή δημιουργεί πραγματική χρέωση 1 € και ότι η επιστροφή δεν είναι αυτόματη.</label></p>
<?php else: ?>
<p><label><input type="checkbox" name="real_order" value="1" required> Είναι πραγματική παραγγελία, όχι δοκιμή.</label></p>
<p><label><input type="checkbox" name="payment_due" value="1" required> Η συμφωνία επιτρέπει να ζητηθεί πληρωμή τώρα.</label></p>
<?php endif; ?>
<p><label><input type="checkbox" name="amount_checked" value="1" required> Έλεγξα τον πελάτη, τις υπηρεσίες και το ποσό.</label></p>
<p><label>Τεκμηρίωση ελέγχου <textarea name="reason" minlength="20" maxlength="1000" required></textarea></label></p>
<p>Μην εισάγεις κωδικούς, στοιχεία κάρτας ή προσωπικά δεδομένα στην τεκμηρίωση.</p>
<button type="submit">Έγκριση πληρωμής με κάρτα</button></form></section><?php endif; ?>
</main></body></html>
