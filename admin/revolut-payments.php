<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
require_once __DIR__.'/../includes/revolut-sandbox-client.php';
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
$probeResult = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'sandbox_probe') {
    $submitted = (string)($_POST['csrf'] ?? '');
    $expected = (string)($_SESSION['wn_revolut_probe_csrf'] ?? '');
    if ($expected === '' || !hash_equals($expected, $submitted)) { http_response_code(403); exit('Invalid CSRF token'); }
    $probeResult = WnRevolutSandboxClient::probe();
}
if (empty($_SESSION['wn_revolut_probe_csrf'])) $_SESSION['wn_revolut_probe_csrf'] = bin2hex(random_bytes(24));
$ready = false; $intents = []; $events = []; $error = '';
try {
    $pdo->query('SELECT id FROM wn_revolut_payment_intents LIMIT 1');
    $pdo->query('SELECT id FROM wn_revolut_webhook_events LIMIT 1');
    $ready = true;
    $intents = $pdo->query('SELECT id,order_id,environment,merchant_reference,amount_minor,currency,status,created_at FROM wn_revolut_payment_intents ORDER BY id DESC LIMIT 20')->fetchAll();
    $events = $pdo->query('SELECT id,environment,event_type,processing_status,received_at FROM wn_revolut_webhook_events ORDER BY id DESC LIMIT 10')->fetchAll();
} catch (Throwable $ex) { $error = 'Database migration not yet installed, or tables unavailable.'; }

