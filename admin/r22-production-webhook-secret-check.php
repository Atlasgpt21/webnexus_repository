<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/r22-webhook-manager.php';
require_once __DIR__.'/../includes/revolut-production-webhook-audit.php';
require_once __DIR__.'/../includes/r22-webhook-secret-check.php';
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
$messages = [
    'match' => 'MATCH: The configured signing secret matches exactly one LIVE endpoint with ORDER_COMPLETED. Delivery has not yet been tested.',
    'mismatch' => 'HOLD: The configured secret does not match the LIVE webhook. Do not enable the receiver or replace secrets without review.',
    'local_secret_missing' => 'HOLD: The production signing secret is missing or invalid.',
    'provider_read_failed' => 'HOLD: The authenticated LIVE webhook GET did not return HTTP 200.',
    'inventory_invalid' => 'HOLD: The provider webhook inventory has an unrecognized shape.',
    'endpoint_missing' => 'HOLD: The exact production webhook endpoint was not found.',
    'endpoint_ambiguous' => 'HOLD: Multiple entries match the production endpoint.',
    'completion_event_missing' => 'HOLD: The matching webhook does not report ORDER_COMPLETED.',
    'provider_secret_unavailable' => 'HOLD: The provider did not return a usable signing secret. No match inferred.',
    'webhook_id_invalid' => 'HOLD: The matching webhook ID is missing or invalid; no detail request was made.',
    'provider_detail_failed' => 'HOLD: The read-only GET for the matching webhook did not return HTTP 200.',
    'provider_detail_mismatch' => 'HOLD: Webhook details did not match the selected provider ID and exact production endpoint.',
    'check_failed' => 'HOLD: The check could not complete. Review the server error log privately.',
];
$status = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!verify_csrf()) { http_response_code(403); exit('Invalid CSRF token'); }
    try {
        $secret = WnRevolutProductionWebhookAudit::signingSecret();
        $status = $secret === null ? 'local_secret_missing'
            : WnR22WebhookSecretCheck::compare(WnR22WebhookManager::call('GET'), $secret, [WnR22WebhookManager::class, 'retrieve']);
        unset($secret);
    } catch (Throwable $e) {
        error_log('WN LIVE webhook secret check failed: '.get_class($e));
        $status = 'check_failed';
    }
}
function wnskh(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>LIVE Webhook Secret Check</title><link rel="stylesheet" href="/assets/css/r22-control.css"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head>
<body><?php require __DIR__ . '/../includes/admin-sidebar-r22.php'; ?><main>
<header><h1>LIVE webhook signing-secret check</h1><p>Administrator-only, read-only Merchant API GET. No registration, rotation, receiver activation, settlement or provisioning.</p></header>
<section class="panel">
<p>Expected endpoint: <code><?=wnskh(WnR22WebhookSecretCheck::URL)?></code></p>
<p>Neither signing secret, API credential, fingerprint nor raw API response is displayed or saved by this check.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=wnskh(csrf())?>"><button type="submit">Compare LIVE webhook secret (GET only)</button></form>
<?php if ($status !== null): ?><p role="status"><strong><?=wnskh($messages[$status])?></strong></p><?php endif; ?>
<p>A MATCH proves configuration correspondence at check time, not delivery, payment success or readiness to launch. All activation settings remain unchanged.</p>
<a href="r22-production-webhooks.php">Return to Production Webhooks</a>
</section></main></body></html>
