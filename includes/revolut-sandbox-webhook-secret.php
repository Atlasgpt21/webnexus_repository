<?php
declare(strict_types=1);
/** Private-only Sandbox signing secret. Never use Merchant API key as a substitute. */
final class WnSandboxWebhookSecret {
    public static function read(): ?string {
        $env=getenv('WN_REVOLUT_SANDBOX_WEBHOOK_SIGNING_SECRET');
        if(is_string($env) && strlen(trim($env))>=16) return trim($env);
        $root=realpath(dirname(__DIR__));
        if($root===false || basename(dirname($root))!=='public_html') return null;
        $dir=realpath(dirname(dirname($root)).'/webnexus_private/revolut');
        if($dir===false) return null;
        $file=realpath($dir.'/sandbox-webhook-secret.php');
        if($file===false || dirname($file)!==$dir || !is_readable($file)) return null;
        $data=require $file;
        $secret=is_array($data)?($data['sandbox_webhook_signing_secret']??null):null;
        return is_string($secret) && strlen(trim($secret))>=16?trim($secret):null;
    }
}
