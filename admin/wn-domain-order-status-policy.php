<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
function s6h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
function s6rows(PDO $pdo,string $sql,array $params=[]): array { $s=$pdo->prepare($sql);$s->execute($params);return $s->fetchAll(PDO::FETCH_ASSOC)?:[]; }
$id=filter_input(INPUT_GET,'order_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 1;
$error='';$order=null;$items=[];$tracking=[];$registry=[];
try {
 $a=s6rows($pdo,'SELECT id,status,payment_status,provisioning_status,total,currency FROM orders WHERE id=? LIMIT 1',[$id]);$order=$a[0]??null;
 if($order){
  $items=s6rows($pdo,"SELECT id,item_type,reference FROM order_items WHERE order_id=? AND item_type='domain_registration' ORDER BY id",[$id]);
  $tracking=s6rows($pdo,'SELECT provider_order_id,last_state,verified_at,last_http_status FROM iphost_order_tracking WHERE order_id=? ORDER BY id DESC',[$id]);
  $registry=s6rows($pdo,'SELECT id,order_item_id,status FROM wn_domain_execution_registry WHERE order_id=? ORDER BY id DESC',[$id]);
 }
} catch(Throwable $e){error_log('Stage6 read-only: '.$e->getMessage());$error='Δεν ήταν δυνατή η ανάγνωση των καταστάσεων. Ελέγξτε τα server logs.';}
$verified=false;
foreach($tracking as $t){if(!empty($t['verified_at'])&&in_array(strtolower((string)$t['last_state']),['registered','active','completed','success'],true)){$verified=true;break;}}
$paid=$order && (string)$order['payment_status']==='paid';
$completed=$order && (string)$order['status']==='completed';
$provisioned=$order && in_array((string)$order['provisioning_status'],['completed','active','provisioned'],true);
$warnings=[];
if($paid&&!$verified)$warnings[]='Η ένδειξη paid δεν αποδεικνύει LIVE εξόφληση ούτε κατοχύρωση.';
if(($completed||$provisioned)&&!$verified)$warnings[]='Η παραγγελία εμφανίζεται ολοκληρωμένη/ενεργή χωρίς επαληθευμένη κατοχύρωση IPHOST.';
if($verified&&!$completed)$warnings[]='Υπάρχει ένδειξη επαληθευμένης κατοχύρωσης, αλλά η παραγγελία δεν έχει ολοκληρωθεί.';
$rules=[
 ['Εκκρεμεί πληρωμή','pending_payment / unpaid / not_started','Επιτρέπεται μόνο έλεγχος και αναμονή πληρωμής.'],
 ['Πληρωμή καταγεγραμμένη','processing / paid / not_started','Δεν αρκεί: απαιτείται ξεχωριστό επαληθευμένο LIVE payment evidence.'],
 ['Προετοιμασία κατοχύρωσης','processing / paid / not_started','LIVE evidence + snapshot + διαθεσιμότητα + κόστος + κλείδωμα registry, όλα υποχρεωτικά.'],
 ['Άγνωστο αποτέλεσμα IPHOST','processing / paid / not_started','Μπλοκάρισμα επανάληψης· reconciliation/manual review. Δεν επιτρέπεται αυτόματο retry.'],
 ['Επιτυχής κατοχύρωση','processing / paid / pending verification','Μόνο με τεκμηριωμένο IPHOST provider response και επιβεβαίωση από registrar.'],
 ['Ολοκλήρωση','completed / paid / completed','Μόνο μετά από επιβεβαίωση κατοχύρωσης και κατάλληλη τεκμηρίωση LIVE πληρωμής.'],
 ['Αποτυχία κατοχύρωσης','processing / paid / not_started ή manual review','Χειροκίνητη εξέταση, χωρίς αυθαίρετη επιστροφή χρημάτων ή δεύτερη χρέωση.'],
];
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · Stage 6</title><style>body{margin:0;background:#f2f6fc;color:#142b4c;font:15px system-ui,Arial}.wrap{max-width:990px;margin:28px auto;padding:0 18px}.hero{background:linear-gradient(110deg,#102a4c,#255da1);color:#fff;padding:27px;border-radius:16px}h1{margin:8px 0;font-size:25px}.card{background:white;border:1px solid #dce5f0;border-radius:14px;padding:22px;margin-top:15px;box-shadow:0 5px 15px #132c4d0a}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px}.metric{background:#f5f8fd;padding:13px;border-radius:9px}.metric small{display:block;color:#667895;margin-bottom:6px}.metric strong{overflow-wrap:anywhere}.warn{background:#fff4e5;border-left:4px solid #df922d;padding:13px;margin:12px 0;border-radius:5px}table{border-collapse:collapse;width:100%}td,th{text-align:left;border-bottom:1px solid #e1e9f3;padding:12px 8px;vertical-align:top}th{color:#637795}a{color:#165aa5}.sub{opacity:.82}.tag{display:inline-block;background:#ffe3ca;color:#784010;padding:6px 10px;border-radius:20px;font-weight:700;font-size:12px}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><section class="hero"><small>WEBNEXUS · STAGE 6 / READ-ONLY</small><h1>Κανόνες καταστάσεων παραγγελίας</h1><div>Παραγγελία #<?=s6h(str_pad((string)$id,6,'0',STR_PAD_LEFT))?> · Χωρίς αλλαγές στη βάση</div><p class="tag">LIVE REGISTRATION DISABLED</p></section>
<?php if($error):?><div class="card warn"><?=s6h($error)?></div><?php elseif(!$order):?><div class="card">Δεν βρέθηκε παραγγελία.</div><?php else:?>
<section class="card"><h2>Τρέχουσα εικόνα</h2><div class="grid"><div class="metric"><small>Order status</small><strong><?=s6h($order['status'])?></strong></div><div class="metric"><small>Payment status</small><strong><?=s6h($order['payment_status'])?></strong></div><div class="metric"><small>Provisioning</small><strong><?=s6h($order['provisioning_status'])?></strong></div><div class="metric"><small>Registrar verified</small><strong><?=$verified?'YES':'NO'?></strong></div><div class="metric"><small>Execution records</small><strong><?=count($registry)?></strong></div><div class="metric"><small>Domain items</small><strong><?=count($items)?></strong></div></div>
<?php foreach($warnings as $w):?><div class="warn"><?=s6h($w)?></div><?php endforeach;?><p class="sub">Η ένδειξη registrar verified βασίζεται μόνο στις αποθηκευμένες καταγραφές tracking και δεν πραγματοποιεί νέα κλήση IPHOST. Δεν αποτελεί αυτοτελή άδεια κατοχύρωσης.</p></section>
<?php endif;?>
<section class="card"><h2>Κλειδωμένη πολιτική μεταβάσεων</h2><table><thead><tr><th>Στάδιο</th><th>Ενδεικτική κατάσταση</th><th>Υποχρεωτικός κανόνας</th></tr></thead><tbody><?php foreach($rules as $r):?><tr><td><strong><?=s6h($r[0])?></strong></td><td><?=s6h($r[1])?></td><td><?=s6h($r[2])?></td></tr><?php endforeach;?></tbody></table><p class="sub">Οι τιμές του πίνακα περιγράφουν την πολιτική. Δεν δημιουργούνται νέα enum/status ούτε εκτελούνται μεταβάσεις. Η οριστική υλοποίηση θα πρέπει να ακολουθεί τις πραγματικές τιμές του schema.</p></section><section class="card"><strong>Όριο ασφάλειας</strong><p>Η σελίδα δεν εκτελεί UPDATE/INSERT/DELETE, δεν επικοινωνεί με IPHOST ή παρόχους πληρωμών και δεν αλλάζει κατάσταση παραγγελίας.</p><a href="/admin/wn-live-order-monitor.php?order_id=<?=$id?>">Live Order Monitor →</a></section></main></body></html>
