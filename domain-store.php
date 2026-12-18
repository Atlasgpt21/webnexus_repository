<?php
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/pointer-store.php';
$cart=$_SESSION['store_cart']??[];
$storeError='';
foreach ($cart as $key=>$item) {
  if (!is_array($item) || ($item['registrar']??null)!=='pointer' || !is_string($item['quote_revision']??null)) {
    unset($cart[$key]);
    $storeError='Αφαιρέθηκαν παλιές δοκιμαστικές επιλογές. Αναζήτησε ξανά το domain.';
  }
}
$_SESSION['store_cart']=$cart;
$wnClient = !empty($_SESSION['uid']) && ($_SESSION['role']??'') === 'client';
// Never trust a previous client-side authentication check.
if ($wnClient && isset($_SESSION['wn_pending_domain']) && $_SERVER['REQUEST_METHOD'] === 'GET') {
  $pending=(string)$_SESSION['wn_pending_domain'];
  unset($_SESSION['wn_pending_domain']);
  try {
    $preview=wn_pointer_store_quote($pdo,$pending);
    $cart[$pending]=wn_pointer_store_cart_item($preview);
    $_SESSION['store_cart']=$cart;
    header('Location: /checkout.php',true,303);exit;
  } catch (Throwable $e) {
    error_log('Pointer pending cart: '.get_class($e));
    $storeError='Το domain δεν είναι πλέον διαθέσιμο ή η τιμή του δεν επιβεβαιώθηκε. Αναζήτησέ το ξανά.';
  }
}

