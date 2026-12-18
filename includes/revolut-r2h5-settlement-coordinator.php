<?php
declare(strict_types=1);
/** WebNexus R2H5 settlement coordinator. No provisioning/registrar actions. */
require_once __DIR__.'/revolut-r2h5-production-settlement.php';
require_once __DIR__.'/revolut-r2h5-production-verifier.php';
require_once __DIR__.'/revolut-r2h5-atomic-guard.php';
require_once __DIR__.'/r22-production-storage.php';
require_once __DIR__.'/r22-pilot17-activation.php';
final class WnR2H54SettlementCoordinator
{
    public const PRODUCTION_SETTLEMENT_ENABLED = false; // Legacy explicit lock; do not remove without production E2E approval.
    /** All release locks and explicit runtime approvals are required by every live writer. */
    public static function productionSettlementEnabled(): bool
    {
        return self::PRODUCTION_SETTLEMENT_ENABLED
            && WnR2H5AtomicGuard::SETTLEMENT_ENABLED
            && WnR2H5ProductionSettlement::ACTIVATION_ENABLED
            && getenv('WN_REVOLUT_SETTLEMENT_APPROVED') === 'yes'
            && getenv('WN_R22_PRODUCTION_ENABLED') === 'yes'
            && getenv('WN_R22_GENERAL_CHECKOUT_ENABLED') === 'yes'
            && !WnR22Pilot17Activation::requested();
    }
    public static function checkoutSettlementEnabled(): bool {
        return self::productionSettlementEnabled()
            || (WnR22Pilot17Activation::enabled() && getenv('WN_REVOLUT_SETTLEMENT_APPROVED') === 'yes')
            || (!WnR22Pilot17Activation::requested()
                && getenv('WN_REVOLUT_CHECKOUT_SETTLEMENT_ENABLED') === 'yes'
                && getenv('WN_REVOLUT_SETTLEMENT_APPROVED') === 'yes'
                && getenv('WN_R22_PRODUCTION_ENABLED') === 'yes'
                && getenv('WN_R22_GENERAL_CHECKOUT_ENABLED') === 'yes');
    }
    public static function reconciliationExecutionEnabled(): bool { return self::checkoutSettlementEnabled() && getenv('WN_REVOLUT_RECONCILIATION_ENABLED') === 'yes'; }
    private static function deny(string $reason): array { return ['ok'=>false,'reason'=>$reason,'committed'=>false,'order_updated'=>false,'payment_updated'=>false,'provisioning_triggered'=>false]; }
    public static function settle(PDO $pdo,int $orderId,int $paymentId,string $providerOrderId): array
    {
        if (!self::productionSettlementEnabled()) return self::deny('production_settlement_locked');
        if ($pdo->inTransaction()) return self::deny('existing_transaction_not_supported');
        $providerOrderId=strtolower($providerOrderId);
        // Network request happens before locking any database row.
        $verified=WnR2H5ProductionVerifier::retrieve($providerOrderId);
        if (!($verified['ok']??false)) return self::deny('provider_verification_failed');
        $e=$verified['evidence'];
        if (($e['environment']??null)!=='live' || ($e['provider']??null)!=='revolut' || ($e['provider_state']??null)!=='completed' || ($e['provider_order_id']??null)!==$providerOrderId) return self::deny('provider_evidence_mismatch');
        try {
            $pdo->beginTransaction();
            $r=WnR2H5AtomicGuard::lock($pdo,$orderId,$paymentId,$providerOrderId);
            if (!$r['ok']) { $pdo->rollBack(); return self::deny($r['reason']); }
            $o=$r['order']; $p=$r['payment']; $i=$r['intent']; $identity=$r['identity'];
            $minor=WnR2H5ProductionSettlement::exactMinor((string)$o['total']);
            $payMinor=WnR2H5ProductionSettlement::exactMinor((string)$p['amount']);
            if ($minor===null || $minor!==$payMinor || $minor!==(int)$e['amount_minor'] || $minor!==(int)$i['amount_minor']) { $pdo->rollBack();return self::deny('amount_mismatch'); }
            if ($o['currency']!=='EUR' || $p['currency']!=='EUR' || $i['currency']!=='EUR' || $e['currency']!=='EUR') { $pdo->rollBack();return self::deny('currency_mismatch'); }
            if (!hash_equals((string)$i['merchant_reference'],(string)$e['merchant_reference'])) { $pdo->rollBack();return self::deny('reference_mismatch'); }
            if ($identity && ((int)$identity['amount_minor']!==$minor || $identity['currency']!=='EUR' || !hash_equals((string)$identity['merchant_reference'],(string)$e['merchant_reference']))) { $pdo->rollBack();return self::deny('identity_data_mismatch'); }
            // Both uniqueness constraints must exist before any live settlement is permitted.
            if (!self::uniqueIndexExists($pdo,'wn_revolut_production_transactions',['provider','environment','provider_order_id']) || !self::uniqueIndexExists($pdo,'payments',['gateway','gateway_reference'])) { $pdo->rollBack();return self::deny('database_uniqueness_not_certified'); }
            $s=$pdo->prepare('SELECT id FROM payments WHERE gateway=? AND gateway_reference=? AND id<>? LIMIT 1 FOR UPDATE');$s->execute(['revolut',$providerOrderId,$paymentId]);
            if ($s->fetchColumn()!==false) { $pdo->rollBack();return self::deny('provider_payment_already_used'); }
            if (!$identity) {
                $s=$pdo->prepare("INSERT INTO wn_revolut_production_transactions(provider,environment,provider_order_id,webnexus_order_id,amount_minor,currency,merchant_reference,state) VALUES('revolut','live',?,?,?,'EUR',?,'settled')");
                $s->execute([$providerOrderId,$orderId,$minor,$e['merchant_reference']]);
                $transactionId=(int)$pdo->lastInsertId();
            } else {
                $transactionId=(int)$identity['id'];
                $s=$pdo->prepare("UPDATE wn_revolut_production_transactions SET state='settled' WHERE id=? AND state IN ('reserved','verified')");$s->execute([$transactionId]);
                if ($s->rowCount()!==1) { $pdo->rollBack();return self::deny('identity_state_changed'); }
            }
            $s=$pdo->prepare("UPDATE payments SET status='paid',paid_at=NOW() WHERE id=? AND order_id=? AND gateway='revolut' AND mode='live' AND status='pending'");$s->execute([$paymentId,$orderId]);
            if ($s->rowCount()!==1) { $pdo->rollBack();return self::deny('payment_state_changed'); }
            $s=$pdo->prepare("UPDATE orders SET status='processing',payment_status='paid' WHERE id=? AND status='pending_payment' AND payment_status='unpaid' AND provisioning_status='not_started'");$s->execute([$orderId]);
            if ($s->rowCount()!==1) { $pdo->rollBack();return self::deny('order_state_changed'); }
            $s=$pdo->prepare("UPDATE wn_revolut_payment_intents SET status='completed',updated_at=NOW() WHERE id=? AND status IN ('pending','completed')");$s->execute([(int)$i['id']]);
            $s=$pdo->prepare("INSERT INTO wn_revolut_production_settlement_audit(transaction_id,event_type,reason_code,evidence_sha256) VALUES(?,'settled','verified_provider_atomic_commit',?)");
            $s->execute([$transactionId,hash('sha256',implode('|',[$providerOrderId,$orderId,$minor,$e['merchant_reference']]))]);
            require_once __DIR__.'/pointer-manual-paid.php';
            WnPointerManualPaid::enqueue($pdo,$orderId);
            $pdo->commit();
            return ['ok'=>true,'reason'=>'settled','committed'=>true,'order_updated'=>true,'payment_updated'=>true,'provisioning_triggered'=>false];
        } catch(Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('WN settlement coordinator failed: '.get_class($ex));
            return self::deny('settlement_transaction_failed');
        }
    }
    /**
     * R22 general checkout settlement. One authenticated provider read, then a
     * single database transaction for attempt, payment, order and identity.
     * No registrar/provisioning calls. Fail closed unless explicitly enabled.
     */
    public static function settleCheckoutAttempt(PDO $pdo,string $providerId): array
    {
        $deny=static fn(string $reason): array => ['ok'=>false,'error'=>$reason,'committed'=>false];
        if (!self::checkoutSettlementEnabled()) return $deny('production_settlement_locked');
        if ($pdo->inTransaction()) return $deny('transaction_already_open');
        if (!preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD',$providerId)) return $deny('invalid_provider_id');
        if (!WnR22ProductionStorage::inspect($pdo)['ok']) return $deny('checkout_storage_not_ready');
        $providerId=strtolower($providerId);
        $v=WnR2H5ProductionVerifier::retrieve($providerId);
        if (!($v['ok']??false)) return $deny('provider_verification_failed');
        $e=$v['evidence'];
        return self::commitCheckoutEvidence($pdo,$providerId,$e);
    }

    /** Internal transaction phase; public callers must pass the release gates and authenticated GET above. */
    private static function commitCheckoutEvidence(PDO $pdo,string $providerId,array $e): array
    {
        $deny=static fn(string $reason): array => ['ok'=>false,'error'=>$reason,'committed'=>false];
        if ($pdo->inTransaction()) return $deny('transaction_already_open');
        if (($e['environment']??'')!=='live' || ($e['provider']??'')!=='revolut' || ($e['provider_state']??'')!=='completed' || ($e['provider_order_id']??'')!==$providerId) return $deny('provider_evidence_invalid');
        try {
            $pdo->beginTransaction();
            // Require DB-enforced uniqueness, not a race-prone COUNT alone.
            if (!self::uniqueIndexExists($pdo,'payments',['gateway','gateway_reference']) || !self::uniqueIndexExists($pdo,'wn_revolut_production_transactions',['provider','environment','provider_order_id'])) { $pdo->rollBack(); return $deny('unique_indexes_missing'); }
            $q=$pdo->prepare('SELECT * FROM wn_revolut_checkout_attempts WHERE provider_order_id=? LIMIT 1 FOR UPDATE');
            $q->execute([$providerId]); $a=$q->fetch(PDO::FETCH_ASSOC);
            if (!$a || (string)$a['currency']!=='EUR' || !in_array($a['status'],['pending','paid'],true)) { $pdo->rollBack(); return $deny('attempt_not_eligible'); }
            $q=$pdo->prepare('SELECT id,user_id,total,currency,status,payment_status,provisioning_status,order_source FROM orders WHERE id=? FOR UPDATE');
            $q->execute([(int)$a['order_id']]); $o=$q->fetch(PDO::FETCH_ASSOC);
            if (!$o || (int)$o['user_id']!==(int)$a['user_id'] || $o['currency']!=='EUR') { $pdo->rollBack(); return $deny('order_mismatch'); }
            $minor=WnR2H5ProductionSettlement::exactMinor((string)$o['total']);
            $ref='WN-'.(int)$o['id'];
            if (WnR22Pilot17Activation::enabled() && !WnR22Pilot17Activation::allows((int)$o['id'],(int)$a['amount_minor'])) { $pdo->rollBack(); return $deny('pilot_scope_rejected'); }
            if ($minor===null || $minor!==(int)$a['amount_minor'] || $minor!==(int)$e['amount_minor'] || $e['currency']!=='EUR' || !hash_equals($ref,(string)$e['merchant_reference'])) { $pdo->rollBack(); return $deny('provider_amount_or_reference_mismatch'); }
            $q=$pdo->prepare('SELECT id,order_id,status,mode,amount,currency FROM payments WHERE gateway=? AND gateway_reference=? LIMIT 1 FOR UPDATE');
            $q->execute(['revolut',$providerId]); $payment=$q->fetch(PDO::FETCH_ASSOC);
            $q=$pdo->prepare('SELECT id,webnexus_order_id,state,amount_minor,currency,merchant_reference FROM wn_revolut_production_transactions WHERE provider=? AND environment=? AND provider_order_id=? FOR UPDATE');
            $q->execute(['revolut','live',$providerId]); $identity=$q->fetch(PDO::FETCH_ASSOC);
            if ($a['status']==='paid' && $o['payment_status']==='paid' && $o['status']==='processing' && $payment && $payment['status']==='paid' && $payment['mode']==='live' && $payment['currency']==='EUR' && WnR2H5ProductionSettlement::exactMinor((string)$payment['amount'])===$minor && (int)$payment['order_id']===(int)$o['id'] && $identity && $identity['state']==='settled' && (int)$identity['webnexus_order_id']===(int)$o['id'] && (int)$identity['amount_minor']===$minor && $identity['currency']==='EUR' && hash_equals((string)$identity['merchant_reference'],$ref)) {
                $pdo->commit(); return ['ok'=>true,'already_processed'=>true,'committed'=>false];
            }
            if ($payment || ($identity && !in_array($identity['state'],['reserved','verified'],true))) { $pdo->rollBack(); return $deny('existing_payment_or_identity_conflict'); }
            if ($o['payment_status']!=='unpaid' || $o['status']!=='pending_payment' || $o['provisioning_status']!=='not_started' || $a['status']!=='pending') { $pdo->rollBack(); return $deny('order_not_eligible'); }
            require_once __DIR__.'/live-order-authorization.php';
            if (!WnLiveOrderAuthorization::matches($pdo,$o,true)) { $pdo->rollBack(); return $deny('live_order_authorization_changed'); }
            if ($identity && ((int)$identity['webnexus_order_id']!==(int)$o['id'] || (int)$identity['amount_minor']!==$minor || $identity['currency']!=='EUR' || !hash_equals((string)$identity['merchant_reference'],$ref))) { $pdo->rollBack(); return $deny('identity_conflict'); }
            // A different checkout attempt must never have completed this order.
            $q=$pdo->prepare("SELECT id FROM wn_revolut_checkout_attempts WHERE order_id=? AND id<>? AND status='paid' LIMIT 1 FOR UPDATE");
            $q->execute([(int)$o['id'],(int)$a['id']]);
            if ($q->fetchColumn()!==false) { $pdo->rollBack(); return $deny('other_checkout_attempt_already_paid'); }
            // Reject another payment for this order, even when its provider reference differs.
            $q=$pdo->prepare("SELECT id FROM payments WHERE order_id=? AND status='paid' LIMIT 1 FOR UPDATE");
            $q->execute([(int)$o['id']]);
            if ($q->fetchColumn()!==false) { $pdo->rollBack(); return $deny('order_has_paid_payment'); }
            $q=$pdo->prepare("SELECT enabled,mode FROM payment_gateways WHERE gateway='revolut' FOR UPDATE"); $q->execute(); $gateway=$q->fetch(PDO::FETCH_ASSOC);
            if (!$gateway || (int)$gateway['enabled']!==1 || $gateway['mode']!=='live') { $pdo->rollBack(); return $deny('gateway_not_live'); }
            if (!$identity) {
                $q=$pdo->prepare("INSERT INTO wn_revolut_production_transactions(provider,environment,provider_order_id,webnexus_order_id,amount_minor,currency,merchant_reference,state) VALUES('revolut','live',?,?,?,'EUR',?,'settled')");
                $q->execute([$providerId,(int)$o['id'],$minor,$ref]); $txId=(int)$pdo->lastInsertId();
            } else {
                $txId=(int)$identity['id'];
                $q=$pdo->prepare("UPDATE wn_revolut_production_transactions SET state='settled' WHERE id=? AND state IN ('reserved','verified')"); $q->execute([$txId]);
                if ($q->rowCount()!==1) throw new RuntimeException('identity_changed');
            }
            $q=$pdo->prepare("INSERT INTO payments(order_id,user_id,gateway,gateway_reference,amount,fee_amount,currency,status,mode,paid_at) VALUES(?,?,'revolut',?,?,0,'EUR','paid','live',NOW())");
            $q->execute([(int)$o['id'],(int)$o['user_id'],$providerId,number_format($minor/100,2,'.','')]);
            $q=$pdo->prepare("UPDATE orders SET status='processing',payment_status='paid' WHERE id=? AND status='pending_payment' AND payment_status='unpaid' AND provisioning_status='not_started'"); $q->execute([(int)$o['id']]);
            if ($q->rowCount()!==1) throw new RuntimeException('order_changed');
            $q=$pdo->prepare("UPDATE wn_revolut_checkout_attempts SET status='paid' WHERE id=? AND status='pending'"); $q->execute([(int)$a['id']]);
            if ($q->rowCount()!==1) throw new RuntimeException('attempt_changed');
            $q=$pdo->prepare("INSERT INTO wn_revolut_production_settlement_audit(transaction_id,event_type,reason_code,evidence_sha256) VALUES(?,'settled','verified_provider_atomic_commit',?)");
            $q->execute([$txId,hash('sha256',implode('|',[$providerId,$o['id'],$minor,$ref]))]);
            require_once __DIR__.'/pointer-manual-paid.php';
            WnPointerManualPaid::enqueue($pdo,(int)$o['id']);
            $pdo->commit();
            return ['ok'=>true,'already_processed'=>false,'committed'=>true,'provisioning_triggered'=>false];
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('WN R22 settlement failed: '.get_class($ex));
            return $deny('settlement_transaction_failed');
        }
    }
    private static function uniqueIndexExists(PDO $pdo,string $table,array $columns): bool
    {
        $q=$pdo->prepare('SELECT INDEX_NAME,SEQ_IN_INDEX,COLUMN_NAME,NON_UNIQUE,SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX');
        $q->execute([$table]);
        return WnR22ProductionStorage::hasUniqueIndex($q->fetchAll(PDO::FETCH_ASSOC),$columns);
    }
    public static function checkFixture(string $requestedProviderOrderId,int $httpStatus,string $rawResponse,array $order,array $payment,array $gateway): array
    {
        $v=WnR2H5ProductionVerifier::validateResponse($requestedProviderOrderId,$httpStatus,$rawResponse);
        return ['ok'=>false,'reason'=>($v['ok']??false)?'fixture_not_trusted_for_settlement':'response_'.($v['reason']??'invalid'),'trusted'=>false,'settlement_permitted'=>false];
    }
}
