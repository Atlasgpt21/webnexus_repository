<?php
declare(strict_types=1);
/** Read-only IPHOST Update Contact preview. No SQL writes or external HTTP. */
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; base-uri 'none'; form-action 'self'");
function wncu_h($v): string {return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function wncu_v($v): string {return is_string($v)?trim($v):'';}
$id=filter_input(INPUT_GET,'id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0;
if (!$id) {http_response_code(400);exit('Invalid customer ID');}
$errors=[];$warnings=[];$draft=[];$updated='';$customer='';
try {
 $q=$pdo->prepare("SELECT id,name FROM users WHERE id=? AND role='client' LIMIT 1");$q->execute([$id]);$c=$q->fetch(PDO::FETCH_ASSOC);
 if (!$c) {http_response_code(404);exit('Customer not found');}
 $customer=(string)$c['name'];
 $q=$pdo->prepare('SELECT draft_json,updated_at FROM wn_iphost_customer_contact_drafts WHERE customer_id=? LIMIT 1');$q->execute([$id]);$r=$q->fetch(PDO::FETCH_ASSOC);
 if (!$r) $errors[]='Δεν υπάρχει αποθηκευμένο προσχέδιο. Συμπλήρωσε και αποθήκευσε πρώτα τα στοιχεία.';
 else {$draft=json_decode((string)$r['draft_json'],true);if(!is_array($draft)){$draft=[];$errors[]='Το αποθηκευμένο JSON δεν είναι έγκυρο.';}$updated=(string)$r['updated_at'];}
} catch(Throwable $e) {$errors[]='Αδυναμία ανάγνωσης δεδομένων. Έλεγξε ότι έχει εγκατασταθεί το migration των προσχεδίων.';}
$countryPath=__DIR__.'/../data/iphost-countries-reference.json';
$countries=is_file($countryPath)?json_decode((string)file_get_contents($countryPath),true):[];
if(!is_array($countries))$countries=[];
$type=wncu_v($draft['type']??'');$country=strtoupper(wncu_v($draft['country_code']??''));
if(!in_array($type,['1','2'],true))$errors[]='Ο τύπος επαφής πρέπει να είναι 1 (ιδιώτης) ή 2 (εταιρεία).';
$required=['email','address','int_address','city','int_city','province','int_province','postcode'];
if($type==='1')$required=array_merge($required,['name','int_name','surname','int_surname']);
if($type==='2')$required=array_merge($required,['name','int_name','organization','int_organization']);
foreach($required as $key)if(wncu_v($draft[$key]??'')==='')$errors[]='Λείπει το πεδίο: '.$key;
$email=wncu_v($draft['email']??'');if($email!==''&&!filter_var($email,FILTER_VALIDATE_EMAIL))$errors[]='Μη έγκυρο email.';
$countryId=isset($countries[$country]['id'])?(int)$countries[$country]['id']:null;
if($countryId===null||$countryId<1)$errors[]='Δεν υπάρχει έγκυρη αντιστοίχιση IPHOST country_id.';
foreach(['int_name','int_surname','int_organization','int_trade_name','int_address','int_city','int_province'] as $key){
 $v=wncu_v($draft[$key]??'');if($v!==''&&!preg_match('/^[\x20-\x7E]*$/D',$v))$errors[]='Μη λατινικοί χαρακτήρες: '.$key;
}
// Normalize only well-formed numbers. Never invent digits or modify the stored draft.
function wncu_phone(string $value, string $country): ?string {
 $value=trim($value);
 if($value==='')return null;
 $v=preg_replace('/[\s()\-]+/u','',$value);
 if(!is_string($v))return null;
 if(preg_match('/^\+([1-9][0-9]{0,2})\.([0-9]{4,15})$/D',$v,$m))return '+'.$m[1].'.'.$m[2];
 if(preg_match('/^\+30([0-9]{10})$/D',$v,$m))return '+30.'.$m[1];
 if($country==='GR' && preg_match('/^0030([0-9]{10})$/D',$v,$m))return '+30.'.$m[1];
 if($country==='GR' && preg_match('/^([0-9]{10})$/D',$v,$m))return '+30.'.$m[1];
 return null;
}
$phones=[];$mobiles=[];
foreach(['telephone'=>'telephones','mobile'=>'mobiles'] as $source=>$target){
 $v=wncu_v($draft[$source]??'');
 if($v==='')continue;
 $normalized=wncu_phone($v,$country);
 if($normalized===null)$errors[]='Μη αναγνωρίσιμη μορφή '.$source.'. Για ελληνικούς αριθμούς επιτρέπονται 10 ψηφία, +30XXXXXXXXXX ή +30.XXXXXXXXXX.';
 elseif($target==='telephones')$phones[]=$normalized;else $mobiles[]=$normalized;
}
if(!$phones&&!$mobiles)$errors[]='Απαιτείται τουλάχιστον ένα έγκυρο τηλέφωνο ή κινητό σύμφωνα με την τεκμηρίωση IPHOST.';
if($type==='2') {
 $warnings[]='API name/int_name = όνομα υπευθύνου· surname/int_surname = επώνυμο υπευθύνου· organization/int_organization = επίσημη εταιρική επωνυμία.';
 $warnings[]='Ο διακριτικός τίτλος του τοπικού προσχεδίου δεν αποστέλλεται, επειδή δεν υπάρχει αντίστοιχη παράμετρος στην τεκμηρίωση Create/Update Contact.';
}

$warnings[]='Ελέγξτε την ήδη υπάρχουσα επαφή IPHOST (ιδίως contact_id 141134 για τον πελάτη #7). Καμία νέα δημιουργία από αυτό το πακέτο.';
$warnings[]='Η αντιστοίχιση ακολουθεί την τεκμηρίωση API: υπεύθυνος στα name/surname, εταιρεία στο organization.';
$warnings[]='Οι διεθνείς ονομασίες και η νομική επωνυμία πρέπει να επιβεβαιωθούν από τον πελάτη.';
$internationalProvince=wncu_v($draft['int_province']??'');
if($country==='GR' && mb_strtolower(wncu_v($draft['province']??''),'UTF-8')==='αττική' && strtoupper($internationalProvince)==='ATTIKI'){
 $internationalProvince='ATTICA';
 $warnings[]='Η παλιά αποθηκευμένη τιμή ATTIKI εμφανίζεται ως ATTICA. Άνοιξε την επεξεργασία προσχεδίου και πάτησε Αποθήκευση για μόνιμη ενημέρωση.';
}
$payload=[
 'type'=>in_array($type,['1','2'],true)?(int)$type:null,
 'name'=>wncu_v($draft['name']??''),
 'int_name'=>wncu_v($draft['int_name']??''),
 'surname'=>wncu_v($draft['surname']??''),
 'int_surname'=>wncu_v($draft['int_surname']??''),
 'organization'=>$type==='2'?wncu_v($draft['organization']??''):'',
 'int_organization'=>$type==='2'?wncu_v($draft['int_organization']??''):'',
 'email'=>$email,'address'=>wncu_v($draft['address']??''),'int_address'=>wncu_v($draft['int_address']??''),
 'city'=>wncu_v($draft['city']??''),'int_city'=>wncu_v($draft['int_city']??''),
 'province'=>wncu_v($draft['province']??''),'int_province'=>$internationalProvince,
 'country_id'=>$countryId,'postcode'=>wncu_v($draft['postcode']??''),
 'telephones'=>$phones,'mobiles'=>$mobiles,'faxes'=>[],
 'tax_id'=>wncu_v($draft['tax_id']??''),'tax_office'=>wncu_v($draft['tax_office']??''),
 'occupation'=>wncu_v($draft['occupation']??'')
];

$contactId=null;$contactState='';
try {
 $q=$pdo->prepare('SELECT contact_id,state FROM wn_iphost_contact_live_attempts WHERE customer_id=? LIMIT 1');
 $q->execute([$id]);$attempt=$q->fetch(PDO::FETCH_ASSOC);
 if($attempt){$contactState=(string)($attempt['state']??'');$candidate=trim((string)($attempt['contact_id']??''));
   if($contactState==='created' && preg_match('/^[1-9][0-9]{0,18}$/D',$candidate))$contactId=$candidate;
 }
} catch(Throwable $e){$errors[]='Δεν ήταν δυνατή η επαλήθευση της αποθηκευμένης αντιστοίχισης IPHOST.';}
if($contactId===null)$errors[]='Δεν υπάρχει επαληθευμένο IPHOST contact_id στον πίνακα προσπαθειών. Δεν επιτρέπεται να χρησιμοποιηθεί ID από URL ή υπόθεση.';
$warnings[]='Δεν έχει ανακτηθεί η τρέχουσα κατάσταση της επαφής από την IPHOST. Δεν υπάρχει επαληθευμένο field-by-field diff· η πραγματική ενημέρωση παραμένει κλειδωμένη.';
// For the PUT endpoint all fields are explicitly supplied, but nothing is transmitted.
$method='PUT';
$path=$contactId===null?'(μη διαθέσιμο)':'/contact/'.$contactId;
$ready=count($errors)===0;
?>
<!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>IPHOST Contact Update · Preview</title>
<style>*{box-sizing:border-box}body{margin:0;background:#f2f6fc;color:#172b49;font:15px system-ui,Arial}.wrap{max-width:1080px;margin:30px auto;padding:0 18px}.hero{background:linear-gradient(115deg,#0b2346,#205fb4);color:white;border-radius:18px;padding:28px}.hero small{letter-spacing:2px;color:#bed9ff}.hero h1{margin:8px 0;font-size:28px}.hero p{color:#d7e7ff}.tag{display:inline-block;background:#ffe9dc;color:#8d3e00;border-radius:8px;padding:8px 12px;font-weight:800}.panel{background:white;border:1px solid #dbe4f0;border-radius:15px;padding:22px;margin-top:16px;box-shadow:0 7px 25px #153b6010}.nav{margin:18px 0;display:flex;gap:18px;flex-wrap:wrap}a{color:#1958a8;font-weight:700}h2{font-size:19px;margin:0 0 12px}li{margin:9px 0;line-height:1.5}.bad{color:#9e2020}.warn{color:#805300}.ok{color:#116446}pre{background:#0c213e;color:#e5f0ff;padding:20px;border-radius:10px;overflow:auto;white-space:pre-wrap;overflow-wrap:anywhere;line-height:1.5}summary{cursor:pointer;font-weight:700}.muted{color:#65738a;line-height:1.6}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><small>WEBNEXUS · IPHOST CONTACT UPDATE</small><h1>Προεπισκόπηση ενημέρωσης επαφής</h1><p><?=wncu_h($customer)?> · Πελάτης #<?=$id?> · <?=wncu_h($updated?:'Χωρίς αποθήκευση')?></p><span class="tag">READ ONLY · NO PUT · NO SQL WRITES</span></header>
<nav class="nav"><a href="/admin/iphost-customer-contact.php?id=<?=$id?>">← Επεξεργασία επαφής</a><a href="/admin/iphost-customer-contact-preflight.php?id=<?=$id?>">Create Preflight</a><a href="/admin/customer.php?id=<?=$id?>">Customer 360</a></nav>
<section class="panel"><h2>Επαφή και κατάσταση</h2><p><strong>HTTP method:</strong> PUT</p><p><strong>Endpoint:</strong> <?=wncu_h($path)?></p><p><strong>IPHOST Contact ID:</strong> <?=wncu_h($contactId??'Δεν έχει επαληθευτεί')?></p><p class="<?= $ready?'ok':'bad' ?>"><strong><?= $ready?'Το JSON πέρασε τους τοπικούς ελέγχους — δεν έχει αποσταλεί.':'Δεν είναι έτοιμο για ενημέρωση: '.count($errors).' ζητήματα' ?></strong></p>
<?php if($errors):?><ul><?php foreach(array_unique($errors) as $e):?><li class="bad"><?=wncu_h($e)?></li><?php endforeach;?></ul><?php endif;?>
<h2>Σημεία προς επιβεβαίωση</h2><p class="muted">Πριν από LIVE ενημέρωση, διόρθωσε τα πεδία από το σύνδεσμο «Επεξεργασία επαφής» παραπάνω. Συμπλήρωσε το όνομα του υπευθύνου ξεχωριστά από την εταιρική επωνυμία.</p><ul><?php foreach(array_unique($warnings) as $w):?><li class="warn"><?=wncu_h($w)?></li><?php endforeach;?></ul>
<p class="muted">Η οθόνη δεν στέλνει αίτημα στην IPHOST και δεν αλλάζει δεδομένα. Πριν από πραγματικό PUT απαιτείται ανάγνωση της τρέχουσας επαφής από την IPHOST και σύγκριση των πεδίων, ώστε να μη χαθούν υφιστάμενα δεδομένα.</p></section>
<section class="panel"><details><summary>Προεπισκόπηση JSON PUT (προσωπικά δεδομένα)</summary><p class="muted">Το σώμα προκύπτει από το αποθηκευμένο προσχέδιο και περιλαμβάνει τα πεδία που τεκμηριώνει η IPHOST. Δεν αποστέλλεται.</p><pre><?=wncu_h(json_encode($payload,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE))?></pre></details></section>
</main></body></html>
