<?php
declare(strict_types=1);
/** Read-only customer contact API preflight. No SQL writes, no external HTTP. */
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; base-uri 'none'; form-action 'self'");
function wncp_h($v): string {return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function wncp_v($v): string {return is_string($v)?trim($v):'';}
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
$type=wncp_v($draft['type']??'');$country=strtoupper(wncp_v($draft['country_code']??''));
if(!in_array($type,['1','2'],true))$errors[]='Ο τύπος επαφής πρέπει να είναι 1 (ιδιώτης) ή 2 (εταιρεία).';
$required=['email','address','int_address','city','int_city','province','int_province','postcode'];
if($type==='1')$required=array_merge($required,['name','int_name','surname','int_surname']);
if($type==='2')$required=array_merge($required,['name','int_name','organization','int_organization']);
foreach($required as $key)if(wncp_v($draft[$key]??'')==='')$errors[]='Λείπει το πεδίο: '.$key;
$email=wncp_v($draft['email']??'');if($email!==''&&!filter_var($email,FILTER_VALIDATE_EMAIL))$errors[]='Μη έγκυρο email.';
$countryId=isset($countries[$country]['id'])?(int)$countries[$country]['id']:null;
if($countryId===null||$countryId<1)$errors[]='Δεν υπάρχει έγκυρη αντιστοίχιση IPHOST country_id.';
foreach(['int_name','int_surname','int_organization','int_trade_name','int_address','int_city','int_province'] as $key){
 $v=wncp_v($draft[$key]??'');if($v!==''&&!preg_match('/^[\x20-\x7E]*$/D',$v))$errors[]='Μη λατινικοί χαρακτήρες: '.$key;
}
// Normalize only well-formed numbers. Never invent digits or modify the stored draft.
function wncp_phone(string $value, string $country): ?string {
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
 $v=wncp_v($draft[$source]??'');
 if($v==='')continue;
 $normalized=wncp_phone($v,$country);
 if($normalized===null)$errors[]='Μη αναγνωρίσιμη μορφή '.$source.'. Για ελληνικούς αριθμούς επιτρέπονται 10 ψηφία, +30XXXXXXXXXX ή +30.XXXXXXXXXX.';
 elseif($target==='telephones')$phones[]=$normalized;else $mobiles[]=$normalized;
}
if(!$phones&&!$mobiles)$errors[]='Απαιτείται τουλάχιστον ένα έγκυρο τηλέφωνο ή κινητό σύμφωνα με την τεκμηρίωση IPHOST.';
$warnings[]='Για εταιρεία: name/int_name = υπεύθυνος, organization/int_organization = επίσημη εταιρική επωνυμία. Ο διακριτικός τίτλος δεν είναι πεδίο του API.';
$warnings[]='Ελέγξτε την ήδη υπάρχουσα επαφή IPHOST (ιδίως contact_id 141134 για τον πελάτη #7). Καμία νέα δημιουργία από αυτό το πακέτο.';
$warnings[]='Η αντιστοίχιση επωνυμίας/διακριτικού τίτλου βασίζεται στην οθόνη IPHOST. Επαλήθευσε τις τιμές πριν από μελλοντική δημιουργία.';
$warnings[]='Οι διεθνείς ονομασίες και η νομική επωνυμία πρέπει να επιβεβαιωθούν από τον πελάτη.';
$internationalProvince=wncp_v($draft['int_province']??'');
if($country==='GR' && mb_strtolower(wncp_v($draft['province']??''),'UTF-8')==='αττική' && strtoupper($internationalProvince)==='ATTIKI'){
 $internationalProvince='ATTICA';
 $warnings[]='Η παλιά αποθηκευμένη τιμή ATTIKI εμφανίζεται ως ATTICA. Άνοιξε την επεξεργασία προσχεδίου και πάτησε Αποθήκευση για μόνιμη ενημέρωση.';
}
$payload=[
 'type'=>in_array($type,['1','2'],true)?(int)$type:null,
 'name'=>wncp_v($draft['name']??''),
 'int_name'=>wncp_v($draft['int_name']??''),
 'surname'=>wncp_v($draft['surname']??''),
 'int_surname'=>wncp_v($draft['int_surname']??''),
 'organization'=>$type==='2'?wncp_v($draft['organization']??''):'',
 'int_organization'=>$type==='2'?wncp_v($draft['int_organization']??''):'',
 'email'=>$email,'address'=>wncp_v($draft['address']??''),'int_address'=>wncp_v($draft['int_address']??''),
 'city'=>wncp_v($draft['city']??''),'int_city'=>wncp_v($draft['int_city']??''),
 'province'=>wncp_v($draft['province']??''),'int_province'=>$internationalProvince,
 'country_id'=>$countryId,'postcode'=>wncp_v($draft['postcode']??''),
 'telephones'=>$phones,'mobiles'=>$mobiles,'faxes'=>[],
 'tax_id'=>wncp_v($draft['tax_id']??''),'tax_office'=>wncp_v($draft['tax_office']??''),
 'occupation'=>wncp_v($draft['occupation']??'')
];
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>IPHOST Contact API Preflight | WebNexus</title><style>
*{box-sizing:border-box}body{margin:0;background:#f2f6fc;color:#172b49;font:15px system-ui,Arial}.wrap{max-width:1080px;margin:30px auto;padding:0 18px}.hero{background:linear-gradient(115deg,#0b2346,#205fb4);color:#fff;border-radius:18px;padding:28px}.hero small{letter-spacing:2px;color:#bed9ff}.hero h1{margin:9px 0;font-size:28px}.hero p{color:#d7e7ff}.tag{display:inline-block;background:#ffe9dc;color:#8d3e00;border-radius:8px;padding:8px 12px;font-weight:800}.panel{background:#fff;border:1px solid #dbe4f0;border-radius:15px;padding:22px;margin-top:16px;box-shadow:0 7px 25px #153b6010}a{color:#1958a8;font-weight:700}.nav{margin:18px 0;display:flex;gap:18px;flex-wrap:wrap}h2{font-size:19px;margin:0 0 12px}li{margin:9px 0;line-height:1.5}.bad{color:#9e2020}.warn{color:#805300}.ok{color:#116446}pre{background:#0c213e;color:#e5f0ff;padding:20px;border-radius:10px;overflow:auto;white-space:pre-wrap;overflow-wrap:anywhere;line-height:1.5}summary{cursor:pointer;font-weight:700}.muted{color:#65738a;line-height:1.6}
</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><small>WEBNEXUS · IPHOST · CUSTOMER PREFLIGHT</small><h1>Έλεγχος API Contact</h1><p><?=wncp_h($customer)?> · Πελάτης #<?=$id?> · <?=wncp_h($updated?:'Χωρίς αποθήκευση')?></p><span class="tag">READ ONLY · LIVE DISABLED · NO IPHOST HTTP</span></header>
<nav class="nav"><a href="/admin/iphost-customer-contact.php?id=<?=$id?>">← Επεξεργασία προσχεδίου</a><a href="/admin/customer.php?id=<?=$id?>">Customer 360</a></nav>
<section class="panel"><h2>Αποτελέσματα ελέγχου</h2><p class="<?=count($errors)?'bad':'ok'?>"><strong><?=count($errors)?'Μη έτοιμο: '.count($errors).' τεχνικά ζητήματα':'Βασικά πεδία: ο έλεγχος ολοκληρώθηκε χωρίς τεχνικά σφάλματα'?></strong></p>
<?php if($errors):?><ul><?php foreach(array_unique($errors) as $e):?><li class="bad"><?=wncp_h($e)?></li><?php endforeach;?></ul><?php endif;?>
<h2>Εκκρεμότητες πριν από LIVE</h2><ul><?php foreach($warnings as $w):?><li class="warn"><?=wncp_h($w)?></li><?php endforeach;?></ul>
<p class="muted">Η απουσία τεχνικών σφαλμάτων δεν αποτελεί έγκριση LIVE. Ο έλεγχος διπλοεγγραφών παραμένει υποχρεωτικός.</p></section>
<section class="panel"><details><summary>Ενδεικτικό JSON POST /contact (περιέχει προσωπικά δεδομένα)</summary><p class="muted">Το JSON είναι μόνο για έλεγχο και δεν αποστέλλεται. Για type=2: name/int_name = υπεύθυνος, organization/int_organization = επίσημη επωνυμία. Τα trade_name και int_trade_name είναι εσωτερικά πεδία του προσχεδίου, όχι παράμετροι του API.</p><pre><?=wncp_h(json_encode($payload,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE))?></pre></details></section>
</main></body></html>
