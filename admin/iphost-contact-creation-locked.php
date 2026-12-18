<?php
declare(strict_types=1);
/** WebNexus IPHOST POST /contact preflight: strictly no writes, no HTTP. */
require __DIR__ . '/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; base-uri 'none'; form-action 'self'");
function esc($x): string { return htmlspecialchars((string)$x, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
function val($x): string { return is_scalar($x) ? trim((string)$x) : ''; }
function intl(?string $v): ?string {
    $v = trim((string)$v);
    if ($v === '') return '';
    if (preg_match('/^[\x20-\x7e]+$/D', $v)) return $v;
    if (function_exists('transliterator_transliterate')) {
        $out = transliterator_transliterate('Any-Latin; Latin-ASCII', $v);
        if (is_string($out) && preg_match('/^[\x20-\x7e]+$/D', $out)) return $out;
    }
    return null;
}
$countryPath = __DIR__ . '/../data/iphost-countries-reference.json';
$countries = is_file($countryPath) ? json_decode((string)file_get_contents($countryPath), true) : [];
if (!is_array($countries)) $countries=[];
$order = filter_input(INPUT_GET, 'order_id', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) ?: 20;
$items=[]; $error='';
try {
    $q=$pdo->prepare("SELECT o.id order_id, o.payment_status, oi.id item_id, oi.reference, s.registrant_json, s.registrant_confirmed FROM orders o JOIN order_items oi ON oi.order_id=o.id LEFT JOIN domain_registration_snapshots s ON s.order_item_id=oi.id WHERE o.id=? AND oi.item_type='domain_registration' ORDER BY oi.id");
    $q->execute([$order]); $items=$q->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $error='Αδυναμία ανάγνωσης παραγγελίας.'; }
function preview(array $s, array $countries): array {
    $issues=[];
    $typeRaw=strtolower(val($s['customer_type']??''));
    $type= in_array($typeRaw,['individual','person','personal'],true) ? 1 : (in_array($typeRaw,['business','company','organization'],true) ? 2 : null);
    if ($type===null) $issues[]=['block','Μη αναγνωρισμένος τύπος πελάτη. Η IPHOST δέχεται type=1 (φυσικό πρόσωπο) ή type=2 (επιχείρηση).'];
    $full=val($s['full_name']??'');
    $parts=preg_split('/\s+/u',$full,-1,PREG_SPLIT_NO_EMPTY) ?: [];
    $name=count($parts)>0 ? array_shift($parts) : '';
    $surname=implode(' ',$parts);
    $company=val($s['organization']??'');
    $email=val($s['email']??'');
    $country=strtoupper(val($s['country_code']??''));
    $address=val($s['address_line1']??'');
    $city=val($s['city']??'');
    $province=val($s['state_province']??'');
    $postcode=val($s['postal_code']??'');
    $phone=val($s['phone']??'');
    $mobile=val($s['mobile']??'');
    // Name/surname must not be assumed from a full name, including business contact names.
    $issues[]=['review','Ο διαχωρισμός ονόματος/επωνύμου από το full_name απαιτεί ανθρώπινη επιβεβαίωση.'];
    if ($name==='') $issues[]=['block','Λείπει το υποχρεωτικό name.'];
    if ($type===1 && $surname==='') $issues[]=['block','Για φυσικό πρόσωπο απαιτείται surname και int_surname.'];
    if ($type===2 && $company==='') $issues[]=['block','Για εταιρεία απαιτείται organization και int_organization.'];
    if (!filter_var($email,FILTER_VALIDATE_EMAIL)) $issues[]=['block','Το email είναι κενό ή μη έγκυρο.'];
    foreach (['Διεύθυνση'=>$address,'Πόλη'=>$city,'Περιφέρεια/Νομός'=>$province,'Ταχυδρομικός κώδικας'=>$postcode] as $label=>$v) {
        if ($v==='') $issues[]=['block',"Λείπει: $label."];
    }
    if (!isset($countries[$country]['id'])) $issues[]=['block','Δεν βρέθηκε IPHOST country_id για τη χώρα.'];
    $base=['name'=>$name,'surname'=>$surname,'organization'=>$company,'address'=>$address,'city'=>$city,'province'=>$province];
    $trans=[];
    foreach($base as $key=>$value) {
        $trans[$key]=intl($value);
        $required=in_array($key,['name','address','city','province'],true) || ($type===1 && $key==='surname') || ($type===2 && $key==='organization');
        if ($required && $trans[$key]===null) $issues[]=['block',"Δεν είναι διαθέσιμη λατινική γραφή για $key."];
        if ($required && $trans[$key]==='') $issues[]=['block',"Λείπει το υποχρεωτικό int_$key."];
        if ($required && $value!=='' && !preg_match('/^[\x20-\x7e]+$/D',$value)) $issues[]=['review',"Η λατινική γραφή του int_$key πρέπει να επιβεβαιωθεί από τον κάτοχο."];
    }
    $validPhone=static function(string $v): bool { return (bool)preg_match('/^\+[1-9][0-9]{0,2}\.[0-9]{4,15}$/D',$v); };
    $phones=[]; $mobiles=[];
    if ($phone!=='' && $validPhone($phone)) $phones[]=$phone;
    elseif ($phone!=='') $issues[]=['block','Το τηλέφωνο πρέπει να είναι της μορφής +30.2101234567.'];
    if ($mobile!=='' && $validPhone($mobile)) $mobiles[]=$mobile;
    elseif ($mobile!=='') $issues[]=['block','Το κινητό πρέπει να είναι της μορφής +30.6912345678.'];
    if (!$phones && !$mobiles) $issues[]=['block','Απαιτείται τουλάχιστον ένα έγκυρο τηλέφωνο ή κινητό.'];
    $issues[]=['review','Ο έλεγχος υπάρχουσας επαφής δεν επιβεβαιώνει ακόμη την ταυτότητα και το contact_id. Απαιτείται έλεγχος πριν από LIVE δημιουργία.'];
    $payload=[
      'type'=>$type, 'name'=>$name, 'int_name'=>$trans['name'],
      'surname'=>$type===1?$surname:'', 'int_surname'=>$type===1?$trans['surname']:'',
      'organization'=>$type===2?$company:'', 'int_organization'=>$type===2?$trans['organization']:'',
      'email'=>$email, 'address'=>$address, 'int_address'=>$trans['address'],
      'city'=>$city, 'int_city'=>$trans['city'], 'province'=>$province, 'int_province'=>$trans['province'],
      'country_id'=>isset($countries[$country]['id'])?(int)$countries[$country]['id']:null,
      'postcode'=>$postcode, 'telephones'=>$phones, 'mobiles'=>$mobiles,
      'tax_id'=>val($s['tax_id']??''), 'tax_office'=>val($s['tax_office']??''), 'occupation'=>val($s['occupation']??'')
    ];
    // citizenship omitted: not documented in the supplied parameter list.
    return [$payload,$issues,$typeRaw,$country];
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · IPHOST Contact Creation Locked Preview</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f1f5fc;color:#142a49;font:14px system-ui,Arial}.wrap{max-width:1060px;margin:28px auto;padding:0 16px}.hero{background:linear-gradient(115deg,#091d3d,#1b5bb0);border-radius:18px;color:white;padding:29px}.hero small{color:#b9d8ff;letter-spacing:2px}.hero h1{font-size:27px;margin:10px 0}.hero p{color:#d7e6ff;line-height:1.6}.locked{display:inline-block;background:#ffe4e4;color:#9e2020;padding:8px 11px;border-radius:9px;font-weight:800}.panel{background:white;border:1px solid #dce5f2;border-radius:16px;margin-top:15px;padding:22px;box-shadow:0 10px 28px #153b6010}.nav{display:flex;gap:8px;flex-wrap:wrap;margin:14px 0}.nav a,button{display:inline-block;background:#e6efff;color:#184d9b;padding:10px 13px;border:0;border-radius:8px;text-decoration:none;font-weight:700}.nav a:first-child,button{background:#205dd2;color:white;cursor:pointer}.muted{color:#60728d;line-height:1.6}.chips{display:flex;gap:8px;flex-wrap:wrap}.chip{background:#edf2fa;border-radius:7px;padding:7px 9px}.warn{background:#fff4e3;color:#81500b;padding:10px 13px;border-radius:8px}.danger{color:#a52323}ul{padding-left:22px;line-height:1.9}pre{background:#0b1e38;color:#e2eeff;padding:18px;border-radius:12px;white-space:pre-wrap;overflow-wrap:anywhere;line-height:1.55}input{width:100px;padding:9px;border:1px solid #c5d3e6;border-radius:8px}h2{font-size:19px;margin:0 0 12px}summary{cursor:pointer;font-weight:700;padding:10px 0}@media(max-width:600px){.hero{padding:20px}.hero h1{font-size:22px}}
</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><small>WEBNEXUS · IPHOST · CONTRACT PREFLIGHT</small><h1>Contact Creation — Locked Preview</h1><span class="locked">POST /contact DISABLED · DOMAIN REGISTRATION DISABLED</span><p>Έλεγχος βάσει τεκμηριωμένων κανόνων IPHOST: type 1/2, υποχρεωτικά πεδία και τηλεφωνική μορφή +κωδικός.αριθμός. Προεπισκόπηση αιτήματος δημιουργίας επαφής. Μόνο SELECT στη βάση. Δεν εκτελείται κανένα HTTP αίτημα ή SQL write.</p></header>
<nav class="nav"><a href="/admin/iphost-contacts-locked.php?order_id=<?= (int)$order ?>">← Contacts Preview</a><a href="/admin/iphost-contact-matching.php?order_id=<?= (int)$order ?>">Contact Matching</a><a href="/admin/orders.php">Παραγγελίες</a></nav>
<section class="panel"><form method="get"><label for="order_id">Παραγγελία # </label><input type="number" min="1" name="order_id" id="order_id" value="<?= (int)$order ?>" required> <button type="submit">Έλεγχος</button></form></section>
<?php if($error): ?><section class="panel"><strong><?=esc($error)?></strong></section><?php elseif(!$items): ?><section class="panel">Δεν βρέθηκαν domain items για την παραγγελία #<?= (int)$order ?>.</section><?php else: foreach($items as $item):
$s=json_decode((string)($item['registrant_json']??''),true); if(!is_array($s)) $s=[];
[$payload,$issues,$customerType,$country]=preview($s,$countries);
if ((int)$item['registrant_confirmed']!==1) array_unshift($issues,['block','Το snapshot του κατόχου δεν έχει επιβεβαιωθεί.']);
$countryLabel=isset($countries[$country]) ? ($country.' → '.$countries[$country]['id'].' ('.$countries[$country]['name'].')') : ($country.' → μη διαθέσιμο');
?><section class="panel"><h2>Παραγγελία #<?= (int)$item['order_id'] ?> · <?=esc($item['reference'])?></h2><div class="chips"><span class="chip">Item #<?= (int)$item['item_id'] ?></span><span class="chip">Payment: <?=esc($item['payment_status'])?></span><span class="chip">Snapshot: <?=((int)$item['registrant_confirmed']===1)?'Confirmed':'Unconfirmed'?></span><span class="chip">Country: <?=esc($countryLabel)?></span></div>
<p class="muted">Customer type στο Portal: <strong><?=esc($customerType?:'Δεν έχει οριστεί')?></strong>. Αντιστοίχιση IPHOST: Individual → 1, Business → 2 (επιβεβαιωμένη από την τεκμηρίωση).</p>
<div class="warn"><strong>LOCKED PREVIEW — ΟΧΙ ΕΓΚΡΙΣΗ LIVE</strong> · <?=count($issues)?> έλεγχοι/εκκρεμότητες. Η προεπισκόπηση δεν αποτελεί έγκριση δημιουργίας επαφής.</div>
<h2 style="margin-top:20px">Έλεγχοι και εκκρεμότητες</h2><ul><?php foreach($issues as $issue): ?><li class="<?= $issue[0]==='block'?'danger':'' ?>"><?=esc($issue[1])?></li><?php endforeach ?></ul>
<details><summary>Ενδεικτικό POST /contact JSON (προσωπικά δεδομένα — μην κοινοποιήσεις screenshot)</summary><pre><?=esc(json_encode($payload,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE))?></pre></details>
<p class="muted">Το JSON είναι μη εκτελέσιμο. Οι αυτόματες μεταγραφές απαιτούν ανθρώπινη επαλήθευση. Δεν δημιουργήθηκε contact_id, δεν αποθηκεύτηκε τίποτα, δεν στάλθηκε αίτημα προς IPHOST.</p></section>
<?php endforeach; endif; ?></main></body></html>
