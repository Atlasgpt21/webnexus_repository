<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

$fields=[
    'seller_name'=>['Επωνυμία ή ονοματεπώνυμο επιχείρησης',200,true],
    'seller_address'=>['Οδός και αριθμός έδρας',200,true],
    'seller_city'=>['Πόλη',100,true],
    'seller_postcode'=>['Ταχυδρομικός κώδικας',20,true],
    'seller_country'=>['Χώρα',100,true],
    'seller_tax_id'=>['ΑΦΜ / αριθμός φορολογικού μητρώου',40,true],
    'seller_tax_office'=>['ΔΟΥ (εφόσον ισχύει)',100,false],
    'seller_email'=>['Email επικοινωνίας',254,true],
    'seller_phone'=>['Τηλέφωνο επικοινωνίας',40,false],
    'seller_registry'=>['Αριθμός ΓΕΜΗ (εφόσον υπάρχει)',100,false],
];
try {
    $q=$pdo->prepare("SELECT setting_key,setting_value,is_secret FROM provider_settings WHERE provider=?");
    $q->execute(['pointer_checkout']);
    $stored=[];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (isset($fields[$row['setting_key']]) || in_array($row['setting_key'],['seller_details','bic'],true)) {
            if ((int)$row['is_secret']!==0) throw new RuntimeException('Unexpected secret checkout setting.');
            $stored[$row['setting_key']]=(string)($row['setting_value']??'');
        }
    }
} catch (Throwable $e) {
    error_log('Pointer checkout settings read: '.get_class($e));
    http_response_code(503);
    exit('Οι ρυθμίσεις δεν είναι διαθέσιμες. Έλεγξε τα server logs.');
}

$values=[];
foreach ($fields as $key=>$field) $values[$key]=$stored[$key]??'';
$bic=$stored['bic']??'';
$legacySeller=$stored['seller_details']??'';
$hasStructured=($stored['seller_name']??'')!=='';
$error=''; $saved=false;
if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
    try {
        if (!verify_csrf()) throw new RuntimeException('Η συνεδρία έληξε. Ανανέωσε τη σελίδα.');
        foreach ($fields as $key=>$field) {
            if (!isset($_POST[$key]) || !is_string($_POST[$key])) {
                throw new InvalidArgumentException('Λείπει πεδίο της φόρμας. Ανανέωσε τη σελίδα και προσπάθησε ξανά.');
            }
            $values[$key]=trim($_POST[$key]);
        }
        if (!isset($_POST['bic']) || !is_string($_POST['bic'])) throw new InvalidArgumentException('Λείπει το πεδίο BIC.');
        $bic=strtoupper(trim($_POST['bic']));
        foreach ($fields as $key=>[$label,$max,$required]) {
            if (!mb_check_encoding($values[$key],'UTF-8') || preg_match('/[\x00-\x1F\x7F]/',$values[$key])
                || mb_strlen($values[$key],'UTF-8')>$max || ($required && $values[$key]==='')) {
                throw new InvalidArgumentException('Έλεγξε το πεδίο «'.$label.'».');
            }
        }
        if (!filter_var($values['seller_email'],FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Συμπλήρωσε έγκυρο email επικοινωνίας.');
        }
        if ($bic!=='' && !preg_match('/^[A-Z]{6}[A-Z0-9]{2}(?:[A-Z0-9]{3})?$/D',$bic)) {
            throw new InvalidArgumentException('Το BIC πρέπει να έχει 8 ή 11 έγκυρους χαρακτήρες.');
        }
        $sellerParts=[];
        foreach ($fields as $key=>[$label]) if ($values[$key]!=='') $sellerParts[]=$label.': '.$values[$key];
        $seller=implode(' · ',$sellerParts);
        if (mb_strlen($seller,'UTF-8')>2000) throw new InvalidArgumentException('Τα στοιχεία πωλητή είναι πολύ μεγάλα.');

        $pdo->beginTransaction();
        foreach ($values as $key=>$value) provider_set($pdo,'pointer_checkout',$key,$value,false,(int)$_SESSION['uid']);
        provider_set($pdo,'pointer_checkout','seller_details',$seller,false,(int)$_SESSION['uid']);
        provider_set($pdo,'pointer_checkout','bic',$bic,false,(int)$_SESSION['uid']);
        $audit=$pdo->prepare('INSERT INTO audit_log(user_id,event,ip,meta,created_at) VALUES(?,?,?,?,NOW())');
        $audit->execute([(int)$_SESSION['uid'],'pointer.checkout_settings.updated',client_ip(),null]);
        $pdo->commit();
        $hasStructured=true;
        $saved=true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Pointer checkout settings: '.get_class($e));
        $error=($e instanceof InvalidArgumentException || ($e instanceof RuntimeException && !($e instanceof PDOException)))
            ? $e->getMessage() : 'Οι ρυθμίσεις δεν αποθηκεύτηκαν. Έλεγξε τα server logs.';
    }
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Ρυθμίσεις checkout Pointer</title>
<link rel="stylesheet" href="/assets/css/r22-control.css?v=2"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main style="max-width:900px;margin:2rem auto;padding:1rem"><h1>Ρυθμίσεις checkout Pointer</h1>
<p>Συμπλήρωσε τα πραγματικά στοιχεία της WebNexus ως πωλητή. Θα εμφανίζονται στους πελάτες στο checkout. Τα πεδία με * είναι υποχρεωτικά.</p>
<?php if (!$hasStructured && $legacySeller!==''): ?><p>Υπάρχουν ήδη αποθηκευμένα στοιχεία στην παλιά μορφή. Διατηρούνται μέχρι να συμπληρώσεις και να αποθηκεύσεις τη νέα φόρμα:</p><p><?=e($legacySeller)?></p><?php endif; ?>
<?php if ($error!==''): ?><p role="alert"><?=e($error)?></p><?php endif; ?>
<?php if ($saved): ?><p role="status">Οι ρυθμίσεις αποθηκεύτηκαν.</p><?php endif; ?>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>">
<fieldset><legend>Στοιχεία επιχείρησης</legend>
<?php foreach ($fields as $key=>[$label,$max,$required]): ?>
<p><label for="<?=e($key)?>"><?=e($label)?><?= $required?' *':'' ?></label><br>
<input id="<?=e($key)?>" name="<?=e($key)?>" type="<?=$key==='seller_email'?'email':($key==='seller_phone'?'tel':'text')?>" maxlength="<?=$max?>" value="<?=e($values[$key])?>"<?= $required?' required':'' ?>></p>
<?php endforeach; ?>
</fieldset>
<fieldset><legend>Τραπεζική κατάθεση</legend>
<p>Το BIC είναι προαιρετικό εδώ, αλλά απαιτείται για να προσφερθεί τραπεζική κατάθεση. Το IBAN και ο δικαιούχος συμπληρώνονται στις <a href="/admin/payment-settings.php">ρυθμίσεις πληρωμών</a>.</p>
<p><label for="bic">BIC / SWIFT τράπεζας</label><br><input id="bic" name="bic" maxlength="11" value="<?=e($bic)?>" autocomplete="off"></p>
</fieldset>
<button type="submit">Αποθήκευση</button></form></main></body></html>
