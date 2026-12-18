<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
header('Cache-Control: private, no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
$uid=(int)($_SESSION['uid']??0);
if($uid<1 || ($_SESSION['role']??'')!=='client' || !empty($_SESSION['preauth_uid'])){header('Location: /customer-login.php');exit;}
$oid=filter_input(INPUT_GET,'order_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if(!$oid){http_response_code(400);exit('Invalid order.');}
$q=$pdo->prepare('SELECT id,status,payment_status,total,currency FROM orders WHERE id=? AND user_id=? LIMIT 1');
$q->execute([$oid,$uid]);$order=$q->fetch(PDO::FETCH_ASSOC);
if(!$order){http_response_code(404);exit('Order not found.');}
$q=$pdo->prepare('SELECT payment_method,live_payment_enabled FROM wn_store_checkout_details WHERE order_id=? AND user_id=? LIMIT 1');
$q->execute([$oid,$uid]);$detail=$q->fetch(PDO::FETCH_ASSOC);
if(!$detail || $detail['payment_method']!=='card' || (int)$detail['live_payment_enabled']!==0){http_response_code(409);exit('Payment mode not supported.');}
$grant=$_SESSION['wn_checkout_order_grants'][(string)$oid]??null;
$valid=is_array($grant) && (int)($grant['user_id']??0)===$uid && (int)($grant['expires']??0)>=time();
if(!$valid){http_response_code(403);exit('Η ασφαλής συνεδρία πληρωμής έληξε. Επικοινώνησε με την υποστήριξη, χωρίς νέα παραγγελία.');}
if($order['status']!=='pending_payment' || $order['payment_status']!=='unpaid' || $order['currency']!=='EUR'){
 http_response_code(409);exit('Η παραγγελία δεν είναι διαθέσιμη για νέα πληρωμή.');
}
function wncs_e(string $s):string{return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Ασφαλής πληρωμή | WebNexus</title><link rel="stylesheet" href="/assets/css/wn-revolut-sandbox-bridge.css?v=2"></head>
<body class="security-page"><header class="security-top"><img src="/assets/img/webnexus-logo-official.png" alt="WebNexus"><a href="/customer-dashboard.php">Ο λογαριασμός μου</a></header><main class="security-content"><div class="eyebrow">REVOLUT SANDBOX · ΔΟΚΙΜΑΣΤΙΚΗ ΠΛΗΡΩΜΗ</div><h1>Μετάβαση στην ασφαλή πληρωμή</h1><section class="panel"><p>Παραγγελία <strong>#<?=(int)$oid?></strong> · <strong><?=wncs_e(number_format((float)$order['total'],2,',','.'))?> €</strong></p><p id="wn-pay-state" role="status" aria-live="polite">Προετοιμάζουμε την ασφαλή δοκιμαστική πληρωμή…</p><button id="wn-pay-retry" type="button" class="primary-btn" hidden>Συνέχεια στην υπάρχουσα πληρωμή</button><p><a href="/customer-dashboard.php">Επιστροφή στον λογαριασμό</a></p></section><p>Δεν πραγματοποιείται πραγματική χρέωση και δεν κατοχυρώνεται domain. Αν υπάρχει αβέβαιη προσπάθεια, δεν δημιουργείται δεύτερη.</p></main><div id="wn-pay-order" data-order-id="<?=(int)$oid?>"></div><script defer src="/assets/js/wn-customer-checkout-sandbox.js?v=1"></script></body></html>
