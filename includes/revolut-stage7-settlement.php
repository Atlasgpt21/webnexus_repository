<?php
declare(strict_types=1);
require_once __DIR__.'/revolut-order-mutation-guard.php';
/** Stage 7: sandbox webhook settlement. Provider GET precedes DB transaction. */
final class WnRevolutStage7Settlement {
    public static function handle(PDO $pdo, string $providerId): string {
        $s=$pdo->prepare('SELECT id,webnexus_order_id,amount_minor,currency,state,provider_order_id,attempt_reference FROM wn_revolut_sandbox_payment_attempts WHERE provider_order_id=? LIMIT 2');
        $s->execute([$providerId]); $rows=$s->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)!==1) return 'hold';
        $a=$rows[0]; $orderId=(int)$a['webnexus_order_id'];
        $s=$pdo->prepare('SELECT id,user_id,total,currency,status,payment_status FROM orders WHERE id=?');
        $s->execute([$orderId]);$o=$s->fetch(PDO::FETCH_ASSOC);
        if(!$o || $o['currency']!=='EUR' || $a['currency']!=='EUR' || !preg_match('/^\d{1,8}\.\d{2}$/D',(string)$o['total'])) return 'hold';
        [$whole,$cents]=explode('.',(string)$o['total']); $minor=(int)$whole*100+(int)$cents;
        if($minor<1 || $minor!==(int)$a['amount_minor']) return 'hold';
        if($o['payment_status']==='paid' && $a['state']==='verified_paid') return 'already_paid';
        if($o['payment_status']!=='unpaid' || $o['status']!=='pending_payment' || $a['state']!=='provider_pending') return 'hold';
        try {
            WnRevolutOrderMutationGuard::checkTestPayment($pdo,$orderId);
        } catch (PDOException $e) {
            error_log('WN Stage7 precheck failed: '.get_class($e));
            return 'retry';
        } catch (RuntimeException $e) {
            error_log('WN Stage7 test payment blocked: '.get_class($e));
            return 'hold';
        }
        $remote=WnRevolutSandboxClient::retrieveSandboxOrder($providerId);
        if(!($remote['ok']??false)) return 'retry';
        if(!hash_equals(strtolower($providerId),strtolower((string)($remote['id']??''))) || ($remote['currency']??null)!=='EUR' || (int)($remote['amount']??-1)!==$minor || !is_string($remote['reference']??null) || !hash_equals((string)$a['attempt_reference'],$remote['reference'])) return 'hold';
        if(($remote['state']??'')!=='completed') return 'retry';
        try {
            $pdo->beginTransaction();
            try {
                $locked=WnRevolutOrderMutationGuard::lock($pdo,$orderId);
                WnRevolutOrderMutationGuard::assertTestSimulationAllowed($pdo,$locked);
            } catch (PDOException $e) {
                throw $e;
            } catch (RuntimeException $e) {
                $pdo->rollBack();
                error_log('WN Stage7 test payment blocked: '.get_class($e));
                return 'hold';
            }
            $s=$pdo->prepare('SELECT id,webnexus_order_id,amount_minor,currency,state,provider_order_id,attempt_reference FROM wn_revolut_sandbox_payment_attempts WHERE id=? AND webnexus_order_id=? FOR UPDATE');$s->execute([(int)$a['id'],$orderId]);$attempt=$s->fetch(PDO::FETCH_ASSOC);
            if(!$locked || !$attempt) { $pdo->rollBack();return 'hold'; }
            if($locked['payment_status']==='paid' && $attempt['state']==='verified_paid') { $pdo->rollBack();return 'already_paid'; }
            if((int)$locked['user_id']!==(int)$o['user_id'] || (string)$locked['total']!==(string)$o['total'] || $locked['currency']!=='EUR' || $locked['status']!=='pending_payment' || $locked['payment_status']!=='unpaid' || $attempt['state']!=='provider_pending' || (int)$attempt['amount_minor']!==$minor || $attempt['currency']!=='EUR' || !hash_equals((string)$attempt['provider_order_id'],$providerId) || !hash_equals((string)$attempt['attempt_reference'],(string)$a['attempt_reference'])) { $pdo->rollBack();return 'hold'; }
            $s=$pdo->prepare('SELECT id FROM payments WHERE order_id=? LIMIT 1 FOR UPDATE');$s->execute([$orderId]);if($s->fetchColumn()) { $pdo->rollBack();return 'hold'; }
            $s=$pdo->prepare("INSERT INTO payments(order_id,user_id,gateway,gateway_reference,amount,fee_amount,currency,status,mode,paid_at) VALUES(?,?,'revolut',?,?,0,'EUR','paid','test',NOW())");$s->execute([$orderId,(int)$locked['user_id'],$providerId,(string)$locked['total']]);
            $s=$pdo->prepare("UPDATE orders SET status='processing',payment_status='paid',provisioning_status='not_started' WHERE id=? AND status='pending_payment' AND payment_status='unpaid'");$s->execute([$orderId]);if($s->rowCount()!==1) throw new RuntimeException('order_concurrency');
            $s=$pdo->prepare("UPDATE wn_revolut_sandbox_payment_attempts SET state='verified_paid',verified_at=NOW(),updated_at=NOW() WHERE id=? AND state='provider_pending'");$s->execute([(int)$attempt['id']]);if($s->rowCount()!==1) throw new RuntimeException('attempt_concurrency');
            $pdo->commit();return 'paid';
        } catch(Throwable $e) {if($pdo->inTransaction())$pdo->rollBack();error_log('WN Stage7 settlement exception (no sensitive data): '.get_class($e));return 'retry';}
    }
}
