<?php
declare(strict_types=1);
/** Customer-specific IPHOST contact staging. LOCAL ONLY: no provider HTTP calls. */
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
function ic_h($x): string {return htmlspecialchars((string)$x,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function ic_s($x): string {return is_string($x)?trim($x):'';}
// Correct only the known legacy auto-transliteration; preserve all other manual values.
function ic_normalize_attica(array &$contact): void {
 $region=mb_strtolower(ic_s($contact['province']??''),'UTF-8');
 $international=strtoupper(ic_s($contact['int_province']??''));
 if (strtoupper(ic_s($contact['country_code']??''))==='GR' && $region==='αττική' && $international==='ATTIKI') {
  $contact['int_province']='ATTICA';
 }
}
$id=filter_input(INPUT_GET,'id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0;
if (!$id) {http_response_code(400);exit('Invalid customer ID');}
$q=$pdo->prepare("SELECT u.id,u.name,u.email,p.customer_type,p.company_name,p.tax_id,p.tax_office,p.legal_form,p.phone,p.billing_address,p.billing_number,p.billing_city,p.billing_postcode,p.country_code FROM users u LEFT JOIN customer_profiles p ON p.user_id=u.id WHERE u.id=? AND u.role='client' LIMIT 1");
$q->execute([$id]);$c=$q->fetch(PDO::FETCH_ASSOC);
if (!$c) {http_response_code(404);exit('Customer not found');}
$region='';
try {$q=$pdo->prepare('SELECT region FROM wn_customer_regions WHERE user_id=? LIMIT 1');$q->execute([$id]);$region=(string)($q->fetchColumn()?:'');}catch(Throwable $e){}
$company=((string)($c['customer_type']??'')==='business');
$full=ic_s($c['name']??'');$parts=preg_split('/\s+/u',$full,-1,PREG_SPLIT_NO_EMPTY)?:[];
$first=$parts?array_shift($parts):'';$last=implode(' ',$parts);
$fields=[
 'type'=>$company?'2':'1',
 'name'=>$first,'int_name'=>'','surname'=>$last,'int_surname'=>'',
 'organization'=>ic_s($c['company_name']??''),'int_organization'=>'',
 'trade_name'=>'','int_trade_name'=>'',
 'email'=>ic_s($c['email']??''),
 'address'=>trim(ic_s($c['billing_address']??'').' '.ic_s($c['billing_number']??'')),
 'int_address'=>'','city'=>ic_s($c['billing_city']??''),'int_city'=>'',
 'province'=>$region,'int_province'=>'','postcode'=>ic_s($c['billing_postcode']??''),
 'country_code'=>strtoupper(ic_s($c['country_code']??'GR'))?:'GR',
 'telephone'=>'','mobile'=>ic_s($c['phone']??''),
 'tax_id'=>ic_s($c['tax_id']??''),'tax_office'=>ic_s($c['tax_office']??''),'occupation'=>'',
];
$labels=[
 'name'=>'Όνομα υπευθύνου επικοινωνίας','int_name'=>'Όνομα υπευθύνου (διεθνής μορφή)','surname'=>'Επώνυμο','int_surname'=>'Επώνυμο (διεθνής μορφή)',
 'organization'=>'Επωνυμία εταιρείας (με νομική μορφή)','int_organization'=>'Επωνυμία εταιρείας (διεθνής μορφή)',
 'trade_name'=>'Διακριτικός τίτλος (όπως δηλώνεται στην IPHOST)','int_trade_name'=>'Διακριτικός τίτλος (διεθνής μορφή)',
 'email'=>'Email','address'=>'Διεύθυνση','int_address'=>'Διεύθυνση (διεθνής μορφή)',
 'city'=>'Πόλη','int_city'=>'Πόλη (διεθνής μορφή)','province'=>'Νομός','int_province'=>'Νομός (διεθνής μορφή)',
 'postcode'=>'Τ.Κ.','country_code'=>'Χώρα (ISO 2)','telephone'=>'Τηλέφωνο','mobile'=>'Κινητό',
 'tax_id'=>'ΑΦΜ','tax_office'=>'ΔΟΥ','occupation'=>'Επάγγελμα'
];
$err='';$ok='';$stored=false;$data=$fields;$updatedAt='';
$countryList=json_decode((string)@file_get_contents(__DIR__.'/../data/iphost-countries-reference.json'),true);
if(!is_array($countryList))$countryList=[];
try {
 $q=$pdo->prepare('SELECT draft_json,updated_at FROM wn_iphost_customer_contact_drafts WHERE customer_id=? LIMIT 1');$q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
 if ($row) {$saved=json_decode((string)$row['draft_json'],true);if(is_array($saved)){$data=array_replace($fields,array_intersect_key($saved,$fields));$stored=true;$updatedAt=(string)$row['updated_at'];}}
}catch(Throwable $e){$err='Ο πίνακας δεν είναι διαθέσιμος. Εγκατάστησε πρώτα το SQL migration.';}
// Display the corrected value without silently writing to the database.
ic_normalize_attica($data);
if ($_SERVER['REQUEST_METHOD']==='POST') {
 if (!verify_csrf()) {$err='Μη έγκυρο CSRF token. Ανανέωσε τη σελίδα.';}
 elseif ($err==='') {
  foreach(array_keys($fields) as $k) {$data[$k]=ic_s($_POST[$k]??'');}
  $data['type']=in_array($data['type'],['1','2'],true)?$data['type']:'';
  $data['country_code']=strtoupper($data['country_code']);
  ic_normalize_attica($data);
  $issues=[];
  if (!$data['type'])$issues[]='Επίλεξε τύπο επαφής.';
  foreach(['email','address','int_address','city','int_city','province','int_province','postcode','country_code'] as $k)if($data[$k]==='')$issues[]='Λείπει: '.$labels[$k];
  if ($data['type']==='1')foreach(['name','int_name','surname','int_surname'] as $k)if($data[$k]==='')$issues[]='Λείπει: '.$labels[$k];
  if ($data['type']==='2')foreach(['name','int_name','organization','int_organization'] as $k)if($data[$k]==='')$issues[]='Λείπει: '.$labels[$k];
  if (!filter_var($data['email'],FILTER_VALIDATE_EMAIL))$issues[]='Μη έγκυρο email.';
  if (!preg_match('/^[A-Z]{2}$/D',$data['country_code']))$issues[]='Η χώρα πρέπει να είναι ISO 2 χαρακτήρων.';
  if(!is_array($countryList)||!isset($countryList[$data['country_code']]['id']))$issues[]='Δεν βρέθηκε επίσημη αντιστοίχιση χώρας IPHOST.';
  foreach(['int_name','int_surname','int_organization','int_trade_name','int_address','int_city','int_province'] as $k)
   if ($data[$k]!==''&&!preg_match('/^[\x20-\x7E]*$/D',$data[$k]))$issues[]='Μόνο λατινικοί χαρακτήρες: '.$labels[$k];
  foreach($data as $k=>$v)if(mb_strlen($v,'UTF-8')>500)$issues[]='Πολύ μεγάλο πεδίο: '.($labels[$k]??$k);
  if (!$issues) {
   try {
    $json=json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    $q=$pdo->prepare('INSERT INTO wn_iphost_customer_contact_drafts(customer_id,draft_json,updated_by) VALUES(?,?,?) ON DUPLICATE KEY UPDATE draft_json=VALUES(draft_json),updated_by=VALUES(updated_by),updated_at=CURRENT_TIMESTAMP');
    $q->execute([$id,$json,(int)$_SESSION['uid']]);$stored=true;$updatedAt=date('Y-m-d H:i:s');
    $ok='Το προσχέδιο αποθηκεύτηκε τοπικά. Δεν έγινε αποστολή στην IPHOST.';
    audit($pdo,'iphost.customer_contact.draft_saved',(int)$_SESSION['uid'],['customer_id'=>$id]);
   }catch(Throwable $e){error_log('IPHOST customer draft save failed');$err='Αδυναμία αποθήκευσης προσχεδίου.';}
  }else{$err=implode(' · ',array_unique($issues));}
 }
}
$preview=$data;
$preview['country_id']=isset($countryList[$data['country_code']]['id'])?(int)$countryList[$data['country_code']]['id']:null;
// This is an internal review object, NOT a verified POST /contact API payload.
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>IPHOST Domain Contact | WebNexus</title><link rel="stylesheet" href="/assets/css/wn-iphost-customer-contact.css?v=1"><script src="/assets/js/wn-elot743-contact.js?v=3" defer></script><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>

<main class="wrap"><a class="back" href="/admin/customer.php?id=<?=$id?>">← Customer 360</a>
<header class="hero"><small>WEBNEXUS · CUSTOMER CONTACT</small><h1>IPHOST Domain Contact</h1><p><?=ic_h($c['name'])?> · Customer #<?=$id?></p><span class="pill">LOCAL DRAFT · LIVE DISABLED · NO IPHOST HTTP</span></header>
<?php if($err):?><div class="alert error"><?=ic_h($err)?></div><?php endif;?><?php if($ok):?><div class="alert success"><?=ic_h($ok)?></div><?php endif;?>
<section class="panel"><h2>Στοιχεία επαφής</h2><p class="muted">Τα στοιχεία προέρχονται αρχικά από το Customer 360. Οι διεθνείς μορφές συμπληρώνονται με καθιερωμένες γεωγραφικές ονομασίες όπου είναι γνωστές και με ΕΛΟΤ 743 στις υπόλοιπες περιπτώσεις και μπορούν να διορθωθούν χειροκίνητα. Ο διακριτικός τίτλος είναι προαιρετικός και δεν αντιγράφεται από την επωνυμία. Η αποθήκευση εδώ δεν αλλάζει τα στοιχεία τιμολόγησης του πελάτη.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=ic_h(csrf())?>"><div class="type-row"><label for="type">Τύπος</label><select id="type" name="type"><option value="1" <?=$data['type']==='1'?'selected':''?>>Ιδιώτης</option><option value="2" <?=$data['type']==='2'?'selected':''?>>Εταιρεία</option></select></div>
<p class="muted"><strong>Για εταιρεία:</strong> η πραγματική νομική επωνυμία συμπληρώνεται στο πεδίο «Επωνυμία εταιρείας», ενώ ο πραγματικός διακριτικός τίτλος συμπληρώνεται στο ομώνυμο πεδίο. Στο API τα name/int_name αφορούν τον υπεύθυνο και τα organization/int_organization την επίσημη εταιρική επωνυμία. Το επώνυμο υπευθύνου αποστέλλεται ξεχωριστά όπου υπάρχει. Ο διακριτικός τίτλος παραμένει προαιρετικό εσωτερικό πεδίο, όχι παράμετρος του συγκεκριμένου API. Μην επινοείς διακριτικό τίτλο: αν δεν υπάρχει επιβεβαιωμένος, μην προχωρήσεις σε LIVE.</p><div class="grid"><?php foreach($labels as $k=>$label):?><label class="field"><span><?=ic_h($label)?></span><input name="<?=ic_h($k)?>" value="<?=ic_h($data[$k])?>" maxlength="500" <?=$k==='email'?'type="email"':''?> autocomplete="off"></label><?php endforeach;?></div>
<div class="actions"><button type="submit">Αποθήκευση προσχεδίου</button><span class="muted">Καμία δημιουργία Contact ή αγορά domain</span></div></form></section>
<section class="panel"><h2>Προεπισκόπηση (μόνο τοπικά)</h2><p class="muted">Εσωτερική αναπαράσταση προς έλεγχο, όχι τελικό API payload. Η αντιστοίχιση του εταιρικού διακριτικού τίτλου με τα πεδία API απαιτεί τεκμηρίωση πριν ενεργοποιηθεί το LIVE.</p>
<?php if($stored):?><p class="success-text">Αποθηκευμένο προσχέδιο · τελευταία ενημέρωση <?=ic_h($updatedAt)?></p><?php else:?><p class="muted">Το προσχέδιο δεν έχει αποθηκευτεί ακόμη.</p><?php endif;?>
<pre><?=ic_h(json_encode($preview,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES))?></pre></section></main><div style="max-width:1100px;margin:18px auto 35px;padding:14px 18px;background:#eef5ff;border:1px solid #c9daf4;border-radius:12px;font:14px system-ui,sans-serif">
  <strong>IPHOST — Έλεγχος υπάρχουσας επαφής</strong>
  <p style="margin:8px 0">Πριν από οποιαδήποτε ενημέρωση, ελέγξτε τη σύνδεση της επαφής με τον συγκεκριμένο πελάτη.</p>
  <a href="/admin/iphost-customer-contact-get-compare.php?id=<?= (int)$id ?>" style="font-weight:700">Άνοιγμα ελέγχου / ενημέρωσης IPHOST →</a>
</div>
</body></html>
