<?php
declare(strict_types=1);
/** R2G.3: admin-controlled Sandbox audit-only receiver enablement. */
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/revolut-sandbox-receiver-switch.php';
require_once __DIR__.'/../includes/revolut-sandbox-webhook-secret.php';
require_once __DIR__.'/../includes/revolut-webhook-verifier.php';
require_once __DIR__.'/../includes/revolut-webhook-receiver-core.php';
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
if (empty($_SESSION['wn_r2g3_csrf'])) $_SESSION['wn_r2g3_csrf']=bin2hex(random_bytes(32));
$csrf=$_SESSION['wn_r2g3_csrf'];
$secret=WnSandboxWebhookSecret::read();
$secretOk=$secret!==null;
$selftest=$secretOk?WnRevolutWebhookVerifier::localSelfTest():['ok'=>false];
$hmacOk=($selftest['ok']??false)===true;
$envelopeOk=false;
if ($secretOk) {
    $body='{"event":"ORDER_COMPLETED","order_id":"00000000-0000-4000-8000-000000000001"}';
    $ts=(string)((int)floor(microtime(true)*1000));
    $sig='v1='.hash_hmac('sha256','v1.'.$ts.'.'.$body,$secret);
    $a=WnRevolutWebhookReceiverCore::inspect($body,['revolut-request-timestamp'=>$ts,'revolut-signature'=>$sig],[$secret]);
    $b=WnRevolutWebhookReceiverCore::inspect($body.' ',['revolut-request-timestamp'=>$ts,'revolut-signature'=>$sig],[$secret]);
    $envelopeOk=($a['ok']??false)===true && ($b['ok']??false)===false;
}
$tableOk=false;
try {
    $st=$pdo->query('SHOW COLUMNS FROM wn_revolut_webhook_events');
    $cols=$st->fetchAll(PDO::FETCH_COLUMN);
    $tableOk=count(array_diff(['id','environment','event_fingerprint','event_type','provider_order_id','processing_status'],$cols))===0;
    // Confirm unique duplicate barrier, not just the table's existence.
    if ($tableOk) {
        $st=$pdo->query('SHOW INDEX FROM wn_revolut_webhook_events');
        $groups=[];
        foreach($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ((int)$r['Non_unique']!==0) continue;
            $groups[$r['Key_name']][(int)$r['Seq_in_index']]=(string)$r['Column_name'];
        }
        $unique=false;
        foreach($groups as $g) { ksort($g); if (array_values($g)===['environment','event_fingerprint']) $unique=true; }
        $tableOk=$unique;
    }
} catch(Throwable $e) { $tableOk=false; }
$receiver=realpath(__DIR__.'/../api/v1/revolut/sandbox-webhook.php');
$receiverOk=$receiver!==false && is_readable($receiver);
$dir=WnRevolutSandboxReceiverSwitch::privateDir();
$privateOk=$dir!==null && is_writable($dir);
$ready=$secretOk && $hmacOk && $envelopeOk && $tableOk && $receiverOk && $privateOk;
$enabled=WnRevolutSandboxReceiverSwitch::enabled();
$message=null;
if (($_SERVER['REQUEST_METHOD']??'')==='POST') {
    if (!hash_equals($csrf,(string)($_POST['csrf']??''))) { http_response_code(403); exit('Invalid CSRF'); }
    unset($_SESSION['wn_r2g3_csrf']);
    $action=(string)($_POST['action']??'');
    if ($action==='disable') $message=WnRevolutSandboxReceiverSwitch::setEnabled(false)?'Receiver DISABLED.':'HOLD: Unable to disable. Check environment override and permissions.';
    elseif ($action==='enable' && $ready && ($_POST['approval']??'')==='SANDBOX_AUDIT_ONLY') $message=WnRevolutSandboxReceiverSwitch::setEnabled(true)?'Receiver ENABLED for Sandbox verified audit only.':'HOLD: Could not write private switch.';
    else $message='HOLD: Prerequisites or explicit approval missing.';
    $enabled=WnRevolutSandboxReceiverSwitch::enabled();
    $_SESSION['wn_r2g3_csrf']=bin2hex(random_bytes(32));
    $csrf=$_SESSION['wn_r2g3_csrf'];
}
function wn_r2g3_e(string $v):string {return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus R2G.3</title><style>body{font:16px system-ui;background:#0a1728;color:#eaf4ff;margin:0;padding:30px 15px}.wrap{max-width:820px;margin:auto}.card{background:#142b41;border:1px solid #38536b;padding:24px;border-radius:16px;margin-top:20px}a{color:#8dd5ff}table{width:100%;border-collapse:collapse}td{padding:11px 4px;border-bottom:1px solid #375169}td:last-child{text-align:right;font-weight:700}.ok{color:#8ae2b8}.bad{color:#ffcb86}button{padding:13px 18px;background:#1594c2;border:0;border-radius:10px;color:white;font-weight:bold;cursor:pointer}button:disabled{opacity:.45}p{line-height:1.6}</style><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><a href="revolut-payments.php">← Revolut payments</a><h1>R2G.3 — Sandbox Webhook Receiver</h1><div class="card"><h2>Preflight</h2><table><?php foreach(['Private signing secret'=>$secretOk,'HMAC valid / tamper rejected'=>$hmacOk,'Envelope signature / tamper test'=>$envelopeOk,'Audit schema + unique index'=>$tableOk,'Receiver file'=>$receiverOk,'Private switch directory'=>$privateOk] as $label=>$ok): ?><tr><td><?=wn_r2g3_e($label)?></td><td class="<?=$ok?'ok':'bad'?>"><?=$ok?'PASS':'FAIL'?></td></tr><?php endforeach; ?><tr><td>Receiver switch</td><td class="<?=$enabled?'ok':'bad'?>"><?=$enabled?'ENABLED':'DISABLED'?></td></tr><tr><td>Payment settlement / Pointer</td><td class="ok">LOCKED — audit only</td></tr></table><?php if($message!==null):?><p><strong><?=wn_r2g3_e($message)?></strong></p><?php endif;?><p>Target: <code>https://portal.webnexus.gr/api/v1/revolut/sandbox-webhook.php</code></p></div><div class="card"><h2>Controlled activation</h2><p>Enable only after all preflight checks PASS. This receives signed Sandbox events and writes audit rows; it cannot settle payments or register domains.</p><form method="post"><input type="hidden" name="csrf" value="<?=wn_r2g3_e($csrf)?>"><label><input type="checkbox" name="approval" value="SANDBOX_AUDIT_ONLY" required> Εγκρίνω μόνο Sandbox audit intake.</label><p><button type="submit" name="action" value="enable" <?=(!$ready||$enabled)?'disabled':''?>>Enable Sandbox receiver</button></p></form><form method="post"><input type="hidden" name="csrf" value="<?=wn_r2g3_e($csrf)?>"><button type="submit" name="action" value="disable">Disable receiver</button></form></div></main><script defer src="/assets/js/wn-unified-91.js?v=2242" data-wn-mode="admin"></script><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script></body></html>
