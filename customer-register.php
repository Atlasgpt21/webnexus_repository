<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require __DIR__.'/includes/customer-account-functions.php';
require __DIR__.'/includes/wn-customer360-shared.php';
header('Cache-Control: no-store, private');
$error='';$notice='';
$wnAwaiting = false;
$wnReturn = wn_customer_safe_return((string)($_GET['return'] ?? ''),
    isset($_SESSION['wn_pending_domain']) ? '/domain-store.php?resume=1' : 'https://webnexus.gr/cart/');
if($_SERVER['REQUEST_METHOD']==='POST'){
 $wnReturn = wn_customer_safe_return((string)($_POST['return'] ?? ''), $wnReturn);
 if(!verify_csrf()){$error='Η συνεδρία έληξε. Δοκιμάστε ξανά.';}
 else{
  try{$wn26=wn26_validate($pdo);$name=trim($wn26['first'].' '.$wn26['last']);$email=$wn26['email'];$pass=(string)($_POST['password']??'');}
  catch(Throwable $e){$error=$e->getMessage();$name='';$email='';$pass='';}
  if($error!==''){} elseif(mb_strlen($name)<2||mb_strlen($name)>150||!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($email)>190||strlen($pass)<12||strlen($pass)>1024){$error='Συμπλήρωσε έγκυρα στοιχεία και κωδικό τουλάχιστον 12 χαρακτήρων.';}
  else{
   try{
    $pdo->beginTransaction();$s=$pdo->prepare('SELECT id FROM users WHERE email=? LIMIT 1');$s->execute([$email]);$existing=$s->fetchColumn();
    if(!$existing){$hash=password_hash($pass,defined('PASSWORD_ARGON2ID')?PASSWORD_ARGON2ID:PASSWORD_DEFAULT);$pdo->prepare("INSERT INTO users(name,email,password_hash,role,status,created_at) VALUES(?,?,?,'client','disabled',NOW())")->execute([$name,$email,$hash]);$uid=(int)$pdo->lastInsertId();
    wn26_store($pdo,$uid,$wn26);
    $token=wn_customer_token($pdo,$uid,'verify');
    $link='https://portal.webnexus.gr/customer-verify.php?token='.$token;
    $pdo->commit();
    $safeLink=htmlspecialchars($link,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $safeName=htmlspecialchars($name,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $html='<!doctype html><html lang="el"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Επιβεβαίωση email · WebNexus</title><link rel="stylesheet" href="/assets/css/webnexus-premium-global.css?v=9.0.0"></head><body style="margin:0;padding:0;background:#f3f6fb;font-family:Arial,Helvetica,sans-serif;color:#14243d"><table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f3f6fb;padding:36px 14px"><tr><td align="center"><table role="presentation" width="560" cellspacing="0" cellpadding="0" style="max-width:560px;width:100%;background:#fff;border-radius:16px;overflow:hidden"><tr><td style="background:#0c1d3d;padding:29px 34px"><span style="color:#fff;font-size:29px;font-weight:800;letter-spacing:-1px">Web<span style="color:#70acff">Nexus</span></span><div style="font-size:10px;letter-spacing:3px;color:#adc5e8;margin-top:5px">BUILD · CONNECT · GROW</div></td></tr><tr><td style="padding:40px 36px"><div style="font-size:12px;color:#2368e8;font-weight:700;letter-spacing:1px">ΕΝΕΡΓΟΠΟΙΗΣΗ ΛΟΓΑΡΙΑΣΜΟΥ</div><h1 style="font-size:27px;line-height:1.25;margin:15px 0 22px;color:#14243d">Επιβεβαίωσε το email σου</h1><p style="font-size:16px;line-height:1.7">Καλώς ήρθες στο WebNexus, '.$safeName.'!</p><p style="font-size:15px;line-height:1.7;color:#4d607d">Για να ενεργοποιήσεις τον λογαριασμό σου και να αποκτήσεις πρόσβαση στις υπηρεσίες μας, επίλεξε το παρακάτω κουμπί.</p><table role="presentation" cellspacing="0" cellpadding="0" style="margin:30px 0"><tr><td bgcolor="#205edb" style="border-radius:9px"><a href="'.$safeLink.'" style="display:inline-block;padding:16px 25px;color:#fff;text-decoration:none;font-weight:700;font-size:15px">Επιβεβαίωση email →</a></td></tr></table><p style="font-size:13px;line-height:1.7;color:#687b95">Ο σύνδεσμος ισχύει για 30 λεπτά. Αν δεν ζήτησες εσύ τη δημιουργία λογαριασμού, μπορείς να αγνοήσεις το μήνυμα.</p><p style="font-size:12px;line-height:1.6;color:#687b95;word-break:break-all">Αν το κουμπί δεν λειτουργεί, αντέγραψε τη διεύθυνση:<br><a style="color:#205edb" href="'.$safeLink.'">'.$safeLink.'</a></p></td></tr><tr><td style="border-top:1px solid #e6ecf4;padding:22px 36px;color:#71819a;font-size:12px;text-align:center">© '.date('Y').' WebNexus · Αυτόματο μήνυμα ασφαλείας<br>webnexus.gr</td></tr></table></td></tr></table></body></html>';
    wn_customer_send($pdo,$email,'WebNexus | Επιβεβαίωση email',$html);
    session_regenerate_id(true);
    $_SESSION['wn_verify_wait']=['uid'=>$uid,'created'=>time(),'secret'=>bin2hex(random_bytes(32)),'return'=>$wnReturn];
    $wnAwaiting=true;
    $notice='Η αίτηση εγγραφής υποβλήθηκε. Έλεγξε το email σου για οδηγίες επιβεβαίωσης. Αν υπάρχει ήδη λογαριασμός, μπορείς να συνδεθείς ή να ανακτήσεις τον κωδικό σου.';
    }
    else{$pdo->rollBack();$notice='Αν υπάρχει λογαριασμός με αυτό το email, χρησιμοποίησε τη σύνδεση ή την ανάκτηση κωδικού. Αν μόλις έκανες εγγραφή, έλεγξε το email σου.';}
   }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();error_log('WebNexus customer registration: '.$e->getMessage());$error='Η εγγραφή δεν ολοκληρώθηκε. Δοκίμασε αργότερα ή επικοινώνησε με την υποστήριξη.';}
  }
 }
}
$pageTitle='Δημιουργία λογαριασμού';$subtitle='Ξεκίνα με έναν ασφαλή λογαριασμό WebNexus.';
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><meta name="theme-color" content="#09142b"><title>Δημιουργία λογαριασμού | WebNexus</title><link rel="stylesheet" href="/assets/wn-customer360-v25.css?v=25"><link rel="stylesheet" href="/assets/wn-customer360-v28.css?v=28"><link rel="stylesheet" href="/assets/wn-customer-register-v26.css?v=27"><link rel="stylesheet" href="/assets/css/wn-registration-verification.css?v=1"></head><body class="wn26-registration">
<div class="shell"><aside class="hero" aria-label="WebNexus"><div class="hero-content"><div class="eyebrow">Your digital infrastructure</div><h1>Ο ψηφιακός σου κόσμος.<br><span>Σε ένα μέρος.</span></h1><p>Ο λογαριασμός σου στη WebNexus είναι το σημείο εκκίνησης για τη διαχείριση των ψηφιακών σου υπηρεσιών.</p></div><div class="hero-foot">© <?=date('Y')?> WebNexus · Customer Access</div></aside>
<main class="panel"><div class="content"><a class="brand customer-logo" href="https://webnexus.gr/"><img class="official-logo" src="assets/webnexus-logo.png" alt="WebNexus — Build Connect Grow" width="340" loading="eager"></a><span class="pill"><span class="dot"></span>ΕΓΓΡΑΦΗ ΠΕΛΑΤΗ</span><h2>Δημιούργησε τον λογαριασμό σου.</h2><p class="intro">Συμπλήρωσε τα στοιχεία σου και επιβεβαίωσε το email σου για να αποκτήσεις πρόσβαση στις υπηρεσίες WebNexus.</p>
<?php if($error):?><div class="error" role="alert"><?=e($error)?></div><?php endif;?>
<?php if($notice):?><div class="notice" role="status"><?=e($notice)?></div><?php endif;?>
<?php
$posted=$_POST;
$c=['name'=>(string)($posted['name']??''),'email'=>(string)($posted['email']??''),'customer_type'=>(($posted['customer_type']??'individual')==='business'?'business':'individual'),'company_name'=>(string)($posted['company_name']??''),'tax_id'=>(string)($posted['tax_id']??''),'tax_office'=>(string)($posted['tax_office']??''),'legal_form'=>(string)($posted['legal_form']??''),'billing_address'=>(string)($posted['billing_address']??''),'billing_number'=>(string)($posted['billing_number']??''),'billing_city'=>(string)($posted['billing_city']??''),'billing_postcode'=>(string)($posted['billing_postcode']??''),'billing_region'=>(string)($posted['billing_region']??''),'country_code'=>(string)($posted['country_code']??'GR'),'ip_contact_first'=>(string)($posted['ip_contact_first']??''),'ip_contact_last'=>(string)($posted['ip_contact_last']??''),'ip_trade_name'=>(string)($posted['ip_trade_name']??''),'ip_occupation'=>(string)($posted['ip_occupation']??'')];
foreach(['telephones','mobiles','faxes'] as $k)$c['ip_'.$k.'_json']=json_encode(preg_split('/[\r\n,;]+/u',(string)($posted['ip_'.$k]??''),-1,PREG_SPLIT_NO_EMPTY)?:[]);
?>
<div class="wn26-unified"><div class="wn22-card"><?php wn_customer_editor($c,0,true,false,$wnReturn); ?></div></div>

<?php $wnLoginUrl='customer-login.php?return='.rawurlencode($wnReturn); ?>
<?php if($wnAwaiting): ?><div id="wn-verify-overlay" class="wn-verify-overlay" role="dialog" aria-modal="true" aria-labelledby="wn-verify-title"><div class="wn-verify-dialog"><div class="wn-verify-brand">Web<span>Nexus</span> · Secure Access</div><div class="wn-verify-symbol">✉</div><h2 id="wn-verify-title">Επιβεβαίωσε το email σου</h2><p>Στείλαμε σύνδεσμο επιβεβαίωσης στη διεύθυνση που δήλωσες. Άνοιξε το email σου και πάτησε τον σύνδεσμο.</p><div class="wn-verify-wait"><span class="wn-verify-spinner"></span><span id="wn-verify-message" aria-live="polite">Αναμονή επιβεβαίωσης…</span></div><p class="wn-verify-foot">Μετά την επιβεβαίωση θα επιστρέψεις στη σελίδα από την οποία ξεκίνησες.</p><a class="wn-verify-recover" href="<?=e($wnLoginUrl)?>">Αν έκλεισες τη σελίδα, μπορείς να συνδεθείς αργότερα</a></div></div><script defer src="/assets/js/wn-registration-verification.js?v=2"></script><?php endif; ?>
<nav class="account-links" aria-label="Πρόσβαση λογαριασμού"><div class="account-signin"><span>Έχεις ήδη λογαριασμό;</span><a class="signin-link" href="<?=e($wnLoginUrl)?>">Σύνδεση στο Portal <span aria-hidden="true">→</span></a></div><a class="recovery-link" href="customer-recover.php">Ξέχασα τον κωδικό μου</a></nav>
<footer class="bottom"><a class="back" href="https://webnexus.gr/"><span aria-hidden="true">←</span> Επιστροφή στο webnexus.gr</a><span class="support">Χρειάζεσαι βοήθεια; <a href="mailto:info@webnexus.gr">Επικοινώνησε μαζί μας <span aria-hidden="true">↗</span></a></span><span class="footer-brand">© <?=date('Y')?> WebNexus · Customer Access</span></footer></div></main></div><script defer src="/assets/wn-customer360-v28.js?v=30"></script></body></html>