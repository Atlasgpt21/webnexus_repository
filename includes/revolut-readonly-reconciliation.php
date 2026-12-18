<?php
declare(strict_types=1);
/** Stage 3F.2F: read-only, sandbox-only local correlation; NEVER a payment confirmation. */
final class WnRevolutReadonlyReconciliation
{
    /** @return array{decision:string,reason:string,order_id:?int,source:?string,may_settle:bool,may_provision:bool} */
    public static function inspect(PDO $pdo, string $environment, string $providerOrderId): array
    {
        $answer = static fn(string $decision, string $reason, ?int $orderId = null, ?string $source = null): array => [
            'decision' => $decision, 'reason' => $reason, 'order_id' => $orderId,
            'source' => $source, 'may_settle' => false, 'may_provision' => false,
        ];
        if ($environment !== 'sandbox') return $answer('HOLD', 'sandbox_only');
        if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/iD', $providerOrderId)) {
            return $answer('HOLD', 'invalid_provider_order_id');
        }
        try {
            $intent = $pdo->prepare('SELECT order_id, amount_minor, currency FROM wn_revolut_payment_intents WHERE environment = :environment AND provider_order_id = :provider LIMIT 2');
            $intent->execute([':environment'=>'sandbox', ':provider'=>$providerOrderId]);
            $intents = $intent->fetchAll(PDO::FETCH_ASSOC);
            $attempt = $pdo->prepare('SELECT webnexus_order_id AS order_id, amount_minor, currency FROM wn_revolut_sandbox_payment_attempts WHERE provider_order_id = :provider LIMIT 2');
            $attempt->execute([':provider'=>$providerOrderId]);
            $attempts = $attempt->fetchAll(PDO::FETCH_ASSOC);
            if (count($intents) > 1 || count($attempts) > 1) return $answer('HOLD', 'ambiguous_provider_reference');
            if (!$intents && !$attempts) return $answer('NOT_FOUND', 'provider_order_not_registered');
            $rows = [];
            if ($intents) $rows[] = ['data'=>$intents[0], 'source'=>'payment_intent'];
            if ($attempts) $rows[] = ['data'=>$attempts[0], 'source'=>'sandbox_attempt'];
            $orderId = null;
            foreach ($rows as $entry) {
                $id = filter_var($entry['data']['order_id'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
                if ($id === false) return $answer('HOLD', 'invalid_local_order_id');
                if ($orderId !== null && $orderId !== $id) return $answer('HOLD', 'conflicting_local_orders');
                $orderId = $id;
            }
            $order = $pdo->prepare('SELECT id, total, currency FROM orders WHERE id = :id LIMIT 2');
            $order->execute([':id'=>$orderId]);
            $orders = $order->fetchAll(PDO::FETCH_ASSOC);
            if (count($orders) !== 1) return $answer('HOLD', 'local_order_missing_or_ambiguous');
            $local = $orders[0];
            $total = (string)$local['total'];
            // EUR-only exact decimal conversion. No floating-point rounding or collation comparisons.
            if (!preg_match('/^(\d{1,10})(?:\.(\d{1,2}))?$/D', $total, $m)) return $answer('HOLD', 'unsupported_order_total');
            $minor = ltrim($m[1] . str_pad($m[2] ?? '', 2, '0'), '0');
            if ($minor === '') $minor = '0';
            if ((string)$local['currency'] !== 'EUR') return $answer('HOLD', 'currency_not_supported');
            foreach ($rows as $entry) {
                $data = $entry['data'];
                if ((string)$data['currency'] !== 'EUR') return $answer('HOLD', 'currency_mismatch');
                $provided = (string)$data['amount_minor'];
                if (!preg_match('/^\d+$/D', $provided) || (ltrim($provided, '0') ?: '0') !== $minor) return $answer('HOLD', 'amount_mismatch');
            }
            return $answer('MATCH', 'local_records_consistent_not_payment_confirmation', $orderId, count($rows) === 2 ? 'both' : $rows[0]['source']);
        } catch (PDOException $e) {
            return $answer('HOLD', 'database_read_failed');
        }
    }
}
