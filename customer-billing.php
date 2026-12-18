<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
header('Cache-Control: no-store, private');
if (empty($_SESSION['uid']) || ($_SESSION['role'] ?? '') !== 'client' || !empty($_SESSION['preauth_uid'])) {
    header('Location: /customer-login.php'); exit;
}
$uid=(int)$_SESSION['uid'];
if (!empty($_SESSION['last_activity']) && time()-(int)$_SESSION['last_activity']>1800) {
    $_SESSION=[]; session_destroy(); header('Location: /customer-login.php?expired=1'); exit;
}
if (!function_exists('touch_session') || !touch_session($pdo,$uid)) {
    $_SESSION=[]; session_destroy(); header('Location: /customer-login.php'); exit;
}
$_SESSION['last_activity']=time();
$error='';$success='';
try {
    $stmt=$pdo->prepare('SELECT billing_type,vat,company_name,trade_name,doy,street,street_no,postal_code,city,legal_form,verified_at FROM wn_customer_billing_preferences WHERE user_id=?');
    $stmt->execute([$uid]);$billing=$stmt->fetch(PDO::FETCH_ASSOC) ?: ['billing_type'=>'receipt'];
} catch(Throwable $ex) {http_response_code(503);exit('Billing profile is temporarily unavailable.');}
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!verify_csrf()) $error='Η συνεδρία ασφαλείας έληξε. Ανανέωσε τη σελίδα.';
    else {
        $type=(string)($_POST['billing_type']??'');
        if ($type==='receipt') {
            try {
                // Keep historic invoice details intact for existing orders and auditability.
                $s=$pdo->prepare("INSERT INTO wn_customer_billing_preferences (user_id,billing_type) VALUES (?,'receipt') ON DUPLICATE KEY UPDATE billing_type='receipt'");
                $s->execute([$uid]);$success='Η προτίμηση παραστατικού ενημερώθηκε σε Απόδειξη.';
            } catch(Throwable $ex) {$error='Δεν ήταν δυνατή η αποθήκευση. Δοκίμασε αργότερα.';}
        } elseif ($type==='invoice') {
            $vat=preg_replace('/\D+/','',(string)($_POST['billing_vat']??''));
            [$valid,$data]=wn_aade_verify_token((string)($_POST['billing_token']??''),$vat);
            if (!$valid || !preg_match('/^\d{9}$/D',$vat) || trim((string)($data['name']??''))==='') {
                $error='Για αλλαγή σε Τιμολόγιο απαιτείται νέα επιτυχής επαλήθευση ΑΦΜ στην ΑΑΔΕ.';
            } else {
                try {
                    $s=$pdo->prepare("INSERT INTO wn_customer_billing_preferences (user_id,billing_type,vat,company_name,trade_name,doy,street,street_no,postal_code,city,legal_form,verified_at) VALUES (?,'invoice',?,?,?,?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE billing_type='invoice',vat=VALUES(vat),company_name=VALUES(company_name),trade_name=VALUES(trade_name),doy=VALUES(doy),street=VALUES(street),street_no=VALUES(street_no),postal_code=VALUES(postal_code),city=VALUES(city),legal_form=VALUES(legal_form),verified_at=NOW()");
                    $s->execute([$uid,$vat,(string)$data['name'],(string)($data['trade_name']??''),(string)($data['doy']??''),(string)($data['street']??''),(string)($data['street_no']??''),(string)($data['postal_code']??''),(string)($data['city']??''),(string)($data['legal_form']??'')]);
                    $success='Τα στοιχεία τιμολογίου ενημερώθηκαν από την ΑΑΔΕ.';
                } catch(Throwable $ex) {$error='Δεν ήταν δυνατή η αποθήκευση. Δοκίμασε αργότερα.';}
            }
        } else $error='Μη έγκυρη επιλογή παραστατικού.';
        if ($success!=='') {
            $s=$pdo->prepare('SELECT billing_type,vat,company_name,trade_name,doy,street,street_no,postal_code,city,legal_form,verified_at FROM wn_customer_billing_preferences WHERE user_id=?');$s->execute([$uid]);$billing=$s->fetch(PDO::FETCH_ASSOC);
            audit($pdo,'customer.billing.preference.updated',$uid,['type'=>$type]);
        }
    }
}
function bval(array $row,string $key):string{return htmlspecialchars((string)($row[$key]??''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Στοιχεία τιμολόγησης | WebNexus</title><link rel="stylesheet" href="/assets/css/customer-billing.css?v=20261015b"><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=910"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"></head><body><main><div class="top"><strong class="brand">Web<span>Nexus</span><small> CUSTOMER AREA</small></strong><nav class="toplinks" aria-label="Πλοήγηση πελάτη"><a href="https://webnexus.gr/">Αρχική WebNexus</a><a href="/customer-dashboard.php">Ο λογαριασμός μου</a></nav></div><div class="eyebrow">WEBNEXUS CUSTOMER AREA / BILLING</div><h1>Στοιχεία τιμολόγησης</h1><p class="muted">Διαχειρίσου τον τύπο παραστατικού σου. Τα εταιρικά στοιχεία επαληθεύονται απευθείας από την ΑΑΔΕ.</p>
<?php if($error):?><div class="status err" role="alert"><?=e($error)?></div><?php endif;?><?php if($success):?><div class="status ok" role="status"><?=e($success)?></div><?php endif;?>
<div class="sectionhint">Διαχείριση προφίλ τιμολόγησης</div><div class="grid"><section class="card"><h2>Επιλογή παραστατικού</h2><p class="muted">Τρέχουσα επιλογή: <strong><?=($billing['billing_type']??'receipt')==='invoice'?'Τιμολόγιο':'Απόδειξη'?></strong></p><form method="post" id="billingForm"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><label for="billing_type">Τύπος παραστατικού</label><select id="billing_type" name="billing_type"><option value="receipt" <?=($billing['billing_type']??'receipt')==='receipt'?'selected':''?>>Απόδειξη — Ιδιώτης</option><option value="invoice" <?=($billing['billing_type']??'')==='invoice'?'selected':''?>>Τιμολόγιο — Επιχείρηση</option></select><div id="invoiceArea" hidden><label for="billing_vat">ΑΦΜ επιχείρησης</label><div class="lookup"><input id="billing_vat" name="billing_vat" inputmode="numeric" maxlength="9" pattern="[0-9]{9}" value="<?=bval($billing,'vat')?>"><button type="button" id="lookupBtn">Αναζήτηση ΑΑΔΕ</button></div><input type="hidden" name="billing_token" id="billing_token"><p id="lookupStatus" class="note" role="status" aria-live="polite"></p><div id="lookupResult" hidden></div></div><p class="note">Για τιμολόγιο απαιτείται νέα επαλήθευση ΑΦΜ πριν από την αποθήκευση.</p><button type="submit">Αποθήκευση αλλαγών →</button></form></section><section class="card"><h2>Αποθηκευμένα στοιχεία</h2><?php if(!empty($billing['company_name'])):?><dl class="details"><?php foreach(['vat'=>'ΑΦΜ','company_name'=>'Επωνυμία','trade_name'=>'Διακριτικός τίτλος','doy'=>'ΔΟΥ','street'=>'Οδός','street_no'=>'Αριθμός','postal_code'=>'Τ.Κ.','city'=>'Πόλη','legal_form'=>'Νομική μορφή','verified_at'=>'Επαλήθευση'] as $key=>$label):?><dt><?=e($label)?></dt><dd><?=bval($billing,$key)?:'—'?></dd><?php endforeach;?></dl><?php else:?><p class="muted">Δεν έχουν αποθηκευτεί εταιρικά στοιχεία.</p><?php endif;?><p class="note">Τα στοιχεία προηγούμενων παραστατικών δεν τροποποιούνται από αυτή τη φόρμα.</p></section></div></main><script defer src="/assets/js/customer-billing.js?v=20261015b"></script><script defer src="/assets/js/wn-unified-91.js?v=910" data-wn-mode="customer"></script><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script></body></html>
