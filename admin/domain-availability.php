<?php
require __DIR__.'/../includes/bootstrap.php';
require_auth();
$wnJsonRequest = isset($_GET['domain']) || (($_SERVER['HTTP_ACCEPT'] ?? '') !== '' && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json'));
if (!$wnJsonRequest) {
    if (!admin()) { http_response_code(403); exit('Forbidden'); }
    ?>
<!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Έλεγχος διαθεσιμότητας | WebNexus</title>

<style>
*{box-sizing:border-box}body{margin:0;background:#f2f5fc;color:#142b50;font:15px/1.55 system-ui,-apple-system,'Segoe UI',sans-serif}.wn-domain-page{margin-left:220px;padding:28px 32px;min-height:100vh;max-width:1500px}.wn-domain-hero{border-radius:18px;padding:34px 38px;color:#fff;background:linear-gradient(110deg,#0c2349,#1955a7);box-shadow:0 12px 32px #193e7017}.wn-domain-kicker{font-size:11px;font-weight:800;letter-spacing:2px;color:#bddaff}.wn-domain-hero h1{font-size:31px;margin:10px 0 6px}.wn-domain-hero p{margin:0;color:#dce9ff}.wn-domain-card{background:#fff;border:1px solid #e0e9f6;border-radius:16px;margin-top:20px;padding:28px;box-shadow:0 8px 25px #173e6610}.wn-domain-card h2{margin:0 0 8px;font-size:21px}.wn-domain-muted{color:#5f7190}.wn-domain-form{display:flex;gap:12px;margin-top:22px}.wn-domain-form input{flex:1;min-width:0;border:1px solid #cbdaf0;border-radius:10px;padding:14px 16px;font-size:16px}.wn-domain-form button{background:#1663eb;color:white;border:0;border-radius:10px;padding:13px 22px;font-size:15px;font-weight:700;cursor:pointer}.wn-domain-form button:disabled{opacity:.65;cursor:wait}.wn-domain-result{margin-top:20px;padding:17px;border-radius:10px;background:#edf4ff;border:1px solid #cfe0fb;display:none}.wn-domain-result.success{background:#edfaf4;border-color:#a8e4c7;color:#176341}.wn-domain-result.error{background:#fff5ec;border-color:#f1d2b0;color:#8d4314}.wn-domain-actions{margin-top:18px}.wn-domain-actions a{color:#1858b5;text-decoration:none;font-weight:600}@media(max-width:850px){.wn-domain-page{margin-left:0;padding:16px}.wn-domain-form{flex-direction:column}.wn-domain-hero{padding:24px}}
</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>


<main class="wn-domain-page"><header class="wn-domain-hero"><div class="wn-domain-kicker">WEBNEXUS / DOMAIN OPERATIONS</div><h1>Έλεγχος διαθεσιμότητας domain</h1><p>Έλεγχος διαθεσιμότητας μέσω του συνδεδεμένου παρόχου, χωρίς αγορά ή καταχώριση.</p></header>
<section class="wn-domain-card"><h2>Αναζήτηση domain</h2><p class="wn-domain-muted">Πληκτρολόγησε πλήρες όνομα, π.χ. example.gr. Ο έλεγχος δεν πραγματοποιεί αγορά.</p>
<form class="wn-domain-form" id="wn-domain-form"><input id="wn-domain-input" type="text" name="domain" required autocomplete="off" spellcheck="false" placeholder="example.gr" aria-label="Όνομα domain"><button id="wn-domain-submit" type="submit">Έλεγχος διαθεσιμότητας</button></form>
<div id="wn-domain-result" class="wn-domain-result" role="status" aria-live="polite"></div>
<div class="wn-domain-actions"><a href="/admin/domain-pricing.php">← Τιμολόγηση Domains</a> · <a href="/admin/domain-watchlist.php">Domain Watchlist</a></div></section></main>
<script>
(()=>{'use strict';const form=document.getElementById('wn-domain-form'),input=document.getElementById('wn-domain-input'),button=document.getElementById('wn-domain-submit'),result=document.getElementById('wn-domain-result');form.addEventListener('submit',async e=>{e.preventDefault();const domain=input.value.trim();if(!domain)return;result.style.display='block';result.className='wn-domain-result';result.textContent='Έλεγχος σε εξέλιξη…';button.disabled=true;try{const response=await fetch('/admin/domain-availability.php?domain='+encodeURIComponent(domain),{credentials:'same-origin',headers:{'Accept':'application/json'}});const data=await response.json();if(!response.ok||!data.ok){result.classList.add('error');result.textContent=data.error||'Ο έλεγχος δεν ολοκληρώθηκε.';}else{result.classList.add(data.available?'success':'error');result.textContent=(data.domain||domain)+(data.available?' — Διαθέσιμο για καταχώριση (επιβεβαίωσε πριν την αγορά).':' — Μη διαθέσιμο.');}}catch(_){result.classList.add('error');result.textContent='Αδυναμία επικοινωνίας με τον έλεγχο διαθεσιμότητας.';}finally{button.disabled=false;}});})();
</script></body></html>
<?php exit;
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
if(!admin()){http_response_code(403);echo json_encode(['ok'=>false,'error'=>'Forbidden']);exit;}
try{
    $domain=wn_domain_normalize((string)($_GET['domain']??''));
    if($domain==='')throw new RuntimeException('Enter a valid domain.');
    if(!provider_has($pdo,'pointer','username')||!provider_has($pdo,'pointer','password'))throw new RuntimeException('Pointer connection is not configured.');
    [$ok,$available,$err]=pointer_exact_domain_availability($pdo,$domain);
    if(!$ok)throw new RuntimeException($err?:'Live availability check failed.');
    audit($pdo,'domain.availability.quote_check',(int)$_SESSION['uid'],['domain'=>$domain,'available'=>$available]);
    echo json_encode(['ok'=>true,'domain'=>$domain,'available'=>$available],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}catch(Throwable $e){http_response_code(422);echo json_encode(['ok'=>false,'error'=>$e->getMessage()],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);}
