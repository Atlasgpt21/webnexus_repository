<?php
declare(strict_types=1);
/** WebNexus IPHOST: fail-closed persistence for ONE registration attempt per item.
 * This module NEVER performs a provider POST and NEVER authorizes a retry.
 * Required storage is checked before reserving any external action.
 */
require_once __DIR__.'/r22-production-storage.php';
final class WnIphostCreateOutcomeGuard {
    public static function storageChecks(PDO $pdo): array {
        $tables=['orders','order_items','domain_registration_snapshots','users','customer_profiles',
            'wn_customer_iphost_fields','wn_customer_regions','wn_iphost_auto_contacts','payments',
            'wn_revolut_production_transactions','wn_revolut_production_settlement_audit',
            'wn_iphost_domain_create_outcomes','iphost_order_tracking'];
        $q=$pdo->prepare('SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('.implode(',',array_fill(0,count($tables),'?')).')');
        $q->execute($tables);$engines=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$engines[$row['TABLE_NAME']]=$row['ENGINE'];
        $checks=[];
        foreach($tables as $table)$checks[]=['label'=>$table.' / InnoDB','ok'=>strcasecmp((string)($engines[$table]??''),'InnoDB')===0];
        foreach(['wn_iphost_domain_create_outcomes'=>[['order_item_id']],
            'iphost_order_tracking'=>[['order_item_id'],['provider_order_id']]] as $table=>$keys){
            $q=$pdo->prepare('SELECT INDEX_NAME,SEQ_IN_INDEX,COLUMN_NAME,NON_UNIQUE,SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX');
            $q->execute([$table]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
            foreach($keys as $key)$checks[]=['label'=>$table.' / UNIQUE ('.implode(', ',$key).')',
                'ok'=>WnR22ProductionStorage::hasUniqueIndex($rows,$key)];
        }
        return $checks;
    }

    public static function reserve(PDO $pdo, int $orderId, int $itemId, string $domain, string $requestSha256, ?Closure $validate=null): array {
        if ($orderId<1 || $itemId<1 || !preg_match('/^[a-f0-9]{64}$/D',$requestSha256)) throw new InvalidArgumentException('Invalid attempt');
        $domain=strtolower(trim($domain));
        if (!preg_match('/^(?=.{3,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D',$domain)) throw new InvalidArgumentException('Invalid domain');
        if($pdo->inTransaction())throw new RuntimeException('Reservation requires its own transaction');
        if(in_array(false,array_column(self::storageChecks($pdo),'ok'),true))throw new RuntimeException('IPHOST transactional storage requirements not met');
        // All validation reads remain locked until the uncertain reservation commits.
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
        $pdo->beginTransaction();
        try {
            $q=$pdo->prepare("SELECT oi.id FROM order_items oi JOIN orders o ON o.id=oi.order_id WHERE oi.id=? AND oi.order_id=? AND oi.item_type='domain_registration' AND LOWER(oi.reference)=? FOR UPDATE");
            $q->execute([$itemId,$orderId,$domain]);
            if (!$q->fetchColumn()) throw new RuntimeException('Order item/domain mismatch');
            $q=$pdo->prepare('SELECT * FROM wn_iphost_domain_create_outcomes WHERE order_item_id=? FOR UPDATE');$q->execute([$itemId]);
            $existing=$q->fetch(PDO::FETCH_ASSOC);
            if ($existing) { $pdo->commit();return ['created'=>false,'state'=>$existing['state'],'attempt_id'=>(int)$existing['id'],'retry_allowed'=>false]; }
            $q=$pdo->prepare('SELECT order_item_id FROM wn_iphost_domain_create_outcomes WHERE domain=? LIMIT 1 FOR UPDATE');
            $q->execute([$domain]);
            if($q->fetchColumn()!==false)throw new RuntimeException('Domain already has a Create attempt; manual review required');
            if($validate!==null)$validate();
            $q=$pdo->prepare("INSERT INTO wn_iphost_domain_create_outcomes(order_id,order_item_id,domain,request_sha256,state) VALUES(?,?,?,?,'uncertain')");
            $q->execute([$orderId,$itemId,$domain,$requestSha256]);$id=(int)$pdo->lastInsertId();$pdo->commit();
            return ['created'=>true,'state'=>'uncertain','attempt_id'=>$id,'retry_allowed'=>false];
        } catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
    /** Record observed response; never mark domain registered based solely on Create. */
    public static function observe(PDO $pdo,int $itemId,string $requestSha256,?int $httpStatus,?string $providerOrderId,string $outcome): array {
        if(!preg_match('/^[a-f0-9]{64}$/D',$requestSha256) || !in_array($outcome,['accepted_unverified','definitive_rejection','uncertain'],true)) throw new InvalidArgumentException('Invalid outcome');
        if($httpStatus!==null && ($httpStatus<100 || $httpStatus>599))throw new InvalidArgumentException('Invalid HTTP');
        $providerOrderId=trim((string)$providerOrderId);
        if($providerOrderId!=='' && !preg_match('/^[0-9]{1,32}$/D',$providerOrderId))throw new InvalidArgumentException('Invalid provider ID');
        $pdo->beginTransaction();
        try{
            $q=$pdo->prepare('SELECT * FROM wn_iphost_domain_create_outcomes WHERE order_item_id=? FOR UPDATE');$q->execute([$itemId]);$r=$q->fetch(PDO::FETCH_ASSOC);
            if(!$r || !hash_equals((string)$r['request_sha256'],$requestSha256))throw new RuntimeException('Attempt identity mismatch');
            // Never overwrite a provider reference with a different one.
            if($r['provider_order_id']!==null && $providerOrderId!=='' && (string)$r['provider_order_id']!==$providerOrderId)throw new RuntimeException('Conflicting provider order IDs');
            if($r['state']!=='uncertain') {
                if($r['state']!==$outcome || (string)($r['provider_order_id']??'')!==$providerOrderId)throw new RuntimeException('Conflicting terminal Create observation');
                $pdo->commit();return ['state'=>$r['state'],'retry_allowed'=>false];
            }
            $q=$pdo->prepare('UPDATE wn_iphost_domain_create_outcomes SET state=?,http_status=?,provider_order_id=COALESCE(provider_order_id,?),observed_at=NOW() WHERE order_item_id=? AND state=\'uncertain\'');
            $q->execute([$outcome,$httpStatus,$providerOrderId===''?null:$providerOrderId,$itemId]);
            $pdo->commit();return ['state'=>$outcome,'retry_allowed'=>false];
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
    public static function inspect(PDO $pdo,int $itemId): array {
        $q=$pdo->prepare('SELECT order_id,order_item_id,domain,state,provider_order_id,http_status,created_at,observed_at FROM wn_iphost_domain_create_outcomes WHERE order_item_id=?');$q->execute([$itemId]);
        $r=$q->fetch(PDO::FETCH_ASSOC);return ['record'=>$r?:null,'retry_allowed'=>false];
    }
}
