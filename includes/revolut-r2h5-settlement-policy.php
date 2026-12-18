<?php
declare(strict_types=1);
/** R2H.5.1 deterministic settlement eligibility. Does not call APIs or write DB. */
final class WnR2H5SettlementPolicy
{
    public static function evaluate(array $provider, array $order, array $payment, array $gateway): array
    {
        $deny = static fn(string $reason): array => ['eligible'=>false,'reason'=>$reason];
        // A positive decision is a policy result only, NEVER authorization to mutate state.
        if (($gateway['mode'] ?? null) !== 'live' || (int)($gateway['enabled'] ?? 0) !== 1) return $deny('gateway_not_live_enabled');
        if (($provider['environment'] ?? null) !== 'live' || ($provider['provider'] ?? null) !== 'revolut') return $deny('wrong_provider_environment');
        if (($provider['state'] ?? null) !== 'completed') return $deny('provider_not_completed');
        $providerId = $provider['id'] ?? null;
        if (!is_string($providerId) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $providerId)) return $deny('invalid_provider_id');
        if (($provider['currency'] ?? null) !== 'EUR' || ($order['currency'] ?? null) !== 'EUR' || ($payment['currency'] ?? null) !== 'EUR') return $deny('currency_mismatch');
        if (!is_int($provider['amount'] ?? null) || $provider['amount'] < 1) return $deny('invalid_provider_amount');
        require_once __DIR__.'/revolut-r2h5-production-settlement.php';
        $orderMinor = WnR2H5ProductionSettlement::exactMinor((string)($order['total'] ?? ''));
        $paymentMinor = WnR2H5ProductionSettlement::exactMinor((string)($payment['amount'] ?? ''));
        if ($orderMinor === null || $paymentMinor === null || $orderMinor !== $provider['amount'] || $paymentMinor !== $provider['amount']) return $deny('amount_mismatch');
        if (!is_int($order['id'] ?? null) || $order['id'] < 1 || (int)($payment['order_id'] ?? 0) !== $order['id']) return $deny('order_mismatch');
        if (($order['payment_status'] ?? null) !== 'unpaid' || ($order['status'] ?? null) !== 'pending_payment' || ($order['provisioning_status'] ?? null) !== 'not_started') return $deny('order_not_eligible');
        if (($payment['mode'] ?? null) !== 'live' || ($payment['gateway'] ?? null) !== 'revolut' || ($payment['status'] ?? null) !== 'pending') return $deny('payment_not_eligible');
        if (!is_string($payment['gateway_reference'] ?? null) || !hash_equals($providerId, $payment['gateway_reference'])) return $deny('provider_id_mismatch');
        $reference = $provider['reference'] ?? null;
        if (!is_string($reference) || $reference === '' || !is_string($payment['merchant_reference'] ?? null) || !hash_equals($payment['merchant_reference'], $reference)) return $deny('reference_mismatch');
        return ['eligible'=>true,'reason'=>'policy_only_requires_live_provider_verification_and_atomic_commit'];
    }
}
