<?php
declare(strict_types=1);
/** Admin-only local contact draft. No registrar HTTP requests. No changes to registrant snapshots. */
require __DIR__ . '/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'");
function hx($x): string { return htmlspecialchars((string)$x, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function vx($x): string { return is_string($x) ? trim($x) : ''; }
function ascii_latin(string $s): bool { return (bool)preg_match('/^[\x20-\x7e]*$/D', $s); }
function phone_ok(string $s): bool { return (bool)preg_match('/^\+[1-9][0-9]{0,2}\.[0-9]{4,15}$/D', $s); }
/** Normalize Greek 10-digit numbers only. Never guess an international country code. */
function wn_normalize_phone(string $value, string $country): string {
 $v=trim($value);
 if($v==='')return '';
 $compact=preg_replace('/[\s()\-]+/u','',$v);
 if(!is_string($compact))return $v;
 if(preg_match('/^\+[1-9][0-9]{0,2}\.[0-9]{4,15}$/D',$compact))return $compact;
 if(strtoupper($country)!=='GR')return $v;
 if(preg_match('/^(?:\+30|0030)([0-9]{10})$/D',$compact,$m))$digits=$m[1];
 elseif(preg_match('/^[0-9]{10}$/D',$compact))$digits=$compact;
 else return $v;
 if(!preg_match('/^(?:69[0-9]{8}|2[0-9]{9})$/D',$digits))return $v;
 return '+30.'.$digits;
}

$countryFile=__DIR__.'/../data/iphost-countries-reference.json';
$countries=is_file($countryFile)?json_decode((string)file_get_contents($countryFile),true):[];
if (!is_array($countries)) $countries=[];
$order=filter_input(INPUT_GET,'order_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 20;
$itemId=filter_input(INPUT_GET,'item_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
$err='';$ok='';$rows=[];$selected=null;$draft=[];$snapshot=[];
try {
 $q=$pdo->prepare("SELECT oi.id item_id,oi.reference,o.payment_status,s.registrant_json,s.registrant_confirmed FROM order_items oi JOIN orders o ON o.id=oi.order_id LEFT JOIN domain_registration_snapshots s ON s.order_item_id=oi.id WHERE oi.order_id=? AND oi.item_type='domain_registration' ORDER BY oi.id");
 $q->execute([$order]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
 foreach($rows as $r){ if($itemId===0 || (int)$r['item_id']===$itemId){$selected=$r;break;} }
 if($selected){
  $itemId=(int)$selected['item_id'];
  $snapshot=json_decode((string)($selected['registrant_json']??''),true);if(!is_array($snapshot))$snapshot=[];
  $q=$pdo->prepare('SELECT draft_json FROM iphost_contact_drafts WHERE order_item_id=? LIMIT 1');$q->execute([$itemId]);
  $raw=$q->fetchColumn();if(is_string($raw)){$draft=json_decode($raw,true);if(!is_array($draft))$draft=[];}
 }
} catch(Throwable $e){$err='Αδυναμία ανάγνωσης. Έλεγξε ότι εγκαταστάθηκε ο πίνακας iphost_contact_drafts.';}
$typeRaw=strtolower(vx($snapshot['customer_type']??''));$type=in_array($typeRaw,['business','company','organization'],true)?2:1;
$full=vx($snapshot['full_name']??'');$parts=preg_split('/\s+/u',$full,-1,PREG_SPLIT_NO_EMPTY)?:[];
$first=$parts?array_shift($parts):'';$last=implode(' ',$parts);
$base=['type'=>(string)$type,'name'=>$first,'int_name'=>'','surname'=>$last,'int_surname'=>'','organization'=>vx($snapshot['organization']??''),'int_organization'=>'','email'=>vx($snapshot['email']??''),'address'=>vx($snapshot['address_line1']??''),'int_address'=>'','city'=>vx($snapshot['city']??''),'int_city'=>'','province'=>vx($snapshot['state_province']??''),'int_province'=>'','postcode'=>vx($snapshot['postal_code']??''),'country_code'=>strtoupper(vx($snapshot['country_code']??'')),'telephone'=>vx($snapshot['phone']??''),'mobile'=>vx($snapshot['mobile']??''),'tax_id'=>vx($snapshot['tax_id']??''),'tax_office'=>vx($snapshot['tax_office']??''),'occupation'=>vx($snapshot['occupation']??'')];
$fields=array_keys($base);$data=array_merge($base,array_intersect_key($draft,$base));
if($_SERVER['REQUEST_METHOD']==='POST'){
 if(!verify_csrf()){$err='Η συνεδρία ασφαλείας έληξε. Ανανέωσε τη σελίδα.';}
 elseif(!$selected || (int)($_POST['item_id']??0)!==$itemId){$err='Μη έγκυρη εγγραφή παραγγελίας.';}
 else {
  foreach($fields as $f){$data[$f]=vx($_POST[$f]??'');}
  $data['country_code']=strtoupper($data['country_code']);
  foreach(['telephone','mobile'] as $f){$data[$f]=wn_normalize_phone($data[$f],$data['country_code']);}
  // A Greek mobile mistakenly entered as telephone can move only if mobile is empty.
  if($data['mobile']==='' && preg_match('/^\+30\.69[0-9]{8}$/D',$data['telephone'])){
   $data['mobile']=$data['telephone'];$data['telephone']='';
  }
  $errors=[];
  if(!in_array($data['type'],['1','2'],true))$errors[]='Επίλεξε τύπο επαφής.';
  foreach(['name','int_name','address','int_address','city','int_city','province','int_province','postcode','country_code'] as $f){if($data[$f]==='')$errors[]='Λείπει το πεδίο '.$f;}
  if($data['type']==='1')foreach(['surname','int_surname'] as $f){if($data[$f]==='')$errors[]='Λείπει το '.$f;}
  if($data['type']==='2')foreach(['organization','int_organization'] as $f){if($data[$f]==='')$errors[]='Λείπει το '.$f;}
  if(!filter_var($data['email'],FILTER_VALIDATE_EMAIL))$errors[]='Μη έγκυρο email.';
  if(!isset($countries[$data['country_code']]['id']))$errors[]='Η χώρα δεν υπάρχει στην επίσημη λίστα IPHOST.';
  foreach(['int_name','int_surname','int_organization','int_address','int_city','int_province'] as $f){if(!ascii_latin($data[$f]))$errors[]='Το '.$f.' πρέπει να περιέχει μόνο λατινικούς χαρακτήρες.';}
  if($data['telephone']!==''&&!phone_ok($data['telephone']))$errors[]='Το τηλέφωνο πρέπει να έχει μορφή +30.2101234567.';
  if($data['mobile']!==''&&!phone_ok($data['mobile']))$errors[]='Το κινητό πρέπει να έχει μορφή +30.6912345678.';
  if($data['telephone']===''&&$data['mobile']==='')$errors[]='Απαιτείται τουλάχιστον ένα τηλέφωνο ή κινητό.';
  foreach($fields as $f){if(mb_strlen($data[$f],'UTF-8')>500)$errors[]='Υπερβολικό μήκος στο '.$f;}
  if(!isset($_POST['confirmed'])||$_POST['confirmed']!=='1')$errors[]='Απαιτείται επιβεβαίωση της ακρίβειας των στοιχείων.';
  if(!$errors){
   try {
    $q=$pdo->prepare('INSERT INTO iphost_contact_drafts(order_item_id,draft_json,confirmed_by,confirmed_at) VALUES(?,?,?,NOW()) ON DUPLICATE KEY UPDATE draft_json=VALUES(draft_json),confirmed_by=VALUES(confirmed_by),confirmed_at=NOW()');
    $q->execute([$itemId,json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),(int)$_SESSION['uid']]);
    $ok='Το προσχέδιο αποθηκεύτηκε τοπικά. Δεν έγινε καμία ενέργεια στην IPHOST.';
   }catch(Throwable $e){$err='Αποτυχία αποθήκευσης. Δεν έγινε ενέργεια στην IPHOST.';}
  }else{$err=implode(' · ',array_unique($errors));}
 }
}
$labels=['type'=>'Τύπος επαφής','name'=>'Όνομα εκπροσώπου / επαφής','int_name'=>'Όνομα (λατινικά)','surname'=>'Επώνυμο','int_surname'=>'Επώνυμο (λατινικά)','organization'=>'Επωνυμία επιχείρησης','int_organization'=>'Επωνυμία (λατινικά)','email'=>'Email','address'=>'Διεύθυνση','int_address'=>'Διεύθυνση (λατινικά)','city'=>'Πόλη','int_city'=>'Πόλη (λατινικά)','province'=>'Νομός / Περιφέρεια','int_province'=>'Νομός / Περιφέρεια (λατινικά)','postcode'=>'Ταχυδρομικός κώδικας','country_code'=>'Χώρα (ISO)','telephone'=>'Τηλέφωνο (+30.2101234567)','mobile'=>'Κινητό (+30.6912345678)','tax_id'=>'ΑΦΜ (προαιρετικό)','tax_office'=>'ΔΟΥ (προαιρετικό)','occupation'=>'Επάγγελμα (προαιρετικό)'];
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · IPHOST Contact Draft</title><style>
*{box-sizing:border-box}body{margin:0;background:#f1f5fc;color:#142c4e;font:14px system-ui,Arial}.wrap{max-width:1040px;margin:26px auto;padding:0 15px}.hero{padding:28px;background:linear-gradient(115deg,#0a1d3b,#1959ae);color:white;border-radius:18px}.hero h1{margin:10px 0}.hero p{line-height:1.6;color:#d8e8ff}.pill{display:inline-block;background:#ffe6e5;color:#9c2020;font-weight:800;border-radius:8px;padding:8px}.panel{background:white;border:1px solid #dce6f4;border-radius:15px;margin-top:16px;padding:22px}.grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:15px}.field{display:flex;flex-direction:column;gap:6px}.field input,.field select{width:100%;padding:11px;border:1px solid #c5d3e5;border-radius:8px;font:inherit}.field label{font-weight:650}.nav{display:flex;gap:10px;flex-wrap:wrap;margin:15px 0}.nav a,button{background:#e3edfd;color:#154b9e;padding:10px 14px;text-decoration:none;border:0;border-radius:8px;font-weight:700;cursor:pointer}.nav a:first-child,button{background:#225dd1;color:white}.alert{padding:14px;border-radius:9px;margin-top:12px;background:#fff0df;color:#7d4305}.success{background:#e7f6eb;color:#1d6934}.muted{color:#607590;line-height:1.6}.check{display:flex;gap:10px;align-items:flex-start;margin:20px 0}h2{font-size:19px}@media(max-width:700px){.grid{grid-template-columns:1fr}.hero{padding:20px}}
</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><small>WEBNEXUS · IPHOST · LOCAL CONTACT DRAFT</small><h1>Στοιχεία Κατόχου Domain — IPHOST</h1><span class="pill">POST /contact ΚΛΕΙΔΩΜΕΝΟ · ΚΑΤΟΧΥΡΩΣΗ DOMAIN ΚΛΕΙΔΩΜΕΝΗ</span><p>Αυτόματη προτεινόμενη μεταγραφή ΕΛΟΤ 743 στα λατινικά (με δυνατότητα χειροκίνητης διόρθωσης). Επιβεβαίωση στοιχείων και τοπική αποθήκευση προσχεδίου. Δεν αλλάζει το επιβεβαιωμένο snapshot, δεν γίνεται καμία κλήση API ή καταχώριση domain.</p></header><nav class="nav"><a href="/admin/iphost-contact-creation-locked.php?order_id=<?= (int)$order ?>">← Contact Preview</a><a href="/admin/iphost-contact-matching.php?order_id=<?= (int)$order ?>">Contact Matching</a><a href="/admin/orders.php">Παραγγελίες</a><a href="/admin/iphost-contact-draft-preview.php?order_id=<?= (int)$order ?>&amp;item_id=<?= (int)$itemId ?>">Προεπισκόπηση αποθηκευμένου Draft → IPHOST</a></nav>
<section class="panel"><form method="get"><label>Παραγγελία # <input type="number" min="1" name="order_id" value="<?= (int)$order ?>" required></label> <button type="submit">Φόρτωση</button></form><?php if($rows): ?><p class="muted">Domain items: <?php foreach($rows as $r): ?><a href="?order_id=<?= (int)$order ?>&amp;item_id=<?= (int)$r['item_id'] ?>"><?=hx($r['reference'])?> (#<?= (int)$r['item_id'] ?>)</a> &nbsp; <?php endforeach ?></p><?php endif ?></section>
<?php if($err): ?><div class="alert" role="alert"><?=hx($err)?></div><?php endif ?><?php if($ok): ?><div class="alert success" role="status"><?=hx($ok)?></div><?php endif ?>
<?php if($selected): ?><section class="panel"><h2>Παραγγελία #<?= (int)$order ?> · <?=hx($selected['reference'])?></h2><p class="muted">Item #<?= (int)$itemId ?> · Payment: <?=hx($selected['payment_status'])?> · Snapshot: <?=((int)$selected['registrant_confirmed']===1)?'Confirmed':'Unconfirmed'?>. Τα πεδία περιέχουν προσωπικά δεδομένα· μη δημοσιεύεις screenshot της συμπληρωμένης φόρμας.</p><form method="post" action="?order_id=<?= (int)$order ?>&amp;item_id=<?= (int)$itemId ?>"><input type="hidden" name="csrf" value="<?=hx(csrf())?>"><input type="hidden" name="item_id" value="<?= (int)$itemId ?>"><div class="grid">
<?php foreach($labels as $f=>$label): ?><div class="field"><label for="f_<?=hx($f)?>"><?=hx($label)?></label><?php if($f==='type'): ?><select id="f_type" name="type"><option value="1" <?=($data['type']==='1'?'selected':'')?>>1 — Φυσικό πρόσωπο</option><option value="2" <?=($data['type']==='2'?'selected':'')?>>2 — Επιχείρηση</option></select><?php else: ?><input id="f_<?=hx($f)?>" name="<?=hx($f)?>" value="<?=hx($data[$f]??'')?>" maxlength="500" <?=($f==='email'?'type="email"':'type="text"')?> autocomplete="off"><?php endif ?></div><?php endforeach ?></div><label class="check"><input type="checkbox" name="confirmed" value="1" required> <span>Επιβεβαιώνω ότι έλεγξα τα στοιχεία και τη λατινική γραφή τους. Η αποθήκευση αφορά μόνο εσωτερικό προσχέδιο και δεν υποβάλλει αίτημα στην IPHOST.</span></label><button type="submit">Αποθήκευση προσχεδίου στο Portal</button></form><p class="muted">Η αυτόματη μεταγραφή είναι πρόταση και πρέπει να ελεγχθεί, ειδικά για επίσημες εταιρικές επωνυμίες. Για επιχείρηση απαιτείται επωνυμία και λατινική επωνυμία, όχι επώνυμο. Το όνομα επαφής παραμένει υποχρεωτικό. Το πρόχειρο δεν χρησιμοποιείται αυτόματα από τις υπάρχουσες λειτουργίες provisioning.</p></section><?php elseif(!$err): ?><section class="panel">Δεν βρέθηκε καταχώριση domain.</section><?php endif ?></main><script src="/assets/js/iphost-contact-draft.js" defer></script>
</body></html>
