<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/revolut-webhook-verifier.php';
require_once __DIR__.'/../includes/revolut-webhook-receiver-core.php';
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
if (empty($_SESSION['wn_r2f_csrf'])) $_SESSION['wn_r2f_csrf']=bin2hex(random_bytes(32));
$result=null;
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (($_POST['action']??'')!=='preflight' || !is_string($_POST['csrf']??null) || !hash_equals((string)$_SESSION['wn_r2f_csrf'],$_POST['csrf'])) { http_response_code(403); exit('Invalid request'); }
    $result=WnRevolutWebhookVerifier::localSelfTest();
}
function r2f_e(string $v): string { return htmlspecialchars($v, ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
$configured=WnRevolutWebhookVerifier::configured();
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>R2F · Webhook Security Preflight</title><style>
:root{color-scheme:dark}*{box-sizing:border-box}body{margin:0;padding:42px 18px;background:#071525;color:#e8f2ff;font:15px system-ui,sans-serif}.wrap{max-width:850px;margin:auto}a{color:#7ad1ff}.panel{background:#10263b;border:1px solid #29485f;border-radius:15px;padding:24px;margin:18px 0}.note{color:#b1c6d9;line-height:1.6}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(175px,1fr));gap:10px}.metric{background:#0c2032;padding:16px;border:1px solid #24445a;border-radius:10px}.metric small{display:block;color:#a8bfd2;font-size:11px;margin-bottom:8px}.metric strong{font-size:17px}.warn{color:#ffd27b}.ok{color:#92ebc4}button{border:0;border-radius:9px;background:#1689c8;color:#fff;padding:12px 18px;font-weight:650;cursor:pointer}h1{font-size:27px}h2{font-size:19px}code{overflow-wrap:anywhere}
</style><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><a href="revolut-payments.php">← Revolut payments</a><h1>R2F — Sandbox Webhook Security Preflight</h1>
<section class="panel"><p class="note">Ασφαλής τοπικός έλεγχος: εξετάζει εάν έχει ρυθμιστεί το ανεξάρτητο webhook signing secret και δοκιμάζει HMAC-SHA256 με συνθετικό μήνυμα. Δεν εκθέτει ή καταγράφει μυστικά, δεν καλεί τη Revolut και δεν δημιουργεί δημόσιο endpoint.</p><form method="post"><input type="hidden" name="action" value="preflight"><input type="hidden" name="csrf" value="<?=r2f_e((string)$_SESSION['wn_r2f_csrf'])?>"><button type="submit">Run local signature preflight</button></form></section>
<section class="panel"><h2>Readiness</h2><div class="grid"><div class="metric"><small>SIGNING SECRET</small><strong class="<?=$configured?'ok':'warn'?>"><?=$configured?'CONFIGURED':'NOT CONFIGURED'?></strong></div><div class="metric"><small>LOCAL HMAC TEST</small><strong class="<?=($result['ok']??false)?'ok':'warn'?>"><?=$result===null?'NOT RUN':(($result['ok']??false)?'PASS':'FAIL')?></strong></div><div class="metric"><small>PUBLIC RECEIVER</small><strong class="warn">NOT ENABLED</strong></div><div class="metric"><small>WEBHOOK REGISTRATION</small><strong class="warn">NOT STARTED</strong></div></div>
<?php if ($result!==null):?><p class="note"><strong>Test:</strong> <?=r2f_e((string)$result['message'])?></p><?php endif; ?>
<p class="note">Αν το signing secret δεν έχει ρυθμιστεί, δεν χρησιμοποιούμε το Merchant API key στη θέση του. Το signing secret αποκτάται από τη διαχείριση του webhook, όταν επιτραπεί η καταχώρισή του.</p><p class="warn">NO PROVIDER WRITES · NO DATABASE WRITES · NO WEBHOOK ENDPOINT · NO PAYMENTS · NO DOMAIN REGISTRATION · PRODUCTION LOCKED</p></section>
<p class="note">Προσωρινή σελίδα admin: διαγράψτε το αρχείο μετά τον έλεγχο. Η επιτυχία τοπικού HMAC test δεν αποδεικνύει παραλαβή πραγματικού webhook.</p></main><script defer src="/assets/js/wn-unified-91.js?v=2242" data-wn-mode="admin"></script><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script></body></html>
