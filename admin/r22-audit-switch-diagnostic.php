<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
require_once __DIR__.'/../includes/revolut-production-webhook-audit.php';

$env = getenv('WN_REVOLUT_PRODUCTION_WEBHOOK_AUDIT_ENABLED');
$rows = [
    'Diagnostic version' => 'AUDIT-DIAG-1',
    'Loaded helper supports private switch' => method_exists(WnRevolutProductionWebhookAudit::class, 'enabled') ? 'YES' : 'NO - old helper loaded',
    'Environment override' => $env === false || $env === '' ? 'NOT SET' : ($env === 'yes' ? 'ENABLES AUDIT' : 'DISABLES AUDIT (nonempty value other than yes)'),
];
$root = realpath(dirname(__DIR__));
$layout = $root !== false && basename(dirname($root)) === 'public_html';
$rows['Expected hosting layout'] = $layout ? 'YES' : 'NO';
$rows['Private directory'] = 'UNAVAILABLE';
$rows['Private switch'] = 'NOT CHECKED';
if ($layout) {
    $publicHtml = dirname($root);
    $dir = realpath(dirname($publicHtml).'/webnexus_private/revolut');
    if ($dir !== false && $dir !== $publicHtml && !str_starts_with($dir, $publicHtml.DIRECTORY_SEPARATOR)) {
        $rows['Private directory'] = 'FOUND OUTSIDE public_html';
        $file = realpath($dir.'/production-audit-receiver-switch.php');
        $rows['Private switch'] = $file === false ? 'MISSING OR NOT ACCESSIBLE'
            : ((dirname($file) === $dir && is_file($file) && is_readable($file)) ? 'FOUND AND READABLE' : 'INVALID LOCATION OR NOT READABLE');
    }
}
$rows['Effective audit state'] = 'UNKNOWN - old helper loaded';
if (method_exists(WnRevolutProductionWebhookAudit::class, 'enabled')) {
    try {
        $rows['Effective audit state'] = WnRevolutProductionWebhookAudit::enabled()
            ? 'ENABLED' : 'DISABLED (if file is readable and no override, review switch format in server log)';
    } catch (Throwable $e) {
        error_log('WN audit switch diagnostic failed: '.get_class($e));
        $rows['Effective audit state'] = 'ERROR - review server log privately';
    }
}
function wnasd(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Audit switch diagnostic</title><link rel="stylesheet" href="/assets/css/r22-control.css"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head>
<body><?php require __DIR__ . '/../includes/admin-sidebar-r22.php'; ?><main><h1>Audit receiver switch - read-only diagnostic</h1>
<p>No configuration writes, provider requests, payment changes or provisioning. No secret values or raw environment values are displayed.</p>
<table><tbody><?php foreach ($rows as $name => $value): ?><tr><th><?=wnasd($name)?></th><td><?=wnasd($value)?></td></tr><?php endforeach; ?></tbody></table>
<p>This inspects the helper loaded by this request, not proof of webhook delivery. If ENABLED here but Disabled on the main screen, verify that the updated admin and endpoint files were deployed and ask hosting support about PHP opcode cache. Do not change payment flags.</p>
<p><a href="r22-production-webhooks.php">Production Webhooks</a></p>
</main></body></html>
