<?php
declare(strict_types=1);
/** Stage 3F.2F: pure offline decision policy; NO database, HTTP, or order mutations. */
final class WnRevolutWebhookLifecyclePolicy
{
    /** @return array{decision:string,reason:string,may_settle:bool,may_provision:bool} */
    public static function evaluate(string $environment, string $eventType, ?string $providerOrderId, bool $verified, bool $duplicate): array
    {
        $response = static fn(string $decision, string $reason): array => [
            'decision' => $decision, 'reason' => $reason,
            'may_settle' => false, 'may_provision' => false,
        ];
        if ($environment !== 'sandbox') return $response('reject', 'environment_not_sandbox');
        if (!$verified) return $response('reject', 'event_not_verified');
        if ($providerOrderId === null || !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/iD', $providerOrderId)) {
            return $response('reject', 'invalid_provider_order_id');
        }
        if ($duplicate) return $response('ignore', 'identical_payload_previously_stored');
        if ($eventType === '' || strlen($eventType) > 80) return $response('manual_review', 'event_type_not_supported_by_store');
        return $response('manual_review', 'verified_event_requires_independent_order_reconciliation');
    }
}