// Stage 3D: explicit, CSRF-protected, Sandbox-only POST. DB reservation occurs before provider call.
$wnDResult = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'sandbox_create_3d') {
    $expected=(string)($_SESSION['wn_revolut_3d_csrf']??'');
    if ($expected==='' || !hash_equals($expected,(string)($_POST['csrf']??''))) { http_response_code(403); exit('Invalid CSRF token'); }
    $orderId=filter_var($_POST['order_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $wnDResult='HOLD: order is not eligible.';
    if ($orderId && $ready && WnRevolutSandboxClient::keyConfigured()) {
        try {
            $pdo->beginTransaction();
            $q=$pdo->prepare('SELECT id,status,payment_status,total FROM orders WHERE id=? FOR UPDATE');$q->execute([$orderId]);$order=$q->fetch(PDO::FETCH_ASSOC);
            if (!$order || $order['status']!=='pending_payment' || $order['payment_status']!=='unpaid' || !preg_match('/^\d{1,8}\.\d{2}$/',(string)$order['total'])) throw new RuntimeException('Order status or amount invalid.');
            $q=$pdo->prepare('SELECT quantity,unit_gross FROM order_items WHERE order_id=?');$q->execute([$orderId]);$items=$q->fetchAll(PDO::FETCH_ASSOC);
            if (!$items) throw new RuntimeException('Missing order items.');
            $sum=0;foreach($items as $item){if (!preg_match('/^\d{1,8}\.\d{2}$/',(string)$item['unit_gross']) || (int)$item['quantity']<1) throw new RuntimeException('Invalid item.');$sum+=(int)round((float)$item['unit_gross']*100)*(int)$item['quantity'];}
            $minor=(int)round((float)$order['total']*100);
            if ($minor<1 || $minor>100000000 || $sum!==$minor) throw new RuntimeException('Amount mismatch.');
            $q=$pdo->prepare('SELECT id FROM wn_revolut_sandbox_payment_attempts WHERE webnexus_order_id=? LIMIT 1');$q->execute([$orderId]);if ($q->fetch()) throw new RuntimeException('Existing attempt: reconciliation required.');
            $reference='wn-sbx-'.$orderId.'-'.bin2hex(random_bytes(12));
            $fingerprint=hash('sha256',$reference.'|'.$minor.'|EUR');
            $q=$pdo->prepare("INSERT INTO wn_revolut_sandbox_payment_attempts (webnexus_order_id,attempt_reference,amount_minor,currency,state,request_fingerprint) VALUES (?,?,?,'EUR','requesting',?)");
            $q->execute([$orderId,$reference,$minor,$fingerprint]);$attemptId=(int)$pdo->lastInsertId();$pdo->commit();
            $result=WnRevolutSandboxClient::createSandboxOrder($minor,$reference,$orderId);
            $state=$result['ok']?'provider_pending':($result['uncertain']?'requires_reconciliation':'provider_rejected');
            $q=$pdo->prepare('UPDATE wn_revolut_sandbox_payment_attempts SET state=?,provider_order_id=?,last_http_status=?,last_error_code=?,updated_at=NOW() WHERE id=? AND state=\'requesting\'');
            $q->execute([$state,$result['id'],$result['status'],$result['ok']?null:($result['uncertain']?'UNKNOWN_REMOTE_OUTCOME':'PROVIDER_REJECTED'),$attemptId]);
            $wnDResult=($result['ok']?'CREATED':'HOLD').' · Attempt #'.$attemptId.' · '.($result['id']??'No verified provider ID').' · '.$result['message'];
        } catch (Throwable $ex) {if($pdo->inTransaction())$pdo->rollBack();$wnDResult='HOLD: '.($ex instanceof PDOException?'Database constraint or transaction failed.':$ex->getMessage());}
    }
}
if (empty($_SESSION['wn_revolut_3d_csrf'])) $_SESSION['wn_revolut_3d_csrf']=bin2hex(random_bytes(24));
// Stage 3E: administrator-triggered, read-only reconciliation. No local or provider writes.
$wnEResult=null;
if ($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='sandbox_reconcile_3e') {
    $csrf=(string)($_SESSION['wn_revolut_3d_csrf']??'');
    if ($csrf==='' || !hash_equals($csrf,(string)($_POST['csrf']??''))) {http_response_code(403);exit('Invalid CSRF token.');}
    $wnEId=filter_var($_POST['attempt_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!$wnEId) $wnEResult=['ok'=>false,'message'=>'Invalid attempt ID.'];
    else {
        try {
            $q=$pdo->prepare('SELECT id,webnexus_order_id,attempt_reference,amount_minor,currency,state,provider_order_id FROM wn_revolut_sandbox_payment_attempts WHERE id=? LIMIT 1');
            $q->execute([$wnEId]); $attempt=$q->fetch(PDO::FETCH_ASSOC);
            if (!$attempt || !is_string($attempt['provider_order_id']) || $attempt['provider_order_id']==='') throw new RuntimeException('No saved provider order ID; manual investigation required.');
            $remote=WnRevolutSandboxClient::retrieveSandboxOrder($attempt['provider_order_id']);
            if (!$remote['ok']) $wnEResult=['ok'=>false,'message'=>$remote['message'],'http'=>$remote['http']??null];
            else {
                $amountMatch=((int)$attempt['amount_minor']===$remote['amount']);
                $currencyMatch=((string)$attempt['currency']===$remote['currency']);
                $referenceMatch=($remote['reference']!==null && hash_equals((string)$attempt['attempt_reference'],$remote['reference']));
                $wnEResult=['ok'=>($amountMatch&&$currencyMatch&&$referenceMatch),'http'=>$remote['http'],'attempt_id'=>(int)$attempt['id'],'order_id'=>(int)$attempt['webnexus_order_id'],'provider_id'=>$remote['id'],'provider_state'=>$remote['state'],'amount_minor'=>$remote['amount'],'currency'=>$remote['currency'],'amount_match'=>$amountMatch,'currency_match'=>$currencyMatch,'reference_match'=>$referenceMatch,'reference_available'=>$remote['reference']!==null,'message'=>($amountMatch&&$currencyMatch&&$referenceMatch)?'MATCH — Provider order verified. No payment settlement inferred.':'HOLD — One or more provider fields do not match, or metadata reference is unavailable.'];
            }
        } catch (Throwable $ex) {$wnEResult=['ok'=>false,'message'=>'Reconciliation unavailable. Check the stored attempt and server logs.'];}
    }
}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Revolut Payments | WebNexus</title><link rel="stylesheet" href="/assets/css/webnexus-v2.css"><style>body{background:#07111f;color:#e7f1ff}.wn-wrap{max-width:1150px;margin:55px auto;padding:20px}.wn-panel{border:1px solid #19354c;border-radius:16px;background:#0b1c2c;padding:24px;margin:16px 0}.wn-kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:12px}.wn-kpis div{background:#10283a;border:1px solid #20435a;padding:18px;border-radius:12px}.wn-kpis small{display:block;color:#87b6d0;margin-bottom:8px}.wn-kpis strong{font-size:19px}.wn-note{color:#a4bed0}.wn-hold{color:#ffd66e}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:11px;border-bottom:1px solid #254057;font-size:13px}a{color:#89d7ff}.wn-scroll{overflow:auto}</style><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wn-wrap"><p><a href="/admin/payments.php">← Payments</a></p><p style="color:#6bcaff;font-size:12px;letter-spacing:2px">WEBNEXUS · REVOLUT PAYMENTS · STAGE 3F WEBHOOK SAFETY FOUNDATION</p><h1>Sandbox Payment Lifecycle — Order Mapping</h1><p class="wn-note">Safe foundation for Revolut Merchant payments. An administrator can explicitly create a Sandbox order. No live charges, bank transfers, or webhook settlement are enabled.</p><div class="wn-kpis"><div><small>DATABASE</small><strong><?= $ready?'READY':'MIGRATION REQUIRED' ?></strong></div><div><small>ENVIRONMENT</small><strong>SANDBOX ONLY</strong></div><div><small>LIVE PAYMENTS</small><strong class="wn-hold">LOCKED</strong></div><div><small>MERCHANT APPROVAL</small><strong class="wn-hold">PENDING / MANUAL</strong></div></div><section class="wn-panel"><h2>Safety gates</h2><p class="wn-note">Only administrator-triggered Sandbox diagnostics and a separately authorized Sandbox create-order action are permitted. No credentials are stored in the database. No webhook processing or order-state changes. A payment must never be marked completed solely by a browser redirect.</p><p class="wn-hold">PRODUCTION CHARGES LOCKED · BANK TRANSFERS LOCKED · AUTO-PROVISIONING LOCKED</p></section><?php if(!$ready):?><section class="wn-panel"><h2>Installation needed</h2><p><?=e($error)?></p><p>Import <code>migrations/revolut-stage1.sql</code> once through phpMyAdmin, then reload.</p></section><?php else:?><section class="wn-panel"><h2>Revolut payment intents</h2><div class="wn-scroll"><table><thead><tr><th>ID</th><th>Order</th><th>Environment</th><th>Reference</th><th>Amount</th><th>Status</th><th>Created</th></tr></thead><tbody><?php foreach($intents as $row):?><tr><td><?= (int)$row['id'] ?></td><td><?= (int)$row['order_id'] ?></td><td><?=e($row['environment'])?></td><td><?=e($row['merchant_reference'])?></td><td><?=number_format(((int)$row['amount_minor'])/100,2)?> <?=e($row['currency'])?></td><td><?=e($row['status'])?></td><td><?=e($row['created_at'])?></td></tr><?php endforeach;?><?php if(!$intents):?><tr><td colspan="7">No payment intents yet — expected for Stage 1.</td></tr><?php endif;?></tbody></table></div></section><section class="wn-panel"><h2>Webhook audit log</h2><div class="wn-scroll"><table><thead><tr><th>ID</th><th>Environment</th><th>Event</th><th>Status</th><th>Received</th></tr></thead><tbody><?php foreach($events as $row):?><tr><td><?=(int)$row['id']?></td><td><?=e($row['environment'])?></td><td><?=e($row['event_type'])?></td><td><?=e($row['processing_status'])?></td><td><?=e($row['received_at'])?></td></tr><?php endforeach;?><?php if(!$events):?><tr><td colspan="5">No webhook events — expected for Stage 1.</td></tr><?php endif;?></tbody></table></div></section><?php endif;?><section class="wn-panel"><h2>Sandbox connection diagnostic</h2><p class="wn-note">Fixed host: <code>https://sandbox-merchant.revolut.com</code>. Method: <code>GET</code>. Endpoint: <code>/api/orders?limit=1</code>. API version: <code>2026-08-17</code>. Response body is discarded; no customer or order data is displayed or stored.</p><p>Sandbox key: <strong><?=WnRevolutSandboxClient::keyConfigured()?'CONFIGURED (server only)':'NOT CONFIGURED'?></strong></p><p class="wn-note">Configure <code>WN_REVOLUT_SANDBOX_SECRET_KEY</code> as a server environment variable, or use <code>webnexus_private/revolut/sandbox-secret.php</code> outside <code>public_html</code>. Never enter secrets in this page, a URL, a database field, or a screenshot.</p><form method="post"><input type="hidden" name="action" value="sandbox_probe"><input type="hidden" name="csrf" value="<?=e($_SESSION['wn_revolut_probe_csrf'])?>"><button type="submit" style="padding:12px 18px;background:#1684b9;color:#fff;border:0;border-radius:9px;cursor:pointer">Run read-only Sandbox connection test</button></form><?php if($probeResult!==null):?><p style="color:<?=$probeResult['ok']?'#8ce6bb':'#ffd66e'?>"><strong><?= $probeResult['ok']?'CONNECTED':'NOT CONNECTED' ?></strong> · HTTP <?= $probeResult['status']===null?'—':(int)$probeResult['status'] ?> · <?=e($probeResult['message'])?></p><?php endif;?><p class="wn-hold">SANDBOX CREATE REQUIRES EXPLICIT ADMIN ACTION · NO CHARGE · NO WEBHOOK WRITES · PRODUCTION LOCKED</p></section><section class="wn-panel"><h2>Next verification</h2><p class="wn-note">Confirm migration and layout. Next stage: controlled Sandbox order creation and verified webhook handling, after connectivity and Merchant account approval checks. Business API for bank deposits is a separate integration.</p></section><?php
$stage3Ready = false;
try { $pdo->query('SELECT id FROM wn_revolut_sandbox_payment_attempts LIMIT 1'); $stage3Ready = true; } catch (Throwable $ignored) {}
?>
<section class="wn-panel"><p style="color:#6bcaff;font-size:12px;letter-spacing:2px">STAGE 3A · CONTROLLED FOUNDATION</p><h2>Sandbox payment lifecycle readiness</h2><div class="wn-kpis"><div><small>SANDBOX API KEY</small><strong><?= WnRevolutSandboxClient::keyConfigured()?'CONFIGURED':'NOT CONFIGURED' ?></strong></div><div><small>STAGE 3 DATABASE</small><strong><?= $stage3Ready?'READY':'MIGRATION REQUIRED' ?></strong></div><div><small>ORDER CREATION</small><strong class="wn-hold">LOCKED</strong></div><div><small>WEBHOOK SETTLEMENT</small><strong class="wn-hold">LOCKED</strong></div></div><p class="wn-note">The first lifecycle step prepares an isolated, auditable attempt record without making a provider request. Checkout URLs, provider IDs and payment success must come from verified Revolut responses, never be fabricated.</p><p class="wn-hold">NO SANDBOX ORDER CREATED · NO PAYMENT CAPTURE · NO ORDER STATUS MUTATION · PRODUCTION LOCKED</p><?php if (!$stage3Ready): ?><p>Install <code>migrations/revolut-stage3a.sql</code> using phpMyAdmin, then refresh.</p><?php else: ?><p class="wn-note">Database migration detected. Next controlled step: validate the WebNexus order model, amount source and provider create-order contract before enabling a manually triggered Sandbox-only operation.</p><?php endif; ?></section>
<?php
// Stage 3B: read-only order eligibility review; never makes provider calls or changes records.
$wnBOrderId = filter_input(INPUT_GET, 'review_order_id', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) ?: 0;
$wnBOrder = null; $wnBItems = []; $wnBReason = ''; $wnBMinor = null;
if ($wnBOrderId > 0 && $stage3Ready) {
    try {
        $wnBS = $pdo->prepare('SELECT id,status,payment_status,provisioning_status,total FROM orders WHERE id=? LIMIT 1');
        $wnBS->execute([$wnBOrderId]); $wnBOrder = $wnBS->fetch(PDO::FETCH_ASSOC) ?: null;
        if (!$wnBOrder) { $wnBReason = 'Order not found.'; }
        else {
            $wnBS = $pdo->prepare('SELECT id,quantity,unit_gross FROM order_items WHERE order_id=? ORDER BY id');
            $wnBS->execute([$wnBOrderId]); $wnBItems = $wnBS->fetchAll(PDO::FETCH_ASSOC);
            $wnBTotal = (string)$wnBOrder['total'];
            if (!preg_match('/^\d{1,8}\.\d{2}$/', $wnBTotal)) $wnBReason = 'Order total must be a positive two-decimal monetary value.';
            elseif (!$wnBItems) $wnBReason = 'Order has no items.';
            elseif ($wnBOrder['status'] !== 'pending_payment' || $wnBOrder['payment_status'] !== 'unpaid') $wnBReason = 'Order must be Pending Payment and Unpaid.';
            else {
                $wnBCents = 0;
                foreach ($wnBItems as $wnBI) {
                    $wnBPrice = (string)$wnBI['unit_gross'];
                    if (!preg_match('/^\d{1,8}\.\d{2}$/', $wnBPrice) || (int)$wnBI['quantity'] < 1) { $wnBReason = 'Invalid order item amount or quantity.'; break; }
                    [$wnBEur,$wnBDec] = explode('.', $wnBPrice);
                    $wnBCents += ((int)$wnBEur*100 + (int)$wnBDec)*(int)$wnBI['quantity'];
                }
                [$wnBEur,$wnBDec] = explode('.', $wnBTotal);
                $wnBMinor = (int)$wnBEur*100 + (int)$wnBDec;
                if ($wnBReason === '' && ($wnBMinor <= 0 || $wnBCents !== $wnBMinor)) $wnBReason = 'Item sum does not match order total, or amount is zero.';
            }
        }
    } catch (Throwable $wnBEx) { $wnBReason = 'Order review unavailable: schema or database query failed.'; }
}
?>
<section class="wn-panel"><p style="color:#6bcaff;font-size:12px;letter-spacing:2px">STAGE 3B · READ-ONLY ORDER MAPPING</p><h2>Controlled Sandbox order preparation</h2>
<p class="wn-note">Source: WebNexus orders.total (VAT included), verified against order_items.quantity × unit_gross. Currency: EUR, as used by the WebNexus order detail. This review is read-only: no Revolut create-order request, no database insert and no order-state mutation.</p>
<form method="get" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center"><label for="wn-review-id">Order ID</label><input id="wn-review-id" name="review_order_id" type="number" min="1" max="2147483647" value="<?= $wnBOrderId ?: '' ?>" required style="background:#10283a;border:1px solid #20435a;border-radius:8px;padding:10px;color:#e7f1ff"><button type="submit" style="padding:10px 16px;background:#1684b9;color:white;border:0;border-radius:8px">Review order (no send)</button></form>
<?php if ($wnBOrderId > 0): ?>
<div class="wn-kpis" style="margin-top:18px"><div><small>ORDER</small><strong>#<?= (int)$wnBOrderId ?></strong></div><div><small>PAYMENT</small><strong><?= $wnBOrder ? e((string)$wnBOrder['payment_status']) : '—' ?></strong></div><div><small>AMOUNT (EUR)</small><strong><?= $wnBOrder ? e((string)$wnBOrder['total']) : '—' ?></strong></div><div><small>ELIGIBILITY</small><strong class="<?= $wnBReason === '' && $wnBOrder ? '' : 'wn-hold' ?>"><?= $wnBReason === '' && $wnBOrder ? 'PREVIEW VALID' : 'HOLD' ?></strong></div></div>
<?php if ($wnBReason !== ''): ?><p class="wn-hold"><?= e($wnBReason) ?></p><?php elseif ($wnBOrder): ?><p class="wn-note">Verified amount: <?= (int)$wnBMinor ?> minor units (EUR cents). Items checked: <?= count($wnBItems) ?>. No payment attempt has been created.</p><?php endif; ?>
<?php endif; ?>
<p class="wn-hold">SANDBOX CREATE ORDER LOCKED · WEBHOOK SETTLEMENT LOCKED · LIVE PAYMENTS LOCKED</p>
<p class="wn-note">Next: verify the Revolut create-order contract and idempotency rules, then introduce a separately authorized Sandbox-only POST action. An eligible preview is not authorization to charge.</p></section>

<?php
// Stage 3C preflight: read-only duplicate and reconciliation guard. No provider POST.
$wnCExisting = []; $wnCBlocked = false; $wnCError = '';
if ($wnBOrderId > 0 && $wnBOrder && $wnBReason === '' && $stage3Ready) {
    try {
        $wnCQ = $pdo->prepare('SELECT id,attempt_reference,state,provider_order_id,created_at FROM wn_revolut_sandbox_payment_attempts WHERE webnexus_order_id=? ORDER BY id DESC LIMIT 10');
        $wnCQ->execute([$wnBOrderId]);
        $wnCExisting = $wnCQ->fetchAll(PDO::FETCH_ASSOC);
        $wnCBlocked = count($wnCExisting) > 0;
    } catch (Throwable $ignored) { $wnCBlocked = true; $wnCError = 'Cannot verify existing attempts. Creation must remain locked.'; }
}
?>
<section class="wn-panel"><p style="color:#6bcaff;font-size:12px;letter-spacing:2px">STAGE 3C · DUPLICATE SAFETY PREFLIGHT</p><h2>Sandbox order creation authorization gates</h2>
<p class="wn-note">This release adds a read-only search for existing Sandbox attempts before any future create-order request. It never creates a Revolut order or changes the WebNexus database.</p>
<div class="wn-kpis"><div><small>ORDER MAPPING</small><strong><?= ($wnBOrderId > 0 && $wnBOrder && $wnBReason === '') ? 'PREVIEW VALID' : 'NOT VERIFIED' ?></strong></div><div><small>EXISTING ATTEMPTS</small><strong><?= $wnBOrderId > 0 && $wnBOrder && $wnBReason === '' && $wnCError === '' ? count($wnCExisting) : '—' ?></strong></div><div><small>DUPLICATE GUARD</small><strong class="wn-hold"><?= $wnCBlocked ? 'HOLD / RECONCILE' : 'NO CREATE AUTHORIZATION' ?></strong></div><div><small>SANDBOX POST</small><strong class="wn-hold">LOCKED</strong></div></div>
<?php if ($wnCError !== ''): ?><p class="wn-hold"><?=e($wnCError)?></p><?php endif; ?>
<?php if ($wnCExisting): ?><div class="wn-scroll"><table><thead><tr><th>Attempt</th><th>Reference</th><th>State</th><th>Provider ID</th><th>Created</th></tr></thead><tbody><?php foreach($wnCExisting as $wnCA): ?><tr><td><?= (int)$wnCA['id'] ?></td><td><?=e((string)$wnCA['attempt_reference'])?></td><td><?=e((string)$wnCA['state'])?></td><td><?=e((string)($wnCA['provider_order_id'] ?? '—'))?></td><td><?=e((string)$wnCA['created_at'])?></td></tr><?php endforeach; ?></tbody></table></div><p class="wn-hold">Existing attempts require reconciliation before any further create request, regardless of local state.</p><?php endif; ?>
<p class="wn-hold">NO PROVIDER POST · NO PAYMENT CAPTURE · NO ORDER STATE CHANGE · PRODUCTION LOCKED</p>
<p class="wn-note">Next gate: verify PREVIEW VALID for a test order, then validate the official Revolut Merchant create-order request and response contract before enabling an administrator-authorized Sandbox POST.</p></section>
<section class="wn-panel"><p style="color:#6bcaff;font-size:12px;letter-spacing:2px">STAGE 3D · MANUAL SANDBOX ORDER CREATION</p><h2>One-time Sandbox creation</h2><p class="wn-note">Requires an eligible unpaid order, zero previous attempts, and an authenticated administrator. A durable attempt is reserved before the provider call. Any ambiguous outcome stays locked for reconciliation. No payment is captured or marked paid.</p><form method="post" style="display:flex;gap:12px;flex-wrap:wrap;align-items:center"><input type="hidden" name="action" value="sandbox_create_3d"><input type="hidden" name="csrf" value="<?=e($_SESSION['wn_revolut_3d_csrf'])?>"><label for="wn-3d-id">WebNexus Order ID</label><input id="wn-3d-id" type="number" min="1" name="order_id" required value="<?= $wnBOrderId ?: '' ?>" style="background:#10283a;border:1px solid #20435a;border-radius:8px;padding:10px;color:#e7f1ff"><button type="submit" onclick="return confirm('Create exactly ONE Revolut SANDBOX order? This action contacts the Sandbox provider. No real payment will be charged.')" style="padding:11px 16px;background:#1684b9;border:0;border-radius:8px;color:white;cursor:pointer">Create Sandbox order (manual)</button></form><?php if($wnDResult!==null):?><p class="wn-hold"><?=e($wnDResult)?></p><?php endif;?><p class="wn-hold">PRODUCTION LOCKED · NO CHARGE · NO WEBHOOK SETTLEMENT · NO AUTO-PROVISIONING</p><p class="wn-note">For verification, refresh the page with Review order and inspect the existing attempts table. Never retry an ambiguous request automatically.</p></section><section class="wn-panel"><p style="color:#6bcaff;font-size:12px;letter-spacing:2px">STAGE 3E · READ-ONLY PROVIDER RECONCILIATION</p><h2>Verify an existing Sandbox order</h2><p class="wn-note">Retrieve the saved Revolut Sandbox order using its provider ID. Compare the provider amount, currency and WebNexus reference. No create, capture, database updates or paid-state changes.</p><form method="post" style="display:flex;gap:12px;align-items:center;flex-wrap:wrap"><input type="hidden" name="action" value="sandbox_reconcile_3e"><input type="hidden" name="csrf" value="<?=e($_SESSION['wn_revolut_3d_csrf'])?>"><label for="wn-3e-id">Payment Attempt ID</label><input id="wn-3e-id" type="number" min="1" name="attempt_id" value="1" required style="background:#10283a;border:1px solid #20435a;border-radius:8px;padding:10px;color:#e7f1ff"><button type="submit" style="padding:11px 16px;background:#1684b9;border:0;border-radius:8px;color:#fff;cursor:pointer">Verify provider order (GET only)</button></form><?php if($wnEResult!==null):?><div class="wn-kpis" style="margin-top:18px"><div><small>RECONCILIATION</small><strong class="<?= $wnEResult['ok']?'':'wn-hold' ?>"><?= $wnEResult['ok']?'MATCH':'HOLD' ?></strong></div><div><small>HTTP</small><strong><?=isset($wnEResult['http'])&&$wnEResult['http']!==null?(int)$wnEResult['http']:'—'?></strong></div><div><small>PROVIDER STATE</small><strong><?=e((string)($wnEResult['provider_state']??'—'))?></strong></div><div><small>PROVIDER AMOUNT</small><strong><?=isset($wnEResult['amount_minor'])?number_format($wnEResult['amount_minor']/100,2).' '.e($wnEResult['currency']):'—'?></strong></div></div><p class="<?= $wnEResult['ok']?'wn-note':'wn-hold' ?>"><?=e($wnEResult['message'])?></p><?php if(isset($wnEResult['provider_id'])):?><p class="wn-note">Provider ID: <code><?=e($wnEResult['provider_id'])?></code> · Amount <?= $wnEResult['amount_match']?'MATCH':'MISMATCH' ?> · Currency <?= $wnEResult['currency_match']?'MATCH':'MISMATCH' ?> · Reference <?= $wnEResult['reference_match']?'MATCH':'MISSING / MISMATCH' ?></p><?php endif;endif;?><p class="wn-hold">READ ONLY · NO PAYMENT SETTLEMENT · NO RETRY OF CREATE · PRODUCTION LOCKED</p></section></main><script defer src="/assets/js/wn-unified-91.js?v=2242" data-wn-mode="admin"></script><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script></body></html>

<?php
// Stage 3F: strictly read-only audit of webhook storage and Sandbox attempts.
// No public webhook route is installed by this release.
$wnFReady=false; $wnFIndexes=false; $wnFEvents=[]; $wnFAttempts=[]; $wnFError='';
try {
    $wnFSchema=$pdo->query("SHOW INDEX FROM wn_revolut_webhook_events")->fetchAll(PDO::FETCH_ASSOC);
    foreach($wnFSchema as $wnFI) {
        if (($wnFI['Key_name']??'')==='uq_revolut_event' && (int)($wnFI['Non_unique']??1)===0) $wnFIndexes=true;
    }
    $wnFEvents=$pdo->query('SELECT id,environment,event_type,provider_order_id,processing_status,received_at FROM wn_revolut_webhook_events ORDER BY id DESC LIMIT 15')->fetchAll(PDO::FETCH_ASSOC);
    $wnFAttempts=$pdo->query('SELECT id,webnexus_order_id,state,provider_order_id,created_at FROM wn_revolut_sandbox_payment_attempts ORDER BY id DESC LIMIT 15')->fetchAll(PDO::FETCH_ASSOC);
    $wnFReady=true;
} catch(Throwable $wnFEx) { $wnFError='Audit schema unavailable. No processing has been enabled.'; }
?>
<section class="wn-panel" id="wn-stage3f">
<p style="color:#6bcaff;font-size:12px;letter-spacing:2px">STAGE 3F · WEBHOOK SAFETY FOUNDATION</p>
<h2>Sandbox payment verification &amp; webhook readiness</h2>
<p class="wn-note">Read-only operational audit. This stage does not register a webhook URL, accept incoming events, validate signatures, mark orders paid, or provision services. The public webhook receiver stays disabled until the official Revolut signature contract and replay protection are implemented and tested.</p>
<div class="wn-kpis">
<div><small>WEBHOOK STORAGE</small><strong><?= $wnFReady?'READY':'HOLD' ?></strong></div>
<div><small>DEDUPLICATION INDEX</small><strong><?= $wnFReady&&$wnFIndexes?'PRESENT':'HOLD' ?></strong></div>
<div><small>SIGNATURE VERIFICATION</small><strong>NOT ENABLED</strong></div>
<div><small>SETTLEMENT / PROVISIONING</small><strong>LOCKED</strong></div>
</div>
<?php if($wnFError!==''):?><p class="wn-hold"><?=e($wnFError)?></p><?php endif;?>
<h3 style="margin-top:22px">Recent Sandbox payment attempts</h3>
<div class="wn-scroll"><table><thead><tr><th>Attempt</th><th>WebNexus order</th><th>Local state</th><th>Provider order</th><th>Created</th></tr></thead><tbody>
<?php if(!$wnFAttempts):?><tr><td colspan="5">No attempts found.</td></tr><?php endif;?>
<?php foreach($wnFAttempts as $wnFA):?><tr><td>#<?= (int)$wnFA['id'] ?></td><td>#<?= (int)$wnFA['webnexus_order_id'] ?></td><td><?=e((string)$wnFA['state'])?></td><td><?=e((string)($wnFA['provider_order_id']??'—'))?></td><td><?=e((string)$wnFA['created_at'])?></td></tr><?php endforeach;?></tbody></table></div>
<h3 style="margin-top:22px">Webhook audit inbox (read-only)</h3>
<div class="wn-scroll"><table><thead><tr><th>ID</th><th>Environment</th><th>Event</th><th>Provider order</th><th>Processing</th><th>Received</th></tr></thead><tbody>
<?php if(!$wnFEvents):?><tr><td colspan="6">No webhook events received — expected while the receiver is disabled.</td></tr><?php endif;?>
<?php foreach($wnFEvents as $wnFE):?><tr><td><?= (int)$wnFE['id'] ?></td><td><?=e((string)$wnFE['environment'])?></td><td><?=e((string)$wnFE['event_type'])?></td><td><?=e((string)($wnFE['provider_order_id']??'—'))?></td><td><?=e((string)$wnFE['processing_status'])?></td><td><?=e((string)$wnFE['received_at'])?></td></tr><?php endforeach;?></tbody></table></div>
<p class="wn-hold">WEBHOOK RECEIVER DISABLED · NO EVENT WRITES · NO AUTO-PAID · NO AUTO-PROVISIONING · PRODUCTION LOCKED</p>
<p class="wn-note">Next gate: confirm the official Revolut webhook signature headers, exact signed bytes, timestamp/replay policy and event payload. Then implement an isolated Sandbox receiver with signature verification before any persistence, durable event deduplication and a separate verified settlement workflow.</p>
</section>

<?php
// Stage 3F.1: verifier code readiness only. Public receiver remains absent/disabled.
$wnF1VerifierFile=dirname(__DIR__).'/includes/revolut-webhook-verifier.php';
$wnF1Loaded=false;
if(is_file($wnF1VerifierFile)) { require_once $wnF1VerifierFile; $wnF1Loaded=class_exists('WnRevolutWebhookVerifier',false); }
$wnF1SecretReady=$wnF1Loaded && WnRevolutWebhookVerifier::configured();
?>
<section class="wn-panel" id="wn-stage3f1" style="max-width:1160px;margin:20px auto">
<p style="color:#6bcaff;font-size:12px;letter-spacing:2px">STAGE 3F.1 · WEBHOOK SIGNATURE VERIFICATION</p>
<h2>Webhook signature verification — offline foundation</h2>
<p class="wn-note">The local HMAC-SHA256 verifier is isolated from payment processing. It validates the original raw payload, Revolut timestamp (5-minute tolerance), and one or more v1 signatures using constant-time comparison. No webhook URL is registered, no inbound events are accepted and no order is marked paid.</p>
<div class="wn-kpis">
<div><small>VERIFIER LIBRARY</small><strong><?= $wnF1Loaded?'INSTALLED':'MISSING' ?></strong></div>
<div><small>WEBHOOK SIGNING SECRET</small><strong><?= $wnF1SecretReady?'CONFIGURED':'NOT CONFIGURED' ?></strong></div>
<div><small>PUBLIC RECEIVER</small><strong>DISABLED</strong></div>
<div><small>SETTLEMENT / PROVISIONING</small><strong>LOCKED</strong></div>
</div>
<p class="wn-hold">OFFLINE VERIFIER ONLY · NO WEBHOOK RECEIVER · NO EVENT INSERT · NO PAYMENT STATE CHANGE · PRODUCTION LOCKED</p>
<p class="wn-note">A separate Revolut Sandbox webhook signing secret is required for live signature validation; the Merchant API key is not interchangeable. Do not paste secrets into this page.</p>
</section>

<?php
// Stage 3F.2: safe server-side signing-secret readiness; no public webhook receiver.
$wnF2Available=class_exists('WnRevolutWebhookVerifier',false);
$wnF2Ready=$wnF2Available && WnRevolutWebhookVerifier::configured();
$wnF2Test=$wnF2Ready ? WnRevolutWebhookVerifier::localSelfTest() : ['ok'=>false,'message'=>'Signing secret not configured'];
?>
<section class="wn-panel" id="wn-stage3f2" style="max-width:1160px;margin:20px auto">
<p style="color:#6bcaff;font-size:12px;letter-spacing:2px">STAGE 3F.2 · SECURE WEBHOOK SECRET CONFIGURATION</p>
<h2>Sandbox signing secret — secure configuration</h2>
<p class="wn-note">Signing secret is read server-side from the environment or from a private file outside public_html. No secret value, fingerprint or signed payload is displayed or logged. The offline check uses a synthetic payload only; it does not prove that Revolut delivered a webhook.</p>
<div class="wn-kpis">
<div><small>VERIFIER LIBRARY</small><strong><?= $wnF2Available?'INSTALLED':'MISSING' ?></strong></div>
<div><small>SANDBOX SIGNING SECRET</small><strong><?= $wnF2Ready?'CONFIGURED':'NOT CONFIGURED' ?></strong></div>
<div><small>OFFLINE HMAC SELF-TEST</small><strong><?= !$wnF2Ready?'WAITING':($wnF2Test['ok']?'PASS':'HOLD') ?></strong></div>
<div><small>PUBLIC RECEIVER</small><strong>DISABLED</strong></div>
</div>
<p class="wn-hold">NO PUBLIC WEBHOOK RECEIVER · NO DATABASE EVENT WRITES · NO PAYMENT SETTLEMENT · NO AUTO-PROVISIONING · PRODUCTION LOCKED</p>
<p class="wn-note">To configure, use the private file <code>webnexus_private/revolut/sandbox-webhook-secret.php</code> outside public_html, or the WN_REVOLUT_SANDBOX_WEBHOOK_SIGNING_SECRET environment variable. The signing secret is separate from the Merchant API key. Do not upload the secret to this chat.</p>
</section>


<?php
// Stage 3F.2A: candidate-key access diagnostic. Read-only and isolated from active credential.
$wnCandidateResult=null;
if (empty($_SESSION['wn_revolut_candidate_csrf'])) $_SESSION['wn_revolut_candidate_csrf']=bin2hex(random_bytes(24));
if ($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='sandbox_candidate_check') {
    $expected=(string)$_SESSION['wn_revolut_candidate_csrf'];
    if (!hash_equals($expected,(string)($_POST['csrf']??''))) {http_response_code(403);exit('Invalid CSRF token.');}
    try {
        $q=$pdo->prepare('SELECT provider_order_id FROM wn_revolut_sandbox_payment_attempts WHERE id=? LIMIT 1');
        $q->execute([1]);
        $providerId=$q->fetchColumn();
        $wnCandidateResult=is_string($providerId) && $providerId!==''
            ? WnRevolutSandboxClient::compareCandidateAccess($providerId)
            : ['status'=>null,'result'=>'HOLD','message'=>'Saved attempt #1 has no provider order ID.'];
    } catch(Throwable $ignored) { $wnCandidateResult=['status'=>null,'result'=>'HOLD','message'=>'Stored attempt lookup unavailable.']; }
}
?>
<section class="wn-panel" style="max-width:1160px;margin:20px auto">
<p style="color:#6bcaff;font-size:12px;letter-spacing:2px">STAGE 3F.2A · CANDIDATE SANDBOX ACCOUNT CHECK</p>
<h2>Candidate key — existing order access (GET only)</h2>
<p class="wn-note">The candidate key is stored separately and never replaces the working Sandbox key. This test only checks whether it can retrieve the existing provider order for attempt #1. No keys, response bodies or order details are shown.</p>
<div class="wn-kpis"><div><small>ACTIVE KEY</small><strong><?=WnRevolutSandboxClient::keyConfigured()?'PRESENT':'MISSING'?></strong></div><div><small>CANDIDATE KEY</small><strong><?=WnRevolutSandboxClient::candidateConfigured()?'CONFIGURED':'NOT CONFIGURED'?></strong></div><div><small>ACCOUNT MATCH</small><strong class="wn-hold">NOT ESTABLISHED</strong></div><div><small>PAYMENT ACTIONS</small><strong class="wn-hold">LOCKED</strong></div></div>
<form method="post"><input type="hidden" name="action" value="sandbox_candidate_check"><input type="hidden" name="csrf" value="<?=e($_SESSION['wn_revolut_candidate_csrf'])?>"><button type="submit" style="padding:12px 18px;background:#1684b9;color:#fff;border:0;border-radius:9px;cursor:pointer" <?=WnRevolutSandboxClient::candidateConfigured()?'':'disabled'?>>Check candidate access to attempt #1 (GET only)</button></form>
<?php if($wnCandidateResult!==null):?><p class="wn-note"><strong><?=e($wnCandidateResult['result'])?></strong> · HTTP <?= $wnCandidateResult['status']===null?'—':(int)$wnCandidateResult['status']?> · <?=e($wnCandidateResult['message'])?></p><?php endif;?>
<p class="wn-hold">NO ORDER CREATE · NO DB WRITES · NO WEBHOOK REGISTRATION · NO PAYMENT SETTLEMENT · PRODUCTION LOCKED</p>
<p class="wn-note">Candidate private file: <code>webnexus_private/revolut/sandbox-candidate-secret.php</code>, outside public_html. Do not place credentials in the portal or send them through chat.</p>
</section>

<?php
// Stage 3F.2B: explicit CSRF-protected, candidate-only GET. No writes or payment operations.
$wnCandidateProbeResult = null;
if (empty($_SESSION['wn_revolut_candidate_probe_csrf'])) $_SESSION['wn_revolut_candidate_probe_csrf'] = bin2hex(random_bytes(24));
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'sandbox_candidate_probe_3f2b') {
    $expected = (string)$_SESSION['wn_revolut_candidate_probe_csrf'];
    if (!hash_equals($expected, (string)($_POST['csrf'] ?? ''))) { http_response_code(403); exit('Invalid CSRF token.'); }
    $wnCandidateProbeResult = WnRevolutSandboxClient::probeCandidate();
}
?>
<section class="wn-panel" id="wn-stage3f2b" style="max-width:1160px;margin:20px auto">
<p style="color:#6bcaff;font-size:12px;letter-spacing:2px">STAGE 3F.2B · CANDIDATE KEY CONNECTIVITY</p>
<h2>Candidate Sandbox connection — read-only</h2>
<p class="wn-note">Uses only the separate candidate credential. GET /api/orders?limit=1. Provider response body is discarded; no order is created or modified. HTTP 200 confirms candidate authentication only, not that both keys belong to the same account.</p>
<div class="wn-kpis">
<div><small>ACTIVE KEY</small><strong><?=WnRevolutSandboxClient::keyConfigured()?'PRESENT':'MISSING'?></strong></div>
<div><small>CANDIDATE KEY</small><strong><?=WnRevolutSandboxClient::candidateConfigured()?'CONFIGURED':'NOT CONFIGURED'?></strong></div>
<div><small>ACCOUNT MATCH</small><strong class="wn-hold">NOT ESTABLISHED</strong></div>
<div><small>PAYMENTS / WEBHOOKS</small><strong class="wn-hold">LOCKED</strong></div>
</div>
<form method="post"><input type="hidden" name="action" value="sandbox_candidate_probe_3f2b"><input type="hidden" name="csrf" value="<?=e($_SESSION['wn_revolut_candidate_probe_csrf'])?>"><button type="submit" style="padding:12px 18px;background:#1684b9;color:#fff;border:0;border-radius:9px;cursor:pointer" <?=WnRevolutSandboxClient::candidateConfigured()?'':'disabled'?>>Test candidate Sandbox connection (GET only)</button></form>
<?php if ($wnCandidateProbeResult !== null): ?><p class="<?= $wnCandidateProbeResult['ok']?'wn-note':'wn-hold' ?>"><strong><?= $wnCandidateProbeResult['ok']?'CONNECTED':'NOT CONNECTED' ?></strong> · HTTP <?= $wnCandidateProbeResult['status']===null?'—':(int)$wnCandidateProbeResult['status'] ?> · <?=e($wnCandidateProbeResult['message'])?></p><?php endif; ?>
<p class="wn-hold">NO ORDER CREATE · NO PAYMENT STATUS CHANGE · NO WEBHOOK REGISTRATION · NO PROVISIONING · PRODUCTION LOCKED</p>
</section>


<?php
// Stage 3F.2C: candidate-only webhook inventory; no writes to Revolut or local database.
$wnCWebhookResult = null;
if (empty($_SESSION['wn_revolut_candidate_webhook_csrf'])) $_SESSION['wn_revolut_candidate_webhook_csrf'] = bin2hex(random_bytes(24));
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'sandbox_candidate_webhooks_3f2c') {
    $expected=(string)$_SESSION['wn_revolut_candidate_webhook_csrf'];
    if (!hash_equals($expected,(string)($_POST['csrf']??''))) { http_response_code(403); exit('Invalid CSRF token.'); }
    $wnCWebhookResult=WnRevolutSandboxClient::listCandidateWebhooks();
}
?>
<section class="wn-panel" id="wn-stage3f2c" style="max-width:1160px;margin:20px auto">
<p style="color:#6bcaff;font-size:12px;letter-spacing:2px">STAGE 3F.2C · CANDIDATE WEBHOOK DISCOVERY</p>
<h2>Candidate Sandbox webhook inventory — read-only</h2>
<p class="wn-note">GET /api/webhooks using only the candidate Sandbox credential. No webhook URLs, signing secrets or provider response bodies are displayed or saved. HTTP 200 alone does not establish account identity.</p>
<div class="wn-kpis"><div><small>CANDIDATE KEY</small><strong><?=WnRevolutSandboxClient::candidateConfigured()?'CONFIGURED':'NOT CONFIGURED'?></strong></div><div><small>WEBHOOK DISCOVERY</small><strong><?= $wnCWebhookResult===null?'NOT RUN':($wnCWebhookResult['ok']?'COMPLETE':'HOLD') ?></strong></div><div><small>PUBLIC RECEIVER</small><strong class="wn-hold">DISABLED</strong></div><div><small>PAYMENT ACTIONS</small><strong class="wn-hold">LOCKED</strong></div></div>
<form method="post" action="#wn-stage3f2c"><input type="hidden" name="action" value="sandbox_candidate_webhooks_3f2c"><input type="hidden" name="csrf" value="<?=e($_SESSION['wn_revolut_candidate_webhook_csrf'])?>"><button type="submit" style="padding:12px 18px;background:#1684b9;color:#fff;border:0;border-radius:9px;cursor:pointer" <?=WnRevolutSandboxClient::candidateConfigured()?'':'disabled'?>>Discover candidate webhooks (GET only)</button></form>
<?php if ($wnCWebhookResult!==null): ?><p class="<?= $wnCWebhookResult['ok']?'wn-note':'wn-hold' ?>"><strong><?= $wnCWebhookResult['ok']?'DISCOVERY COMPLETE':'DISCOVERY HOLD' ?></strong> · HTTP <?= $wnCWebhookResult['status']===null?'—':(int)$wnCWebhookResult['status'] ?><?php if($wnCWebhookResult['count']!==null): ?> · Webhooks: <?= (int)$wnCWebhookResult['count'] ?><?php endif; ?> · <?=e($wnCWebhookResult['message'])?></p><?php endif; ?>
<p class="wn-hold">NO WEBHOOK CREATE/UPDATE/DELETE · NO SIGNING SECRET CHANGE · NO ORDER WRITES · NO SETTLEMENT · PRODUCTION LOCKED</p>
</section>
