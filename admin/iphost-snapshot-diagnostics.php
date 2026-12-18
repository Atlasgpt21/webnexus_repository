<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/wn-iphost-snapshot-link.php';
header('Cache-Control: no-store, private, max-age=0');
header('Content-Security-Policy: default-src \'none\'; style-src \'unsafe-inline\'; base-uri \'none\'; form-action \'none\'');
$id=filter_input(INPUT_GET,'order_id',FILTER_VALIDATE_INT) ?: 0;
if ($id<1) { http_response_code(400); exit('Invalid order'); }
function wn_diag_h($x):string { return htmlspecialchars((string)$x,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
$rows=[];$error='';$meta='';
try {
 $s=$pdo->prepare('SELECT s.domain,s.registrant_json,s.registrant_confirmed,o.user_id FROM domain_registration_snapshots s JOIN orders o ON o.id=s.order_id WHERE s.order_id=? ORDER BY s.id');
 $s->execute([$id]);$snaps=$s->fetchAll(PDO::FETCH_ASSOC);
 if (!$snaps) { $meta='Δεν βρέθηκαν snapshots.'; }
 else {
  $uid=(int)$snaps[0]['user_id'];
  $q=$pdo->prepare('SELECT contact_id,state,synced_at,payload_hash FROM wn_iphost_auto_contacts WHERE customer_id=? LIMIT 1');$q->execute([$uid]);$contact=$q->fetch(PDO::FETCH_ASSOC);
  if (!$contact || $contact['state']!=='synced') $meta='Η επαφή δεν έχει κατάσταση synced.';
  else {
   $p=wn_sync_payload($pdo,$uid);
   $hash=hash('sha256',json_encode($p,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
   $hashOk=is_string($contact['payload_hash']) && hash_equals($contact['payload_hash'],$hash);
   $meta=$hashOk?'Το payload hash συμφωνεί με τα στοιχεία συγχρονισμού.':'Το payload hash ΔΕΝ συμφωνεί με τα τρέχοντα στοιχεία.';
   foreach ($snaps as $s) {
    $j=json_decode((string)$s['registrant_json'],true);
    if(!is_array($j)) { $rows[]=['domain'=>$s['domain'],'checks'=>['JSON snapshot'=>'Μη έγκυρο']]; continue; }
    $checks=[
     'Επιβεβαίωση κατόχου'=>(int)$s['registrant_confirmed']===1,
     'Ονοματεπώνυμο'=>wn_sl_norm($j['full_name']??'')===wn_sl_norm($p['name'].' '.$p['surname']),
     'Email'=>wn_sl_norm($j['email']??'')===wn_sl_norm($p['email']),
     'Διεύθυνση'=>wn_sl_norm($j['address_line1']??'')===wn_sl_norm($p['address']),
     'Πόλη'=>wn_sl_norm($j['city']??'')===wn_sl_norm($p['city']),
     'Νομός / Περιφέρεια'=>wn_sl_region_norm($j['state_province']??'')===wn_sl_region_norm($p['province']),
     'Τ.Κ.'=>wn_sl_norm($j['postal_code']??'')===wn_sl_norm($p['postcode']),
     'Τύπος πελάτη'=>(($j['customer_type']??'individual')==='business'?2:1)===(int)$p['type'],
     'Επωνυμία επιχείρησης'=>(int)$p['type']!==2 || wn_sl_norm($j['organization']??'')===wn_sl_norm($p['organization']??''),
    ];
    $phone=wn_sl_digits($j['phone']??'');$phones=array_merge($p['telephones'],$p['mobiles']);
    $checks['Τηλέφωνο']=$phone!=='' && count(array_filter($phones,static function($n)use($phone){$d=wn_sl_digits($n);return $d===$phone || (strlen($d)>=10&&strlen($phone)>=10&&substr($d,-10)===substr($phone,-10));}))>0;
    $rows[]=['domain'=>$s['domain'],'checks'=>$checks];
   }
  }
 }
} catch(Throwable $e) { error_log('WN snapshot diagnostic: '.$e->getMessage());$error='Ο έλεγχος απέτυχε. Δες το PHP error log.'; }
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus Snapshot Diagnostics</title><style>body{font:15px system-ui;background:#f1f5fd;color:#102449;margin:0;padding:30px}.panel{max-width:780px;margin:auto;background:white;padding:26px;border-radius:15px;box-shadow:0 8px 30px #132c4d14}h1{font-size:24px}table{width:100%;border-collapse:collapse;margin:18px 0}th,td{text-align:left;padding:10px;border-bottom:1px solid #dce5f1}.ok{color:#087b57;font-weight:700}.bad{color:#b42318;font-weight:700}.info{background:#eef4ff;padding:12px;border-radius:8px}small{color:#596d89}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="panel"><h1>IPHOST · Διάγνωση ασυμφωνίας</h1><p>Παραγγελία #<?=wn_diag_h(str_pad((string)$id,6,'0',STR_PAD_LEFT))?></p><p class="info"><?=wn_diag_h($error?:$meta)?></p><?php foreach($rows as $row):?><h2><?=wn_diag_h($row['domain'])?></h2><table><thead><tr><th>Πεδίο</th><th>Σύγκριση</th></tr></thead><tbody><?php foreach($row['checks'] as $name=>$pass):?><tr><td><?=wn_diag_h($name)?></td><td class="<?=$pass===true?'ok':'bad'?>"><?=$pass===true?'Συμφωνεί':'Διαφορά'?></td></tr><?php endforeach;?></tbody></table><?php endforeach;?><small>Μόνο ανάγνωση. Δεν εμφανίζονται προσωπικά στοιχεία, δεν ενημερώνεται η βάση και δεν πραγματοποιούνται κλήσεις IPHOST. Το αποτέλεσμα συγκρίνει το snapshot με το τρέχον payload προφίλ, όχι απευθείας με τα απομακρυσμένα δεδομένα IPHOST.</small></main></body></html>
