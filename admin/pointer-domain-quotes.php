<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/pointer-domain-quotes.php';
require_once __DIR__.'/../includes/pointer-readonly.php';
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$error=''; $preview=null;
if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
    try {
        if (!verify_csrf()) throw new RuntimeException('Η συνεδρία έληξε. Ανανέωσε τη σελίδα.');
        $action=$_POST['action']??null;
        if ($action==='preview') {
            $domain=is_string($_POST['domain']??null)?trim($_POST['domain']):'';
            $suffix=is_string($_POST['suffix']??null)?trim($_POST['suffix']):'';
            $months=filter_var($_POST['months']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>12,'max_range'=>120]]);
            $cost=is_string($_POST['cost']??null)?str_replace(',','.',trim($_POST['cost'])):'';
            $evidence=is_string($_POST['evidence']??null)?trim($_POST['evidence']):'';
            if (!wn_pointer_quote_domain($domain) || !$months || $months%12!==0 ||
                mb_strlen($evidence,'UTF-8')<20 || mb_strlen($evidence,'UTF-8')>1000 ||
                ($_POST['cost_verified']??null)!=='1') {
                throw new InvalidArgumentException('Συμπλήρωσε έγκυρο domain, διάρκεια, κόστος και τεκμηρίωση ελέγχου.');
            }
            if (!wn_pointer_readonly_check($pdo,$domain,$suffix)) throw new RuntimeException('Το domain δεν επιβεβαιώθηκε διαθέσιμο από την Pointer.');
            $q=$pdo->query('SELECT registration_markup_pct,vat_pct,rounding_mode,minimum_margin,premium_threshold,premium_markup_pct,premium_minimum_margin FROM domain_pricing_rules WHERE id=1');
            $rules=$q->fetch(PDO::FETCH_ASSOC);
            if (!$rules) throw new RuntimeException('Δεν βρέθηκαν οι κανόνες τιμολόγησης.');
            $preview=['domain'=>$domain,'suffix'=>$suffix,'months'=>(int)$months,'cost'=>$cost,
                'evidence'=>$evidence,'amounts'=>wn_pointer_quote_amounts($cost,$rules),
                'token'=>bin2hex(random_bytes(32)),'expires'=>time()+600];
            $_SESSION['wn_pointer_quote_preview']=$preview;
        } elseif ($action==='save') {
            $preview=$_SESSION['wn_pointer_quote_preview']??null;
            $token=$_POST['token']??null;
            if (!is_array($preview) || !is_string($token) || !hash_equals((string)$preview['token'],$token) ||
                (int)$preview['expires']<time() || ($_POST['confirm']??null)!=='1') {
                throw new RuntimeException('Η προεπισκόπηση έληξε ή δεν επιβεβαιώθηκε.');
            }
            if (!wn_pointer_readonly_check($pdo,$preview['domain'],$preview['suffix'])) {
                throw new RuntimeException('Το domain δεν είναι πλέον διαθέσιμο.');
            }
            wn_pointer_quote_save($pdo,(int)$_SESSION['uid'],$preview['domain'],$preview['months'],
                $preview['cost'],$preview['evidence'],$preview['amounts']);
            unset($_SESSION['wn_pointer_quote_preview']);
            header('Location: /admin/pointer-domain-quotes.php?saved=1',true,303); exit;
        } else {
            throw new InvalidArgumentException('Μη έγκυρη ενέργεια.');
        }
    } catch (Throwable $e) {
        error_log('Pointer quote administration: '.get_class($e));
        $error=($e instanceof InvalidArgumentException || ($e instanceof RuntimeException && !($e instanceof PDOException)))
            ? $e->getMessage() : 'Η προσφορά δεν αποθηκεύτηκε. Έλεγξε τα server logs.';
    }
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Επιβεβαίωση τιμής Pointer</title>
<link rel="stylesheet" href="/assets/css/r22-control.css?v=2"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main style="max-width:900px;margin:2rem auto;padding:1rem">
<h1>Επιβεβαιωμένη τιμή domain Pointer</h1>
<p>Η προσφορά αφορά μόνο το συγκεκριμένο domain και διάρκεια, λήγει σε 24 ώρες και δεν κάνει αγορά ή κράτηση.</p>
<?php if ($error!==''): ?><p role="alert"><?=e($error)?></p><?php endif; ?>
<?php if (($_GET['saved']??'')==='1'): ?><p role="status">Η επιβεβαιωμένη προσφορά αποθηκεύτηκε.</p><?php endif; ?>
<form method="post">
<input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="preview">
<p><label>Ακριβές domain <input name="domain" maxlength="253" required placeholder="example.gr"></label></p>
<p><label>Κατάληξη στην Pointer <input name="suffix" maxlength="64" required placeholder=".gr"></label></p>
<p><label>Διάρκεια σε μήνες <input name="months" type="number" min="12" max="120" step="12" required></label></p>
<p><label>Επιβεβαιωμένο καθαρό κόστος Pointer σε ευρώ <input name="cost" required inputmode="decimal" placeholder="15.90"></label></p>
<p><label>Πώς επιβεβαιώθηκε η τιμή για το συγκεκριμένο domain και διάρκεια
<textarea name="evidence" minlength="20" maxlength="1000" required></textarea></label></p>
<p>Μην εισάγεις κωδικούς, στοιχεία κάρτας ή προσωπικά δεδομένα στην τεκμηρίωση.</p>
<p><label><input type="checkbox" name="cost_verified" value="1" required> Έλεγξα στην Pointer το κόστος ειδικά για αυτό το domain και τη διάρκεια.</label></p>
<button type="submit">Προεπισκόπηση</button></form>
<?php if ($preview): ?><section><h2>Έλεγχος προσφοράς</h2>
<p><?=e($preview['domain'])?> · <?=(int)$preview['months']?> μήνες · καθαρό κόστος <?=e($preview['cost'])?> €
· λιανική με ΦΠΑ <?=e(wn_pointer_quote_money($preview['amounts']['gross_minor']))?> €</p>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="save">
<input type="hidden" name="token" value="<?=e($preview['token'])?>">
<label><input type="checkbox" name="confirm" value="1" required> Επιβεβαιώνω την τιμή και τη διάρκεια.</label>
<button type="submit">Αποθήκευση προσφοράς</button></form></section><?php endif; ?>
</main></body></html>
