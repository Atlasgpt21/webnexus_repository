<?php
declare(strict_types=1);
/** Stage 3F.2D: offline-only validation building block. Not an HTTP endpoint. */
final class WnRevolutWebhookReceiverCore {
    private const MAX_BODY = 65536;
    /**
     * Validate an untrusted webhook envelope without writing to DB or mutating orders.
     * Secrets are supplied only by server-side callers; never from HTTP request fields.
     * @param array<string,string> $headers normalized header names, lowercase
     * @param list<string> $signingSecrets
     * @return array{ok:bool,reason:string,event_type:?string,provider_order_id:?string}
     */
    public static function inspect(string $rawBody, array $headers, array $signingSecrets, ?int $nowMs=null): array {
        $fail=static fn(string $reason): array => ['ok'=>false,'reason'=>$reason,'event_type'=>null,'provider_order_id'=>null];
        if ($rawBody==='' || strlen($rawBody)>self::MAX_BODY) return $fail('invalid_body');
        if (!class_exists('WnRevolutWebhookVerifier', false)) return $fail('verifier_unavailable');
        $timestamp=$headers['revolut-request-timestamp']??'';
        $signature=$headers['revolut-signature']??'';
        if (!is_string($timestamp) || !is_string($signature)) return $fail('invalid_headers');
        $verified=WnRevolutWebhookVerifier::verify($rawBody,$timestamp,$signature,$signingSecrets,$nowMs);
        if (($verified['ok']??false)!==true) return $fail('signature_rejected');
        try { $event=json_decode($rawBody,true,32,JSON_THROW_ON_ERROR); }
        catch (JsonException $e) { return $fail('invalid_json'); }
        if (!is_array($event) || array_is_list($event)) return $fail('invalid_event');
        $type=$event['event']??null;
        $order=$event['order_id']??null;
        if (!is_string($type) || $type==='' || strlen($type)>120) return $fail('invalid_event_type');
        if (!is_string($order) || !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/iD',$order)) return $fail('invalid_order_id');
        return ['ok'=>true,'reason'=>'signature_and_shape_valid','event_type'=>$type,'provider_order_id'=>$order];
    }
}
