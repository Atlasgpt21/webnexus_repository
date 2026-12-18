<?php
declare(strict_types=1);
/**
 * WebNexus: fail-closed, read-only LIVE payment evidence for domain provisioning.
 * No payment creation, order updates, registrar requests, or LIVE activation.
 * This is a prerequisite verifier, NOT an authorization to register a domain.
 */
require_once __DIR__ . '/r22-production-client.php';
require_once __DIR__ . '/r22-production-checkout-policy.php';

final class WnDomainLivePaymentEvidence
{
    public static function verify(PDO $pdo, int $orderId): array
    {
        $deny = static fn(string $reason): array => ['ok' => false, 'reason' => $reason];
        if ($orderId < 1) return $deny('invalid_order_id');
        try {
            $q = $pdo->prepare('SELECT id, user_id, total, currency, payment_status, status, provisioning_status FROM orders WHERE id = ? LIMIT 1');
            $q->execute([$orderId]);
            $order = $q->fetch(PDO::FETCH_ASSOC);
            if (!$order) return $deny('order_not_found');
            if ($order['payment_status'] !== 'paid' || $order['status'] !== 'processing' || $order['provisioning_status'] !== 'not_started') {
                return $deny('order_not_eligible');
            }
            if (strtoupper((string)$order['currency']) !== 'EUR') return $deny('currency_not_supported');
            $expected = WnR22ProductionCheckoutPolicy::amountMinor((string)$order['total']);
            if ($expected === null) return $deny('invalid_order_amount');

            $q = $pdo->prepare("SELECT id, user_id, gateway, gateway_reference, amount, currency, status, mode FROM payments WHERE order_id = ? AND status = 'paid' ORDER BY id DESC LIMIT 20");
            $q->execute([$orderId]);
            $payments = $q->fetchAll(PDO::FETCH_ASSOC);
            if (!$payments) return $deny('no_paid_payment');
            // Fail closed on ambiguity: never choose between multiple LIVE payment records.
            $live = array_values(array_filter($payments, static fn(array $p): bool => strtolower((string)$p['mode']) === 'live'));
            if (count($live) !== 1) return $deny('live_payment_missing_or_ambiguous');
            $p = $live[0];
            if (strtolower((string)$p['gateway']) !== 'revolut') return $deny('unsupported_live_gateway');
            if ((int)$p['user_id'] !== (int)$order['user_id']) return $deny('payment_owner_mismatch');
            if (strtoupper((string)$p['currency']) !== 'EUR') return $deny('payment_currency_mismatch');
            $actual = WnR22ProductionCheckoutPolicy::amountMinor((string)$p['amount']);
            if ($actual === null || $actual !== $expected) return $deny('payment_amount_mismatch');
            $providerId = (string)$p['gateway_reference'];
            if (!preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/iD', $providerId)) return $deny('invalid_provider_reference');
            // The provider GET is read-only and works with the global Production gate CLOSED.
            $provider = WnR22ProductionClient::inspectOrderReadOnly($providerId);
            if (($provider['ok'] ?? false) !== true) return $deny('provider_verification_failed');
            if (strtolower((string)$provider['state']) !== 'completed') return $deny('provider_not_completed');
            if ((int)$provider['amount_minor'] !== $expected || strtoupper((string)$provider['currency']) !== 'EUR') return $deny('provider_amount_or_currency_mismatch');
            if (!hash_equals('WN-' . $orderId, (string)($provider['merchant_reference'] ?? ''))) return $deny('provider_order_reference_mismatch');
            return [
                'ok' => true,
                'order_id' => $orderId,
                'payment_id' => (int)$p['id'],
                'provider_order_id' => $providerId,
                'amount_minor' => $expected,
                'currency' => 'EUR',
                'verified_at' => (string)$provider['verified_at'],
                'note' => 'Read-only evidence only; registrar execution remains disabled.'
            ];
        } catch (Throwable $e) {
            error_log('WN live payment evidence check failed: ' . $e->getMessage());
            return $deny('verification_unavailable');
        }
    }
}
