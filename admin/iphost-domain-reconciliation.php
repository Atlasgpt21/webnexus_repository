<?php
declare(strict_types=1);
/** WebNexus reconciliation v2. TEST simulation ONLY. No IPHOST or payment requests. */
require __DIR__ . '/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'");
function wnrec_h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
$orderId = filter_input(INPUT_GET, 'order_id', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) ?: 1;
$notice=''; $error=''; $rows=[];
try { $pdo->query('SELECT id FROM wn_domain_reconciliation_events LIMIT 1'); }
catch (Throwable $e) { $error='Λείπει ο πίνακας reconciliation. Εκτέλεσε πρώτα το SQL migration.'; }
if (!$error && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
 if (!verify_csrf()) { http_response_code(403); $error='Μη έγκυρο CSRF token.'; }
 else {
  $registryId=filter_input(INPUT_POST,'registry_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if (!$registryId) $error='Μη έγκυρο registry ID.';
  else {
   try {
    $pdo->beginTransaction();
    $q=$pdo->prepare("SELECT r.id,r.status,r.order_item_id,s.domain FROM wn_domain_execution_registry r JOIN domain_registration_snapshots s ON s.order_item_id=r.order_item_id WHERE r.id=? AND r.order_id=? FOR UPDATE");
    $q->execute([$registryId,$orderId]); $r=$q->fetch(PDO::FETCH_ASSOC);
    if (!$r || $r['status']!=='reserved' || strtolower((string)$r['domain'])==='') throw new RuntimeException('Δεν βρέθηκε κατάλληλη TEST δέσμευση.');
    $key=hash('sha256','webnexus-reconciliation-test-v2:'.$registryId.':unknown');
    $q=$pdo->prepare("INSERT INTO wn_domain_reconciliation_events (execution_registry_id,event_key,event_type,created_by) VALUES (?,?,'test_unknown_outcome',?) ON DUPLICATE KEY UPDATE id=id");
    $q->execute([$registryId,$key,$_SESSION['uid']??null]);
    $pdo->commit(); $notice='Καταγράφηκε ή υπήρχε ήδη TEST σενάριο αβέβαιου αποτελέσματος. Καμία κλήση IPHOST.';
   } catch(Throwable $e) { if($pdo->inTransaction()) $pdo->rollBack(); $error=$e instanceof RuntimeException ? $e->getMessage() : 'Σφάλμα καταγραφής.'; }
  }
 }
}
if (!$error || $notice) {
 try {
  $q=$pdo->prepare("SELECT r.id,r.order_item_id,r.domain,r.status,r.execution_key,e.id AS event_id,e.event_type,e.resolution,e.created_at AS event_at FROM wn_domain_execution_registry r LEFT JOIN wn_domain_reconciliation_events e ON e.execution_registry_id=r.id AND e.event_type='test_unknown_outcome' WHERE r.order_id=? ORDER BY r.id");
  $q->execute([$orderId]); $rows=$q->fetchAll(PDO::FETCH_ASSOC);
 } catch(Throwable $e) { $error='Αδυναμία ανάγνωσης reconciliation.'; }
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · TEST Reconciliation</title><style>*{box-sizing:border-box}body{margin:0;background:#f1f5fb;color:#142d50;font:15px system-ui,Arial}.wrap{max-width:900px;margin:30px auto;padding:0 16px}.hero{background:linear-gradient(110deg,#112b4c,#2a60a6);color:#fff;padding:28px;border-radius:15px}.card{background:#fff;border:1px solid #dce5f1;border-radius:13px;padding:22px;margin-top:15px}.warn{color:#a12626;font-weight:700}.ok{color:#087b52}.muted{color:#51637d}button{background:#245ca4;color:#fff;border:0;padding:11px 15px;border-radius:8px;cursor:pointer}button:disabled{background:#aab3c2}a{color:#245ca4}code{overflow-wrap:anywhere}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><small>WEBNEXUS · RECONCILIATION JOURNAL</small><h1>IPHOST · Execution Reconciliation v2</h1><p>Παραγγελία #<?=wnrec_h(str_pad((string)$orderId,6,'0',STR_PAD_LEFT))?></p><strong>TEST ONLY — ΚΑΜΙΑ ΠΡΑΓΜΑΤΙΚΗ ΚΑΤΟΧΥΡΩΣΗ</strong></header><section class="card"><p>Το εργαλείο καταγράφει μόνο μία <b>προσομοίωση αβέβαιου αποτελέσματος</b> ανά τοπική δέσμευση. Δεν αποστέλλει domain στην IPHOST, δεν αλλάζει κατάσταση στο κύριο μητρώο και δεν επαληθεύει LIVE πληρωμές.</p><?php if($error):?><p class="warn"><?=wnrec_h($error)?></p><?php endif;?><?php if($notice):?><p class="ok"><?=wnrec_h($notice)?></p><?php endif;?></section><?php foreach($rows as $r):?><section class="card"><h2><?=wnrec_h($r['domain'])?></h2><p>Order item <b><?=wnrec_h($r['order_item_id'])?></b> · Registry <b>#<?=wnrec_h($r['id'])?></b> · Κατάσταση <b><?=wnrec_h($r['status'])?></b></p><p>Execution key: <code><?=wnrec_h(substr((string)$r['execution_key'],0,16))?>…</code></p><?php if($r['event_id']):?><p class="warn">TEST άγνωστο αποτέλεσμα · needs_review · Event #<?=wnrec_h($r['event_id'])?></p><p class="muted">Δημιουργήθηκε <?=wnrec_h($r['event_at'])?>. Η προσομοίωση δεν αποδεικνύει πραγματική απόπειρα IPHOST.</p><?php else: ?><p>Δεν υπάρχει TEST reconciliation event.</p><?php endif;?><p class="warn">IPHOST SUBMISSION: DISABLED</p><form method="post" action="?order_id=<?=wnrec_h($orderId)?>"><input type="hidden" name="csrf" value="<?=wnrec_h(csrf())?>"><input type="hidden" name="registry_id" value="<?=wnrec_h($r['id'])?>"><button type="submit" <?=($r['event_id'] || $r['status']!=='reserved')?'disabled':''?>><?=$r['event_id']?'TEST event ήδη καταγεγραμμένο':'Προσομοίωση άγνωστου αποτελέσματος (TEST)'?></button></form></section><?php endforeach;?><section class="card"><p class="muted">Η πραγματική συμφωνία με τον registrar απαιτεί ξεχωριστή, επαληθευμένη ανάγνωση από IPHOST. Δεν επιτρέπεται αυτόματη επανυποβολή με βάση αυτό το TEST event.</p><a href="/admin/iphost-domain-execution-safety.php?order_id=<?=wnrec_h($orderId)?>">Επιστροφή στο Execution Safety</a></section></main></body></html>
