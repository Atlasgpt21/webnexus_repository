<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; base-uri 'none'; object-src 'none'; frame-ancestors 'none'");
$uid=(int)($_SESSION['uid']??0);
if($uid<1 || ($_SESSION['role']??'')!=='client' || !empty($_SESSION['preauth_uid'])) {header('Location: /customer-login.php');exit;}
$last=(int)($_SESSION['last_activity']??0);
if(($last>0 && time()-$last>1800) || !touch_session($pdo,$uid)) {http_response_code(401);exit('Η συνεδρία έληξε.');}
$oid=filter_input(INPUT_GET,'order_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if(!$oid) {http_response_code(400);exit('Μη έγκυρη παραγγελία.');}
$q=$pdo->prepare('SELECT id,total,currency,payment_status FROM orders WHERE id=? AND user_id=? LIMIT 1');
$q->execute([$oid,$uid]);$o=$q->fetch(PDO::FETCH_ASSOC);
if(!$o) {http_response_code(404);exit('Η παραγγελία δεν βρέθηκε.');}
function h(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
?><!doctype html>
<html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#071426"><title>Επιβεβαίωση πληρωμής | WebNexus</title>
<style>
:root{font-family:Inter,system-ui,-apple-system,'Segoe UI',sans-serif;color:#eaf2ff;background:#061325}*{box-sizing:border-box}body{margin:0;min-height:100vh;background:radial-gradient(ellipse 600px 400px at 14% 15%,#123a684a,transparent),radial-gradient(ellipse 700px 470px at 89% 80%,#422e8c3b,transparent),#061325}a{color:inherit}.site-header{height:84px;border-bottom:1px solid #ffffff13;background:#07132699;display:flex;align-items:center;justify-content:space-between;padding:0 clamp(22px,6vw,100px)}.brand{display:flex;align-items:center;gap:12px;text-decoration:none;font-weight:850;font-size:23px;letter-spacing:-.9px}.brand-mark{width:45px;height:38px;display:grid;place-items:center;font-weight:950;font-size:30px;letter-spacing:-6px;padding-right:6px;background:linear-gradient(130deg,#00c4ef,#3676ff 58%,#8d57f8);-webkit-background-clip:text;background-clip:text;color:transparent}.brand-name span{color:#8a62f5}.brand small{display:block;font-size:9px;letter-spacing:2.5px;color:#90a4c6;font-weight:600;margin-top:1px}.top-link{font-size:13px;text-decoration:none;color:#b4c5e0}.top-link:hover{color:#fff}.layout{width:min(760px,calc(100% - 32px));margin:clamp(40px,7vh,92px) auto 65px}.eyebrow{display:flex;align-items:center;justify-content:center;gap:10px;color:#8bb8ff;font-size:11px;font-weight:800;letter-spacing:2.3px;margin-bottom:22px}.eyebrow:before,.eyebrow:after{content:'';width:32px;height:1px;background:#4178bc}.card{position:relative;overflow:hidden;background:linear-gradient(155deg,#101f38,#0b192f 85%);border:1px solid #ffffff20;border-radius:26px;box-shadow:0 24px 80px #0007;padding:clamp(25px,5vw,53px);text-align:center}.card:before{content:'';position:absolute;inset:0 0 auto;height:3px;background:linear-gradient(90deg,#12b8ee,#3978ff,#9559fa)}.status-icon{height:90px;width:90px;border-radius:50%;display:grid;place-items:center;margin:3px auto 22px;font-size:39px;font-weight:750;border:1px solid #3978ff7c;background:#2769e720;color:#7cb2ff;box-shadow:0 0 0 10px #3978ff0b}.status-icon.success-icon{background:#0d9f6c22;border-color:#29ce9788;color:#57e7b1;box-shadow:0 0 0 10px #23c98b10}.status-icon.warning-icon{background:#d79b3020;border-color:#e5b45366;color:#f4c56a}.status-label{font-size:11px;font-weight:850;letter-spacing:2px;color:#7fb4ff}h1{font-size:clamp(25px,4.5vw,36px);letter-spacing:-1.1px;margin:13px auto 12px;line-height:1.25;max-width:580px}.subtitle{color:#9aacc9;font-size:15px;line-height:1.75;margin:0 auto 28px;max-width:490px}.order-box{display:grid;grid-template-columns:1fr 1fr;gap:16px;background:#07152a;border:1px solid #ffffff14;border-radius:16px;padding:22px 24px;text-align:left;margin:24px 0}.order-box .label{display:block;color:#8197b8;font-size:11px;letter-spacing:1px;font-weight:750;margin-bottom:8px}.order-box strong{font-size:21px;font-weight:800}.order-box .amount{text-align:right}.message{border:1px solid #3565a64f;border-radius:13px;padding:16px 20px;background:#14335c66;color:#b9d4ff;font-size:14px;line-height:1.65;margin:20px 0 24px}.message.success{background:#0c65432b;color:#8af0c4;border-color:#28c58a50}.message.warning{background:#7a55162a;color:#f5d596;border-color:#d2a34950}.actions{display:flex;justify-content:center;gap:12px;flex-wrap:wrap}.btn{display:inline-flex;justify-content:center;align-items:center;gap:9px;min-height:51px;border-radius:12px;padding:13px 24px;font-weight:750;font-size:14px;cursor:pointer;text-decoration:none;transition:transform .2s,filter .2s}.btn:hover{transform:translateY(-2px);filter:brightness(1.1)}.btn-primary{border:0;color:white;background:linear-gradient(110deg,#176bf4,#7653f3);box-shadow:0 9px 24px #245ee52c}.btn-outline{border:1px solid #446ba5;color:#cfe0ff;background:#152a49}button:disabled{opacity:.55;cursor:wait}.footnote{display:flex;align-items:flex-start;gap:10px;color:#8da0be;text-align:left;border-top:1px solid #ffffff13;padding-top:22px;margin-top:30px;font-size:12px;line-height:1.7}.shield{font-size:17px;color:#59d3b5}.footer{text-align:center;margin-top:25px;color:#6f87a8;font-size:12px}.footer strong{color:#b5c6e3}.footer .dot{margin:0 10px;color:#3f5c81}[hidden]{display:none!important}@media(max-width:500px){.site-header{height:70px}.brand{font-size:19px}.top-link{font-size:12px}.order-box{padding:17px}.order-box strong{font-size:18px}.card{border-radius:20px}.btn{width:100%}}
</style></head><body>
<header class="site-header"><a class="brand" href="/customer-dashboard.php" aria-label="WebNexus — λογαριασμός"><span class="brand-mark">W</span><span class="brand-name">Web<span>Nexus</span><small>BUILD · CONNECT · GROW</small></span></a><a class="top-link" href="/customer-dashboard.php">← Ο λογαριασμός μου</a></header>
<main class="layout"><div class="eyebrow">SECURE PAYMENT CONFIRMATION</div><section class="card" aria-labelledby="payment-heading"><div id="status-icon" class="status-icon" aria-hidden="true">···</div><div id="status-label" class="status-label">ΕΛΕΓΧΟΣ ΠΛΗΡΩΜΗΣ</div><h1 id="payment-heading">Επιβεβαιώνουμε την πληρωμή σας</h1><p class="subtitle">Ελέγχουμε με ασφάλεια την κατάσταση της συναλλαγής σας στη Revolut.</p>
<div class="order-box"><div><span class="label">ΑΡΙΘΜΟΣ ΠΑΡΑΓΓΕΛΙΑΣ</span><strong>#<?= (int)$oid ?></strong></div><div class="amount"><span class="label">ΣΥΝΟΛΙΚΟ ΠΟΣΟ</span><strong><?= h((string)$o['total']) ?> <?= h((string)$o['currency']) ?></strong></div></div>
<div id="result" class="message" role="status" aria-live="polite">Επιβεβαιώνουμε την πληρωμή σας…</div>
<div class="actions"><button class="btn btn-outline" id="verify" type="button" hidden>↻ Επανέλεγχος πληρωμής</button><a class="btn btn-primary" id="dashboard" href="/customer-dashboard.php" hidden style="display:none">Μετάβαση στον λογαριασμό μου →</a></div>
<div class="footnote"><span class="shield" aria-hidden="true">◈</span><span>Ασφαλές δοκιμαστικό περιβάλλον Revolut Sandbox. Ο έλεγχος δεν πραγματοποιεί νέα χρέωση ούτε ενεργοποιεί domain ή hosting.<span id="pending-note"> Αν η επιβεβαίωση καθυστερεί, μην δημιουργήσετε δεύτερη παραγγελία.</span></span></div>
</section><div class="footer"><strong>WebNexus</strong><span class="dot">•</span>Secure Checkout<span class="dot">•</span>Sandbox Environment</div></main>
<script>
(()=>{'use strict';
 const button=document.getElementById('verify'),result=document.getElementById('result'),
       dashboard=document.getElementById('dashboard');
 let busy=false,paid=false,tries=0;
 const MAX=6,DELAY=3000;
 function success(){
   paid=true;result.textContent='Η πληρωμή σας ολοκληρώθηκε επιτυχώς! Η παραγγελία είναι εξοφλημένη.';
   result.className='message success';document.getElementById('status-icon').className='status-icon success-icon';document.getElementById('status-icon').innerHTML='✓';document.getElementById('status-label').textContent='ΕΠΙΤΥΧΗΣ ΠΛΗΡΩΜΗ';document.getElementById('pending-note').hidden=true;
   document.querySelector('h1').textContent='Η πληρωμή σας ολοκληρώθηκε!';
   button.hidden=true;dashboard.hidden=false;dashboard.style.display='inline-block';
 }
 function manual(message){
   result.textContent=message;result.className='message warning';document.getElementById('status-icon').className='status-icon warning-icon';document.getElementById('status-icon').textContent='!';document.getElementById('status-label').textContent='ΑΝΑΜΟΝΗ ΕΠΙΒΕΒΑΙΩΣΗΣ';
   button.hidden=false;button.disabled=false;
 }
 async function verify(automatic){
   if(busy||paid)return;
   busy=true;button.disabled=true;button.hidden=true;
   if(automatic)tries++;
   result.textContent='Επιβεβαιώνουμε την πληρωμή σας…'+(automatic?' ('+tries+'/'+MAX+')':'');
   let retry=true;
   try{
     const response=await fetch('/api/v1/payments/revolut-confirm-sandbox.php',{
       method:'POST',credentials:'same-origin',cache:'no-store',
       headers:{'Content-Type':'application/json','Accept':'application/json'},
       body:JSON.stringify({order_id:<?= (int)$oid ?>})
     });
     const data=await response.json();
     if(response.ok&&data.ok===true&&data.payment_status==='paid'){success();return;}
     if(response.ok&&data.ok===true&&data.payment_status==='unpaid'){retry=true;}
     else{
       retry=response.status>=500||response.status===429||
         data.error==='concurrent_state_change';
       if(!retry){manual('Η επιβεβαίωση χρειάζεται έλεγχο ('+
         (data.error||'unavailable')+'). Δεν έγινε νέα χρέωση.');return;}
     }
   }catch(e){retry=true;}
   finally{busy=false;button.disabled=false;}
   if(paid)return;
   if(automatic&&retry&&tries<MAX){
     setTimeout(()=>verify(true),DELAY);
   }else{
     manual('Η πληρωμή δεν έχει ακόμη επιβεβαιωθεί. Πατήστε «Επανέλεγχος πληρωμής» για νέα προσπάθεια.');
   }
 }
 button.addEventListener('click',()=>verify(false));
 <?php if ((string)$o['payment_status']==='paid'): ?>
 success();
 <?php else: ?>
 verify(true);
 <?php endif; ?>
})();
</script></body></html>
