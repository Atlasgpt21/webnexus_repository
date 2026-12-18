<?php
declare(strict_types=1);
/** Live Revolut webhook: signature verified, audit only. NEVER settles payments. */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
function wn_live_reply(int $http,string $status): never {
    http_response_code($http);
    echo json_encode(['status'=>$status],JSON_UNESCAPED_SLASHES);
    exit;
}
if (($_SERVER['REQUEST_METHOD']??'')!=='POST') {header('Allow: POST');wn_live_reply(405,'method_not_allowed');}
if (stripos((string)($_SERVER['CONTENT_TYPE']??''),'application/json')!==0) wn_live_reply(415,'unsupported_media_type');
if ((int)($_SERVER['CONTENT_LENGTH']??0)>65536) wn_live_reply(413,'payload_too_large');
// This switch authorizes signed audit intake ONLY, not live payment operations.
require __DIR__.'/../../../includes/bootstrap.php';
require_once __DIR__.'/../../../includes/revolut-production-webhook-audit.php';
if (!WnRevolutProductionWebhookAudit::enabled()) wn_live_reply(503,'audit_receiver_disabled');
require_once __DIR__.'/../../../includes/revolut-webhook-verifier.php';
require_once __DIR__.'/../../../includes/revolut-webhook-receiver-core.php';
require_once __DIR__.'/../../../includes/revolut-production-webhook-audit.php';
$secret=WnRevolutProductionWebhookAudit::signingSecret();
if ($secret===null) wn_live_reply(503,'signing_secret_unavailable');
$body=file_get_contents('php://input',false,null,0,65537);
if (!is_string($body)||$body===''||strlen($body)>65536) wn_live_reply(413,'invalid_payload');
$headers=['revolut-request-timestamp'=>(string)($_SERVER['HTTP_REVOLUT_REQUEST_TIMESTAMP']??''),'revolut-signature'=>(string)($_SERVER['HTTP_REVOLUT_SIGNATURE']??'')];
$check=WnRevolutWebhookReceiverCore::inspect($body,$headers,[$secret]);
if (($check['ok']??false)!==true) wn_live_reply(401,'signature_rejected');
try {
    if (!isset($pdo)||!($pdo instanceof PDO)) wn_live_reply(503,'storage_unavailable');
    $outcome=WnRevolutProductionWebhookAudit::record($pdo,$body,$headers,$secret);
    if (($outcome['ok']??false)!==true) wn_live_reply(503,'storage_unavailable');
    wn_live_reply(200,$outcome['status']);
} catch(Throwable $e) {wn_live_reply(503,'storage_unavailable');}
