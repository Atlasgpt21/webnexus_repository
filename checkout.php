<?php
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/pointer-store.php';
require_once __DIR__.'/includes/wn-legal-acceptance.php';
require_once __DIR__.'/includes/live-order-authorization.php';
require_once __DIR__.'/includes/r22-revolut-checkout.php';
require_once __DIR__.'/includes/r22-customer-payment-mode.php';
require_once __DIR__.'/includes/pointer-checkout-settings.php';
$cart=$_SESSION['store_cart']??[];$msg='';$orderId=0;
if(!$cart){header('Location: /domain-store.php');exit;}
try {
  $sellerDetails=WnPointerCheckoutSettings::seller($pdo);
} catch (RuntimeException $e) {
  error_log('Pointer checkout seller configuration unavailable.');
  http_response_code(503); exit('Το checkout δεν είναι διαθέσιμο. Επικοινώνησε με τη WebNexus.');
}
$bankReady=false;
try {
  WnPointerCheckoutSettings::bank($pdo);
  $bankReady=true;
} catch (RuntimeException $e) {
  error_log('Pointer checkout bank configuration unavailable.');
}
$cardReady=WnR22CustomerPaymentMode::resolve((string)($_SERVER['HTTP_HOST']??''))==='production'
  && !WnR22Pilot17Activation::enabled()
  && WnR22RevolutCheckout::gate($pdo) && WnR2H54SettlementCoordinator::reconciliationExecutionEnabled();
$checkoutCustomer=null;
if (!empty($_SESSION['uid']) && ($_SESSION['role']??'')==='client' && empty($_SESSION['preauth_uid'])) {
  $last=(int)($_SESSION['last_activity']??0);
  if (($last>0 && time()-$last>1800) || !touch_session($pdo,(int)$_SESSION['uid'])) {
    http_response_code(401); exit('Η συνεδρία έληξε.');
  }
  $_SESSION['last_activity']=time();
  $q=$pdo->prepare("SELECT id,name,email FROM users WHERE id=? AND role='client' AND status='active' LIMIT 1");
  $q->execute([(int)$_SESSION['uid']]);
  $checkoutCustomer=$q->fetch(PDO::FETCH_ASSOC) ?: null;
  if (!$checkoutCustomer) { header('Location: /customer-login.php'); exit; }
}
$pricingChanged = false;
$pricingUnavailable = false;
foreach ($cart as $cartKey => $cartItem) {
  try {
    if (!is_array($cartItem)) { $pricingUnavailable=true; continue; }
    $quoted=wn_pointer_resolve_quote($pdo,(string)($cartItem['domain']??''));
    if ($quoted===null) { $pricingUnavailable=true; continue; }
    if (!wn_pointer_store_quote_matches($quoted,$cartItem)) {
      $pricingChanged=true;
      $cart[$cartKey]=wn_pointer_store_cart_item($quoted);
    }
  } catch (Throwable $e) {
    error_log('Pointer checkout quote: '.get_class($e));
    $pricingUnavailable=true;
  }
}
if ($pricingChanged) $_SESSION['store_cart'] = $cart;
$total=array_sum(array_column($cart,'gross'));
$billing=[];$profile=[];
if($checkoutCustomer){
 try{$q=$pdo->prepare('SELECT billing_type,vat,company_name,trade_name,doy,street,street_no,postal_code,city,verified_at FROM wn_customer_billing_preferences WHERE user_id=? LIMIT 1');$q->execute([(int)$checkoutCustomer['id']]);$billing=$q->fetch(PDO::FETCH_ASSOC)?:[];}catch(Throwable $e){}
 try{$q=$pdo->prepare('SELECT phone,address_line1,city,postal_code,country_code,customer_type FROM customer_profiles WHERE user_id=? LIMIT 1');$q->execute([(int)$checkoutCustomer['id']]);$profile=$q->fetch(PDO::FETCH_ASSOC)?:[];}catch(Throwable $e){}
}
$billingType=($billing['billing_type']??'receipt')==='invoice'?'invoice':'receipt';
// Registrant must be explicitly reviewed by the customer, independently of billing.
$registrantAddress=trim((string)($billing['street']??$profile['address_line1']??'').' '.(string)($billing['street_no']??''));
$registrantCity=trim((string)($billing['city']??$profile['city']??''));
$registrantPostcode=trim((string)($billing['postal_code']??$profile['postal_code']??''));
$registrantCountry=strtoupper(trim((string)($profile['country_code']??'GR')));
$registrantPhone=trim((string)($profile['phone']??''));
$registrantType=($billingType==='invoice')?'business':'individual';
$registrantCompany=$registrantType==='business'?trim((string)($billing['company_name']??'')):'';

