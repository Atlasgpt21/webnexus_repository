<?php
declare(strict_types=1);
/** Admin-only read-only IPHOST contact payload preview from locally confirmed draft. No HTTP or writes. */
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; base-uri 'none'");
function h($v): string { return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function v($v): string { return is_string($v)?trim($v):''; }
$order=filter_input(INPUT_GET,'order_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
$item=filter_input(INPUT_GET,'item_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
$err='';$r=null;$data=[];$issues=[];$payload=[];
try {
 if (!$order || !$item) throw new RuntimeException('Απαιτείται έγκυρο order_id και item_id.');
 $q=$pdo->prepare("SELECT oi.id,oi.reference,o.payment_status,s.registrant_confirmed,d.draft_json,d.confirmed_at FROM order_items oi JOIN orders o ON o.id=oi.order_id LEFT JOIN domain_registration_snapshots s ON s.order_item_id=oi.id LEFT JOIN iphost_contact_drafts d ON d.order_item_id=oi.id WHERE o.id=? AND oi.id=? AND oi.item_type='domain_registration' LIMIT 1");
 $q->execute([$order,$item]);$r=$q->fetch(PDO::FETCH_ASSOC);
 if (!$r) throw new RuntimeException('Δεν βρέθηκε το domain item ή ο πίνακας προσχεδίων.');
 if (!is_string($r['draft_json']) || !$r['confirmed_at']) throw new RuntimeException('Δεν υπάρχει αποθηκευμένο και επιβεβαιωμένο προσχέδιο για το domain.');
 $data=json_decode($r['draft_json'],true,512,JSON_THROW_ON_ERROR);
 if (!is_array($data)) throw new RuntimeException('Μη έγκυρο προσχέδιο.');
} catch(Throwable $e) { $err='Δεν μπορεί να δημιουργηθεί προεπισκόπηση: '.(($e instanceof RuntimeException)?$e->getMessage():'Σφάλμα ανάγνωσης βάσης.'); }
if (!$err) {
 $countries=json_decode((string)@file_get_contents(__DIR__.'/../data/iphost-countries-reference.json'),true);
 if (!is_array($countries)) $countries=[];
 $type=v($data['type']??'');$cc=strtoupper(v($data['country_code']??''));
 if (!in_array($type,['1','2'],true)) $issues[]='Μη έγκυρος τύπος επαφής.';
 foreach(['name','int_name','address','int_address','city','int_city','province','int_province','postcode'] as $k) if (v($data[$k]??'')==='') $issues[]='Λείπει '.$k.'.';
 if ($type==='1') foreach(['surname','int_surname'] as $k) if(v($data[$k]??'')==='')$issues[]='Λείπει '.$k.'.';
 if ($type==='2') foreach(['organization','int_organization'] as $k) if(v($data[$k]??'')==='')$issues[]='Λείπει '.$k.'.';
 if (!filter_var(v($data['email']??''),FILTER_VALIDATE_EMAIL))$issues[]='Μη έγκυρο email.';
 if (!isset($countries[$cc]['id']))$issues[]='Η χώρα δεν αντιστοιχεί σε IPHOST country_id.';
 foreach(['int_name','int_address','int_city','int_province'] as $k) if(!preg_match('/^[\x20-\x7E]*$/D',v($data[$k]??'')))$issues[]='Μη λατινικοί χαρακτήρες στο '.$k.'.';
 foreach($type==='1'?['int_surname']:($type==='2'?['int_organization']:[]) as $k)if(!preg_match('/^[\x20-\x7E]*$/D',v($data[$k]??'')))$issues[]='Μη λατινικοί χαρακτήρες στο '.$k.'.';
 $tel=v($data['telephone']??'');$mobile=v($data['mobile']??'');$phonePattern='/^\+[1-9][0-9]{0,2}\.[0-9]{4,15}$/D';
 if ($tel!==''&&!preg_match($phonePattern,$tel))$issues[]='Μη έγκυρο τηλέφωνο.';
 if ($mobile!==''&&!preg_match($phonePattern,$mobile))$issues[]='Μη έγκυρο κινητό.';
 if ($tel===''&&$mobile==='')$issues[]='Απαιτείται τηλέφωνο ή κινητό.';
 if ((int)$r['registrant_confirmed']!==1)$issues[]='Το αρχικό snapshot δεν είναι επιβεβαιωμένο.';
 if ($r['payment_status']!=='paid')$issues[]='Η πληρωμή δεν είναι paid.';
 $payload=['type'=>in_array($type,['1','2'],true)?(int)$type:null,'name'=>v($data['name']??''),'int_name'=>v($data['int_name']??''),'surname'=>$type==='1'?v($data['surname']??''):'','int_surname'=>$type==='1'?v($data['int_surname']??''):'','organization'=>$type==='2'?v($data['organization']??''):'','int_organization'=>$type==='2'?v($data['int_organization']??''):'','email'=>v($data['email']??''),'address'=>v($data['address']??''),'int_address'=>v($data['int_address']??''),'city'=>v($data['city']??''),'int_city'=>v($data['int_city']??''),'province'=>v($data['province']??''),'int_province'=>v($data['int_province']??''),'postcode'=>v($data['postcode']??''),'country_id'=>isset($countries[$cc]['id'])?(int)$countries[$cc]['id']:null,'telephones'=>$tel!==''?[$tel]:[],'mobiles'=>$mobile!==''?[$mobile]:[],'faxes'=>[],'tax_id'=>v($data['tax_id']??''),'tax_office'=>v($data['tax_office']??''),'occupation'=>v($data['occupation']??'')];
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · IPHOST Draft → Contact Preview</title><style>*{box-sizing:border-box}body{margin:0;background:#f1f5fc;color:#142b4e;font:14px system-ui,Arial}.wrap{max-width:940px;margin:28px auto;padding:0 16px}.hero{background:linear-gradient(110deg,#0b1d3c,#195bb0);color:#fff;padding:27px;border-radius:16px}.hero h1{margin:10px 0}.hero p{color:#dbe8ff;line-height:1.6}.panel{background:white;border:1px solid #dbe5f2;border-radius:14px;padding:22px;margin-top:16px}.tag{display:inline-block;background:#ffe6e5;color:#9e2525;padding:8px;border-radius:7px;font-weight:bold}a{color:#1654b3}pre{background:#0b1d37;color:#e5f0ff;padding:17px;border-radius:10px;white-space:pre-wrap;overflow-wrap:anywhere}summary{cursor:pointer;font-weight:700}li{margin:7px 0}.muted{color:#5b708c}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><small>WEBNEXUS · IPHOST · LOCAL DRAFT INTEGRATION</small><h1>Contact Draft → Creation Preview</h1><span class="tag">GET /contact &amp; POST /contact NOT EXECUTED · NO DOMAIN REGISTRATION</span><p>Ανάγνωση του αποθηκευμένου, επιβεβαιωμένου τοπικού προσχεδίου και παραγωγή μη εκτελέσιμου JSON. Δεν γίνεται καμία εγγραφή ή API κλήση.</p></header><p><a href="/admin/iphost-contact-draft.php?order_id=<?= (int)$order ?>&amp;item_id=<?= (int)$item ?>">← Επιστροφή στη φόρμα</a></p><section class="panel"><?php if($err): ?><strong><?=h($err)?></strong><?php else: ?><h2>Παραγγελία #<?= (int)$order ?> · <?=h($r['reference'])?></h2><p class="muted">Item #<?= (int)$item ?> · Payment: <?=h($r['payment_status'])?> · Επιβεβαίωση draft: <?=h($r['confirmed_at'])?></p><h3><?=count($issues)===0?'Οι βασικοί έλεγχοι προσχεδίου πέρασαν':'Εκκρεμότητες: '.count($issues)?></h3><?php if($issues): ?><ul><?php foreach($issues as $issue): ?><li><?=h($issue)?></li><?php endforeach ?></ul><?php endif ?><p><strong>Υποχρεωτικός επόμενος έλεγχος:</strong> Επιβεβαίωση πραγματικής ταυτότητας επαφής/διπλοεγγραφών στην IPHOST. Το αποτέλεσμα δεν αποτελεί άδεια LIVE δημιουργίας.</p><details><summary>Προεπισκόπηση POST /contact JSON (περιέχει προσωπικά δεδομένα)</summary><pre><?=h(json_encode($payload,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE))?></pre></details><?php endif ?></section></main></body></html>
