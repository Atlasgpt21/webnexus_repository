<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/revolut-sandbox-webhook-secret.php';
require_once __DIR__.'/../includes/revolut-webhook-verifier.php';
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
$secret = WnSandboxWebhookSecret::read();
$enabled = getenv('WN_REVOLUT_SANDBOX_WEBHOOK_RECEIVER_ENABLED') === '1';
$table = false;
try { $q=$pdo->query("SHOW TABLES LIKE 'wn_revolut_webhook_events'"); $table=$q->fetchColumn()!==false; } catch(Throwable $ignored) {}
$local = WnRevolutWebhookVerifier::localSelfTest();
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = (string)($_SERVER['HTTP_HOST'] ?? '');
$hostValid = (bool)preg_match('/^[a-z0-9.-]+(?::[0-9]{1,5})?$/iD', $host);
$endpoint = $hostValid && $scheme==='https' ? 'https://'.$host.'/api/v1/revolut/sandbox-webhook.php' : '/api/v1/revolut/sandbox-webhook.php';
$endpointFile = is_file(__DIR__.'/../api/v1/revolut/sandbox-webhook.php');
function r2g_e(string $s): string { return htmlspecialchars($s, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · R2G readiness</title><style>:root{color-scheme:dark}body{margin:0;padding:38px 16px;background:#071525;color:#eaf3ff;font:15px system-ui}.wrap{max-width:860px;margin:auto}a{color:#79cfff}.panel{background:#10263b;border:1px solid #31516b;border-radius:14px;padding:24px;margin:18px 0}h1{font-size:26px}h2{font-size:19px}table{width:100%;border-collapse:collapse}td{padding:12px 8px;border-bottom:1px solid #31516b}td:last-child{text-align:right;font-weight:700}.ok{color:#89e9c5}.warn{color:#ffd17d}p,li{line-height:1.65;color:#bbcee0}code{overflow-wrap:anywhere;color:#b3e8ff}.small{font-size:13px}</style><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><a href="revolut-payments.php">← Revolut payments</a><h1>R2G.1 — Sandbox Webhook Deployment Gate</h1><section class="panel"><h2>Εγκατάσταση και ασφάλεια</h2><table>
<tr><td>Active Sandbox signing secret</td><td class="<?= $secret!==null?'ok':'warn' ?>"><?= $secret!==null?'CONFIGURED':'NOT CONFIGURED' ?></td></tr>
<tr><td>Offline HMAC implementation self-test</td><td class="<?=($local['ok']??false)?'ok':'warn'?>"><?=($local['ok']??false)?'PASS':'FAIL'?></td></tr>
<tr><td>Webhook audit table</td><td class="<?= $table?'ok':'warn' ?>"><?= $table?'PRESENT':'MISSING' ?></td></tr>
<tr><td>Receiver PHP file</td><td class="<?= $endpointFile?'ok':'warn' ?>"><?= $endpointFile?'PRESENT':'MISSING' ?></td></tr>
<tr><td>Receiver switch</td><td class="<?= !$enabled?'ok':'warn' ?>"><?= $enabled?'ENABLED — REVIEW REQUIRED':'DISABLED (SAFE)' ?></td></tr>
<tr><td>Payment settlement / Pointer provisioning</td><td class="ok">NOT ENABLED BY THIS PACKAGE</td></tr></table></section>
<section class="panel"><h2>Receiver address</h2><p>Actual route from installed package:</p><p><code><?=r2g_e($endpoint)?></code></p><p class="warn">The earlier displayed path <code>/portal/api/revolut/sandbox-webhook.php</code> was incorrect. Do not register that path.</p><p>While the receiver switch is disabled, a valid JSON POST returns HTTP 503. This is intentional; Revolut webhook delivery cannot be tested successfully until the signing secret has been stored and the receiver has been explicitly enabled.</p></section>
<section class="panel"><h2>Next controlled action</h2><p>1. Confirm the correct HTTPS URL and the receiver file are reachable on the deployed host. 2. Prepare a deliberate Sandbox-only webhook creation operation with explicit approval. 3. Store the resulting signing secret only in <code>webnexus_private/revolut/sandbox-webhook-secret.php</code> outside the web root. 4. Enable the receiver only after verifying signature handling and storage; then test actual event delivery. No credentials should be sent in chat.</p><p class="small">This page makes no Revolut requests, database changes, webhook registrations, charges or domain registrations. A local self-test does not prove that Revolut delivery works.</p></section></main><script defer src="/assets/js/wn-unified-91.js?v=2242" data-wn-mode="admin"></script><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script></body></html>
