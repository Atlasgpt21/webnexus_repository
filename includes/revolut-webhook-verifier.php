<?php
declare(strict_types=1);
/** Revolut Merchant webhook signature verification. No network or database side effects. */
final class WnRevolutWebhookVerifier {
    private const MAX_BODY_BYTES = 65536;
    private const WINDOW_MS = 300000;
    /** @param list<string> $secrets */
    public static function verify(string $body, string $timestamp, string $signatureHeader, array $secrets, ?int $nowMs = null): array {
        if ($body === '' || strlen($body) > self::MAX_BODY_BYTES) return ['ok'=>false,'reason'=>'invalid_body'];
        if (!preg_match('/^[0-9]{13}$/D', $timestamp)) return ['ok'=>false,'reason'=>'invalid_timestamp'];
        $nowMs ??= (int)floor(microtime(true)*1000);
        if (abs($nowMs-(int)$timestamp)>self::WINDOW_MS) return ['ok'=>false,'reason'=>'timestamp_outside_window'];
        if ($signatureHeader === '' || strlen($signatureHeader)>1024) return ['ok'=>false,'reason'=>'invalid_signature_header'];
        $provided=[];
        foreach(explode(',', $signatureHeader) as $part) {
            $part=trim($part);
            if (!preg_match('/^v1=([a-f0-9]{64})$/Di', $part, $m)) return ['ok'=>false,'reason'=>'invalid_signature_header'];
            $provided[]=strtolower($m[1]);
        }
        if (count($provided)>8) return ['ok'=>false,'reason'=>'too_many_signatures'];
        $message='v1.'.$timestamp.'.'.$body;
        foreach($secrets as $secret) {
            if (!is_string($secret) || strlen($secret)<16) continue;
            $expected=hash_hmac('sha256',$message,$secret);
            foreach($provided as $received) {
                if (hash_equals($expected,$received)) return ['ok'=>true,'reason'=>'verified'];
            }
        }
        return ['ok'=>false,'reason'=>'signature_mismatch'];
    }
    /** No fallback to the Merchant API secret: webhook signing secrets are independent. */
    /** Read Sandbox webhook secret from environment or private server-side file only. */
    private static function sandboxSecret(): ?string {
        $env=getenv('WN_REVOLUT_SANDBOX_WEBHOOK_SIGNING_SECRET');
        if (is_string($env) && strlen(trim($env))>=16) return trim($env);
        // /account/public_html/portal/includes -> /account/webnexus_private/revolut
        $portalRoot=realpath(dirname(__DIR__));
        if ($portalRoot===false) return null;
        $publicHtml=dirname($portalRoot);
        if (basename($publicHtml)!=='public_html') return null;
        $privateDir=dirname($publicHtml).'/webnexus_private/revolut';
        $resolvedDir=realpath($privateDir);
        $resolvedFile=realpath($privateDir.'/sandbox-webhook-secret.php');
        if ($resolvedDir===false || $resolvedFile===false || dirname($resolvedFile)!==$resolvedDir || !is_file($resolvedFile) || !is_readable($resolvedFile)) return null;
        $settings=require $resolvedFile;
        if (!is_array($settings)) return null;
        $key=$settings['sandbox_webhook_signing_secret']??null;
        return is_string($key) && strlen(trim($key))>=16 ? trim($key) : null;
    }
    public static function configured(): bool { return self::sandboxSecret()!==null; }
    /** Synthetic local test; never accepts network payloads and never exposes the secret. */
    public static function localSelfTest(): array {
        $secret=self::sandboxSecret();
        if ($secret===null) return ['ok'=>false,'message'=>'Signing secret not configured'];
        $timestamp=(string)((int)floor(microtime(true)*1000));
        $body='{"event":"WEBNEXUS_LOCAL_TEST","sandbox":true}';
        $signature='v1='.hash_hmac('sha256','v1.'.$timestamp.'.'.$body,$secret);
        $valid=self::verify($body,$timestamp,$signature,[$secret]);
        $invalid=self::verify($body.' ',$timestamp,$signature,[$secret]);
        return ['ok'=>($valid['ok']===true && $invalid['ok']===false),'message'=>'Synthetic HMAC verification and tamper rejection'];
    }
}
