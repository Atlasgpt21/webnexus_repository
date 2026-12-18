<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/revolut-sandbox-client.php';
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
$results = null;
if (empty($_SESSION['wn_r2d_compare_csrf'])) $_SESSION['wn_r2d_compare_csrf'] = bin2hex(random_bytes(32));
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals((string)$_SESSION['wn_r2d_compare_csrf'], (string)($_POST['csrf'] ?? ''))) { http_response_code(403); exit('Invalid CSRF token'); }
    $results = ['active' => ['http'=>null,'ok'=>false], 'candidate'=>['status'=>null,'result'=>'HOLD'], 'conclusion'=>'UNDETERMINED'];
    try {
        $q = $pdo->prepare('SELECT provider_order_id FROM wn_revolut_sandbox_payment_attempts WHERE id = ? LIMIT 1');
        $q->execute([1]);
        $id = $q->fetchColumn();
        if (!is_string($id) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i', $id)) {
            $results['conclusion'] = 'Attempt #1 has no valid saved provider order UUID.';
        } else {
            $a = WnRevolutSandboxClient::retrieveSandboxOrder($id);
            $c = WnRevolutSandboxClient::compareCandidateAccess($id);
            $results['active'] = ['http'=>$a['http'] ?? null,'ok'=>($a['ok'] ?? false) === true];
            $results['candidate'] = ['status'=>$c['status'] ?? null,'result'=>$c['result'] ?? 'HOLD'];
            if ($results['active']['ok'] && $results['candidate']['result']==='ORDER ACCESS VERIFIED') $results['conclusion']='BOTH KEYS CAN RETRIEVE THE SAVED ORDER';
            elseif ($results['active']['ok'] && ($c['status']??null)===404) $results['conclusion']='ACTIVE KEY CAN READ ORDER; CANDIDATE RETURNS 404';
            elseif (($a['http']??null)===404 && ($c['status']??null)===404) $results['conclusion']='BOTH KEYS RETURN 404; SAVED ORDER MAY BE STALE OR INACCESSIBLE';
            else $results['conclusion']='INCONCLUSIVE — DO NOT CHANGE KEYS';
        }
    } catch (Throwable $ex) { $results['conclusion']='Database or provider check failed; no changes made.'; }
}
function wn_cmp_escape(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>R2D Sandbox Order Comparison</title><style>body{font:16px system-ui;background:#081526;color:#eaf2ff;margin:0;padding:40px 16px}.wrap{max-width:780px;margin:auto}.panel{background:#10243a;border:1px solid #28435d;border-radius:14px;padding:24px;margin-top:20px}button{background:#1689c8;color:white;border:0;border-radius:8px;padding:12px 18px;cursor:pointer}table{border-collapse:collapse;width:100%}td,th{padding:12px;border-bottom:1px solid #35516b;text-align:left}.note{color:#a7c0d6}strong{color:#f5ca63}</style><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><a href="revolut-payments.php" style="color:#70caff">← Revolut payments</a><h1>R2D — Sandbox order access comparison</h1><div class="panel"><p class="note">READ ONLY. Checks the saved provider order from attempt #1 using Active and Candidate Sandbox keys. No credentials, order IDs or provider response bodies are displayed. No database writes, webhook creation, payment, or domain registration.</p><form method="post"><input type="hidden" name="csrf" value="<?=wn_cmp_escape($_SESSION['wn_r2d_compare_csrf'])?>"><button type="submit">Compare both keys (GET only)</button></form></div><?php if ($results !== null): ?><div class="panel"><h2>Results</h2><table><tr><th>Credential</th><th>HTTP status</th><th>Outcome</th></tr><tr><td>Active Sandbox</td><td><?=wn_cmp_escape((string)($results['active']['http'] ?? '—'))?></td><td><?=($results['active']['ok'] ?? false)?'ORDER VERIFIED':'NOT VERIFIED'?></td></tr><tr><td>Candidate Sandbox</td><td><?=wn_cmp_escape((string)($results['candidate']['status'] ?? '—'))?></td><td><?=wn_cmp_escape((string)($results['candidate']['result'] ?? 'HOLD'))?></td></tr></table><p><strong><?=wn_cmp_escape($results['conclusion'])?></strong></p></div><?php endif; ?><p class="note">Production locked. Delete this temporary diagnostic after review.</p></main><script defer src="/assets/js/wn-unified-91.js?v=2242" data-wn-mode="admin"></script><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script></body></html>
