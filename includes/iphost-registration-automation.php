<?php
declare(strict_types=1);
require_once __DIR__.'/iphost-create-pipeline.php';

final class WnIphostRegistrationAutomation {
    public static function settings(PDO $pdo):array {
        $q=$pdo->prepare("SELECT setting_key,setting_value,is_secret FROM provider_settings WHERE provider='iphost' AND setting_key IN ('registration_automation','registration_min_item')");
        $q->execute();$values=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
            if((int)$row['is_secret']!==0)throw new RuntimeException('Invalid registration automation settings.');
            $values[$row['setting_key']]=(string)$row['setting_value'];
        }
        return ['enabled'=>($values['registration_automation']??'')==='enabled',
            'min_item'=>preg_match('/^[1-9][0-9]{0,17}$/D',$values['registration_min_item']??'')?(int)$values['registration_min_item']:null];
    }

    public static function storageChecks(PDO $pdo):array {
        $checks=array_merge(WnIphostCreateOutcomeGuard::storageChecks($pdo),WnBankTransferConfirmation::storageChecks($pdo));
        foreach(['wn_iphost_registration_queue','audit_log','provider_settings'] as $table){
            $q=$pdo->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
            $q->execute([$table]);$checks[]=['label'=>$table.' / InnoDB','ok'=>strcasecmp((string)$q->fetchColumn(),'InnoDB')===0];
        }
        foreach(['wn_iphost_registration_queue'=>[['order_item_id'],['domain']],'provider_settings'=>[['provider','setting_key']]] as $table=>$keys){
            $q=$pdo->prepare('SELECT INDEX_NAME,SEQ_IN_INDEX,COLUMN_NAME,NON_UNIQUE,SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX');
            $q->execute([$table]);$indexes=$q->fetchAll(PDO::FETCH_ASSOC);
            foreach($keys as $key)$checks[]=['label'=>$table.' / UNIQUE ('.implode(', ',$key).')','ok'=>WnR22ProductionStorage::hasUniqueIndex($indexes,$key)];
        }
        return $checks;
    }

    public static function requireStorage(PDO $pdo):void {
        if(in_array(false,array_column(self::storageChecks($pdo),'ok'),true))throw new RuntimeException('Automation storage is not ready. No registration submitted.');
    }

    private static function audit(PDO $pdo,int $adminId,string $event,array $meta):void {
        $q=$pdo->prepare('INSERT INTO audit_log(user_id,event,ip,meta,created_at) VALUES(?,?,?,?,NOW())');
        $q->execute([$adminId,$event,client_ip(),json_encode($meta,JSON_THROW_ON_ERROR)]);
    }

    private static function lockAdmin(PDO $pdo,int $adminId):void {
        $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND status='active' FOR UPDATE");
        $q->execute([$adminId]);if(!$q->fetchColumn())throw new RuntimeException('Active administrator required.');
    }

    public static function setEnabled(PDO $pdo,int $adminId,bool $enabled):void {
        self::requireStorage($pdo);
        if($pdo->inTransaction())throw new RuntimeException('Activation requires a separate transaction.');
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');$pdo->beginTransaction();
        try{
            self::lockAdmin($pdo,$adminId);
            $current=self::settings($pdo);
            if($enabled && $current['min_item']===null){
                $q=$pdo->query('SELECT COALESCE(MAX(id),0)+1 FROM order_items');
                $min=(int)$q->fetchColumn();
                provider_set($pdo,'iphost','registration_min_item',(string)$min,false,$adminId);
            }
            provider_set($pdo,'iphost','registration_automation',$enabled?'enabled':'disabled',false,$adminId);
            self::audit($pdo,$adminId,$enabled?'iphost.automation.enabled':'iphost.automation.disabled',
                ['existing_orders_auto_enrolled'=>false,'card_handled_by'=>'IPHOST','payment_gate'=>'full_verified']);
            $pdo->commit();
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }

    public static function enqueue(PDO $pdo,int $orderId,int $itemId,int $adminId=0,bool $manualApproval=false):array {
        self::requireStorage($pdo);
        if($pdo->inTransaction())throw new RuntimeException('Queueing requires a separate transaction.');
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');$pdo->beginTransaction();
        try{
            if($adminId>0)self::lockAdmin($pdo,$adminId);
            $settings=self::settings($pdo);
            if(!$settings['enabled'] || $settings['min_item']===null)throw new RuntimeException('API automation is disabled.');
            if($adminId===0 && $itemId<$settings['min_item'])throw new RuntimeException('Existing orders need explicit administrator enrollment.');
            $q=$pdo->prepare('SELECT id FROM order_items WHERE id=? AND order_id=? FOR UPDATE');
            $q->execute([$itemId,$orderId]);if(!$q->fetchColumn())throw new RuntimeException('Order item mismatch.');
            $q=$pdo->prepare("SELECT id FROM domain_registration_snapshots WHERE order_id=? AND order_item_id=? AND registrar_provider='iphost' FOR UPDATE");
            $q->execute([$orderId,$itemId]);if(!$q->fetchColumn())throw new RuntimeException('Domain snapshot is not assigned to IPHOST.');
            $q=$pdo->prepare('SELECT id,state FROM wn_iphost_registration_queue WHERE order_item_id=? FOR UPDATE');
            $q->execute([$itemId]);$existing=$q->fetch(PDO::FETCH_ASSOC);
            if($existing){$pdo->commit();return ['state'=>$existing['state'],'already_queued'=>true];}
            $attempt=WnIphostCreateOutcomeGuard::inspect($pdo,$itemId)['record'];
            if($attempt){
                if(!$manualApproval || $adminId<1 || $attempt['state']!=='uncertain' || $attempt['provider_order_id']!==null ||
                    $attempt['http_status']!==null || $attempt['observed_at']!==null)throw new RuntimeException('An existing attempt blocks submission. Never retry an uncertain provider request.');
                $q=$pdo->prepare("SELECT id FROM audit_log WHERE event='iphost.registration.manual_reserved' AND JSON_EXTRACT(meta,'$.order_id')=? AND JSON_EXTRACT(meta,'$.item_id')=? LIMIT 1");
                $q->execute([$orderId,$itemId]);
                if(!$q->fetchColumn())throw new RuntimeException('No documented manual-only reservation. Reconciliation required.');
            }
            $payload=WnIphostCreatePipeline::payloadForOrder($pdo,$orderId,$itemId,$attempt!==null,true);
            $domain=$payload['domains'][0]['name'];$hash=hash('sha256',json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
            if($attempt){
                $q=$pdo->prepare('SELECT request_sha256 FROM wn_iphost_domain_create_outcomes WHERE order_item_id=? FOR UPDATE');
                $q->execute([$itemId]);
                if(!hash_equals((string)$q->fetchColumn(),$hash))throw new RuntimeException('Manual reservation payload changed.');
            }
            $q=$pdo->prepare("INSERT INTO wn_iphost_registration_queue(order_id,order_item_id,domain,request_sha256,existing_manual,state) VALUES(?,?,?,?,?,'queued')");
            $q->execute([$orderId,$itemId,$domain,$hash,$attempt?1:0]);
            // Worker enrollments have no human actor; the original payer remains in payment evidence.
            $q=$pdo->prepare('SELECT created_by,user_id FROM orders WHERE id=?');$q->execute([$orderId]);$owner=$q->fetch(PDO::FETCH_ASSOC);
            $actor=$adminId>0?$adminId:(int)($owner['created_by']?:$owner['user_id']);
            self::audit($pdo,$actor,$attempt?'iphost.registration.manual_to_api_approved':'iphost.registration.queued',
                ['order_id'=>$orderId,'item_id'=>$itemId,'request_sha256'=>$hash,'actor_type'=>$adminId>0?'administrator':'automatic_worker','manual_not_submitted_attested'=>$attempt!==null,'provider_called'=>false]);
            $pdo->commit();return ['state'=>'queued','already_queued'=>false];
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }

    public static function run(PDO $pdo,int $limit=10):array {
        if($limit<1 || $limit>25)throw new InvalidArgumentException('Invalid worker limit.');
        self::requireStorage($pdo);$settings=self::settings($pdo);
        if(!$settings['enabled'] || $settings['min_item']===null)throw new RuntimeException('API automation is disabled.');
        $q=$pdo->prepare("SELECT oi.id,oi.order_id FROM order_items oi JOIN orders o ON o.id=oi.order_id
            JOIN domain_registration_snapshots s ON s.order_item_id=oi.id AND s.order_id=oi.order_id AND s.registrar_provider='iphost'
            WHERE oi.id>=? AND oi.item_type='domain_registration' AND o.payment_status='paid'
            AND o.status='processing' AND o.provisioning_status='not_started'
            AND NOT EXISTS(SELECT 1 FROM wn_iphost_registration_queue q WHERE q.order_item_id=oi.id OR q.domain COLLATE utf8mb4_unicode_ci=LOWER(oi.reference) COLLATE utf8mb4_unicode_ci)
            AND NOT EXISTS(SELECT 1 FROM wn_iphost_domain_create_outcomes c WHERE c.order_item_id=oi.id OR c.domain COLLATE utf8mb4_unicode_ci=LOWER(oi.reference) COLLATE utf8mb4_unicode_ci)
            ORDER BY oi.id LIMIT ".$limit);
        $q->execute([$settings['min_item']]);$enrollmentErrors=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
            try{
                wn_sl_apply($pdo,(int)$row['order_id']);
                self::enqueue($pdo,(int)$row['order_id'],(int)$row['id']);
            }catch(Throwable $e){
                error_log('WN registration enrollment item '.$row['id'].': '.$e->getMessage());$enrollmentErrors[]=(int)$row['id'];
                $q=$pdo->prepare("INSERT INTO wn_iphost_registration_queue(order_id,order_item_id,domain,request_sha256,state,error_code)
                    SELECT oi.order_id,oi.id,LOWER(oi.reference),?,'held','enrollment_requires_review' FROM order_items oi
                    WHERE oi.id=? AND oi.order_id=? AND NOT EXISTS(SELECT 1 FROM wn_iphost_registration_queue q WHERE q.order_item_id=oi.id OR q.domain COLLATE utf8mb4_unicode_ci=LOWER(oi.reference) COLLATE utf8mb4_unicode_ci)");
                $q->execute([str_repeat('0',64),$row['id'],$row['order_id']]);
            }
        }
        $rows=$pdo->query("SELECT * FROM wn_iphost_registration_queue WHERE state='queued' ORDER BY id LIMIT ".$limit)->fetchAll(PDO::FETCH_ASSOC);
        $results=[];
        foreach($rows as $row){
            $q=$pdo->prepare("UPDATE wn_iphost_registration_queue SET state='dispatching',claimed_at=NOW() WHERE id=? AND state='queued'");
            $q->execute([$row['id']]);if($q->rowCount()!==1)continue;
            try{
                $payload=WnIphostCreatePipeline::payloadForOrder($pdo,(int)$row['order_id'],(int)$row['order_item_id'],(bool)$row['existing_manual'],true);
                $hash=hash('sha256',json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
                if(!hash_equals($row['request_sha256'],$hash))throw new RuntimeException('Queued registration payload changed.');
                $result=WnIphostCreatePipeline::executeQueued($pdo,$row,$payload);
                $state=($result['binding']??'')==='BOUND_UNVERIFIED'?'submitted_unverified':'uncertain';
                $q=$pdo->prepare("UPDATE wn_iphost_registration_queue SET state=?,finished_at=NOW() WHERE id=? AND state='dispatching'");
                $q->execute([$state,$row['id']]);
                if($q->rowCount()!==1)throw new RuntimeException('Cannot persist registration queue result.');
                $results[]=['item_id'=>(int)$row['order_item_id'],'state'=>$state];
            }catch(Throwable $e){
                error_log('WN registration worker item '.$row['order_item_id'].': '.$e->getMessage());
                $q=$pdo->prepare("UPDATE wn_iphost_registration_queue SET state='held',error_code='dispatch_requires_reconciliation',finished_at=NOW() WHERE id=? AND state='dispatching'");
                $q->execute([$row['id']]);
                $results[]=['item_id'=>(int)$row['order_item_id'],'state'=>'held'];
            }
        }
        $q=$pdo->query("SELECT COUNT(*) FROM wn_iphost_registration_queue WHERE state IN ('held','uncertain','dispatching')");
        return ['items'=>$results,'enrollment_errors'=>$enrollmentErrors,'attention_required'=>(int)$q->fetchColumn(),
            'registration_confirmed'=>false,'automatic_retry'=>false];
    }
}
