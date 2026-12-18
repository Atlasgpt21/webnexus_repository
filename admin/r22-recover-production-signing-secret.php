<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/r22-webhook-manager.php';
require_once __DIR__.'/../includes/r22-webhook-secret-check.php';
require_once __DIR__.'/../includes/revolut-production-webhook-audit.php';
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
$message = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!verify_csrf()) { http_response_code(403); exit('Invalid CSRF token'); }
    try {
        if (($_SERVER['HTTP_HOST'] ?? '') !== 'portal.webnexus.gr') throw new RuntimeException('HOLD: Production host required.');
        if (!method_exists(WnRevolutProductionWebhookAudit::class, 'signingSecretDirectory')) throw new RuntimeException('HOLD: Upload the new audit helper first.');
        $env = getenv('WN_REVOLUT_PRODUCTION_WEBHOOK_SIGNING_SECRET');
        if ($env !== false && $env !== '') throw new RuntimeException('HOLD: Environment secret is set and takes precedence. No file was written.');
        $dir = WnRevolutProductionWebhookAudit::signingSecretDirectory();
        if ($dir === null || !is_writable($dir)) throw new RuntimeException('HOLD: Private directory unavailable or not writable.');
        $target = $dir.'/production-webhook-signing-secret.php';
        if (file_exists($target) || is_link($target)) throw new RuntimeException('HOLD: Destination already exists. It will not be overwritten.');
        $inventory = WnR22WebhookManager::call('GET');
        if (($inventory['ok'] ?? false) !== true || ($inventory['http'] ?? null) !== 200) throw new RuntimeException('HOLD: Cannot read LIVE inventory.');
        $data = $inventory['data'] ?? null;
        $hooks = is_array($data) ? (array_is_list($data) ? $data : ($data['webhooks'] ?? null)) : null;
        if (!is_array($hooks) || !array_is_list($hooks)) throw new RuntimeException('HOLD: Unrecognized inventory shape.');
        $matches = [];
        foreach ($hooks as $hook) {
            if (!is_array($hook) || !is_string($hook['url'] ?? null)) throw new RuntimeException('HOLD: Invalid inventory entry.');
            if ($hook['url'] === WnR22WebhookSecretCheck::URL) $matches[] = $hook;
        }
        if (count($matches) !== 1) throw new RuntimeException('HOLD: Exactly one production endpoint required.');
        $id = $matches[0]['id'] ?? null;
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{1,190}$/D', $id)) throw new RuntimeException('HOLD: Invalid webhook ID.');
        $details = WnR22WebhookManager::retrieve($id);
        $hook = $details['data'] ?? null;
        if (($details['ok'] ?? false) !== true || ($details['http'] ?? null) !== 200 || !is_array($hook) || ($hook['id'] ?? null) !== $id) throw new RuntimeException('HOLD: Provider detail identity could not be verified.');
        $secret = $hook['signing_secret'] ?? null;
        if (!is_string($secret) || strlen($secret) < 16 || WnR22WebhookSecretCheck::compare(['ok'=>true,'http'=>200,'data'=>['webhooks'=>[$hook]]], $secret) !== 'match') throw new RuntimeException('HOLD: Provider secret, endpoint or ORDER_COMPLETED not verified.');
        $content = "<?php\nreturn ".var_export(['production_webhook_signing_secret'=>$secret], true).";\n";
        $mask = umask(0077);
        try { $file = fopen($target, 'x'); } finally { umask($mask); }
        if ($file === false) throw new RuntimeException('HOLD: Cannot exclusively create private file. No overwrite attempted.');
        $saved = false;
        try {
            if (!chmod($target, 0600)) throw new RuntimeException('HOLD: Cannot restrict private file permissions.');
            if (fwrite($file, $content) !== strlen($content) || !fflush($file)) throw new RuntimeException('HOLD: Private file write failed.');
            $saved = true;
        } finally {
            fclose($file);
            if (!$saved && !unlink($target)) error_log('WN LIVE recovery: incomplete private file requires manual cleanup.');
        }
        unset($secret, $content, $details, $hook, $inventory, $data, $hooks, $matches);
        $loaded = WnRevolutProductionWebhookAudit::signingSecret();
        if ($loaded === null) throw new RuntimeException('HOLD: File created but helper cannot load it. Do not retry recovery.');
        unset($loaded);
        $message = 'SAVED: Existing LIVE webhook signing secret recovered privately. No rotation or activation performed. Run the separate MATCH check and local HMAC self-test.';
    } catch (Throwable $e) {
        error_log('WN LIVE signing secret recovery failed: '.get_class($e));
        $message = $e instanceof RuntimeException && str_starts_with($e->getMessage(), 'HOLD:')
            ? $e->getMessage() : 'HOLD: Recovery failed. Review server logs privately. Do not retry blindly.';
    }
}
function wnrh(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Recover existing LIVE signing secret</title><link rel="stylesheet" href="/assets/css/r22-control.css"></head><body><main>
<h1>Recover existing LIVE webhook signing secret</h1>
<p>GET only at Revolut. Creates one new private file outside public_html. Never overwrites an existing file, registers a webhook, rotates a secret or enables payments.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=wnrh(csrf())?>"><button type="submit">Recover existing secret privately (once)</button></form>
<?php if ($message !== ''): ?><p role="status"><?=wnrh($message)?></p><?php endif; ?>
<p><a href="r22-production-webhook-secret-check.php">Run MATCH check</a> | <a href="r22-production-webhooks.php">Production Webhooks / HMAC self-test</a></p>
<p>Remove this temporary recovery page after verification. Do not send secrets or private file contents in chat.</p>
</main></body></html>
