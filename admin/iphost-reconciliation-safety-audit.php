<?php
declare(strict_types=1);
/** WebNexus IPHOST Reconciliation Audit v1.1 — READ ONLY. No registrar/payment API calls. */
require __DIR__ . '/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; base-uri 'none'; form-action 'none'");
function wna_h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
$orderId = filter_input(INPUT_GET, 'order_id', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) ?: 1;
$errors=[]; $registry=[]; $events=[]; $payments=[]; $order=null;
try {
 $q=$pdo->prepare('SELECT id,status,payment_status,total,currency FROM orders WHERE id=? LIMIT 1');
 $q->execute([$orderId]); $order=$q->fetch(PDO::FETCH_ASSOC) ?: null;
 if (!$order) $errors[]='Δεν βρέθηκε η παραγγελία.';
} catch (Throwable $e) { $errors[]='Δεν ήταν δυνατή η ανάγνωση της παραγγελίας (ενδέχεται να διαφέρει το σχήμα).'; }
try {
 $q=$pdo->prepare('SELECT id,order_item_id,domain,status,execution_key,created_at FROM wn_domain_execution_registry WHERE order_id=? ORDER BY id');
 $q->execute([$orderId]); $registry=$q->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $errors[]='Δεν ήταν δυνατή η ανάγνωση του execution registry.'; }
try {
 $q=$pdo->prepare('SELECT e.id,e.execution_registry_id,e.event_type,e.resolution,e.created_at FROM wn_domain_reconciliation_events e JOIN wn_domain_execution_registry r ON r.id=e.execution_registry_id WHERE r.order_id=? ORDER BY e.id');
 $q->execute([$orderId]); $events=$q->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $errors[]='Δεν ήταν δυνατή η ανάγνωση των reconciliation events.'; }
try {
 $q=$pdo->prepare('SELECT id,gateway,mode,status,amount,currency FROM payments WHERE order_id=? ORDER BY id');
 $q->execute([$orderId]); $payments=$q->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $errors[]='Δεν ήταν δυνατή η ανάγνωση των payments.'; }
$livePaid=array_values(array_filter($payments,static function($p){return strtolower((string)$p['gateway'])==='revolut' && strtolower((string)$p['mode'])==='live' && strtolower((string)$p['status'])==='paid';}));
$duplicateItems=[]; $seen=[];
foreach($registry as $r){$item=(string)$r['order_item_id'];if(isset($seen[$item]))$duplicateItems[]=$item;$seen[$item]=true;}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · IPHOST Read-only Audit</title><style>*{box-sizing:border-box}body{margin:0;background:#f1f5fb;color:#162d50;font:14px system-ui,Arial}.wrap{max-width:1050px;margin:28px auto;padding:0 15px}.hero{background:linear-gradient(110deg,#102947,#285ca2);color:#fff;border-radius:16px;padding:25px}.card{background:#fff;border:1px solid #dbe4ef;border-radius:13px;margin-top:15px;padding:20px;overflow-x:auto}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:10px;border-bottom:1px solid #e3eaf4}th{background:#f4f7fc}.bad{color:#a21e2a;font-weight:700}.ok{color:#08774b;font-weight:700}.muted{color:#5c6d83}code{overflow-wrap:anywhere}a{color:#245ea8}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><header class="hero"><small>WEBNEXUS · DATABASE READ ONLY</small><h1>IPHOST · Reconciliation Safety Audit</h1><p>Παραγγελία #<?=wna_h(str_pad((string)$orderId,6,'0',STR_PAD_LEFT))?></p><strong>NO WRITES · NO REVOLUT API · NO IPHOST API · LIVE REGISTRATION LOCKED</strong></header>
<section class="card"><h2>Σύνοψη</h2><p>Παραγγελία: <b><?=wna_h($order['status']??'μη διαθέσιμη')?></b> · Payment status: <b><?=wna_h($order['payment_status']??'μη διαθέσιμο')?></b></p><p>Σύνολο παραγγελίας: <b><?= $order ? wna_h($order['total']).' '.wna_h($order['currency']) : 'μη διαθέσιμο' ?></b></p><p>LIVE Revolut paid records: <b><?=count($livePaid)?></b> · Execution registry entries: <?=count($registry)?> · Reconciliation events: <?=count($events)?></p><p class="<?=count($livePaid)===1?'ok':'bad'?>">LIVE payment evidence (local count only): <?=count($livePaid)===1?'1 record found — provider verification still required':'NOT SATISFIED'?></p><p class="<?=!$duplicateItems?'ok':'bad'?>">Duplicate local registry item IDs: <?=!$duplicateItems?'none found':wna_h(implode(', ',array_unique($duplicateItems)))?></p><p class="bad">ΑΥΤΟ ΤΟ ΕΡΓΑΛΕΙΟ ΔΕΝ ΠΙΣΤΟΠΟΙΕΙ ΚΑΤΟΧΥΡΩΣΗ ΟΥΤΕ ΕΠΙΤΡΕΠΕΙ LIVE ΕΚΤΕΛΕΣΗ.</p><?php foreach($errors as $err):?><p class="bad"><?=wna_h($err)?></p><?php endforeach;?></section>
<section class="card"><h2>Execution registry</h2><table><thead><tr><th>ID</th><th>Order item</th><th>Domain</th><th>Status</th><th>Execution key (prefix)</th></tr></thead><tbody><?php foreach($registry as $r):?><tr><td><?=wna_h($r['id'])?></td><td><?=wna_h($r['order_item_id'])?></td><td><?=wna_h($r['domain'])?></td><td><?=wna_h($r['status'])?></td><td><code><?=wna_h(substr((string)$r['execution_key'],0,16))?>…</code></td></tr><?php endforeach;?><?php if(!$registry):?><tr><td colspan="5">Καμία εγγραφή</td></tr><?php endif;?></tbody></table></section>
<section class="card"><h2>Reconciliation events</h2><table><thead><tr><th>ID</th><th>Registry</th><th>Event</th><th>Resolution</th><th>Created</th></tr></thead><tbody><?php foreach($events as $e):?><tr><td><?=wna_h($e['id'])?></td><td><?=wna_h($e['execution_registry_id'])?></td><td><?=wna_h($e['event_type'])?></td><td><?=wna_h($e['resolution']??'')?></td><td><?=wna_h($e['created_at'])?></td></tr><?php endforeach;?><?php if(!$events):?><tr><td colspan="5">Κανένα event</td></tr><?php endif;?></tbody></table></section>
<section class="card"><h2>Local payments</h2><table><thead><tr><th>ID</th><th>Gateway</th><th>Mode</th><th>Status</th><th>Amount</th></tr></thead><tbody><?php foreach($payments as $p):?><tr><td><?=wna_h($p['id'])?></td><td><?=wna_h($p['gateway'])?></td><td><?=wna_h($p['mode'])?></td><td><?=wna_h($p['status'])?></td><td><?=wna_h($p['amount'])?> <?=wna_h($p['currency'])?></td></tr><?php endforeach;?><?php if(!$payments):?><tr><td colspan="5">Καμία εγγραφή</td></tr><?php endif;?></tbody></table><p class="muted">Οι τοπικές εγγραφές δεν υποκαθιστούν την επαλήθευση του παρόχου. TEST events δεν αποδεικνύουν πραγματική υποβολή.</p><a href="/admin/iphost-domain-execution-preflight.php?order_id=<?=wna_h($orderId)?>">Επιστροφή στο Preflight</a></section></main></body></html>