<?php
declare(strict_types=1);
/** IPHOST registration contract preview. Intentionally contains NO HTTP client or write path. */
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header('Content-Security-Policy: default-src \'self\'; style-src \'self\' \'unsafe-inline\'; form-action \'self\'; base-uri \'none\'');
function lh($v): string { return htmlspecialchars((string)$v, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
$id=filter_input(INPUT_GET,'order_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 20;
$rows=[];$error='';
try {
 $q=$pdo->prepare("SELECT o.id order_id,o.status order_status,o.payment_status,o.currency,oi.id item_id,oi.item_type,oi.reference,oi.quantity,s.domain snapshot_domain,s.registration_years,s.nameserver1,s.nameserver2,s.registrant_confirmed,s.registrant_json,(SELECT COUNT(*) FROM provisioning_jobs j WHERE j.item_id=oi.id) provisioning_count,(SELECT COUNT(*) FROM iphost_mock_jobs m WHERE m.item_id=oi.id) mock_count FROM orders o JOIN order_items oi ON oi.order_id=o.id LEFT JOIN domain_registration_snapshots s ON s.order_item_id=oi.id WHERE o.id=? AND oi.item_type='domain_registration' ORDER BY oi.id");
 $q->execute([$id]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {$error='Αδυναμία ανάγνωσης των απαιτούμενων πινάκων. Δεν έγινε καμία αλλαγή.';}
function preview(array $r): array {
 $issues=[];
 $domain=strtolower(trim((string)$r['reference']));
 if(!preg_match('/^(?=.{3,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D',$domain))$issues[]='Μη έγκυρη μορφή domain.';
 if($domain!==strtolower((string)$r['snapshot_domain']))$issues[]='Ασυμφωνία domain και snapshot.';
 if((int)$r['quantity']!==1)$issues[]='Η ποσότητα πρέπει να είναι 1.';
 $years=(int)$r['registration_years'];if($years<1||$years>10)$issues[]='Η διάρκεια χρειάζεται επαλήθευση ανά TLD.';
 $ns=array_values(array_filter([trim((string)$r['nameserver1']),trim((string)$r['nameserver2'])],static fn($s)=>$s!==''));
 if(count($ns)!==2||strcasecmp($ns[0],$ns[1])===0)$issues[]='Απαιτούνται δύο διαφορετικοί nameservers.';
 foreach($ns as $host){if(!preg_match('/^(?=.{3,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/iD',$host))$issues[]='Μη έγκυρη μορφή nameserver.';}
 $registrant=json_decode((string)$r['registrant_json'],true);
 if(!is_array($registrant)||!$registrant||(int)$r['registrant_confirmed']!==1)$issues[]='Δεν υπάρχουν επιβεβαιωμένα στοιχεία κατόχου.';
 if((int)$r['provisioning_count']>0)$issues[]='Υπάρχει ήδη provisioning job — απαιτείται συμφωνία καταστάσεων.';
 if((int)$r['mock_count']>0)$issues[]='Υπάρχει MOCK job — δεν αποτελεί LIVE καταχώριση.';
 if(!in_array((string)$r['payment_status'],['paid','test_paid'],true))$issues[]='Η παραγγελία δεν εμφανίζεται εξοφλημένη.';
 if((string)$r['currency']!=='EUR')$issues[]='Μη αναμενόμενο νόμισμα.';
 $issues[]='Δεν έχει επαληθευθεί LIVE πληρωμή από τον πάροχο.';
 $issues[]='Δεν έχει αντιστοιχιστεί επιβεβαιωμένο IPHOST contact ID για owner/administrator/technical/billing.';
 $issues[]='Δεν έχει γίνει LIVE έλεγχος διαθεσιμότητας/τιμής ούτε reconciliation του IPHOST order status.';
 $issues[]='LIVE POST /domain είναι σκόπιμα ανύπαρκτο από αυτή την υλοποίηση.';
 // Null contact IDs are deliberate: never fabricate provider identifiers or leak customer PII.
 $body=['domains'=>[['name'=>$domain,'period'=>$years>0?$years:null,'owner'=>null,'dns'=>$ns,'administrator'=>[],'technical'=>[],'billing'=>[],'autoRenew'=>0]]];
 return [$issues,$body];
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · IPHOST Locked Registration</title><style>*{box-sizing:border-box}body{margin:0;background:#f2f6fc;color:#152c4f;font:14px system-ui,Arial}.wrap{max-width:1040px;margin:34px auto;padding:0 18px}.hero{background:linear-gradient(120deg,#081d3c,#1559b0);color:white;padding:30px;border-radius:19px}.hero small{letter-spacing:2px;color:#a9d2ff}.hero h1{font-size:27px;margin:10px 0}.hero p{line-height:1.6;color:#d3e3fa}.panel{background:white;border:1px solid #dae5f5;border-radius:16px;margin-top:16px;padding:22px;box-shadow:0 10px 25px #0c2b5010}.locked{display:inline-block;background:#ffe7e5;color:#a12727;padding:8px 11px;border-radius:9px;font-weight:800}.links{display:flex;gap:10px;flex-wrap:wrap;margin:17px 0}.links a,button{background:#e5edfc;color:#184a96;text-decoration:none;padding:10px 14px;border:0;border-radius:9px;font-weight:700;cursor:pointer}.links a:first-child,button{background:#205ed5;color:white}input{padding:10px;border:1px solid #bfcde0;border-radius:8px;width:100px}label{margin-right:8px}ul{line-height:1.85;padding-left:23px}pre{background:#0b1d37;color:#e3f0ff;padding:19px;border-radius:12px;white-space:pre-wrap;overflow-wrap:anywhere;line-height:1.6}.muted{color:#607592}h2{margin:0 0 13px;font-size:19px}@media(max-width:600px){.hero{padding:21px}.hero h1{font-size:22px}}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><small>WEBNEXUS · IPHOST · CONTRACT PREVIEW</small><h1>LIVE Registration — Locked Mode</h1><span class="locked">LIVE WRITE DISABLED</span><p>Προεπισκόπηση της δομής POST /domain βάσει τεκμηρίωσης IPHOST. Δεν υπάρχει εκτέλεση HTTP, δημιουργία επαφής, εγγραφή στη βάση ή κατοχύρωση domain από αυτή τη σελίδα.</p></header><nav class="links"><a href="/admin/orders.php">← Παραγγελίες</a><a href="/admin/iphost-domain-provisioning.php?order_id=<?=$id?>">Safe Test</a><a href="/admin/iphost-order-readiness.php">Readiness</a></nav><section class="panel"><form method="get"><label for="order_id">Παραγγελία</label><input id="order_id" name="order_id" type="number" min="1" value="<?=$id?>" required> <button type="submit">Προβολή</button></form></section><?php if($error):?><section class="panel"><?=lh($error)?></section><?php elseif(!$rows):?><section class="panel">Δεν βρέθηκε domain registration για την παραγγελία #<?=$id?>.</section><?php else:foreach($rows as $r):[$issues,$body]=preview($r);?><section class="panel"><h2>Παραγγελία #<?=(int)$r['order_id']?> · <?=lh($r['reference'])?></h2><p class="muted">Item #<?=(int)$r['item_id']?> · Payment: <?=lh($r['payment_status'])?> · Order: <?=lh($r['order_status'])?></p><h2>Υποχρεωτικοί έλεγχοι πριν από LIVE</h2><ul><?php foreach($issues as $issue):?><li><?=lh($issue)?></li><?php endforeach;?></ul><h2>Ενδεικτικό JSON — ΜΗ εκτελέσιμο</h2><p class="muted">Τα κενά contact IDs δεν είναι έγκυρα για υποβολή. Δεν εμφανίζονται προσωπικά στοιχεία κατόχου ή credentials.</p><pre><?=lh(json_encode($body,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE))?></pre><p><strong>IPHOST:</strong> POST https://api.portal.iphost.net/domain · αναμενόμενο response: success, msg, order_id. Το success δεν επιβεβαιώνει τελική κατοχύρωση.</p><p class="locked">ΚΑΜΙΑ LIVE ΕΝΤΟΛΗ · ΚΑΜΙΑ ΧΡΕΩΣΗ</p></section><?php endforeach;endif;?></main></body></html>
