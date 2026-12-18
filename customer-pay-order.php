<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
header('Cache-Control: private, no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; base-uri 'self'; object-src 'none'; frame-ancestors 'none'; form-action 'self'");
$uid=(int)($_SESSION['uid']??0);
if($uid<1||($_SESSION['role']??'')!=='client'||!empty($_SESSION['preauth_uid'])) {header('Location: /customer-login.php');exit;}
$last=(int)($_SESSION['last_activity']??0);
if(($last>0&&time()-$last>1800)||!touch_session($pdo,$uid)){http_response_code(401);exit('Η συνεδρία έληξε.');}
$_SESSION['last_activity']=time();
$oid=filter_input(INPUT_GET,'order_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if(!$oid){http_response_code(400);exit('Μη έγκυρη παραγγελία.');}
$q=$pdo->prepare('SELECT id,user_id,total,currency,status,payment_status,order_source FROM orders WHERE id=? AND user_id=? LIMIT 1');
$q->execute([$oid,$uid]);$order=$q->fetch(PDO::FETCH_ASSOC);
if(!$order){http_response_code(404);exit('Η παραγγελία δεν βρέθηκε.');}
function wn_escape($v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
$paid=$order['payment_status']==='paid';
$partial=$order['payment_status']==='partially_paid';
$payable=$order['payment_status']==='unpaid'&&$order['status']==='pending_payment'&&$order['currency']==='EUR';
require_once __DIR__.'/includes/r22-customer-payment-mode.php';
$paymentMode=WnR22CustomerPaymentMode::resolve((string)($_SERVER['HTTP_HOST']??''));
$liveReady=false;
$liveCanPay=false;
if ($paymentMode==='production' && $payable) {
    require_once __DIR__.'/includes/r22-revolut-checkout.php';
    $liveReady=WnR22RevolutCheckout::gate($pdo)
        && WnR2H54SettlementCoordinator::reconciliationExecutionEnabled();
    if ($liveReady) {
        try {
            $pilotAllowed=!WnR22Pilot17Activation::enabled() || WnR22Pilot17Activation::allows(
                (int)$order['id'],WnR22ProductionCheckoutPolicy::amountMinor((string)$order['total']) ?? 0);
            $liveCanPay=$pilotAllowed && WnLiveOrderAuthorization::matches($pdo,$order);
        } catch (Throwable $e) {
            error_log('Live order authorization check failed: '.get_class($e));
        }
    }
}
?>
<!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Πληρωμή #<?= (int)$oid ?> | WebNexus</title>
<style>:root{font-family:Inter,system-ui,-apple-system,'Segoe UI',sans-serif;color:#152947}*{box-sizing:border-box}body{margin:0;min-height:100vh;background:radial-gradient(circle at 80% 0%,#dfe9ff,transparent 40%),#f2f6fd}.wrap{width:min(720px,calc(100% - 28px));margin:60px auto;padding:clamp(22px,5vw,42px);background:white;border:1px solid #dfe8f7;border-radius:24px;box-shadow:0 25px 70px #183b7515}.brand{font-size:23px;font-weight:900;color:#1265e8}h1{font-size:clamp(25px,4vw,36px);letter-spacing:-1px;margin:18px 0 9px}.sub{color:#60748e;line-height:1.6}.summary{background:#f4f8ff;border:1px solid #e0e9f8;border-radius:15px;padding:18px 20px;margin:22px 0;display:flex;justify-content:space-between;gap:12px;align-items:center}.amount{font-size:27px;font-weight:850}.notice{padding:15px 17px;background:#eef5ff;border:1px solid #cfe0fa;border-radius:12px;color:#31567f;line-height:1.6;margin:18px 0}.notice.good{background:#eafaf2;border-color:#bce6d0;color:#176640}.notice.warn{background:#fff6e9;border-color:#f4dfb7;color:#80551c}.notice.bad{background:#fff0ef;border-color:#f1c7c5;color:#a12d2d}.actions{display:flex;flex-wrap:wrap;gap:12px;margin-top:18px}button,.btn{font:inherit;border:0;border-radius:12px;background:linear-gradient(110deg,#166af0,#7551ef);color:#fff;font-weight:750;padding:14px 20px;cursor:pointer;text-decoration:none;display:inline-block}button.secondary,.btn.secondary{background:#eaf1fb;color:#24466f}button:disabled{opacity:.55;cursor:wait}.foot{color:#7a8da6;font-size:12px;margin-top:26px;line-height:1.7}</style></head><body><main class="wrap"><a href="/customer-dashboard.php" style="color:#3468b1;text-decoration:none">← Ο λογαριασμός μου</a><div class="brand" style="margin-top:25px">WebNexus</div><h1>Πληρωμή παραγγελίας</h1><p class="sub">Διαχείριση της ήδη καταχωρισμένης παραγγελίας σου, χωρίς δημιουργία νέας.</p><div class="summary"><div><small>ΠΑΡΑΓΓΕΛΙΑ</small><div><strong>#<?= (int)$oid ?></strong></div></div><div class="amount"><?= wn_escape(number_format((float)$order['total'],2,',','.')) ?> €</div></div>
<?php if($paid): ?><div class="notice good">✓ Η παραγγελία εμφανίζεται ως εξοφλημένη.</div>
<?php elseif($partial): ?><div class="notice warn">Έχει επιβεβαιωθεί προκαταβολή, όχι πλήρης εξόφληση. Για το υπόλοιπο επικοινώνησε με τη WebNexus. Μην πληρώσεις ξανά ολόκληρη την παραγγελία με κάρτα. Δεν έχει επιβεβαιωθεί κατοχύρωση domain.</div>
<?php elseif(!$payable): ?><div class="notice warn">Η παραγγελία δεν είναι διαθέσιμη για πληρωμή. Επικοινώνησε με την υποστήριξη.</div>
<?php elseif($paymentMode==='unavailable'): ?><div class="notice warn">Οι πληρωμές δεν είναι διαθέσιμες από αυτή τη διεύθυνση.</div>
<?php elseif($paymentMode==='production' && !$liveReady): ?><div class="notice warn">Οι ηλεκτρονικές πληρωμές δεν είναι ακόμη διαθέσιμες. Δεν δημιουργήθηκε συναλλαγή. Επικοινώνησε με την υποστήριξη πριν προχωρήσεις.</div>
<?php elseif($paymentMode==='production'): ?>
<div id="production-payment" data-order-id="<?= (int)$oid ?>" data-can-pay="<?= $liveCanPay?'1':'0' ?>">
<div id="production-status" class="notice" role="status" aria-live="polite">Η επιστροφή από τη Revolut δεν αποτελεί απόδειξη εξόφλησης. Έλεγξε την πληρωμή ή συνέχισε μόνο με το αντίστοιχο κουμπί.</div>
<?php if (!$liveCanPay): ?><p class="notice warn">Η παραγγελία δεν έχει εγκριθεί ακόμη για πληρωμή με κάρτα. Επικοινώνησε με την υποστήριξη.</p><?php endif; ?>
<div class="actions"><button type="button" id="production-check">Έλεγχος πληρωμής</button><button type="button" id="production-pay" class="secondary" <?= $liveCanPay?'':'disabled' ?>>Πληρωμή / συνέχεια στη Revolut</button></div>
</div>
<script src="/assets/js/wn-customer-payment-production.js?v=1" defer></script>
<?php else: ?><div id="status" class="notice" role="status" aria-live="polite">Η παραγγελία παραμένει ανεξόφλητη. Μπορείς να ελέγξεις την υπάρχουσα προσπάθεια Revolut Sandbox.</div><div class="actions"><button type="button" id="check">Έλεγχος κατάστασης</button><button type="button" id="continue" class="secondary" disabled>Συνέχεια υπάρχουσας πληρωμής</button></div>
<script>(()=>{'use strict';const id=<?= (int)$oid ?>,box=document.getElementById('status'),check=document.getElementById('check'),cont=document.getElementById('continue');let url='';
async function post(endpoint){const r=await fetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',headers:{'Content-Type':'application/json','Accept':'application/json'},body:JSON.stringify({order_id:id})});let d;try{d=await r.json()}catch{throw Error('Αδυναμία επικοινωνίας με το Portal.')}if(!r.ok||d.ok!==true)throw Error(d.error||'Η κατάσταση δεν επιβεβαιώθηκε.');return d}
function say(msg,cls='notice'){box.className=cls;box.textContent=msg}
async function verify(){url='';cont.disabled=true;check.disabled=true;say('Ελέγχουμε την κατάσταση της συναλλαγής απευθείας στη Revolut Sandbox…');try{const d=await post('/api/v1/payments/revolut-confirm-sandbox.php');if(d.payment_status==='paid'){say('✓ Η πληρωμή έχει επιβεβαιωθεί. Ανανεώνουμε την παραγγελία…','notice good');location.reload();return}if(d.provider_state && d.provider_state!=='pending'){say('Η Revolut αναφέρει κατάσταση '+d.provider_state+'. Δεν θα δημιουργηθεί νέα προσπάθεια αυτόματα. Για νέα πληρωμή απαιτείται ασφαλής επανεκκίνηση της προσπάθειας.','notice warn');return}const e=await post('/api/v1/payments/revolut-existing-checkout.php');const u=new URL(e.checkout_url);if(u.protocol!=='https:'||!(u.hostname==='revolut.com'||u.hostname.endsWith('.revolut.com')||u.hostname==='revolut.codes'||u.hostname.endsWith('.revolut.codes')))throw Error('Μη έγκυρη διεύθυνση Revolut.');url=u.href;cont.disabled=false;if(e.retry_after_failed_card){cont.textContent='Νέα δοκιμή κάρτας (ίδια Revolut παραγγελία)';say('Η προηγούμενη πληρωμή κάρτας απέτυχε. Η Revolut παραγγελία παραμένει ανοικτή και δεν υπάρχει άλλη ενεργή επιμέρους πληρωμή. Μπορείς να δοκιμάσεις άλλη κάρτα στην ίδια Revolut παραγγελία, χωρίς νέα παραγγελία WebNexus.','notice good');}else{cont.textContent='Συνέχεια υπάρχουσας πληρωμής';say('Η Revolut παραγγελία είναι ανοικτή, χωρίς προηγούμενη πληρωμή κάρτας. Μπορείς να συνεχίσεις στην υπάρχουσα σελίδα πληρωμής.','notice good');}}catch(e){say('Η προσπάθεια δεν είναι διαθέσιμη για συνέχεια: '+e.message+'. Αν υπάρχει ενεργή ή αβέβαιη πληρωμή, η επανάληψη παραμένει κλειδωμένη.','notice warn')}finally{check.disabled=false}}
check.addEventListener('click',verify);cont.addEventListener('click',()=>{if(url)location.assign(url)});verify();})();</script>
<?php endif; ?><div class="actions"><a class="btn secondary" href="/customer-dashboard.php">Επιστροφή στον λογαριασμό μου</a></div><p class="foot"><?php if($paymentMode==='sandbox'): ?>SAFE TEST · Revolut Sandbox. Δεν εκτελείται κατοχύρωση domain, provisioning ή πραγματική χρέωση. Η νέα δοκιμή κάρτας επιτρέπεται μόνο στην ίδια ανοικτή Revolut παραγγελία και μόνο εφόσον όλες οι προηγούμενες επιμέρους πληρωμές είναι οριστικά αποτυχημένες. Αβέβαιες καταστάσεις παραμένουν κλειδωμένες.<?php else: ?>Η κατάσταση πληρωμής επιβεβαιώνεται από τον διακομιστή. Η εξόφληση δεν σημαίνει ότι ολοκληρώθηκε η κατοχύρωση domain.<?php endif; ?></p></main></body></html>
