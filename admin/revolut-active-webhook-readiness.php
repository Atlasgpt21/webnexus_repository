<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/revolut-sandbox-client.php';
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
if (empty($_SESSION['wn_r2e_csrf'])) $_SESSION['wn_r2e_csrf'] = bin2hex(random_bytes(32));
$result = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($_POST['action'] ?? '') !== 'active_inventory' ||
        !is_string($_POST['csrf'] ?? null) ||
        !hash_equals((string)$_SESSION['wn_r2e_csrf'], $_POST['csrf'])) {
        http_response_code(403); exit('Invalid request');
    }
    $result = WnRevolutSandboxClient::listActiveWebhooks();
}
function wn_r2e_e(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>R2E — Active Sandbox Webhook Readiness</title><style>
:root{color-scheme:dark}body{margin:0;background:#071525;color:#e8f2ff;font:15px system-ui,sans-serif;padding:38px 16px}.wrap{max-width:850px;margin:auto}a{color:#7ad1ff}.panel{background:#10263b;border:1px solid #29485f;border-radius:15px;padding:24px;margin:18px 0}.note{color:#abc1d5;line-height:1.6}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px}.metric{background:#0c2032;padding:17px;border-radius:10px;border:1px solid #24445a}.metric small{display:block;color:#a8bfd2;font-size:11px;margin-bottom:9px}.metric strong{font-size:18px}.warn{color:#ffd27b}.ok{color:#92ebc4}button{border:0;border-radius:9px;background:#1689c8;color:#fff;padding:12px 18px;font-weight:650;cursor:pointer}button:hover{background:#249cd9}h1{font-size:27px}h2{font-size:19px}
</style><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><a href="revolut-payments.php">← Revolut payments</a><h1>R2E — Active Sandbox Webhook Readiness</h1>
<section class="panel"><p class="note">Admin-only, read-only inventory using the existing Active Sandbox credential. Calls GET /api/webhooks. No provider payloads, URLs, signing secrets, API keys or webhook IDs are displayed or stored.</p><form method="post"><input type="hidden" name="action" value="active_inventory"><input type="hidden" name="csrf" value="<?=wn_r2e_e((string)$_SESSION['wn_r2e_csrf'])?>"><button type="submit">Check Active Sandbox webhooks (GET only)</button></form></section>
<section class="panel"><h2>Readiness</h2><div class="grid"><div class="metric"><small>ACTIVE SANDBOX KEY</small><strong><?=WnRevolutSandboxClient::keyConfigured()?'CONFIGURED':'NOT CONFIGURED'?></strong></div><div class="metric"><small>WEBHOOK READ ACCESS</small><strong class="<?=($result['ok']??false)?'ok':'warn'?>"><?= $result===null?'NOT TESTED':(($result['ok']??false)?'VERIFIED':'NOT VERIFIED') ?></strong></div><div class="metric"><small>WEBHOOK WRITE ACCESS</small><strong class="warn">NOT TESTED</strong></div><div class="metric"><small>PRODUCTION</small><strong class="warn">LOCKED</strong></div></div>
<?php if($result!==null):?><h2>Result</h2><p><strong>HTTP:</strong> <?= $result['status']===null?'—':(int)$result['status'] ?> · <strong>Webhook count:</strong> <?= $result['count']===null?'—':(int)$result['count'] ?></p><p class="note"><?=wn_r2e_e((string)$result['message'])?></p><?php endif; ?>
<p class="warn">NO WEBHOOK CREATE/UPDATE/DELETE · NO DATABASE WRITES · NO PAYMENT ACTIONS · NO DOMAIN REGISTRATION</p></section><p class="note">After review, delete this temporary admin diagnostic file. Do not infer webhook creation permissions from a successful GET.</p></main><script defer src="/assets/js/wn-unified-91.js?v=2242" data-wn-mode="admin"></script><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script></body></html>
