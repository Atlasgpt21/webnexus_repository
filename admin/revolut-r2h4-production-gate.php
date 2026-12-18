<?php
declare(strict_types=1);
/** R2H.4: SELECT-only production settlement readiness. Never settles, calls Revolut or provisions. */
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
function r2h4e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
$checks=[];
function r2h4check(array &$checks,string $name,bool $ok,string $detail): void { $checks[]=[$name,$ok,$detail]; }
try {
    $stmt=$pdo->query("SELECT mode, enabled FROM payment_gateways WHERE gateway='revolut' LIMIT 1");
    $gateway=$stmt->fetch(PDO::FETCH_ASSOC);
    r2h4check($checks,'Revolut live gateway locked', !$gateway || $gateway['mode']!=='live' || (int)$gateway['enabled']===0,
        $gateway ? 'Configured mode: '.$gateway['mode'].'; enabled: '.((int)$gateway['enabled']?'yes':'no') : 'Gateway configuration missing');
    $stmt=$pdo->query("SELECT COUNT(*) FROM wn_revolut_sandbox_settlement_ledger");
    $count=(int)$stmt->fetchColumn();
    r2h4check($checks,'Sandbox evidence isolated',true,'Sandbox ledger records: '.$count.' (never production settlement)');
    $stmt=$pdo->query("SELECT COUNT(*) FROM payments WHERE gateway='revolut' AND mode='live' AND status='paid'");
    $live=(int)$stmt->fetchColumn();
    r2h4check($checks,'Existing live paid records reviewed', $live===0, 'Existing live paid Revolut records: '.$live.'; manual review required if nonzero');
    $stmt=$pdo->query("SELECT COUNT(*) FROM orders WHERE payment_status='paid' AND provisioning_status NOT IN ('not_started','')");
    $active=(int)$stmt->fetchColumn();
    r2h4check($checks,'Paid/provisioning coupling reviewed',false,'Existing paid orders with downstream provisioning state: '.$active.'; paid status is not a safe Sandbox target');
    $stmt=$pdo->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='payments' AND non_unique=0 AND index_name<>'PRIMARY' AND column_name IN ('gateway_reference','mode','gateway')");
    $unique=(int)$stmt->fetchColumn();
    r2h4check($checks,'Production transaction uniqueness',false,'Existing relevant unique index columns: '.$unique.'; no verified composite provider/environment identity');
    r2h4check($checks,'Production settlement implementation',false,'Not installed. Requires independent production credentials, verified completed provider order, atomic order/payment locks, idempotency, and audit');
    r2h4check($checks,'Provisioning authorization',false,'Not installed. Must be a separate explicit authorization gate after live payment settlement');
} catch(Throwable $e) {
    error_log('R2H4 readiness: '.$e->getMessage());
    r2h4check($checks,'Database inspection',false,'HOLD: cannot read all required schema/tables; see server error log');
}
$holds=count(array_filter($checks,static fn($r)=>!$r[1]));
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus R2H.4</title><style>body{margin:0;padding:30px 16px;background:#081523;color:#edf6ff;font:15px system-ui}main{max-width:1050px;margin:auto}a{color:#8cdaff}.panel{background:#12283c;border:1px solid #34536c;border-radius:15px;padding:22px;margin:18px 0}table{width:100%;border-collapse:collapse}th,td{padding:12px 9px;text-align:left;border-bottom:1px solid #35516a}th{color:#b6d2e6}.pass{color:#8ef0bb}.hold{color:#ffd28c}.muted{color:#b8cad8}@media(max-width:700px){.scroll{overflow:auto}table{min-width:650px}}</style><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main><a href="revolut-r2h3-transition-preflight.php">← R2H.3 Preflight</a><h1>R2H.4 — Production Settlement Readiness</h1><p class="muted">Read-only inspection. No provider API call, no payment status update, no SQL writes, no Pointer execution.</p><section class="panel"><h2 class="hold">PRODUCTION SETTLEMENT: NOT ENABLED</h2><p><?= $holds ?> readiness gates require attention. A PASS on isolation is not authorization to charge or provision.</p><div class="scroll"><table><thead><tr><th>Gate</th><th>Status</th><th>Evidence</th></tr></thead><tbody><?php foreach($checks as $c): ?><tr><td><?=r2h4e($c[0])?></td><td class="<?=$c[1]?'pass':'hold'?>"><?=$c[1]?'PASS':'HOLD'?></td><td><?=r2h4e($c[2])?></td></tr><?php endforeach;?></tbody></table></div></section><section class="panel"><h2>Next engineering requirement</h2><p>Implement a dedicated production payment transaction identity and immutable audit, then a disabled-by-default settlement service with provider verification, atomic row locking, repeat-call and race-condition tests. Only afterward consider explicit activation. Sandbox ledger must never set <code>orders.payment_status = 'paid'</code>.</p><p class="hold">PAYMENT STATUS UNCHANGED · POINTER LOCKED · PRODUCTION LOCKED</p></section></main><script defer src="/assets/js/wn-unified-91.js?v=2242" data-wn-mode="admin"></script><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script></body></html>
