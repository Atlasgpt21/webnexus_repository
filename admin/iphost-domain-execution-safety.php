<?php
declare(strict_types=1);
/** WebNexus execution safety v1: local reservation only. NEVER calls IPHOST. */
require __DIR__ . '/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'");
function wn_h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
$orderId=filter_input(INPUT_GET,'order_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 1;
$message='';$error='';$items=[];$installed=true;
try {
 $pdo->query('SELECT id FROM wn_domain_execution_registry LIMIT 1');
} catch (Throwable $e) { $installed=false;$error='Δεν βρέθηκε ο πίνακας ασφαλείας. Εκτέλεσε πρώτα το SQL migration.'; }
if ($installed && $_SERVER['REQUEST_METHOD']==='POST') {
 if (!verify_csrf()) { http_response_code(403);$error='Μη έγκυρο CSRF token.'; }
 else {
  $itemId=filter_input(INPUT_POST,'item_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if (!$itemId) $error='Μη έγκυρο item.';
  else {
   try {
    $pdo->beginTransaction();
    $q=$pdo->prepare("SELECT oi.id,oi.order_id,oi.item_type,s.domain,s.pointer_contact_handle,s.registrant_confirmed,s.registration_months,s.nameserver1,s.nameserver2,o.status AS order_status FROM order_items oi JOIN orders o ON o.id=oi.order_id JOIN domain_registration_snapshots s ON s.order_item_id=oi.id WHERE oi.id=? AND o.id=? FOR UPDATE");
    $q->execute([$itemId,$orderId]);$r=$q->fetch(PDO::FETCH_ASSOC);
    if (!$r || $r['item_type']!=='domain_registration' || !in_array($r['order_status'],['processing','paid'],true) || (int)$r['registrant_confirmed']!==1 || trim((string)$r['pointer_contact_handle'])==='' || (int)$r['registration_months']<1 || trim((string)$r['nameserver1'])==='' || trim((string)$r['nameserver2'])==='') throw new RuntimeException('Δεν πληρούνται οι τοπικές προϋποθέσεις.');
    $domain=strtolower(trim((string)$r['domain']));
    if (!preg_match('/^(?=.{3,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D',$domain)) throw new RuntimeException('Μη έγκυρο domain.');
    // Stable identity for this order item, independent of repeated clicks.
    $key=hash('sha256','webnexus-domain-registration-v1:'.$itemId.':'.$domain);
    $q=$pdo->prepare("INSERT INTO wn_domain_execution_registry (order_id,order_item_id,domain,execution_key,status,created_by) VALUES (?,?,?,?, 'reserved', ?) ON DUPLICATE KEY UPDATE id=id");
    $q->execute([$orderId,$itemId,$domain,$key,$_SESSION['uid']??null]);
    $pdo->commit();$message='Η τοπική δέσμευση υπάρχει. Δεν έγινε υποβολή στην IPHOST.';
   } catch(Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack();$error='Η δέσμευση δεν πραγματοποιήθηκε: '.($e instanceof RuntimeException ? $e->getMessage() : 'σφάλμα βάσης.'); }
  }
 }
}
if ($installed) {
 try {
  $q=$pdo->prepare("SELECT oi.id AS item_id,s.domain,s.pointer_contact_handle,s.registrant_confirmed,s.registration_months,s.nameserver1,s.nameserver2,r.id AS registry_id,r.status AS registry_status,r.created_at FROM order_items oi JOIN domain_registration_snapshots s ON s.order_item_id=oi.id LEFT JOIN wn_domain_execution_registry r ON r.order_item_id=oi.id WHERE oi.order_id=? AND oi.item_type='domain_registration' ORDER BY oi.id");
  $q->execute([$orderId]);$items=$q->fetchAll(PDO::FETCH_ASSOC);
 } catch(Throwable $e) {$error='Αδυναμία ανάγνωσης εγγραφών.';}
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · Execution Safety</title><style>*{box-sizing:border-box}body{background:#f1f5fb;color:#152b4c;font:15px system-ui,Arial;margin:0}.wrap{max-width:940px;margin:36px auto;padding:0 16px}.hero{background:linear-gradient(115deg,#102744,#285fa6);color:white;padding:28px;border-radius:16px}.card{background:white;border:1px solid #dbe4f1;border-radius:14px;padding:24px;margin-top:16px}.note{background:#edf4ff;border-radius:8px;padding:12px}.error{color:#a12b2b}.success{color:#087b52}.pill{font-weight:700;color:#a12b2b}button{background:#225ca6;color:white;border:0;border-radius:8px;padding:12px 16px;cursor:pointer}button:disabled{background:#9ca8b9}a{color:#2059ad}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><small>WEBNEXUS · LOCAL EXECUTION REGISTRY</small><h1>IPHOST · Idempotency &amp; Execution Safety</h1><p>Παραγγελία #<?=wn_h(str_pad((string)$orderId,6,'0',STR_PAD_LEFT))?></p><strong>TEST ONLY — ΠΡΑΓΜΑΤΙΚΗ ΚΑΤΟΧΥΡΩΣΗ ΚΛΕΙΔΩΜΕΝΗ</strong></header><section class="card"><p class="note">Η λειτουργία δημιουργεί αποκλειστικά μία τοπική εγγραφή ανά order item. Δεν επικοινωνεί με την IPHOST, δεν επιβεβαιώνει LIVE πληρωμές και δεν κατοχυρώνει domain.</p><?php if($error):?><p class="error"><?=wn_h($error)?></p><?php endif;?><?php if($message):?><p class="success"><?=wn_h($message)?></p><?php endif;?></section><?php foreach($items as $it):?><section class="card"><h2><?=wn_h($it['domain'])?></h2><p>Order item: <strong><?=wn_h($it['item_id'])?></strong> · Contact: <strong><?=wn_h($it['pointer_contact_handle'])?></strong></p><p>Μητρώο: <strong><?= $it['registry_id'] ? '#'.wn_h($it['registry_id']).' · '.wn_h($it['registry_status']) : 'Δεν υπάρχει δέσμευση' ?></strong></p><p class="pill">IPHOST SUBMISSION: DISABLED</p><form method="post" action="?order_id=<?=wn_h($orderId)?>"><input type="hidden" name="csrf" value="<?=wn_h(csrf())?>"><input type="hidden" name="item_id" value="<?=wn_h($it['item_id'])?>"><button type="submit" <?= $it['registry_id'] ? 'disabled' : '' ?>><?= $it['registry_id'] ? 'Ήδη δεσμευμένο' : 'Δημιουργία τοπικής δέσμευσης (TEST)' ?></button></form></section><?php endforeach;?><section class="card"><p>Ασφάλεια: μοναδικό κλειδί ανά item, SQL transaction, row lock και μοναδικοί περιορισμοί βάσης. Η εγγραφή <code>reserved</code> δεν αποτελεί άδεια για εκτέλεση.</p><a href="/admin/iphost-domain-execution-preflight.php?order_id=<?=wn_h($orderId)?>">Επιστροφή στο Preflight</a></section></main></body></html>
