<?php
declare(strict_types=1);
/**
 * WebNexus Sandbox: customer-authorized, provider-verified settlement.
 * No live payments, domain registration, hosting provisioning or Pointer calls.
 * Must never be invoked as a substitute for Revolut's provider verification.
 */
require dirname(__DIR__, 3) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 3) . '/includes/revolut-sandbox-client.php';
require_once dirname(__DIR__, 3) . '/includes/revolut-order-mutation-guard.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
function wn_rcs_reply(int $code, array $data): never {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
if ($origin !== '' && !in_array($origin, ['https://webnexus.gr','https://www.webnexus.gr','https://portal.webnexus.gr'], true))
    wn_rcs_reply(403,['ok'=>false,'error'=>'origin_denied']);
if ($origin !== '') {
    header('Access-Control-Allow-Origin: '.$origin);
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Allow-Headers: Content-Type');
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Vary: Origin');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') wn_rcs_reply(405,['ok'=>false,'error'=>'method_not_allowed']);
if (stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''),'application/json') !== 0)
    wn_rcs_reply(415,['ok'=>false,'error'=>'json_required']);
$raw = file_get_contents('php://input');
if (!is_string($raw) || strlen($raw) > 2048) wn_rcs_reply(400,['ok'=>false,'error'=>'invalid_body']);
$input = json_decode($raw,true);
$orderId = filter_var(is_array($input) ? ($input['order_id'] ?? null) : null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if (!$orderId) wn_rcs_reply(422,['ok'=>false,'error'=>'invalid_order']);
$uid=(int)($_SESSION['uid']??0);
$grant=$_SESSION['wn_checkout_order_grants'][(string)$orderId]??null;
$grantOk=is_array($grant) && (int)($grant['expires']??0)>=time() && (int)($grant['user_id']??0)>0;
if (!$grantOk && ($uid<1 || !empty($_SESSION['preauth_uid'])))
    wn_rcs_reply(403,['ok'=>false,'error'=>'order_access_denied']);
$ownerId=$grantOk?(int)$grant['user_id']:$uid;
// Only an active client session or an unexpired checkout grant can confirm.
if (!$grantOk) {
    $last=(int)($_SESSION['last_activity']??0);
    if (($last>0 && time()-$last>1800) || !touch_session($pdo,$uid))
        wn_rcs_reply(401,['ok'=>false,'error'=>'session_expired']);
    $u=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='client' AND status='active' LIMIT 1");
    $u->execute([$uid]);
    if (!$u->fetchColumn()) wn_rcs_reply(403,['ok'=>false,'error'=>'client_required']);
}
if (!WnRevolutSandboxClient::keyConfigured())
    wn_rcs_reply(503,['ok'=>false,'error'=>'sandbox_not_configured']);
try {
    $s=$pdo->prepare("SELECT id,user_id,total,currency,payment_status,status FROM orders WHERE id=?");
    $s->execute([$orderId]); $order=$s->fetch(PDO::FETCH_ASSOC);
    if (!$order || (int)$order['user_id']!==$ownerId)
        wn_rcs_reply(403,['ok'=>false,'error'=>'order_access_denied']);
    try {
        WnRevolutOrderMutationGuard::checkTestPayment($pdo,(int)$orderId);
    } catch (Throwable $e) {
        error_log('WN Revolut sandbox guard: '.get_class($e));
        if ($e instanceof RuntimeException && !($e instanceof PDOException))
            wn_rcs_reply(409,['ok'=>false,'error'=>'live_order_not_sandbox_eligible']);
        wn_rcs_reply(500,['ok'=>false,'error'=>'payment_guard_unavailable']);
    }
    $s=$pdo->prepare("SELECT id,amount_minor,currency,state,provider_order_id,attempt_reference FROM wn_revolut_sandbox_payment_attempts WHERE webnexus_order_id=? ORDER BY id DESC LIMIT 2");
    $s->execute([$orderId]); $attempts=$s->fetchAll(PDO::FETCH_ASSOC);
    if (count($attempts)!==1) wn_rcs_reply(409,['ok'=>false,'error'=>'attempt_requires_review']);
    $attempt=$attempts[0];
    if ($order['payment_status']==='paid' && $attempt['state']==='verified_paid')
        wn_rcs_reply(200,['ok'=>true,'payment_status'=>'paid','already_processed'=>true,'provisioning'=>'disabled']);
    if ($order['payment_status']!=='unpaid' || $order['status']!=='pending_payment' || $attempt['state']!=='provider_pending')
        wn_rcs_reply(409,['ok'=>false,'error'=>'order_or_attempt_not_payable']);
    if ($order['currency']!=='EUR' || $attempt['currency']!=='EUR' || !preg_match('/^\\d{1,8}\\.\\d{2}$/D',(string)$order['total']))
        wn_rcs_reply(409,['ok'=>false,'error'=>'invalid_currency_or_amount']);
    [$eu,$ct]=explode('.',(string)$order['total']);
    $minor=(int)$eu*100+(int)$ct;
    if ($minor<1 || $minor!==(int)$attempt['amount_minor'])
        wn_rcs_reply(409,['ok'=>false,'error'=>'local_amount_mismatch']);
    $providerId=(string)$attempt['provider_order_id'];
    if (!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i',$providerId))
        wn_rcs_reply(409,['ok'=>false,'error'=>'invalid_provider_id']);
    $remote=WnRevolutSandboxClient::retrieveSandboxOrder($providerId);
    if (!($remote['ok']??false) || !hash_equals($providerId,(string)($remote['id']??'')) ||
        ($remote['currency']??null)!=='EUR' || (int)($remote['amount']??-1)!==$minor ||
        !hash_equals((string)$attempt['attempt_reference'],(string)($remote['reference']??'')))
        wn_rcs_reply(409,['ok'=>false,'error'=>'provider_verification_failed']);
    if (($remote['state']??'')!=='completed')
        wn_rcs_reply(200,['ok'=>true,'payment_status'=>'unpaid','provider_state'=>$remote['state'],'provisioning'=>'disabled']);
    // Re-read all mutable data under locks. Provider GET is done BEFORE starting the transaction.
    $pdo->beginTransaction();
    $guardedOrder=WnRevolutOrderMutationGuard::lock($pdo,(int)$orderId);
    WnRevolutOrderMutationGuard::assertTestSimulationAllowed($pdo,$guardedOrder);
    $s=$pdo->prepare("SELECT id,user_id,total,currency,payment_status,status FROM orders WHERE id=? FOR UPDATE");
    $s->execute([$orderId]);$locked=$s->fetch(PDO::FETCH_ASSOC);
    $s=$pdo->prepare("SELECT id,amount_minor,currency,state,provider_order_id,attempt_reference FROM wn_revolut_sandbox_payment_attempts WHERE id=? AND webnexus_order_id=? FOR UPDATE");
    $s->execute([(int)$attempt['id'],$orderId]);$a=$s->fetch(PDO::FETCH_ASSOC);
    if (!$locked || !$a || (int)$locked['user_id']!==$ownerId ||
        $locked['payment_status']!=='unpaid' || $locked['status']!=='pending_payment' ||
        (string)$locked['total']!==(string)$order['total'] || $locked['currency']!=='EUR' ||
        $a['state']!=='provider_pending' || (int)$a['amount_minor']!==$minor ||
        $a['currency']!=='EUR' || $a['provider_order_id']!==$providerId ||
        $a['attempt_reference']!==$attempt['attempt_reference']) {
        $pdo->rollBack();
        wn_rcs_reply(409,['ok'=>false,'error'=>'concurrent_state_change']);
    }
    $s=$pdo->prepare("SELECT id FROM payments WHERE order_id=? LIMIT 1 FOR UPDATE");
    $s->execute([$orderId]);
    if ($s->fetchColumn()) {
        $pdo->rollBack();
        wn_rcs_reply(409,['ok'=>false,'error'=>'existing_payment_requires_review']);
    }
    $amount=(string)$locked['total'];
    $s=$pdo->prepare("INSERT INTO payments(order_id,user_id,gateway,gateway_reference,amount,fee_amount,currency,status,mode,paid_at) VALUES(?,?,'revolut',?,?,0,'EUR','paid','test',NOW())");
    $s->execute([$orderId,$ownerId,$providerId,$amount]);
    $s=$pdo->prepare("UPDATE orders SET status='processing',payment_status='paid',provisioning_status='not_started' WHERE id=? AND payment_status='unpaid' AND status='pending_payment'");
    $s->execute([$orderId]);
    if ($s->rowCount()!==1) throw new RuntimeException('Order state changed');
    $s=$pdo->prepare("UPDATE wn_revolut_sandbox_payment_attempts SET state='verified_paid',verified_at=NOW(),updated_at=NOW() WHERE id=? AND state='provider_pending'");
    $s->execute([(int)$a['id']]);
    if ($s->rowCount()!==1) throw new RuntimeException('Attempt state changed');
    $pdo->commit();
    // Read back committed state. Never report success based solely on a successful provider GET.
    $check=$pdo->prepare("SELECT o.status,o.payment_status,o.provisioning_status, a.state AS attempt_state, COUNT(p.id) AS paid_records FROM orders o JOIN wn_revolut_sandbox_payment_attempts a ON a.webnexus_order_id=o.id LEFT JOIN payments p ON p.order_id=o.id AND p.gateway='revolut' AND p.status='paid' WHERE o.id=? AND a.id=? GROUP BY o.id,o.status,o.payment_status,o.provisioning_status,a.state");
    $check->execute([$orderId,(int)$a['id']]);
    $confirmed=$check->fetch(PDO::FETCH_ASSOC);
    if (!$confirmed || $confirmed['status']!=='processing' || $confirmed['payment_status']!=='paid' || $confirmed['provisioning_status']!=='not_started' || $confirmed['attempt_state']!=='verified_paid' || (int)$confirmed['paid_records']!==1)
        wn_rcs_reply(503,['ok'=>false,'error'=>'post_commit_state_requires_review']);
    wn_rcs_reply(200,['ok'=>true,'payment_status'=>'paid','order_status'=>'processing','provisioning'=>'disabled']);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('WN Revolut sandbox confirm failed: '.$e->getMessage());
    wn_rcs_reply(503,['ok'=>false,'error'=>'reconciliation_unavailable']);
}
