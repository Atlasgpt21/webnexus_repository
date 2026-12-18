<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
// Admin-triggered, read-only Revolut verification. Never run during auto-refresh.
$wnVerifyResult = null;
$wnVerifyOrderId = 0;
$wnVerifyCsrfKey = 'wn_revolut_live_verify_csrf';
if (empty($_SESSION[$wnVerifyCsrfKey])) {
    $_SESSION[$wnVerifyCsrfKey] = bin2hex(random_bytes(32));
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['wn_action'] ?? '') === 'verify_revolut_live') {
    $wnVerifyOrderId = filter_var($_POST['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
    if (!hash_equals((string)$_SESSION[$wnVerifyCsrfKey], (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit('Invalid verification token');
    }
    if ($wnVerifyOrderId < 1) {
        $wnVerifyResult = ['ok' => false, 'reason' => 'invalid_order_id'];
    } else {
        try {
            require_once __DIR__ . '/../includes/wn-domain-live-payment-evidence.php';
            $wnVerifyResult = WnDomainLivePaymentEvidence::verify($pdo, $wnVerifyOrderId);
        } catch (Throwable $e) {
            error_log('WN monitor LIVE payment verification failed: ' . $e->getMessage());
            $wnVerifyResult = ['ok' => false, 'reason' => 'verification_unavailable'];
        }
    }
}
$wnVerifyReasons = [
 'invalid_order_id'=>'Μη έγκυρος αριθμός παραγγελίας',
 'order_not_found'=>'Η παραγγελία δεν βρέθηκε',
 'order_not_eligible'=>'Η παραγγελία δεν είναι κατάλληλη για LIVE επαλήθευση',
 'currency_not_supported'=>'Μη υποστηριζόμενο νόμισμα',
 'invalid_order_amount'=>'Μη έγκυρο ποσό',
 'no_paid_payment'=>'Δεν υπάρχει καταγεγραμμένη πληρωμή',
 'live_payment_missing_or_ambiguous'=>'Δεν υπάρχει ακριβώς μία καταγεγραμμένη LIVE πληρωμή',
 'unsupported_live_gateway'=>'Μη υποστηριζόμενος LIVE πάροχος',
 'payment_owner_mismatch'=>'Ασυμφωνία παραγγελίας και πληρωμής',
 'payment_currency_mismatch'=>'Ασυμφωνία νομίσματος',
 'payment_amount_mismatch'=>'Ασυμφωνία ποσού',
 'invalid_provider_reference'=>'Μη έγκυρη αναφορά συναλλαγής',
 'provider_verification_failed'=>'Η Revolut δεν επιβεβαίωσε τη συναλλαγή',
 'provider_not_completed'=>'Η συναλλαγή δεν έχει ολοκληρωθεί στη Revolut',
 'provider_amount_or_currency_mismatch'=>'Ασυμφωνία ποσού ή νομίσματος στη Revolut',
 'provider_order_reference_mismatch'=>'Ασυμφωνία αναφοράς παραγγελίας στη Revolut',
 'verification_unavailable'=>'Η επαλήθευση δεν ήταν διαθέσιμη',
];
function mon_h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function mon_rows(PDO $pdo, string $sql, array $params = []): array {
    try { $s=$pdo->prepare($sql); $s->execute($params); return $s->fetchAll(PDO::FETCH_ASSOC) ?: []; }
    catch (Throwable $e) { error_log('WebNexus monitor query: '.$e->getMessage()); return []; }
}
function mon_stage(string $name, string $state, string $detail, ?string $at = null): array {
    return ['name'=>$name,'state'=>$state,'detail'=>$detail,'at'=>$at];
}
function mon_payload(PDO $pdo, int $id): array {
    $a=mon_rows($pdo, 'SELECT o.id,o.user_id,o.status,o.payment_status,o.provisioning_status,o.order_source,o.total,o.currency,o.created_at,u.name AS customer_name FROM orders o LEFT JOIN users u ON u.id=o.user_id WHERE o.id=? LIMIT 1', [$id]);
    if (!$a) return ['found'=>false,'order_id'=>$id];
    $o=$a[0];
    $items=mon_rows($pdo,'SELECT id,type,description,reference FROM order_items WHERE order_id=? ORDER BY id',[$id]);
    $payments=mon_rows($pdo,'SELECT id,gateway,status,mode,amount,currency,created_at,paid_at FROM payments WHERE order_id=? ORDER BY id DESC LIMIT 20',[$id]);
    $snap=mon_rows($pdo,'SELECT id,domain,registrant_confirmed,pointer_contact_handle,pointer_contact_verified_at,created_at FROM domain_registration_snapshots WHERE order_id=? ORDER BY id DESC LIMIT 20',[$id]);
    $jobs=mon_rows($pdo,'SELECT id,provider,action,status,mode,attempts,created_at,started_at,finished_at FROM provisioning_jobs WHERE order_id=? ORDER BY id DESC LIMIT 20',[$id]);
    $track=mon_rows($pdo,'SELECT id,provider_order_id,last_state,last_http_status,last_reason,verified_at,last_checked_at FROM iphost_order_tracking WHERE order_id=? ORDER BY id DESC LIMIT 20',[$id]);
    $bank=mon_rows($pdo,'SELECT payment_method,mail_state,attempted_at,sent_at FROM wn_bank_transfer_orders WHERE order_id=?',[$id]);
    $rev=mon_rows($pdo,'SELECT id,environment,status,created_at,updated_at FROM wn_revolut_payment_intents WHERE order_id=? ORDER BY id DESC LIMIT 20',[$id]);
    $checkout=mon_rows($pdo,'SELECT payment_method,live_payment_enabled,live_provisioning_enabled,created_at FROM wn_store_checkout_details WHERE order_id=?',[$id]);
    // Read-only per-domain readiness; no registrar calls or provisioning writes.
    $domainReadiness=mon_rows($pdo,"SELECT oi.id AS item_id,oi.reference AS domain,oi.item_type, s.domain AS snapshot_domain,s.registration_years,s.nameserver1,s.nameserver2,s.registrant_confirmed,CASE WHEN s.registrant_json IS NULL OR s.registrant_json='' THEN 0 ELSE 1 END AS has_registrant,(SELECT COUNT(*) FROM provisioning_jobs j WHERE j.item_id=oi.id) AS jobs_count FROM order_items oi LEFT JOIN domain_registration_snapshots s ON s.order_item_id=oi.id WHERE oi.order_id=? AND oi.item_type IN ('domain_registration','domain_renewal','domain_transfer') ORDER BY oi.id",[$id]);
    foreach($domainReadiness as &$dr){
        $checks=[];
        $checks[]=(string)$o['payment_status']==='paid'?'Πληρωμή καταγεγραμμένη (όχι επιβεβαίωση LIVE)':'Πληρωμή μη ολοκληρωμένη';
        $checks[]=(int)$dr['has_registrant']===1 && (int)$dr['registrant_confirmed']===1?'Στοιχεία κατόχου επιβεβαιωμένα':'Εκκρεμούν επιβεβαιωμένα στοιχεία κατόχου';
        $checks[]=trim((string)$dr['snapshot_domain'])!==''?'Snapshot domain διαθέσιμο':'Δεν υπάρχει snapshot domain';
        $checks[]=trim((string)$dr['nameserver1'])!=='' && trim((string)$dr['nameserver2'])!==''?'Nameservers καταχωρισμένοι':'Ελλιπείς nameservers';
        $dr['readiness_summary']=implode(' · ',$checks);
        $dr['registration_state']='Δεν υπάρχει επαληθευμένη κατοχύρωση';
        $dr['execution_mode']='TEST — Κατοχύρωση κλειδωμένη';
    }
    unset($dr);
    $contacts=mon_rows($pdo,'SELECT customer_id,contact_id,state,synced_at,updated_at FROM wn_iphost_auto_contacts WHERE customer_id=? LIMIT 1',[(int)$o['user_id']]);
    $contact=$contacts[0]??null;
    // Payment stage is informational. A local paid flag, including TEST payments,
    // is NOT independently verified production settlement.
    $isPaid=in_array(strtolower((string)$o['payment_status']),['paid','settled','test_paid'],true);
    $livePaidRows=array_values(array_filter($payments,static function(array $p):bool {
        return strtolower((string)($p['mode']??''))==='live'
            && strtolower((string)($p['gateway']??''))==='revolut'
            && strtolower((string)($p['status']??''))==='paid';
    }));
    $hasLiveCandidate=count($livePaidRows)===1;
    $paymentStageDetail=$hasLiveCandidate
        ? 'Υπάρχει μία καταγεγραμμένη LIVE πληρωμή Revolut — απαιτείται ξεχωριστή επαλήθευση στον πάροχο'
        : ($isPaid ? 'Η παραγγελία σημειώνεται paid, αλλά δεν υπάρχει μοναδική καταγεγραμμένη LIVE πληρωμή Revolut (πιθανό TEST)' : 'Δεν έχει καταγραφεί ολοκληρωμένη πληρωμή');
    $payAttempt=(bool)$payments || (bool)$rev || (bool)$bank;
    $verifiedContact=false;
    foreach($snap as $s){ if(!empty($s['pointer_contact_verified_at'])){$verifiedContact=true;break;} }
    $hasContactHandle=false;
    foreach($snap as $s){ if(!empty($s['pointer_contact_handle'])){$hasContactHandle=true;break;} }
    $provDone=in_array(strtolower((string)$o['provisioning_status']),['completed','active','provisioned'],true);
    $registered=false;
    foreach($track as $t){if(!empty($t['verified_at']) && in_array(strtolower((string)$t['last_state']),['registered','active','completed','success'],true)){$registered=true;break;}}
    $autoState=strtolower((string)($contact['state']??''));
    $autoId=trim((string)($contact['contact_id']??''));
    $autoSynced=$autoState==='synced' && $autoId!=='' && !empty($contact['synced_at']);
    $contactDone=$verifiedContact || $autoSynced;
    $contactPending=$hasContactHandle || $autoId!=='' || in_array($autoState,['new','ready','sending','uncertain','manual_review'],true);
    $contactDetail=$verifiedContact?'Επαληθευμένη επαφή στο snapshot παραγγελίας':($autoSynced?'IPHOST Contact ID '.$autoId.' — δημιουργήθηκε και επιβεβαιώθηκε με GET read-back (όχι επιβεβαίωση email)':($autoState==='uncertain'||$autoState==='manual_review'?'Η δημιουργία επαφής χρειάζεται χειροκίνητο έλεγχο':($contactPending?'Επαφή σε αναμονή ολοκλήρωσης / επιβεβαίωσης':'Δεν υπάρχει επιβεβαίωση δημιουργίας επαφής')));
    $stages=[
      mon_stage('Πελάτης','done','Η παραγγελία συνδέεται με πελάτη στο Portal', $o['created_at']),
      mon_stage('Παραγγελία','done','Καταχωρίστηκε στο Portal: '.(string)$o['status'],$o['created_at']),
      mon_stage('IPHOST Contact',$contactDone?'done':($contactPending?'pending':'unknown'),$contactDetail,$autoSynced?($contact['synced_at']??null):null),
      mon_stage('Πληρωμή',($isPaid||$payAttempt)?'pending':'unknown',$paymentStageDetail,null),
      mon_stage('Αγορά / κατοχύρωση domain',$registered?'done':($track||$jobs?'pending':'unknown'),$registered?'Επαληθευμένη από καταγραφή IPHOST':'Δεν υπάρχει επαληθευμένη κατοχύρωση',null),
      mon_stage('Ενεργοποίηση υπηρεσίας',$provDone?'done':($jobs?'pending':'unknown'),$provDone?'Η υπηρεσία εμφανίζεται ενεργοποιημένη':'Δεν έχει επιβεβαιωθεί ενεργοποίηση',null),
    ];
    return ['found'=>true,'order'=>['id'=>(int)$o['id'],'number'=>str_pad((string)$o['id'],6,'0',STR_PAD_LEFT),'customer'=>$o['customer_name'] ?: '—','status'=>$o['status'],'payment_status'=>$o['payment_status'],'provisioning_status'=>$o['provisioning_status'],'total'=>$o['total'],'currency'=>$o['currency'],'created_at'=>$o['created_at']], 'stages'=>$stages,'items'=>$items,'payments'=>$payments,'snapshots'=>$snap,'jobs'=>$jobs,'tracking'=>$track,'bank'=>$bank,'revolut'=>$rev,'checkout'=>$checkout,'contacts'=>$contacts,'domain_readiness'=>$domainReadiness,'updated_at'=>date('Y-m-d H:i:s')];
}
$id=max(0,(int)($_GET['id']??($wnVerifyOrderId ?: 0)));
if (isset($_GET['orders_json'])) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['orders'=>mon_rows($pdo,'SELECT id,status,payment_status,created_at FROM orders ORDER BY id DESC LIMIT 30')],JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);exit;
}
if (isset($_GET['json'])) {
    header('Content-Type: application/json; charset=utf-8');
    if($id<1){http_response_code(400);echo json_encode(['error'=>'Invalid order ID']);exit;}
    echo json_encode(mon_payload($pdo,$id),JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);exit;
}
$recent=mon_rows($pdo,'SELECT id,status,payment_status,created_at FROM orders ORDER BY id DESC LIMIT 30');
if ($id < 1 && count($recent) === 1) { $id = (int)$recent[0]['id']; }
?><!doctype html>
<html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Live Order Monitor | WebNexus</title>
<link rel="stylesheet" href="/assets/css/webnexus-v2.css?v=0.4.0-beta-r18.2">
<link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242">
<link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920">
<link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930">
<link rel="stylesheet" href="/assets/css/wn-live-order-monitor-premium.css?v=2">
<link rel="stylesheet" href="/assets/css/wn-r22-app
roved-sidebar.css?v=2301"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body class="security-page wn-monitor-page">
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>

<header class="security-top"><img src="/assets/img/webnexus-logo-official.png" alt="WebNexus"><a href="/admin/orders.php">← Orders & Checkout</a></header>
<main class="security-content beta-content wn-monitor">
 <div class="wn-mon-crumb">COMMERCE <span>/</span> ORDER INTELLIGENCE <span>/</span> LIVE MONITOR</div>
 <section class="wn-mon-hero">
  <div class="wn-mon-hero-copy"><div class="wn-mon-kicker"><span class="wn-mon-kicker-dot"></span> WEBNEXUS CONTROL CENTER</div><h1>Live Order <em>Monitor.</em></h1><p>Η πλήρης διαδρομή της παραγγελίας, από το checkout έως την επιβεβαίωση του παρόχου. Όλα τα κρίσιμα στάδια, σε μία οθόνη.</p>
  <div class="wn-mon-hero-flags"><span>READ ONLY</span><span>SECURE ADMIN VIEW</span><span>AUTO SYNC · 5 SEC</span></div></div>
  <div class="wn-mon-hero-art" aria-hidden="true"><div class="wn-mon-orbit wn-mon-orbit-a"></div><div class="wn-mon-orbit wn-mon-orbit-b"></div><div class="wn-mon-core">W<span>·</span>N</div></div>
 </section>
 <section class="wn-mon-toolbar" aria-label="Επιλογή παραγγελίας">
  <div class="wn-mon-picker"><label for="order">ΠΑΡΑΓΓΕΛΙΑ ΠΡΟΣ ΠΑΡΑΚΟΛΟΥΘΗΣΗ</label><div class="wn-mon-picker-row"><select id="order"><option value="">Επίλεξε παραγγελία…</option><?php foreach($recent as $r):?><option value="<?=(int)$r['id']?>" <?=$id===(int)$r['id']?'selected':''?>>#<?=mon_h(str_pad((string)$r['id'],6,'0',STR_PAD_LEFT))?> — <?=mon_h($r['status'])?></option><?php endforeach;?></select><button id="refresh" type="button" title="Άμεση ανανέωση">↻ <span>Ανανέωση</span></button></div></div>
  <div class="wn-mon-connection"><span class="wn-mon-live" id="live"><i></i> LIVE CONNECTION</span><small id="stamp">Αναμονή επιλογής</small></div>
 </section>
 <div id="message" class="wn-mon-message">Επίλεξε μία παραγγελία για να δεις την πορεία της σε πραγματικό χρόνο.</div>
 <div id="content" hidden>
  <section class="wn-mon-metrics" id="metrics" aria-label="Σύνοψη παραγγελίας"></section>
  <div class="wn-mon-main-grid">
   <section class="wn-mon-panel wn-mon-timeline-panel"><div class="wn-mon-section-head"><div><span class="wn-mon-eyebrow">ORDER JOURNEY</span><h2>Πορεία παραγγελίας</h2><p>Επιβεβαιωμένα στάδια και σημεία αναμονής</p></div><span class="wn-mon-tag">6 ΣΤΑΔΙΑ</span></div><div id="stages" class="wn-mon-timeline"></div><div class="wn-mon-legend"><span><i class="done"></i> Επιβεβαιωμένο</span><span><i class="pending"></i> Σε αναμονή</span><span><i class="unknown"></i> Χωρίς επιβεβαίωση</span></div></section>
   <aside class="wn-mon-panel wn-mon-summary-panel"><div class="wn-mon-section-head"><div><span class="wn-mon-eyebrow">ORDER DETAILS</span><h2>Στοιχεία αγοράς</h2><p>Προϊόντα και στοιχεία checkout</p></div></div><div id="items"></div><div class="wn-mon-divider"></div><div id="checkout"></div><div class="wn-mon-info"><strong>Ασφαλής παρακολούθηση</strong><p>Η οθόνη δεν δημιουργεί πληρωμές, επαφές ή αιτήματα κατοχύρωσης. Εμφανίζει μόνο όσα έχουν καταγραφεί.</p></div></aside>
  </div>
  <div class="wn-mon-section-heading"><span class="wn-mon-eyebrow">DETAILED ACTIVITY</span><h2>Αναλυτικά δεδομένα παρόχων</h2><p>Καταγραφές πληρωμών, επικοινωνίας με IPHOST και ενεργοποίησης υπηρεσιών.</p></div>
  <div class="wn-mon-data-grid">
   <section class="wn-mon-panel"><div class="wn-mon-data-head"><div class="wn-mon-data-icon">€</div><div><h3>Πληρωμές</h3><small>Payment gateway activity</small></div></div><div class="wn-mon-table" id="payments"></div><h4>Revolut</h4><div class="wn-mon-table" id="revolut"></div>
   <div class="wn-mon-verify" style="margin:14px 0;padding:15px;border:1px solid #dbe5f2;border-radius:12px;background:#f8fbff">
    <strong style="display:block;margin-bottom:7px">Επαλήθευση LIVE πληρωμής Revolut</strong>
    <p style="font-size:12px;color:#64748b;margin:0 0 12px">Μόνο ανάγνωση από τον πάροχο. Χωρίς δημιουργία πληρωμής, αλλαγή κατάστασης ή κατοχύρωση domain.</p>
    <form method="post" action="/admin/wn-live-order-monitor.php" id="wn-revolut-verify-form">
     <input type="hidden" name="wn_action" value="verify_revolut_live">
     <input type="hidden" name="csrf" value="<?=mon_h($_SESSION[$wnVerifyCsrfKey])?>">
     <input type="hidden" name="order_id" id="wn-verify-order-id" value="<?=(int)$id?>">
     <button type="submit" id="wn-verify-button" style="background:#1955a2;color:#fff;border:0;border-radius:8px;padding:10px 13px;font-weight:700;cursor:pointer">Έλεγχος LIVE πληρωμής</button>
    </form>
    <?php if ($wnVerifyResult !== null): ?>
     <div role="status" style="margin-top:12px;padding:12px;border-radius:8px;background:<?=($wnVerifyResult['ok']??false)?'#e9f8f1':'#fff1f0'?>;color:<?=($wnVerifyResult['ok']??false)?'#087b55':'#a52c2c'?>">
      <?php if (($wnVerifyResult['ok']??false) === true): ?>
       <strong>Η Revolut επιβεβαίωσε την LIVE πληρωμή.</strong>
       <div style="font-size:12px;margin-top:5px">Payment #<?=(int)($wnVerifyResult['payment_id']??0)?> · <?=mon_h($wnVerifyResult['currency']??'')?> · <?=mon_h($wnVerifyResult['verified_at']??'')?></div>
      <?php else: $wnReason=(string)($wnVerifyResult['reason']??'verification_unavailable'); ?>
       <strong>Η LIVE πληρωμή δεν επιβεβαιώθηκε.</strong>
       <div style="font-size:12px;margin-top:5px"><?=mon_h($wnVerifyReasons[$wnReason]??$wnVerifyReasons['verification_unavailable'])?> (<?=mon_h($wnReason)?>)</div>
      <?php endif; ?>
     </div>
    <?php endif; ?>
   </div><h4>Τραπεζική κατάθεση</h4><div class="wn-mon-table" id="bank"></div></section>
   <section class="wn-mon-panel"><div class="wn-mon-data-head"><div class="wn-mon-data-icon">◎</div><div><h3>IPHOST & Provisioning</h3><small>Registrar and fulfillment activity</small></div></div><h4>IPHOST Customer Contact</h4><div class="wn-mon-table" id="contacts"></div><h4>Επαφή στο snapshot παραγγελίας</h4><div class="wn-mon-table" id="snapshots"></div><h4>Ετοιμότητα domain · μόνο ανάγνωση</h4><div class="wn-mon-table" id="readiness"></div><h4>Κατάσταση κατοχύρωσης</h4><div class="wn-mon-table" id="tracking"></div><h4>Εργασίες ενεργοποίησης</h4><div class="wn-mon-table" id="jobs"></div><p style="font-size:12px;color:#64748b;margin-top:12px">TEST MODE: Η προεπισκόπηση δεν εκτελεί κατοχύρωση ή provisioning. <a href="/admin/iphost-order-readiness.php">Order Readiness</a> · <a href="/admin/iphost-provisioning-simulator.php">Simulator</a></p></section>
  </div>
 </div>
 <footer class="wn-mon-footer"><span>WEBNEXUS <b>·</b> COMMERCE OPERATIONS</span><span>LIVE ORDER MONITOR / ADMIN ONLY</span></footer>
</main>
<script defer src="/assets/js/wn-live-order-monitor.js?v=6"></script>
<script src="/assets/js/webnexus-v2.js?v=0.4.0-beta-r18.2"></script><script defer src="/assets/js/wn-unified-91.js?v=2242" data-wn-mode="admin"></script><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script>
<script>
(function(){
 const selector=document.getElementById('order');
 const field=document.getElementById('wn-verify-order-id');
 const button=document.getElementById('wn-verify-button');
 const form=document.getElementById('wn-revolut-verify-form');
 function sync(){const id=selector?selector.value:'';field.value=id;button.disabled=!/^\d+$/.test(id);button.style.opacity=button.disabled?'.5':'1';}
 if(selector && field && button){selector.addEventListener('change',sync);sync();}
 if(form){form.addEventListener('submit',function(e){sync();if(button.disabled){e.preventDefault();return;}button.disabled=true;button.textContent='Έλεγχος σε εξέλιξη…';});}
})();
</script>
<script>
// Guard against duplicate navigation created by legacy layout scripts.
// Keep the first unified admin sidebar; remove only extra identical sidebars.
(function(){
  function deduplicateAdminSidebar(){
    const sidebars = document.querySelectorAll('body > .wn-sidebar, body > .wn-frame > .wn-sidebar, body > .wn-content > .wn-sidebar');
    for(let i=1;i<sidebars.length;i++) sidebars[i].remove();
  }
  if(document.readyState==='loading') document.addEventListener('DOMContentLoaded',deduplicateAdminSidebar,{once:true});
  else deduplicateAdminSidebar();
})();
</script>
</body></html>
