<?php
declare(strict_types=1);
/** WebNexus: admin-only, opt-in registrar GET diagnostic. No registrar writes or DB mutations. */
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'");
function wnrd_h($x): string { return htmlspecialchars((string)$x, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
$orderId=filter_input(INPUT_GET,'order_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 1;
$error=''; $rows=[];
try {
 $q=$pdo->prepare("SELECT r.id AS registry_id,r.status AS registry_status,r.order_item_id,s.domain,s.pointer_contact_handle FROM wn_domain_execution_registry r JOIN domain_registration_snapshots s ON s.order_item_id=r.order_item_id WHERE r.order_id=? ORDER BY r.id");
 $q->execute([$orderId]); $rows=$q->fetchAll(PDO::FETCH_ASSOC);
 if (!$rows) $error='Δεν βρέθηκαν εγγραφές μητρώου εκτέλεσης για την παραγγελία.';
} catch (Throwable $e) { $error='Αδυναμία ανάγνωσης του τοπικού μητρώου.'; }
$checked=null;
if (!$error && ($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
 if (!verify_csrf()) { http_response_code(403); $error='Μη έγκυρο CSRF token.'; }
 else {
  $registryId=filter_input(INPUT_POST,'registry_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  $selected=null; foreach($rows as $r) { if ((int)$r['registry_id']===$registryId) { $selected=$r; break; } }
  if (!$selected) $error='Η εγγραφή δεν ανήκει στην επιλεγμένη παραγγελία.';
  else {
   $domain=strtolower(trim((string)$selected['domain']));
   if (!preg_match('/^(?=.{3,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D',$domain)) $error='Μη έγκυρο domain.';
   else {
    require_once __DIR__.'/../includes/iphost-registrar-read.php';
    try {
     [$ok,$data,$reason]=wn_iphost_registrar_read($pdo,'domains',$domain);
     // Expose ONLY schema keys and value types, never actual registrar fields/PII.
     $shape=[];
     if ($ok) {
      foreach($data as $key=>$value) {
       if (!is_string($key) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,60}$/D',$key)) continue;
       $shape[]=['key'=>$key,'type'=>gettype($value)];
       if(count($shape)>=25)break;
      }
     }
     $checked=['domain'=>$domain,'ok'=>$ok,'reason'=>$reason,'shape'=>$shape];
    } catch (Throwable $e) { $checked=['domain'=>$domain,'ok'=>false,'reason'=>'Αδυναμία ολοκλήρωσης ασφαλούς ανάγνωσης.','shape'=>[]]; }
   }
  }
 }
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · Registrar Read Diagnostic</title><style>*{box-sizing:border-box}body{margin:0;background:#f1f5fb;color:#142d50;font:15px system-ui,Arial}.wrap{max-width:900px;margin:30px auto;padding:0 16px}.hero{background:linear-gradient(110deg,#112b4c,#2a60a6);color:#fff;padding:28px;border-radius:15px}.card{background:#fff;border:1px solid #dce5f1;border-radius:13px;padding:22px;margin-top:15px}.warn{color:#a12626;font-weight:700}.ok{color:#087b52;font-weight:700}.muted{color:#51637d}button{background:#245ca4;color:#fff;border:0;padding:11px 15px;border-radius:8px;cursor:pointer}a{color:#245ca4}table{width:100%;border-collapse:collapse}td,th{padding:9px;text-align:left;border-bottom:1px solid #e3eaf5}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><small>WEBNEXUS · READ-ONLY REGISTRAR DIAGNOSTIC</small><h1>IPHOST · Domain GET</h1><p>Παραγγελία #<?=wnrd_h(str_pad((string)$orderId,6,'0',STR_PAD_LEFT))?></p><strong>NO DOMAIN SUBMISSION · NO DATABASE WRITES</strong></header><section class="card"><p>Ελέγχουμε εάν η υπάρχουσα λειτουργία <code>GET /domain/{domain}</code> επιστρέφει δομημένη απάντηση. Δεν ερμηνεύουμε ακόμη την απάντηση ως απόδειξη ιδιοκτησίας ή κατοχύρωσης.</p><?php if($error):?><p class="warn"><?=wnrd_h($error)?></p><?php endif;?></section><?php foreach($rows as $r):?><section class="card"><h2><?=wnrd_h($r['domain'])?></h2><p>Registry #<?=wnrd_h($r['registry_id'])?> · <?=wnrd_h($r['registry_status'])?> · Contact <?=wnrd_h($r['pointer_contact_handle'])?></p><form method="post" action="?order_id=<?=wnrd_h($orderId)?>"><input type="hidden" name="csrf" value="<?=wnrd_h(csrf())?>"><input type="hidden" name="registry_id" value="<?=wnrd_h($r['registry_id'])?>"><button type="submit">Εκτέλεση μόνο GET στην IPHOST</button></form></section><?php endforeach;?><?php if($checked):?><section class="card"><h2>Αποτέλεσμα ανάγνωσης · <?=wnrd_h($checked['domain'])?></h2><p class="<?=$checked['ok']?'ok':'warn'?>"><?=$checked['ok']?'HTTP 200 και success=true — έγκυρη δομημένη απάντηση':'Η ανάγνωση δεν επιβεβαιώθηκε'?></p><?php if(!$checked['ok']):?><p><?=wnrd_h($checked['reason'])?></p><?php else:?><p class="muted">Μόνο ονόματα πεδίων ανώτατου επιπέδου και τύποι δεδομένων (χωρίς τιμές):</p><table><thead><tr><th>Πεδίο</th><th>Τύπος</th></tr></thead><tbody><?php foreach($checked['shape'] as $s):?><tr><td><?=wnrd_h($s['key'])?></td><td><?=wnrd_h($s['type'])?></td></tr><?php endforeach;?></tbody></table><?php endif;?><p class="warn">Δεν έχει πιστοποιηθεί κατάσταση κατοχύρωσης ή κάτοχος. Καμία αλλαγή στο execution registry.</p></section><?php endif;?><section class="card"><p class="muted">Η λειτουργία χρησιμοποιεί τον υπάρχοντα ασφαλή gateway IPHOST. Δεν κάνει POST, PUT, PATCH ή DELETE, δεν ενημερώνει τη βάση και δεν ενεργοποιεί LIVE πληρωμή.</p><a href="/admin/iphost-domain-reconciliation.php?order_id=<?=wnrd_h($orderId)?>">Επιστροφή στο Reconciliation</a></section></main></body></html>