$storeError=$storeError??'';
if($_SERVER['REQUEST_METHOD']==='POST'){
 if(!verify_csrf()){
  http_response_code(400);
  $posted=isset($_POST['csrf'])&&is_string($_POST['csrf'])?(string)$_POST['csrf']:'';
  $expected=csrf();
  $reason=$posted===''?'missing_token':(strlen($posted)!==strlen($expected)?'invalid_token_length':'session_token_mismatch');
  error_log('[WebNexus Domain Store CSRF] reason='.$reason.' action='.substr((string)($_POST['action']??''),0,24).' session_active='.(session_status()===PHP_SESSION_ACTIVE?'yes':'no'));
  header('Content-Type: text/html; charset=UTF-8');
  echo '<!doctype html><html lang="el"><head><meta charset="utf-8"><title>WebNexus – Ασφάλεια καλαθιού</title><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/assets/css/webnexus-v2.css"></head><body><main style="max-width:650px;margin:6vh auto;padding:24px"><h1>Δεν ολοκληρώθηκε η προσθήκη</h1><p>Ο έλεγχος ασφαλείας απέτυχε. Δεν έγινε προσθήκη στο καλάθι ούτε παραγγελία.</p><p>Κωδικός διάγνωσης: <strong>'.htmlspecialchars($reason,ENT_QUOTES,'UTF-8').'</strong></p><p><a href="/domain-store.php">Επιστροφή στην αναζήτηση domains</a></p></main></body></html>';
  exit;
 }
 $action=(string)($_POST['action']??'');
 if($action==='intent'){
  $domain=wn_domain_normalize((string)($_POST['domain']??''));
  if (!preg_match('/^[a-z0-9][a-z0-9.-]{1,251}[a-z0-9]$/i',$domain)) {
    $storeError='Μη έγκυρο domain.';
  } else {
    $_SESSION['wn_pending_domain']=$domain;
    if($wnClient){header('Location: /domain-store.php?resume=1',true,303);exit;}
    $next=(string)($_POST['next']??'login');
    header('Location: '.($next==='register'?'/customer-register.php':'/customer-login.php?return=%2Fdomain-store.php'),true,303);exit;
  }
 }
 if($action==='add'){
  if (!$wnClient) {
    $domain=wn_domain_normalize((string)($_POST['domain']??''));
    $_SESSION['wn_pending_domain']=$domain;
    header('Location: /customer-login.php?return=%2Fdomain-store.php',true,303);exit;
  }
  $domain=wn_domain_normalize((string)($_POST['domain']??''));
  try {
   $preview=wn_pointer_store_quote($pdo,$domain);
   $cart[$domain]=wn_pointer_store_cart_item($preview);
   $_SESSION['store_cart']=$cart;
   header('Location: /domain-store.php?added=1',true,303);exit;
  } catch (Throwable $e) {
   error_log('Pointer cart add: '.get_class($e));
   $storeError='Το domain δεν είναι διαθέσιμο ή χρειάζεται επιβεβαιωμένη προσφορά.';
  }
 }
 if($action==='remove'){
  unset($cart[(string)($_POST['domain']??'')]);$_SESSION['store_cart']=$cart;
  header('Location: /domain-store.php');exit;
 }
}
$total=array_sum(array_column($cart,'gross'));
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Domains | WebNexus</title><meta name="wn-csrf-token" content="<?=e(csrf())?>"><link rel="stylesheet" href="/assets/css/webnexus-v2.css?v=0.4.0-beta-r19"><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=910"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"><link rel="stylesheet" href="/assets/css/wn-domain-auth-premium.css?v=1"></head><body class="security-page" data-wn-client="<?= $wnClient?'1':'0' ?>">
<header class="security-top"><img src="/assets/img/webnexus-logo-official.png" alt="WebNexus"><a href="/">Portal</a></header><main class="security-content domain-search-content"><div class="eyebrow"><span></span> DOMAIN STORE · POINTER</div><h1>Find your WebNexus domain</h1><p class="security-lead">Availability is checked with Pointer. If the exact price has not been verified, request an individual offer.</p>
<section class="domain-search-hero panel"><form id="r19-search" class="domain-search-form"><label for="r19-q">DOMAIN NAME</label><div class="domain-search-row"><input id="r19-q" placeholder="yourbrand.gr or yourbrand" maxlength="253" required><button class="primary-btn" type="submit">Search →</button></div></form></section>
<?php if($storeError!==''):?><div class="alert"><?=e($storeError)?></div><?php endif;?><div id="r19-results" aria-live="polite"></div><template id="wn-add-to-cart-csrf"><input type="hidden" name="csrf" value="<?=e(csrf())?>"></template>
<?php if($cart):?><section class="panel r19-cart"><div class="engine-head"><div><small>YOUR CART</small><h2><?=count($cart)?> domain<?=count($cart)===1?'':'s'?></h2></div><strong><?=number_format($total,2,',','.')?> € VAT incl.</strong></div><?php foreach($cart as $i):?><div class="r19-cart-row"><div><strong><?=e($i['domain'])?></strong><small><?=e((string)$i['period'])?> months registration</small></div><strong><?=number_format((float)$i['gross'],2,',','.')?> €</strong><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="remove"><input type="hidden" name="domain" value="<?=e($i['domain'])?>"><button class="row-save" type="submit">Remove</button></form></div><?php endforeach;?><p><a class="primary-btn r19-checkout-link" href="/checkout.php">Continue to secure checkout →</a></p></section><?php endif;?>
<section class="security-note wide"><span class="shield">✓</span><div><strong>Manual registration</strong><small>Availability is checked again before an order. The domain is not reserved; after confirmed payment WebNexus checks and registers it manually through Pointer.</small></div></section></main>
<div id="wn-auth-modal" class="wn-auth-backdrop" hidden><section class="wn-auth-dialog" role="dialog" aria-modal="true" aria-labelledby="wn-auth-title"><button class="wn-auth-close" type="button" aria-label="Κλείσιμο">×</button><div class="wn-auth-eyebrow">WEBNEXUS · SECURE CHECKOUT</div><h2 id="wn-auth-title">Το domain σου σε περιμένει.</h2><p>Συνδέσου ή δημιούργησε λογαριασμό για να το προσθέσεις με ασφάλεια στο καλάθι σου.</p><div class="wn-auth-domain" id="wn-auth-domain"></div><div class="wn-auth-actions"><button type="button" class="wn-auth-primary" data-wn-next="login">Σύνδεση →</button><button type="button" class="wn-auth-secondary" data-wn-next="register">Δημιουργία λογαριασμού</button></div><small>Η διαθεσιμότητα και η τιμή επανελέγχονται πριν από την προσθήκη.</small></section></div>
<script src="/assets/js/domain-store.js?v=20261101-pointer2"></script><script defer src="/assets/js/wn-unified-91.js?v=910" data-wn-mode="customer"></script><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script></body></html>
