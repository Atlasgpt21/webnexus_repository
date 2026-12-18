<?php
declare(strict_types=1);
/** R2H.5.2: fail-closed production provider verifier. No DB writes or provisioning. */
final class WnR2H5ProductionVerifier
{
    private const BASE = 'https://merchant.revolut.com';
    private const API_VERSION = '2026-08-17';
    public const LIVE_FETCH_ENABLED = true; // Read-only GET only; settlement remains locked.

    /** Validate the response to a trusted, authenticated GET, not arbitrary webhook input. */
    public static function validateResponse(string $requestedId, int $http, string $raw): array
    {
        $deny = static fn(string $reason): array => ['ok'=>false,'reason'=>$reason,'evidence'=>null];
        if (!self::uuid($requestedId)) return $deny('invalid_requested_id');
        if ($http !== 200) return $deny('provider_http_not_200');
        if (strlen($raw) > 65536) return $deny('response_too_large');
        try { $d = json_decode($raw, true, 32, JSON_THROW_ON_ERROR); }
        catch (JsonException $e) { return $deny('invalid_json'); }
        if (!is_array($d)) return $deny('invalid_body');
        $id = $d['id'] ?? null;
        if (!is_string($id) || !self::uuid($id) || !hash_equals(strtolower($requestedId), strtolower($id))) return $deny('provider_id_mismatch');
        if (($d['state'] ?? null) !== 'completed') return $deny('provider_not_completed');
        if (!is_int($d['amount'] ?? null) || $d['amount'] < 1) return $deny('invalid_amount');
        if (($d['currency'] ?? null) !== 'EUR') return $deny('currency_not_eur');
        $metadata = $d['metadata'] ?? null;
        $reference = is_array($metadata) ? ($metadata['webnexus_reference'] ?? null) : null;
        if (!is_string($reference) || !preg_match('/^[a-zA-Z0-9_-]{8,190}$/D', $reference)) return $deny('missing_or_invalid_reference');
        return ['ok'=>true,'reason'=>'provider_response_shape_valid_only','evidence'=>[
            'provider'=>'revolut','provider_order_id'=>strtolower($id),'provider_state'=>'completed',
            'amount_minor'=>$d['amount'],'currency'=>'EUR','merchant_reference'=>$reference,
        ]];
    }

    /** Authenticated, read-only LIVE fetch via the existing production client.
     * This does not authorize settlement or provisioning.
     */
    public static function retrieve(string $providerOrderId): array
    {
        $deny = static fn(string $reason): array => ['ok'=>false,'reason'=>$reason,'evidence'=>null];
        if (!self::uuid($providerOrderId)) return $deny('invalid_requested_id');
        require_once __DIR__.'/r22-production-client.php';
        try {
            $r = WnR22ProductionClient::inspectOrderReadOnly($providerOrderId);
        } catch (Throwable $e) {
            return $deny('production_read_exception');
        }
        if (!($r['ok'] ?? false)) return $deny('production_read_failed');
        if (($r['http'] ?? null) !== 200) return $deny('unexpected_http_status');
        $id = $r['id'] ?? null;
        if (!is_string($id) || !self::uuid($id) || !hash_equals(strtolower($providerOrderId), strtolower($id))) return $deny('provider_id_mismatch');
        if (($r['state'] ?? null) !== 'completed') return $deny('provider_not_completed');
        $amount = $r['amount_minor'] ?? null;
        if (!is_int($amount) || $amount < 1) return $deny('invalid_amount');
        if (($r['currency'] ?? null) !== 'EUR') return $deny('currency_not_eur');
        $reference = $r['merchant_reference'] ?? null;
        if (!is_string($reference) || !preg_match('/^[a-zA-Z0-9_-]{8,190}$/D', $reference)) return $deny('missing_or_invalid_reference');
        return ['ok'=>true,'reason'=>'live_provider_read_verified_requires_order_policy', 'evidence'=>[
            'environment'=>'live','provider'=>'revolut','provider_order_id'=>strtolower($id),
            'provider_state'=>'completed','amount_minor'=>$amount,'currency'=>'EUR',
            'merchant_reference'=>$reference,
        ]];
    }

    private static function uuid(string $id): bool
    {
        return (bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $id);
    }
}
