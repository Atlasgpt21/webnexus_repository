<?php
declare(strict_types=1);
/** R2G.3: Sandbox-only signature-verified, audit-only webhook receiver. */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
function wn_r2g3_reply(int $code,string $status): never {
    http_response_code($code);
    echo json_encode(['status'=>$status],JSON_UNESCAPED_SLASHES);
    exit;
}
if (($_SERVER['REQUEST_METHOD']??'')!=='POST') { header('Allow: POST'); wn_r2g3_reply(405,'method_not_allowed'); }
if (stripos((string)($_SERVER['CONTENT_TYPE']??''),'application/json')!==0) wn_r2g3_reply(415,'unsupported_media_type');
if ((int)($_SERVER['CONTENT_LENGTH']??0)>65536) wn_r2g3_reply(413,'payload_too_large');
// From portal/api/v1/revolut up THREE levels to portal/includes.
require_once __DIR__.'/../../../includes/revolut-sandbox-receiver-switch.php';
if (!WnRevolutSandboxReceiverSwitch::enabled()) wn_r2g3_reply(503,'receiver_disabled');
require_once __DIR__.'/../../../includes/revolut-sandbox-webhook-secret.php';
require_once __DIR__.'/../../../includes/revolut-webhook-verifier.php';
require_once __DIR__.'/../../../includes/revolut-webhook-receiver-core.php';
require_once __DIR__.'/../../../includes/revolut-webhook-event-store.php';
require_once __DIR__.'/../../../includes/revolut-sandbox-client.php';
require_once __DIR__.'/../../../includes/revolut-stage7-settlement.php';
$secret=WnSandboxWebhookSecret::read();
if ($secret===null) wn_r2g3_reply(503,'signing_secret_unavailable');
$body=file_get_contents('php://input',false,null,0,65537);
if (!is_string($body) || $body==='' || strlen($body)>65536) wn_r2g3_reply(413,'invalid_payload');
$headers=[
 'revolut-request-timestamp'=>(string)($_SERVER['HTTP_REVOLUT_REQUEST_TIMESTAMP']??''),
 'revolut-signature'=>(string)($_SERVER['HTTP_REVOLUT_SIGNATURE']??''),
];
$inspection=WnRevolutWebhookReceiverCore::inspect($body,$headers,[$secret]);
if (($inspection['ok']??false)!==true) wn_r2g3_reply(401,'signature_rejected');
try {
    require __DIR__.'/../../../includes/bootstrap.php';
    if (!isset($pdo) || !$pdo instanceof PDO) wn_r2g3_reply(503,'storage_unavailable');
    $result=WnRevolutWebhookEventStore::recordSandbox($pdo,$body,$headers,[$secret]);
    if (($result['ok']??false)!==true) wn_r2g3_reply(503,'storage_unavailable');
    // Only verified ORDER_COMPLETED can settle. Duplicate deliveries are safe and retryable.
    if (($inspection['event_type']??'')!=='ORDER_COMPLETED') {
        wn_r2g3_reply(200,'event_recorded');
    }
    $eventId=(int)($result['event_id']??0);
    if ($eventId<1) wn_r2g3_reply(503,'event_storage_unavailable');
    // Serialize processing of this webhook fingerprint, including retries after failure.
    $lockName='wn_stage7_event_'.hash('sha256',(string)$eventId);
    $lock=$pdo->prepare('SELECT GET_LOCK(?, 3)');$lock->execute([$lockName]);
    if ((int)$lock->fetchColumn()!==1) wn_r2g3_reply(503,'busy_retry');
    try {
        $s=$pdo->prepare("SELECT processing_status FROM wn_revolut_webhook_events WHERE id=? AND environment='sandbox'");
        $s->execute([$eventId]);$current=$s->fetchColumn();
        if ($current==='processed') wn_r2g3_reply(200,'already_processed');
        if ($current!=='received') wn_r2g3_reply(503,'manual_review_required');
        $outcome=WnRevolutStage7Settlement::handle($pdo,(string)$inspection['provider_order_id']);
        if (in_array($outcome,['paid','already_paid'],true)) {
            $s=$pdo->prepare("UPDATE wn_revolut_webhook_events SET processing_status='processed', processed_at=COALESCE(processed_at,NOW()) WHERE id=? AND processing_status='received'");
            $s->execute([$eventId]);
            wn_r2g3_reply(200,$outcome);
        }
        if ($outcome==='hold') {
            $s=$pdo->prepare("UPDATE wn_revolut_webhook_events SET processing_status='ignored' WHERE id=? AND processing_status='received'");
            $s->execute([$eventId]);
            wn_r2g3_reply(200,'manual_review_required');
        }
        wn_r2g3_reply(503,'provider_check_retry');
    } finally {
        $unlock=$pdo->prepare('SELECT RELEASE_LOCK(?)');$unlock->execute([$lockName]);
    }
} catch(Throwable $e) { wn_r2g3_reply(503,'storage_unavailable'); }
