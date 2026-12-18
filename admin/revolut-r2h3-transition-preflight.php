<?php
declare(strict_types=1);
/** R2H.3 — read-only transition impact audit. Never writes to orders/payments or provisions. */
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
function r2h3e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
$rows=[]; $error=null;
try {
 $sql="SELECT a.id AS attempt_id,a.webnexus_order_id,a.state AS attempt_state,a.amount_minor,a.currency,
 o.status AS order_state,o.payment_status,o.provisioning_status,o.total AS order_total,o.currency AS order_currency,
 l.id AS ledger_id,l.webhook_event_id,l.verified_at
 FROM wn_revolut_sandbox_payment_attempts a
 LEFT JOIN orders o ON o.id=a.webnexus_order_id
 LEFT JOIN wn_revolut_sandbox_settlement_ledger l ON l.attempt_id=a.id
 ORDER BY a.id DESC LIMIT 20";
 $q=$pdo->query($sql);
 $rows=$q->fetchAll(PDO::FETCH_ASSOC);
} catch(Throwable $e) { $error='HOLD: cannot read required tables. Check R2H.2 migration and server logs.'; error_log('R2H3 preflight: '.$e->getMessage()); }
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · R2H.3</title><style>body{margin:0;padding:28px 16px;background:#081523;color:#e9f4ff;font:15px system-ui}main{max-width:1050px;margin:auto}a{color:#8cdaff}.panel{background:#12283c;border:1px solid #34536c;border-radius:15px;padding:22px;margin:18px 0}table{width:100%;border-collapse:collapse}th,td{padding:11px 8px;text-align:left;border-bottom:1px solid #35516a}th{color:#b6d2e6}.pass{color:#8ef0bb}.hold{color:#ffd28c}.muted{color:#b8cad8}code{color:#a8e0ff}h1{margin-bottom:6px}@media(max-width:750px){.scroll{overflow:auto}table{min-width:800px}}</style><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main><a href="revolut-r2h2-ledger.php">← R2H.2 Ledger</a><h1>R2H.3 — Payment Transition Preflight</h1><p class="muted">Sandbox evidence &amp; state impact, database SELECT only. No payment/order update, no settlement, no Pointer, no Production.</p><section class="panel"><h2>Ασφαλής απομόνωση</h2><p class="pass">READ-ONLY: δεν υπάρχει κουμπί αλλαγής κατάστασης.</p><p>Η μετάβαση σε <code>paid</code> <strong>δεν επιτρέπεται</strong> από αυτό το εργαλείο: η κατάσταση αυτή μπορεί να επιτρέψει downstream provisioning.</p><p class="hold">R2H.3 is a preflight, not a live or Sandbox payment-status migration.</p></section><section class="panel"><h2>Συσχέτιση Sandbox ledger / τοπικής παραγγελίας</h2><?php if($error):?><p class="hold"><?=r2h3e($error)?></p><?php else:?><div class="scroll"><table><thead><tr><th>Attempt</th><th>Order</th><th>Ledger</th><th>Attempt state</th><th>Order state</th><th>Payment</th><th>Provisioning</th><th>Evidence</th></tr></thead><tbody><?php foreach($rows as $r): $matched=($r['ledger_id']!==null && $r['order_state']!==null && (int)round((float)$r['order_total']*100)===(int)$r['amount_minor'] && (string)$r['order_currency']===(string)$r['currency']); ?><tr><td>#<?=(int)$r['attempt_id']?></td><td>#<?=(int)$r['webnexus_order_id']?></td><td><?=($r['ledger_id']!==null)?'#'.(int)$r['ledger_id']:'—'?></td><td><?=r2h3e($r['attempt_state'])?></td><td><?=r2h3e($r['order_state']??'MISSING')?></td><td><?=r2h3e($r['payment_status']??'MISSING')?></td><td><?=r2h3e($r['provisioning_status']??'MISSING')?></td><td class="<?=$matched?'pass':'hold'?>"><?=$matched?'LEDGER + AMOUNT MATCH':'HOLD'?></td></tr><?php endforeach; ?><?php if(!$rows):?><tr><td colspan="8">No Sandbox attempts.</td></tr><?php endif;?></tbody></table></div><?php endif;?></section><section class="panel"><h2>Απαραίτητα πριν από πραγματικό settlement</h2><p>Ξεχωριστός μηχανισμός Production, με επαλήθευση provider, atomic row locks, unique transaction identity, κατάσταση περιβάλλοντος και ρητή άδεια provisioning. Τα Sandbox δεδομένα δεν πρέπει να εγγράφονται ως πραγματικό έσοδο.</p><p class="hold">PAYMENT STATUS UNCHANGED · POINTER LOCKED · PRODUCTION LOCKED</p></section></main><script defer src="/assets/js/wn-unified-91.js?v=2242" data-wn-mode="admin"></script><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script></body></html>
