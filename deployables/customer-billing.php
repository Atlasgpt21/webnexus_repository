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
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Στοιχεία τιμολόγησης | WebNexus</title><style>
:root{color-scheme:dark}*{box-sizing:border-box}body{margin:0;background:#071323;color:#edf5ff;font:15px/1.6 system-ui,-apple-system,'Segoe UI',sans-serif}main{max-width:950px;margin:0 auto;padding:36px 20px 70px}.top{display:flex;justify-content:space-between;align-items:center;gap:20px}.top a{color:#9bc9ff;text-decoration:none}.eyebrow{font-size:12px;letter-spacing:.18em;color:#55b9ed;font-weight:800;margin-top:48px}h1{font-size:clamp(30px,5vw,44px);line-height:1.15;margin:12px 0}.muted{color:#9aafc7}.grid{display:grid;grid-template-columns:1fr 1fr;gap:22px;margin-top:30px}.card{border:1px solid #21374e;border-radius:18px;background:#0c1c2e;padding:27px}.card h2{font-size:21px;margin:0 0 10px}.status{padding:12px 16px;border-radius:10px;margin:20px 0}.ok{background:#103d32;color:#baf5d9}.err{background:#4c202a;color:#ffd2d7}label{display:block;font-weight:650;margin:17px 0 7px}input,select{display:block;width:100%;border:1px solid #35516a;border-radius:10px;background:#071725;color:#fff;padding:13px;font:inherit}button{border:0;border-radius:10px;background:linear-gradient(100deg,#11b9db,#3e8ff5);color:#041526;padding:13px 17px;font:700 14px system-ui;cursor:pointer}button:disabled{opacity:.55;cursor:wait}.lookup{display:flex;gap:8px}.lookup input{min-width:0}.details{display:grid;grid-template-columns:140px 1fr;gap:12px;margin:20px 0}.details dt{color:#8fa9c2}.details dd{margin:0;overflow-wrap:anywhere}.full{grid-column:1/-1}.note{font-size:13px;color:#a6b9cf}#lookupResult{white-space:pre-line;background:#102d41;padding:14px;border-radius:10px;margin:14px 0}@media(max-width:700px){.grid{grid-template-columns:1fr}.lookup{flex-direction:column}.details{grid-template-columns:1fr;gap:2px}.details dd{margin-bottom:12px}}
</style></head><body><main><div class="top"><strong>WebNexus <span style="color:#4db7ff">Customer Portal</span></strong><a href="/">← Portal</a></div><div class="eyebrow">CUSTOMER BILLING</div><h1>Στοιχεία τιμολόγησης</h1><p class="muted">Διαχειρίσου τον τύπο παραστατικού σου. Τα εταιρικά στοιχεία επαληθεύονται απευθείας από την ΑΑΔΕ.</p>
<?php if($error):?><div class="status err" role="alert"><?=e($error)?></div><?php endif;?><?php if($success):?><div class="status ok" role="status"><?=e($success)?></div><?php endif;?>
<div class="grid"><section class="card"><h2>Επιλογή παραστατικού</h2><p class="muted">Τρέχουσα επιλογή: <strong><?=($billing['billing_type']??'receipt')==='invoice'?'Τιμολόγιο':'Απόδειξη'?></strong></p><form method="post" id="billingForm"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><label for="billing_type">Τύπος παραστατικού</label><select id="billing_type" name="billing_type"><option value="receipt" <?=($billing['billing_type']??'receipt')==='receipt'?'selected':''?>>Απόδειξη — Ιδιώτης</option><option value="invoice" <?=($billing['billing_type']??'')==='invoice'?'selected':''?>>Τιμολόγιο — Επιχείρηση</option></select><div id="invoiceArea" hidden><label for="billing_vat">ΑΦΜ επιχείρησης</label><div class="lookup"><input id="billing_vat" name="billing_vat" inputmode="numeric" maxlength="9" pattern="[0-9]{9}" value="<?=bval($billing,'vat')?>"><button type="button" id="lookupBtn">Αναζήτηση ΑΑΔΕ</button></div><input type="hidden" name="billing_token" id="billing_token"><p id="lookupStatus" class="note" role="status" aria-live="polite"></p><div id="lookupResult" hidden></div></div><p class="note">Για τιμολόγιο απαιτείται νέα επαλήθευση ΑΦΜ πριν από την αποθήκευση.</p><button type="submit">Αποθήκευση αλλαγών →</button></form></section><section class="card"><h2>Αποθηκευμένα στοιχεία</h2><?php if(!empty($billing['company_name'])):?><dl class="details"><?php foreach(['vat'=>'ΑΦΜ','company_name'=>'Επωνυμία','trade_name'=>'Διακριτικός τίτλος','doy'=>'ΔΟΥ','street'=>'Οδός','street_no'=>'Αριθμός','postal_code'=>'Τ.Κ.','city'=>'Πόλη','legal_form'=>'Νομική μορφή','verified_at'=>'Επαλήθευση'] as $key=>$label):?><dt><?=e($label)?></dt><dd><?=bval($billing,$key)?:'—'?></dd><?php endforeach;?></dl><?php else:?><p class="muted">Δεν έχουν αποθηκευτεί εταιρικά στοιχεία.</p><?php endif;?><p class="note">Τα στοιχεία προηγούμενων παραστατικών δεν τροποποιούνται από αυτή τη φόρμα.</p></section></div></main><script>
(()=>{'use strict';const type=document.getElementById('billing_type'),area=document.getElementById('invoiceArea'),vat=document.getElementById('billing_vat'),token=document.getElementById('billing_token'),btn=document.getElementById('lookupBtn'),status=document.getElementById('lookupStatus'),result=document.getElementById('lookupResult'),form=document.getElementById('billingForm');function clear(){token.value='';result.hidden=true;result.textContent='';status.textContent='';}function sync(){area.hidden=type.value!=='invoice';vat.required=type.value==='invoice';clear();}type.addEventListener('change',sync);vat.addEventListener('input',clear);btn.addEventListener('click',async()=>{if(!/^[0-9]{9}$/.test(vat.value)){status.textContent='Συμπλήρωσε ΑΦΜ 9 ψηφίων.';return;}btn.disabled=true;clear();status.textContent='Αναζήτηση στην ΑΑΔΕ…';const requestedVat=vat.value;try{const response=await fetch('/api/v1/store/aade-lookup.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify({vat:requestedVat})});const data=await response.json();if(!response.ok||!data.ok||!data.verified||!data.verification_token)throw Error(data.message||'Η αναζήτηση απέτυχε.');if(vat.value!==requestedVat)return;token.value=data.verification_token;const d=data.data||{};result.textContent=['Επωνυμία: '+(d.name||'—'),'ΔΟΥ: '+(d.doy||'—'),'Διεύθυνση: '+[d.street,d.street_no,d.postal_code,d.city].filter(Boolean).join(', ')].join('\n');result.hidden=false;status.textContent='Επιτυχής επαλήθευση. Ισχύει για 15 λεπτά.';}catch(err){status.textContent=err.message||'Η αναζήτηση απέτυχε.';}finally{btn.disabled=false;}});form.addEventListener('submit',ev=>{if(type.value==='invoice'&&!token.value){ev.preventDefault();status.textContent='Πρέπει πρώτα να ολοκληρωθεί η αναζήτηση ΑΑΔΕ.';}});sync();})();
</script></body></html>