$paymentMethod='card';

if($_SERVER['REQUEST_METHOD']==='POST'){
 if(!verify_csrf()){$msg='Security validation failed. Refresh and try again.';}
 else try{
  if ($pricingUnavailable) throw new RuntimeException('Κάποιο domain δεν έχει πλέον ενεργή τιμή. Επέστρεψε στο καλάθι.');
  if ($pricingChanged) throw new RuntimeException('Η τιμή του domain άλλαξε. Έλεγξε το νέο σύνολο και επιβεβαίωσε ξανά.');
  $name=$checkoutCustomer ? (string)$checkoutCustomer['name'] : trim((string)($_POST['name']??''));$email=$checkoutCustomer ? strtolower((string)$checkoutCustomer['email']) : strtolower(trim((string)($_POST['email']??'')));
  if($name===''||!filter_var($email,FILTER_VALIDATE_EMAIL))throw new RuntimeException('Name and a valid email address are required.');
  if(!$checkoutCustomer)throw new RuntimeException('Για ολοκλήρωση παραγγελίας απαιτείται σύνδεση πελάτη.');
  $billingType=(string)($_POST['billing_type']??'');
  if(!in_array($billingType,['receipt','invoice'],true))throw new RuntimeException('Επίλεξε είδος παραστατικού.');
  $savedBillingType=($billing['billing_type']??'receipt')==='invoice'?'invoice':'receipt';
  if($billingType!==$savedBillingType)throw new RuntimeException('Ενημέρωσε πρώτα τα στοιχεία παραστατικού στη σελίδα Χρεώσεις.');
  if($billingType==='invoice' && (empty($billing['vat'])||empty($billing['company_name'])||empty($billing['verified_at'])))throw new RuntimeException('Απαιτούνται επαληθευμένα στοιχεία τιμολογίου. Ενημέρωσέ τα στη σελίδα Χρεώσεις.');
  $paymentMethod='card';
  if(!$cardReady)throw new RuntimeException('Η πληρωμή με κάρτα δεν είναι διαθέσιμη αυτή τη στιγμή. Οι παραγγελίες domain ολοκληρώνονται αποκλειστικά με κάρτα μέσω Revolut.');
  if(empty($_POST['confirm_billing'])||empty($_POST['accept_terms'])||empty($_POST['accept_privacy']))throw new RuntimeException('Επιβεβαίωσε τα στοιχεία τιμολόγησης και τους όρους.');
  if (empty($_POST['confirm_registrant'])) throw new RuntimeException('Επιβεβαίωσε ρητά τα στοιχεία κατόχου domain.');
  $regRegion=trim((string)($_POST['registrant_region']??''));
  $regPhone=trim((string)($_POST['registrant_phone']??''));
  if ($regRegion==='' || mb_strlen($regRegion)>120 || $regPhone==='' || mb_strlen($regPhone)>50 ||
      $registrantAddress==='' || $registrantCity==='' || $registrantPostcode==='' ||
      !preg_match('/^[A-Z]{2}$/D',$registrantCountry) ||
      ($registrantType==='business' && $registrantCompany===''))
    throw new RuntimeException('Συμπλήρωσε τα υποχρεωτικά στοιχεία κατόχου (διεύθυνση, πόλη, ΤΚ, περιφέρεια, τηλέφωνο, εταιρεία όπου απαιτείται).');
  [$ns1,$ns2]=WnPointerCheckoutSettings::nameservers($pdo);
  $registrantSnapshot=['customer_type'=>$registrantType,'full_name'=>$name,
    'organization'=>$registrantType==='business'?$registrantCompany:null,'email'=>$email,
    'phone'=>$regPhone,'address_line1'=>$registrantAddress,'city'=>$registrantCity,
    'state_province'=>$regRegion,'postal_code'=>$registrantPostcode,'country_code'=>$registrantCountry];
  $registrantJson=json_encode($registrantSnapshot,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
  $verified=[];
  foreach($cart as $i){
   $domain=wn_domain_normalize((string)($i['domain']??''));
   $preview=wn_pointer_store_quote($pdo,$domain);
   if (!wn_pointer_store_quote_matches($preview,$i))
     throw new RuntimeException('Η τιμή ή η διάρκεια κατοχύρωσης άλλαξε. Επέστρεψε στο καλάθι για νέα επιβεβαίωση.');
   $verified[]=$preview;
  }
  wn_db_ensure_alive($pdo);$userId=$checkoutCustomer ? (int)$checkoutCustomer['id'] : 0;
  if (!$checkoutCustomer) { $s=$pdo->prepare("SELECT id FROM users WHERE email=? LIMIT 1");$s->execute([$email]);$userId=(int)($s->fetchColumn()?:0); }
  wn_pointer_store_assert_storage($pdo);
  usort($verified,static fn(array $a,array $b): int => strcmp($a['domain'],$b['domain']));
  $pdo->beginTransaction();
  foreach ($verified as $v) {
   $locked=wn_pointer_quote_find($pdo,$v['domain'],true);
   if ($locked!==null) {
     if (!hash_equals($locked['revision'],$v['revision']) ||
         $locked['gross_minor']!==$v['gross_minor'] || $locked['months']!==$v['months'])
       throw new RuntimeException('Η προσφορά άλλαξε ή έληξε. Δεν δημιουργήθηκε παραγγελία.');
   } else {
     // No stored quote: the price came from the automatic Pointer-cost quote.
     // Recompute it inside the transaction and require an exact match.
     $auto=wn_pointer_auto_quote($pdo,$v['domain']);
     if ($auto===null || !hash_equals($auto['revision'],$v['revision']) ||
         $auto['gross_minor']!==$v['gross_minor'] || $auto['months']!==$v['months'])
       throw new RuntimeException('Η τιμή άλλαξε. Επέστρεψε στο καλάθι για νέα επιβεβαίωση.');
   }
   $q=$pdo->prepare("SELECT oi.id FROM order_items oi JOIN orders o ON o.id=oi.order_id
     WHERE oi.item_type='domain_registration' AND oi.reference=? AND o.order_source='pointer_manual'
       AND o.status IN ('pending_payment','processing') AND o.payment_status IN ('unpaid','partially_paid','paid')
     LIMIT 1 FOR UPDATE");
   $q->execute([$v['domain']]);
   if ($q->fetchColumn()) throw new RuntimeException('Υπάρχει ήδη ανοιχτή παραγγελία για το domain. Επικοινώνησε με την υποστήριξη.');
   $q=$pdo->prepare('SELECT id FROM domains WHERE domain=? LIMIT 1 FOR UPDATE');
   $q->execute([$v['domain']]);
   if ($q->fetchColumn()) throw new RuntimeException('Το domain υπάρχει ήδη στο portal. Επικοινώνησε με την υποστήριξη.');
  }
  if(!$userId){$hash=password_hash(bin2hex(random_bytes(32)),PASSWORD_ARGON2ID);$s=$pdo->prepare("INSERT INTO users(name,email,password_hash,role,status,created_at) VALUES(?,? ,?,'client','active',NOW())");$s->execute([$name,$email,$hash]);$userId=(int)$pdo->lastInsertId();}
  $grandMinor=array_sum(array_column($verified,'gross_minor'));
  if($grandMinor!==(int)round($total*100))throw new RuntimeException('Η τιμή του domain άλλαξε. Δεν δημιουργήθηκε παραγγελία.');
  $grand=wn_pointer_quote_money($grandMinor);
  $s=$pdo->prepare("INSERT INTO orders(user_id,created_by,status,total,currency,payment_status,provisioning_status,order_source,created_at) VALUES(?,NULL,'pending_payment',?,'EUR','unpaid','not_started','pointer_manual',NOW())");$s->execute([$userId,$grand]);$orderId=(int)$pdo->lastInsertId();
  $ins=$pdo->prepare("INSERT INTO order_items(order_id,item_type,description,reference,quantity,unit_gross,unit_net,vat_pct,vat_amount,provider_cost) VALUES(?,'domain_registration',?,?,1,?,?,?,?,?)");foreach($verified as $v){
    $ins->execute([$orderId,'Domain registration · '.$v['domain'],$v['domain'],wn_pointer_quote_money($v['gross_minor']),
      wn_pointer_quote_money($v['net_minor']),wn_pointer_quote_money($v['vat_basis_points']),
      wn_pointer_quote_money($v['vat_minor']),wn_pointer_quote_money($v['cost_minor'])]);
    $itemId=(int)$pdo->lastInsertId();
    $months=(int)$v['months']; // Immutable period from the same verified quote as price and provider cost.
    if ($months<12 || $months%12!==0) throw new RuntimeException('Μη έγκυρη διάρκεια κατοχύρωσης domain.');
    $pdo->prepare("INSERT INTO domain_registration_snapshots(order_id,order_item_id,domain,registration_months,registration_years,nameserver1,nameserver2,registrant_json,registrant_confirmed,registrar_provider,created_at) VALUES(?,?,?,?,?,?,?,?,1,'pointer',NOW())")
      ->execute([$orderId,$itemId,$v['domain'],$months,intdiv($months,12),$ns1,$ns2,$registrantJson]);
  }
  $snap=$pdo->prepare('INSERT INTO wn_store_checkout_details(order_id,user_id,billing_type,billing_name,billing_email,company_name,tax_id,tax_office,billing_address,billing_city,billing_postcode,payment_method,live_payment_enabled,live_provisioning_enabled,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,0,0,NOW())');
  $snap->execute([$orderId,$userId,$billingType,(string)$checkoutCustomer['name'],(string)$checkoutCustomer['email'],$billingType==='invoice'?(string)($billing['company_name']??''):'',$billingType==='invoice'?(string)($billing['vat']??''):'',$billingType==='invoice'?(string)($billing['doy']??''):'',trim((string)($billing['street']??$profile['address_line1']??'').' '.(string)($billing['street_no']??'')),(string)($billing['city']??$profile['city']??''),(string)($billing['postal_code']??$profile['postal_code']??''),$paymentMethod]);
  if ($paymentMethod==='bank_transfer') $pdo->prepare("INSERT INTO wn_bank_transfer_orders(order_id,payment_method,mail_state) VALUES(?,'bank_transfer','pending')")->execute([$orderId]);
  wn_legal_record($pdo,$orderId,$userId,'portal_checkout');
  if ($paymentMethod==='card') WnLiveOrderAuthorization::authorizePointerCheckout($pdo,$orderId);
  $audit=$pdo->prepare('INSERT INTO audit_log(user_id,event,ip,meta,created_at) VALUES(?,?,?,?,NOW())');
  $audit->execute([$userId,'store.pointer.order.created',client_ip(),json_encode(
    ['order_id'=>$orderId,'domains'=>array_column($verified,'domain'),'total'=>$grand],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
  $pdo->commit();
  if(!isset($_SESSION['wn_checkout_order_grants']) || !is_array($_SESSION['wn_checkout_order_grants']))$_SESSION['wn_checkout_order_grants']=[];
  $_SESSION['wn_checkout_order_grants'][(string)$orderId]=['user_id'=>$userId,'expires'=>time()+1800];
  $_SESSION['store_cart']=[];
  if($paymentMethod==='card'){
   header('Location: /customer-pay-order.php?order_id='.$orderId, true, 303);
   exit;
  }
 }catch(Throwable $e){if($pdo->inTransaction()){$pdo->rollBack();$orderId=0;}error_log('Pointer checkout: '.get_class($e));$msg=$e instanceof RuntimeException&&!($e instanceof PDOException)?$e->getMessage():'Checkout could not be completed.';}
}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Checkout | WebNexus</title><link rel="stylesheet" href="/assets/css/webnexus-v2.css?v=0.4.0-beta-r19"><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=910"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"><link rel="stylesheet" href="/assets/css/wn-checkout-flow.css?v=1"></head><body class="security-page"><header class="security-top"><img src="/assets/img/webnexus-logo-official.png" alt="WebNexus"><a href="/domain-store.php">← Domain Store</a></header><main class="security-content"><div class="eyebrow"><span></span> SECURE CHECKOUT · POINTER</div><section class="security-note wide" style="margin:16px 0"><span class="shield">i</span><div><strong>Στοιχεία πωλητή</strong><small><?=e($sellerDetails)?></small></div></section><?php if($orderId):?><h1>Η παραγγελία καταχωρίστηκε</h1><div class="security-ok">Η παραγγελία #<?=(int)$orderId?> καταχωρίστηκε. Δεν έχει επιβεβαιωθεί πληρωμή ή κατοχύρωση domain.</div><section class="security-note wide"><span class="shield">✓</span><div><strong>Χειροκίνητη κατοχύρωση</strong><small>Μετά την πλήρη επιβεβαιωμένη πληρωμή η WebNexus ελέγχει και αγοράζει το domain από την Pointer. Η διαθεσιμότητα δεν είναι κράτηση.</small></div></section><p id="pointer-bank-instructions" data-order-id="<?=(int)$orderId?>" role="status">Αποστολή οδηγιών κατάθεσης…</p><script src="/assets/js/pointer-bank-instructions.js" defer></script><?php else:?><h1>Checkout</h1><p class="security-lead">Έλεγχος παραγγελίας, στοιχείων τιμολόγησης και επιλογής τρόπου πληρωμής. Η κατοχύρωση γίνεται χειροκίνητα μετά την επιβεβαίωση πληρωμής.</p>
<?php if($pricingChanged):?><div class="alert">Η τιμή του domain ενημερώθηκε σύμφωνα με το Domain Pricing. Έλεγξε το νέο σύνολο πριν συνεχίσεις.</div><?php endif;?><?php if($pricingUnavailable):?><div class="alert">Κάποιο domain δεν έχει πλέον ενεργή τιμή. Επέστρεψε στο καλάθι.</div><?php endif;?><?php if($msg):?><div class="alert"><?=e($msg)?></div><?php endif;?>
<section class="panel"><h2>Σύνοψη παραγγελίας</h2><?php foreach($cart as $i):?><div class="r19-cart-row"><strong><?=e($i['domain'])?></strong><span><?=number_format((float)$i['gross'],2,',','.')?> € με ΦΠΑ</span></div><?php endforeach;?><div class="engine-head"><h2>Σύνολο</h2><strong><?=number_format($total,2,',','.')?> €</strong></div></section>
<section class="panel"><form method="post" class="security-form"><input type="hidden" name="csrf" value="<?=e(csrf())?>">
<?php if($checkoutCustomer):?>
<h2>Στοιχεία πελάτη</h2><div class="security-note wide"><span class="shield">✓</span><div><strong><?=e($checkoutCustomer['name'])?></strong><small><?=e($checkoutCustomer['email'])?></small></div></div>
<h2>Στοιχεία τιμολόγησης</h2><p>Τα στοιχεία προέρχονται από το αποθηκευμένο προφίλ και δεν αλλάζουν σιωπηρά κατά την παραγγελία.</p>
<label>Παραστατικό<select name="billing_type" required><option value="receipt" <?=$billingType==='receipt'?'selected':''?>>Απόδειξη</option><option value="invoice" <?=$billingType==='invoice'?'selected':''?>>Τιμολόγιο</option></select></label>
<?php if($billingType==='invoice'):?><div class="security-note wide"><div><strong><?=e((string)($billing['company_name']??''))?></strong><small>ΑΦΜ: <?=e((string)($billing['vat']??''))?> · ΔΟΥ: <?=e((string)($billing['doy']??''))?></small><small><?=e(trim((string)($billing['street']??'').' '.(string)($billing['street_no']??'')))?>, <?=e((string)($billing['city']??''))?> <?=e((string)($billing['postal_code']??''))?></small></div></div><?php endif;?>
<p><a href="/customer-billing.php">Προβολή / αλλαγή στοιχείων τιμολόγησης →</a></p>
<h2>Στοιχεία κατόχου domain</h2>
<p>Έλεγξε τα στοιχεία που θα αποθηκευτούν στο snapshot κατοχύρωσης. Η επιβεβαίωση αφορά τον κάτοχο domain, όχι μόνο το παραστατικό.</p>
<div class="security-note wide"><div><strong><?=e($checkoutCustomer['name'])?><?= $registrantCompany!==''?' · '.e($registrantCompany):'' ?></strong>
<small><?=e($checkoutCustomer['email'])?> · <?=e($registrantAddress)?> · <?=e($registrantCity)?> <?=e($registrantPostcode)?> · <?=e($registrantCountry)?></small></div></div>
<label>Νομός / Περιφέρεια κατόχου<input name="registrant_region" maxlength="120" required value="<?=e((string)($_POST['registrant_region']??''))?>" placeholder="π.χ. Αττική"></label>
<label>Τηλέφωνο κατόχου<input name="registrant_phone" maxlength="50" required value="<?=e((string)($_POST['registrant_phone']??$registrantPhone))?>" placeholder="+30.2101234567"></label>
<label><input type="checkbox" name="confirm_registrant" value="1" required> Επιβεβαιώνω ότι τα παραπάνω στοιχεία είναι σωστά και ότι είμαι εξουσιοδοτημένος/η να δηλώσω τον κάτοχο του domain.</label>
<h2>Τρόπος πληρωμής</h2><label><input type="radio" name="payment_method" value="card" checked disabled> Κάρτα μέσω Revolut — <b>αποκλειστικός τρόπος πληρωμής για domains</b><?= $cardReady ? "" : " (προσωρινά μη διαθέσιμη)" ?></label><?php if(!$cardReady):?><div class="alert">Η πληρωμή με κάρτα δεν είναι διαθέσιμη αυτή τη στιγμή. Δεν είναι δυνατή η ολοκλήρωση παραγγελίας domain.</div><?php endif;?>
<label><input type="checkbox" name="confirm_billing" value="1" required> Επιβεβαιώνω τα στοιχεία τιμολόγησης.</label><label><input type="checkbox" name="accept_terms" value="1" required> Αποδέχομαι τους <a href="https://webnexus.gr/terms-of-use/" target="_blank" rel="noopener noreferrer">Όρους Χρήσης και Πωλήσεων</a> (έκδοση <?=e(WN_TERMS_VERSION)?>).</label><label><input type="checkbox" name="accept_privacy" value="1" required> Έχω ενημερωθεί για την <a href="https://webnexus.gr/privacy-policy/" target="_blank" rel="noopener noreferrer">Πολιτική Απορρήτου</a> (έκδοση <?=e(WN_PRIVACY_VERSION)?>). Η ενημέρωση δεν αποτελεί συγκατάθεση για προαιρετική επεξεργασία.</label>
<div class="security-note wide"><span class="shield">✓</span><div><strong>Έλεγχος πριν την κατοχύρωση</strong><small>Η καταχώριση παραγγελίας δεν αποτελεί πληρωμή ή κράτηση του domain.</small></div></div>
<button class="primary-btn" type="submit" <?= $pricingUnavailable || (!$cardReady && !$bankReady) ? "disabled" : "" ?>>Συνέχεια στην πληρωμή →</button>
<?php else:?><p>Για ολοκλήρωση παραγγελίας απαιτείται σύνδεση πελάτη.</p><a href="/customer-login.php">Σύνδεση →</a><?php endif;?></form></section><?php endif;?></main><script defer src="/assets/js/wn-unified-91.js?v=910" data-wn-mode="customer"></script><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script></body></html>
