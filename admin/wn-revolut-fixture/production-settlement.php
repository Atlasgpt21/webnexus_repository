<?php
declare(strict_types=1);
/** R2H.5: fail-closed foundation. Deliberately NO production credentials, provider API or settlement entrypoint. */
final class WnR2H5ProductionSettlement
{
    public const ACTIVATION_ENABLED = false;

    public static function validateEvidence(array $e): array
    {
        $required=['environment','provider','provider_order_id','merchant_reference','provider_state','amount_minor','currency','order_id'];
        foreach ($required as $key) {
            if (!array_key_exists($key,$e) || $e[$key] === null || $e[$key] === '') return ['ok'=>false,'reason'=>'missing_'.$key];
        }
        if ($e['environment'] !== 'live' || $e['provider'] !== 'revolut') return ['ok'=>false,'reason'=>'wrong_environment_or_provider'];
        if (!is_string($e['provider_order_id']) || !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/iD',$e['provider_order_id'])) return ['ok'=>false,'reason'=>'invalid_provider_order_id'];
        if ($e['provider_state'] !== 'completed') return ['ok'=>false,'reason'=>'not_completed'];
        if (!is_int($e['amount_minor']) || $e['amount_minor'] < 1) return ['ok'=>false,'reason'=>'invalid_amount'];
        if ($e['currency'] !== 'EUR') return ['ok'=>false,'reason'=>'unsupported_currency'];
        if (!is_int($e['order_id']) || $e['order_id'] < 1) return ['ok'=>false,'reason'=>'invalid_order'];
        if (!is_string($e['merchant_reference']) || strlen($e['merchant_reference']) > 190 || !preg_match('/^[a-zA-Z0-9_-]{8,190}$/D',$e['merchant_reference'])) return ['ok'=>false,'reason'=>'invalid_reference'];
        return ['ok'=>true,'reason'=>'shape_valid_not_provider_verified'];
    }

    /** A fail-closed entrypoint: no live settlement until independently reviewed production provider integration exists. */
    public static function settle(PDO $pdo, array $providerEvidence): array
    {
        return ['ok'=>false,'reason'=>'PRODUCTION_LOCKED_R2H5','order_updated'=>false,'provisioning_triggered'=>false];
    }

    public static function exactMinor(string $amount): ?int
    {
        if (!preg_match('/^(0|[1-9][0-9]{0,9})\.([0-9]{2})$/D',$amount,$m)) return null;
        $minor=(int)$m[1]*100+(int)$m[2];
        return $minor > 0 ? $minor : null;
    }
}
