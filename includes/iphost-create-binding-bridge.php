<?php
declare(strict_types=1);
/**
 * IPHOST Create outcome -> local order binding bridge (STAGED).
 * No registrar POST; no registration confirmation; no automatic retry.
 * Call after a separately authorised Create transport has returned a response.
 */
require_once __DIR__.'/iphost-create-outcome-guard.php';
require_once __DIR__.'/iphost-reconciliation-read.php';
final class WnIphostCreateBindingBridge {
    public static function capture(PDO $pdo,int $orderId,int $itemId,string $domain,string $requestHash,?int $http,?string $providerId,string $outcome): array {
        // Reserve first, before a provider call. This function does NOT make that call.
        $reserved=WnIphostCreateOutcomeGuard::inspect($pdo,$itemId)['record'];
        if (!$reserved || (int)$reserved['order_id']!==$orderId || strtolower((string)$reserved['domain'])!==strtolower(trim($domain))) {
            throw new RuntimeException('Create attempt must be reserved and match the order/item/domain before capture');
        }
        $result=WnIphostCreateOutcomeGuard::observe($pdo,$itemId,$requestHash,$http,$providerId,$outcome);
        $id=trim((string)$providerId);
        if ($id==='' || $outcome!=='accepted_unverified') return ['outcome'=>$result,'binding'=>'NOT_BOUND','retry_allowed'=>false];
        // Local binding is only a reference; verified_at MUST stay NULL.
        $pdo->beginTransaction();
        try {
            $q=$pdo->prepare("SELECT oi.id FROM order_items oi WHERE oi.id=? AND oi.order_id=? AND oi.item_type='domain_registration' AND LOWER(oi.reference)=? FOR UPDATE");
            $q->execute([$itemId,$orderId,strtolower(trim($domain))]);
            if (!$q->fetchColumn()) throw new RuntimeException('Domain/order mismatch');
            $q=$pdo->prepare('SELECT order_id,order_item_id FROM iphost_order_tracking WHERE provider_order_id=? AND order_item_id<>? LIMIT 1 FOR UPDATE');
            $q->execute([$id,$itemId]);
            if ($q->fetch()) throw new RuntimeException('Provider order ID already bound to another item');
            $q=$pdo->prepare('SELECT provider_order_id FROM iphost_order_tracking WHERE order_item_id=? FOR UPDATE');
            $q->execute([$itemId]);$current=$q->fetchColumn();
            if ($current!==false && (string)$current!==$id) throw new RuntimeException('Conflicting existing order binding');
            if ($current===false) {
                $q=$pdo->prepare("INSERT INTO iphost_order_tracking(order_id,order_item_id,provider_order_id,last_state) VALUES(?,?,?,'verification_pending')");
                $q->execute([$orderId,$itemId,$id]);
            }
            $pdo->commit();
            return ['outcome'=>$result,'binding'=>'BOUND_UNVERIFIED','provider_order_id'=>$id,'retry_allowed'=>false];
        } catch(Throwable $e) {if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
    public static function reconcile(PDO $pdo,int $itemId): array {
        $record=WnIphostCreateOutcomeGuard::inspect($pdo,$itemId)['record'];
        if (!$record) return ['decision'=>'NO_CREATE_ATTEMPT','retry_allowed'=>false];
        $q=$pdo->prepare('SELECT provider_order_id FROM iphost_order_tracking WHERE order_item_id=?');$q->execute([$itemId]);
        $bound=$q->fetchColumn();
        $outcomeId=trim((string)($record['provider_order_id']??''));
        if ($bound!==false && $outcomeId!=='' && (string)$bound!==$outcomeId) return ['decision'=>'CONFLICT_REQUIRES_REVIEW','retry_allowed'=>false];
        $id=$outcomeId!==''?$outcomeId:($bound===false?null:(string)$bound);
        $read=wn_iphost_reconcile_read($pdo,(string)$record['domain'],$id);
        return ['decision'=>'NEEDS_REVIEW','create_state'=>$record['state'],'read'=>$read,'retry_allowed'=>false,'registration_confirmed'=>false];
    }
}
