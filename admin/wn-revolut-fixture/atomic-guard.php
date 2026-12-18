<?php
declare(strict_types=1);
/** WebNexus R2H5 atomic settlement guard. No external calls or commits here. */
final class WnR2H5AtomicGuard
{
    public const SETTLEMENT_ENABLED = false; // Activation requires DB uniqueness migration + E2E validation.

    /** Must be called INSIDE a transaction. Returns locked rows; caller owns commit/rollback. */
    public static function lock(PDO $pdo, int $orderId, int $paymentId, string $providerOrderId): array
    {
        $deny = static fn(string $r): array => ['ok'=>false,'reason'=>$r];
        if (!$pdo->inTransaction()) return $deny('transaction_required');
        if ($orderId < 1 || $paymentId < 1 || !preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD', $providerOrderId)) return $deny('invalid_identity');
        $get = static function(string $sql, array $args) use ($pdo): ?array {
            $s=$pdo->prepare($sql); $s->execute($args); $r=$s->fetch(PDO::FETCH_ASSOC);
            return $r===false ? null : $r;
        };
        $order=$get('SELECT id,user_id,status,payment_status,provisioning_status,total,currency FROM orders WHERE id=? FOR UPDATE',[$orderId]);
        $payment=$get('SELECT id,order_id,user_id,gateway,gateway_reference,amount,currency,status,mode FROM payments WHERE id=? FOR UPDATE',[$paymentId]);
        $gateway=$get('SELECT gateway,enabled,mode FROM payment_gateways WHERE gateway=? FOR UPDATE',['revolut']);
        $intent=$get("SELECT id,order_id,environment,provider_order_id,merchant_reference,amount_minor,currency,status FROM wn_revolut_payment_intents WHERE order_id=? AND environment='production' AND provider_order_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE",[$orderId,$providerOrderId]);
        $identity=$get('SELECT id,webnexus_order_id,state,amount_minor,currency,merchant_reference FROM wn_revolut_production_transactions WHERE provider=? AND environment=? AND provider_order_id=? FOR UPDATE',['revolut','live',$providerOrderId]);
        if (!$order || !$payment || !$intent || !$gateway) return $deny('required_record_missing');
        if ((int)$payment['order_id']!==$orderId || (int)$intent['order_id']!==$orderId || (int)$payment['user_id']!==(int)$order['user_id']) return $deny('order_identity_mismatch');
        if ($identity && ((int)$identity['webnexus_order_id']!==$orderId || $identity['state']==='settled')) return $deny('identity_conflict_or_already_settled');
        if ($order['status']!=='pending_payment' || $order['payment_status']!=='unpaid' || $order['provisioning_status']!=='not_started') return $deny('order_not_eligible');
        if ($payment['gateway']!=='revolut' || $payment['mode']!=='live' || $payment['status']!=='pending') return $deny('payment_not_eligible');
        if (!hash_equals(strtolower((string)$payment['gateway_reference']),$providerOrderId)) return $deny('payment_provider_mismatch');
        if ($gateway['mode']!=='live' || (int)$gateway['enabled']!==1) return $deny('gateway_not_live');
        if (!in_array($intent['status'],['pending','completed'],true)) return $deny('intent_not_eligible');
        return ['ok'=>true,'reason'=>'locked','order'=>$order,'payment'=>$payment,'intent'=>$intent,'identity'=>$identity];
    }

    /** Compatibility: read-only preflight, always rolls back. */
    public static function inspect(PDO $pdo,int $orderId,int $paymentId,string $providerOrderId): array
    {
        if ($pdo->inTransaction()) return ['ok'=>false,'reason'=>'existing_transaction_not_supported','committed'=>false];
        try { $pdo->beginTransaction(); $r=self::lock($pdo,$orderId,$paymentId,strtolower($providerOrderId)); $pdo->rollBack(); unset($r['order'],$r['payment'],$r['intent'],$r['identity']); $r['committed']=false; return $r; }
        catch(Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); return ['ok'=>false,'reason'=>'guard_database_error','committed'=>false]; }
    }
    public static function settle(PDO $pdo,int $orderId,int $paymentId,string $providerOrderId): array
    {
        return ['ok'=>false,'reason'=>'use_coordinator_for_authenticated_provider_verification','committed'=>false,'provisioning_triggered'=>false];
    }
}
