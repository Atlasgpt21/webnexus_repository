<?php
declare(strict_types=1);
/** Offline-only classification. NOT a durable deduplication or payment decision. */
final class WnRevolutWebhookIdentityPolicy {
    public static function classify(string $environment, string $eventType, string $orderId, string $rawBody, array $prior): array {
        $hold = static fn(string $reason): array => ['decision'=>'HOLD','reason'=>$reason,'may_settle'=>false,'may_provision'=>false];
        if ($environment !== 'sandbox') return $hold('sandbox_only');
        if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/iD', $orderId)) return $hold('invalid_order_id');
        if ($eventType === '' || strlen($eventType) > 80 || $rawBody === '' || strlen($rawBody) > 65536) return $hold('invalid_event');
        $fingerprint = hash('sha256', $rawBody);
        foreach ($prior as $entry) {
            if (!is_array($entry) || !isset($entry['environment'],$entry['event_type'],$entry['provider_order_id'],$entry['fingerprint'])) return $hold('invalid_prior_records');
            if ($entry['environment'] !== $environment) continue;
            if (hash_equals((string)$entry['fingerprint'], $fingerprint)) return ['decision'=>'DUPLICATE_PAYLOAD','reason'=>'same_payload_fingerprint','may_settle'=>false,'may_provision'=>false];
        }
        foreach ($prior as $entry) {
            if ($entry['environment'] === $environment && $entry['event_type'] === $eventType && strcasecmp((string)$entry['provider_order_id'], $orderId) === 0) {
                return $hold('semantic_collision_manual_review');
            }
        }
        return ['decision'=>'NEW_CANDIDATE','reason'=>'no_local_collision_found_not_provider_confirmation','may_settle'=>false,'may_provision'=>false];
    }
}
